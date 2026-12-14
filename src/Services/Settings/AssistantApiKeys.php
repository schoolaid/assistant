<?php

namespace SchoolAid\Assistant\Services\Settings;

use SchoolAid\Assistant\Support\AssistantNaming;
use SchoolAid\Assistant\Services\Anthropic\AnthropicSettings;
use SchoolAid\Assistant\Enums\AssistantApiKeyStatusEnum;
use SchoolAid\Assistant\Models\AssistantApiKey;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Guarda, quita y describe las llaves de Anthropic del asistente: las generales de SAID (`tenant_id` null, una lista en
 * orden: {@see self::add()}, {@see self::reorder()}, {@see self::deleteGeneral()},
 * {@see self::reactivateGeneral()}) y la propia de cada market. Antes de guardar, la prueba con `GET /v1/models` (gratis, no consume tokens): si Anthropic no la acepta o no
 * se pudo probar, no se guarda. Ninguna respuesta lleva la llave: {@see self::state()} da `last4` y el estado.
 *
 * Guardar o quitar la llave propia de un market borra su marca de lectura de links rechazada ({@see AssistantLinks}):
 * la organización de la otra llave puede tener web fetch encendido.
 */
class AssistantApiKeys
{
    private const VERIFY_TIMEOUT_SECONDS = 15;

    /**
     * El ancho de `last_error` (`varchar(500)`). `Str::limit()` agrega `...` después del corte, así que se corta
     * tres antes: con MySQL estricto, un error más largo no se guarda y la llave no queda `invalid`.
     */
    private const MAX_ERROR_CHARS = 500;

    public function __construct(private readonly AssistantLinks $links)
    {
    }

    /**
     * La llave propia de un market (la reemplaza o la crea). Las generales de SAID van por {@see self::add()}.
     *
     * @throws AssistantSettingsRejected 422 `assistant_api_key_invalid` en `errors.api_key`
     */
    public function save(string $tenantId, string $apiKey, ?string $updatedBy): AssistantApiKey
    {
        $apiKey = $this->verified($apiKey);

        $row = $this->find($tenantId) ?? new AssistantApiKey(['tenant_id' => $tenantId]);
        $this->store($row, $apiKey, $updatedBy);
        $this->links->clearUnavailable($tenantId);

        return $row;
    }

    /**
     * Agrega una llave general de SAID al final de la lista. Una que ya está en la lista (en cualquier estado) se rechaza
     * antes de probarla con Anthropic.
     *
     * @throws AssistantSettingsRejected 422 `assistant_api_key_duplicate` o `assistant_api_key_invalid` en `errors.api_key`
     */
    public function add(string $apiKey, ?string $updatedBy): AssistantApiKey
    {
        $this->rejectDuplicateGeneral(trim($apiKey));
        $apiKey = $this->verified($apiKey);
        $last = (int) AssistantApiKey::query()->whereNull('tenant_id')->max('position');

        return $this->store(new AssistantApiKey(['tenant_id' => null, 'position' => $last + 1]), $apiKey, $updatedBy);
    }

    /**
     * Quita una llave general de SAID. False si el id no es de una general.
     */
    public function deleteGeneral(int $id): bool
    {
        return AssistantApiKey::query()->whereNull('tenant_id')->whereKey($id)->delete() > 0;
    }

    /**
     * Nuevo orden de las llaves generales: `$ids` tiene que ser exactamente el conjunto de las generales, sin repetir.
     *
     * @param  list<int>  $ids
     *
     * @throws AssistantSettingsRejected 422 `assistant_api_keys_order_invalid` en `errors.ids`
     */
    public function reorder(array $ids): void
    {
        $current = AssistantApiKey::query()->whereNull('tenant_id')->pluck('id')->map(fn ($id): int => (int) $id)->sort()->values()->all();
        $given = collect($ids)->map(fn ($id): int => (int) $id);

        if ($given->duplicates()->isNotEmpty() || $given->sort()->values()->all() !== $current) {
            throw AssistantSettingsRejected::on('ids', AssistantSettingsRejected::API_KEYS_ORDER_INVALID);
        }

        DB::connection((new AssistantApiKey)->getConnectionName())->transaction(function () use ($given): void {
            $given->each(fn (int $id, int $index) => AssistantApiKey::query()->whereKey($id)->update(['position' => $index + 1]));
        });
    }

    /**
     * Quita la llave propia de un market. Las generales de SAID se quitan por id con {@see self::deleteGeneral()}.
     */
    public function delete(string $tenantId): void
    {
        $this->find($tenantId)?->delete();
        $this->links->clearUnavailable($tenantId);
    }

    /**
     * Anthropic rechazó la llave en uso (401/403): queda `invalid` hasta que la cambien. No se reemplaza por otra.
     */
    public function markInvalid(AssistantApiKey $key, string $error): void
    {
        AssistantApiKey::query()->whereKey($key->getKey())->update([
            'status' => AssistantApiKeyStatusEnum::Invalid->value,
            'last_error' => Str::limit($error, self::MAX_ERROR_CHARS - 3),
        ]);
    }

    /**
     * Anthropic dijo que la llave llegó a su límite de gasto: se salta hasta `$until` y vuelve sola. La fecha se guarda
     * en la zona de la app, como cualquier timestamp de Eloquent.
     */
    public function markExhausted(AssistantApiKey $key, CarbonImmutable $until, string $error): void
    {
        AssistantApiKey::query()->whereKey($key->getKey())->update([
            'exhausted_until' => $until->setTimezone(config('app.timezone')),
            'last_error' => Str::limit($error, self::MAX_ERROR_CHARS - 3),
        ]);
    }

    /**
     * Devuelve antes de tiempo una llave general de SAID agotada (por ejemplo, porque subieron su límite en Anthropic):
     * borra `exhausted_until` y el `last_error` que dejó {@see self::markExhausted()}, en su misma posición. El resolver
     * lee la lista de la base en cada pedido, así que el siguiente ya puede tomarla. Una llave que no está agotada no
     * cambia. False si el id no es de una general.
     *
     * @throws AssistantSettingsRejected 422 `assistant_api_key_not_reactivatable` en `errors.id` si Anthropic la rechazó
     */
    public function reactivateGeneral(int $id, ?string $updatedBy): bool
    {
        $key = AssistantApiKey::query()->whereNull('tenant_id')->find($id);

        if ($key === null) {
            return false;
        }

        if ($key->status === AssistantApiKeyStatusEnum::Invalid) {
            throw AssistantSettingsRejected::on('id', AssistantSettingsRejected::API_KEY_NOT_REACTIVATABLE);
        }

        if ($key->exhausted_until !== null) {
            $key->fill(['exhausted_until' => null, 'last_error' => null, 'updated_by' => $updatedBy])->save();
        }

        return true;
    }

    /**
     * `ANTHROPIC_API_KEY` llegó a su límite: no tiene fila, así que su «agotada hasta» va en caché hasta esa fecha. La
     * clave lleva una huella de la llave: cambiar la env la deja disponible otra vez.
     */
    public function markEnvExhausted(CarbonImmutable $until, string $error): void
    {
        $key = $this->envCacheKey();

        if ($key === null || $until->lessThanOrEqualTo(now())) {
            return;
        }

        Cache::put($key, ['until' => $until->utc()->toIso8601String(), 'error' => Str::limit($error, self::MAX_ERROR_CHARS - 3)], $until);
    }

    /**
     * Hasta cuándo está agotada `ANTHROPIC_API_KEY`, o null si no lo está (o no hay).
     */
    public function envExhaustedUntil(): ?CarbonImmutable
    {
        $key = $this->envCacheKey();
        $state = $key !== null ? Cache::get($key) : null;

        if (! is_array($state) || ! is_string($state['until'] ?? null)) {
            return null;
        }

        $until = CarbonImmutable::parse($state['until']);

        return $until->greaterThan(now()) ? $until : null;
    }

    /**
     * `exhausted_until` solo mientras siga en el futuro: una llave que ya volvió no dice «agotada hasta» una fecha pasada.
     *
     * @return array{id: int, last4: string, position: int|null, status: string, exhausted_until: string|null, verified_at: string|null, last_error: string|null}|null
     */
    public function state(?AssistantApiKey $key): ?array
    {
        if ($key === null) {
            return null;
        }

        return [
            'id' => (int) $key->getKey(),
            'last4' => $key->last4,
            'position' => $key->position,
            'status' => $key->status->value,
            'exhausted_until' => $key->exhausted_until?->isFuture() ? $key->exhausted_until->toIso8601String() : null,
            'verified_at' => $key->verified_at?->toIso8601String(),
            'last_error' => $key->last_error,
        ];
    }

    private function envCacheKey(): ?string
    {
        $env = AnthropicSettings::apiKey();

        return $env === '' ? null : 'assistant:env-key-exhausted:'.substr(hash('sha256', $env), 0, 16);
    }

    private function find(string $tenantId): ?AssistantApiKey
    {
        return AssistantApiKey::query()->where('tenant_id', $tenantId)->first();
    }

    /**
     * Compara con el valor descifrado de cada llave general (son pocas). Una fila que no se descifra (otra `APP_KEY`) no
     * cuenta como repetida.
     *
     * @throws AssistantSettingsRejected 422 `assistant_api_key_duplicate` en `errors.api_key`
     */
    private function rejectDuplicateGeneral(string $apiKey): void
    {
        if ($apiKey === '') {
            return;
        }

        $duplicate = AssistantApiKey::query()->whereNull('tenant_id')->get()->first(function (AssistantApiKey $key) use ($apiKey): bool {
            try {
                return hash_equals((string) $key->api_key, $apiKey);
            } catch (DecryptException) {
                return false;
            }
        });

        if ($duplicate !== null) {
            throw AssistantSettingsRejected::on('api_key', AssistantSettingsRejected::API_KEY_DUPLICATE, ['last4' => $duplicate->last4]);
        }
    }

    /**
     * @throws AssistantSettingsRejected
     */
    private function verified(string $apiKey): string
    {
        $apiKey = trim($apiKey);
        $failure = $this->verify($apiKey);

        if ($failure !== null) {
            throw AssistantSettingsRejected::on('api_key', AssistantSettingsRejected::API_KEY_INVALID, ['reason' => $failure]);
        }

        return $apiKey;
    }

    private function store(AssistantApiKey $row, string $apiKey, ?string $updatedBy): AssistantApiKey
    {
        $row->fill([
            'api_key' => $apiKey,
            'last4' => Str::substr($apiKey, -4),
            'status' => AssistantApiKeyStatusEnum::Valid,
            'verified_at' => now(),
            'exhausted_until' => null,
            'last_error' => null,
            'updated_by' => $updatedBy,
        ])->save();

        return $row;
    }

    /**
     * Motivo por el que la llave no sirve, o null si Anthropic la aceptó.
     */
    private function verify(string $apiKey): ?string
    {
        if ($apiKey === '') {
            return AssistantNaming::trans('settings.api_key_empty');
        }

        try {
            $response = Http::withHeaders([
                'x-api-key' => $apiKey,
                'anthropic-version' => AnthropicSettings::version(),
            ])
                ->timeout(self::VERIFY_TIMEOUT_SECONDS)
                ->acceptJson()
                ->get(AnthropicSettings::url().'/models', ['limit' => 1]);
        } catch (ConnectionException) {
            return AssistantNaming::trans('settings.api_key_unreachable');
        }

        if ($response->successful()) {
            return null;
        }

        return in_array($response->status(), [401, 403], true)
            ? AssistantNaming::trans('settings.api_key_rejected')
            : AssistantNaming::trans('settings.api_key_unverified', ['status' => $response->status()]);
    }
}
