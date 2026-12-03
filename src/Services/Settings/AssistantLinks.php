<?php

namespace SchoolAid\Assistant\Services\Settings;

use SchoolAid\Assistant\Contracts\LinkReading;
use SchoolAid\Assistant\Models\AssistantTenantSetting;
use SchoolAid\Assistant\Support\AssistantNaming;
use SchoolAid\Assistant\Support\AssistantPlace;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * La lectura de links de cada espacio, guardada en `assistant_tenant_settings` (fila por `AssistantPlace::key()`): el
 * interruptor (`links_enabled`, apagado sin fila) y la última vez que Anthropic rechazó la tool (`links_unavailable_at`,
 * `links_last_error`). Es la implementación del motor de {@see LinkReading}: un host la liga tal cual o la envuelve
 * para avisar a alguien (en MarketAid, `Host\MarketLinkReading`).
 *
 * Un rechazo deja la tool sin declararse `assistant.links.retry_after_hours`; después se vuelve a probar sola (si la
 * organización la volvió a encender, sigue; si no, otro 400 y otra marca). Encender el interruptor o cambiar la llave
 * propia la borran antes.
 *
 * Se lee la fila entera y no la columna: sin la migración (la ventana entre el deploy y el Job de migraciones) el
 * atributo falta y la lectura queda apagada, en vez de romper cada turno.
 */
class AssistantLinks implements LinkReading
{
    /**
     * El ancho de `links_last_error` (`varchar(500)`). `Str::limit()` agrega `...` después del corte, así que se corta
     * tres antes: con MySQL estricto, un error más largo no se guarda y la marca de rechazo no queda.
     */
    private const MAX_ERROR_CHARS = 500;

    public function offered(): bool
    {
        $row = $this->row(AssistantPlace::key());

        return $row !== null && $row->links_enabled && ! $this->recentlyRejected($row);
    }

    public function rejected(string $error): void
    {
        $this->markUnavailable($error);
    }

    /**
     * Marca el rechazo en la fila del espacio en curso y la devuelve (su id es el sujeto del aviso del host).
     */
    public function markUnavailable(string $error): AssistantTenantSetting
    {
        $error = Str::limit($error, self::MAX_ERROR_CHARS - 3);

        Log::warning('Anthropic rejected the web_fetch tool: the assistant stops reading links for a while.', [
            'place' => AssistantPlace::key(),
            'error' => $error,
        ]);

        return AssistantTenantSetting::query()->updateOrCreate(['tenant_id' => AssistantPlace::key()], [
            'links_unavailable_at' => now(),
            'links_last_error' => $error,
        ]);
    }

    /**
     * Lo que fija la plataforma para un espacio. Encender borra la marca de rechazo: se vuelve a probar ya.
     */
    public function setEnabled(string $placeKey, bool $enabled): void
    {
        AssistantTenantSetting::query()->updateOrCreate(
            ['tenant_id' => $placeKey],
            $enabled ? ['links_enabled' => true, 'links_unavailable_at' => null, 'links_last_error' => null] : ['links_enabled' => false],
        );
    }

    /**
     * Con otra llave puede que su organización sí tenga web fetch: se vuelve a probar en el turno siguiente. Como
     * {@see self::offered()}, lee la fila entera: sin la migración no hay marca y guardar la llave no se rompe.
     */
    public function clearUnavailable(string $placeKey): void
    {
        $row = $this->row($placeKey);

        if ($row?->links_unavailable_at === null) {
            return;
        }

        $row->forceFill(['links_unavailable_at' => null, 'links_last_error' => null])->save();
    }

    /**
     * Para el panel y la central: `available` es lo que decide {@see self::offered()}; `unavailable_at` y `last_error`
     * dicen por qué no, mientras el rechazo siga vigente.
     *
     * @return array{enabled: bool, available: bool, unavailable_at: string|null, last_error: string|null}
     */
    public function state(): array
    {
        $row = $this->row(AssistantPlace::key());
        $rejected = $row !== null && $this->recentlyRejected($row);

        return [
            'enabled' => (bool) $row?->links_enabled,
            'available' => $row !== null && $row->links_enabled && ! $rejected,
            'unavailable_at' => $rejected ? $row->links_unavailable_at?->toIso8601String() : null,
            'last_error' => $rejected ? $row->links_last_error : null,
        ];
    }

    private function recentlyRejected(AssistantTenantSetting $row): bool
    {
        $since = $row->links_unavailable_at;

        return $since instanceof Carbon
            && $since->greaterThan(now()->subHours(max(1, (int) AssistantNaming::config('links.retry_after_hours', 24))));
    }

    private function row(string $placeKey): ?AssistantTenantSetting
    {
        return AssistantTenantSetting::query()->where('tenant_id', $placeKey)->first();
    }
}
