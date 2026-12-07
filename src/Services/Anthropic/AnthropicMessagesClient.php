<?php

namespace SchoolAid\Assistant\Services\Anthropic;

use SchoolAid\Assistant\Enums\AssistantKeySourceEnum;
use SchoolAid\Assistant\Services\Settings\AssistantApiKeys;
use SchoolAid\Assistant\Support\AssistantNaming;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;

/**
 * POST /v1/messages (y /v1/messages/count_tokens, {@see self::countTokens()}) con la llave de
 * {@see AnthropicApiKeyResolver}.
 *
 * Un solo reintento ante una falla pasajera ({@see AnthropicRequestFailed::isTransient()}: sin conexión, 429, 529 u
 * otro 5xx), tras {@see self::RETRY_DELAY_SECONDS}, y solo si el primer intento falló rápido (antes de
 * {@see self::RETRY_WINDOW_SECONDS}): así el peor caso (30 s + 2 s + {@see self::TIMEOUT_SECONDS}) queda bajo el
 * `timeout` de 200 s del Job del paso con margen para sus tools. Un 4xx de la API no se repite.
 *
 * Las llaves se prueban en el orden de {@see AnthropicApiKeyResolver::candidates()}. Con una de SAID, si Anthropic dice que
 * llegó a su límite de gasto o que no hay crédito ({@see AnthropicRequestFailed::availableAgainAt()}), queda agotada
 * hasta esa fecha y el mismo pedido sale con la siguiente; un 401/403 con una general la marca `invalid` y también pasa
 * a la siguiente. Sin más llaves, {@see AnthropicKeysExhausted}. Cualquier otra falla sale tal cual.
 *
 * La propia del market no rota: un 401/403 la marca `invalid` y lanza {@see AnthropicApiKeyRejected}. La respuesta
 * lleva de dónde salió la llave (`keySource`).
 */
class AnthropicMessagesClient
{
    public const RETRY_WINDOW_SECONDS = 30;

    private const RETRY_DELAY_SECONDS = 2;

    private const TIMEOUT_SECONDS = 120;

    public function __construct(private readonly AnthropicApiKeyResolver $keys)
    {
    }

    /**
     * @param array<string, mixed> $payload cuerpo de POST /v1/messages (model, max_tokens, system, tools, messages…)
     * @param list<string> $betas headers beta de esta llamada (`anthropic-beta`); vacío, no se envía
     *
     * @throws AnthropicRequestFailed
     */
    public function create(array $payload, array $betas = []): AnthropicResponse
    {
        [$response, $key] = $this->sendRotating(fn (ResolvedApiKey $key): array => $this->postWith($key, '/messages', $payload, $betas));

        return AnthropicResponse::fromArray($response)->withKeySource($key->source);
    }

    /**
     * Los tokens de entrada de un pedido sin mandarlo (POST /v1/messages/count_tokens): gratis, con la misma llave y
     * el mismo reintento que {@see self::create()}. `model` sale de la config si el pedido no lo trae. La API rechaza en
     * el conteo las server tools, así que el pedido de un adjunto va sin `tools`. Un 400 es que la API no puede leer
     * lo que se le mandó.
     *
     * @param array<string, mixed> $payload `messages` y, si hace falta, `system`
     *
     * @throws AnthropicRequestFailed
     */
    public function countTokens(array $payload): int
    {
        $payload = ['model' => (string) AssistantNaming::config('model'), ...$payload];
        [$response] = $this->sendRotating(fn (ResolvedApiKey $key): array => $this->postWith($key, '/messages/count_tokens', $payload, []));

        if (! isset($response['input_tokens']) || ! is_numeric($response['input_tokens'])) {
            throw new AnthropicRequestFailed('Anthropic count_tokens answered without input_tokens.');
        }

        return (int) $response['input_tokens'];
    }

    /**
     * @param array<string, mixed> $payload
     * @param list<string> $betas
     * @return array<string, mixed>
     *
     * @throws AnthropicRequestFailed
     */
    private function postWith(ResolvedApiKey $key, string $path, array $payload, array $betas): array
    {
        $headers = [
            'x-api-key' => $key->key,
            'anthropic-version' => AnthropicSettings::version(),
        ];

        if ($betas !== []) {
            $headers['anthropic-beta'] = implode(',', $betas);
        }

        $retryUntil = now()->addSeconds(self::RETRY_WINDOW_SECONDS);

        try {
            return $this->send($headers, $path, $payload);
        } catch (AnthropicRequestFailed $failure) {
            if (! $failure->isTransient() || now()->greaterThanOrEqualTo($retryUntil)) {
                throw $failure;
            }
        }

        Sleep::for(self::RETRY_DELAY_SECONDS)->seconds();

        return $this->send($headers, $path, $payload);
    }

    /**
     * Manda el pedido con cada candidata hasta que una responde o la falla no es de llave.
     *
     * @param  Closure(ResolvedApiKey): array<string, mixed>  $send
     * @return array{0: array<string, mixed>, 1: ResolvedApiKey}
     *
     * @throws AnthropicRequestFailed
     */
    private function sendRotating(Closure $send): array
    {
        foreach ($this->keys->candidates() as $key) {
            try {
                return [$send($key), $key];
            } catch (AnthropicRequestFailed $failure) {
                if (! $this->setAside($key, $failure)) {
                    throw $this->rejectedKey($key, $failure) ?? $failure;
                }
            }
        }

        throw new AnthropicKeysExhausted('No SAID Anthropic key is available.');
    }

    /**
     * Una llave de SAID que no puede seguir: agotada (límite o sin crédito, hasta su fecha) o, si es una general,
     * rechazada (`invalid`). True si quedó marcada y el pedido puede pasar a la siguiente.
     */
    private function setAside(ResolvedApiKey $key, AnthropicRequestFailed $failure): bool
    {
        if ($key->source !== AssistantKeySourceEnum::Said) {
            return false;
        }

        $keys = app(AssistantApiKeys::class);
        $until = $failure->availableAgainAt(CarbonImmutable::now());
        $last4 = Str::substr($key->key, -4);

        if ($until !== null) {
            $key->row !== null
                ? $keys->markExhausted($key->row, $until, $failure->getMessage())
                : $keys->markEnvExhausted($until, $failure->getMessage());

            Log::warning('Anthropic usage limit reached on an assistant key; trying the next one.', [
                'last4' => $last4,
                'env' => $key->row === null,
                'until' => $until->toIso8601String(),
            ]);

            return true;
        }

        if ($key->row !== null && in_array($failure->status, [401, 403], true)) {
            $keys->markInvalid($key->row, $failure->getMessage());

            Log::warning('Anthropic rejected an assistant key; trying the next one.', ['last4' => $last4, 'status' => $failure->status]);

            return true;
        }

        return false;
    }

    /**
     * Anthropic no acepta la llave: si es una guardada, queda `invalid`; si es la propia del market, la falla pasa a
     * ser {@see AnthropicApiKeyRejected}.
     */
    private function rejectedKey(ResolvedApiKey $key, AnthropicRequestFailed $failure): ?AnthropicApiKeyRejected
    {
        if (! in_array($failure->status, [401, 403], true) || $key->row === null) {
            return null;
        }

        app(AssistantApiKeys::class)->markInvalid($key->row, $failure->getMessage());

        return $key->source === AssistantKeySourceEnum::Own
            ? new AnthropicApiKeyRejected($failure->getMessage(), $failure->status)
            : null;
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     *
     * @throws AnthropicRequestFailed
     */
    private function send(array $headers, string $path, array $payload): array
    {
        try {
            $response = Http::withHeaders($headers)
                ->timeout(self::TIMEOUT_SECONDS)
                ->acceptJson()
                ->post(AnthropicSettings::url().$path, $payload);
        } catch (ConnectionException $exception) {
            throw new AnthropicRequestFailed('Anthropic request failed: '.$exception->getMessage(), connectionFailed: true);
        }

        if ($response->failed()) {
            throw new AnthropicRequestFailed(
                'Anthropic answered HTTP '.$response->status().': '.($response->json('error.message') ?? $response->body()),
                $response->status(),
            );
        }

        return (array) $response->json();
    }
}
