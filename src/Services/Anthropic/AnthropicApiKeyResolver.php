<?php

namespace SchoolAid\Assistant\Services\Anthropic;

use SchoolAid\Assistant\Contracts\Workspace;
use SchoolAid\Assistant\Enums\AssistantApiKeyStatusEnum;
use SchoolAid\Assistant\Enums\AssistantKeySourceEnum;
use SchoolAid\Assistant\Models\AssistantApiKey;
use SchoolAid\Assistant\Services\Settings\AssistantApiKeys;
use SchoolAid\Assistant\Services\Settings\AssistantSettings;

/**
 * Único punto donde se decide con qué llaves se llama a Anthropic ({@see AssistantSettings::keySource()}), en el orden
 * en que se prueban ({@see self::candidates()}):
 *
 * - La propia del market, si central se lo permite y la cargó: sola. Si Anthropic ya la rechazó (`invalid`), falla con
 *   {@see AnthropicApiKeyRejected} sin llamar: no se cambia por las de SAID, que pagarían sin tope.
 * - Si no, las de SAID: las generales disponibles en su orden (ni rechazadas ni agotadas) y, al final,
 *   `ANTHROPIC_API_KEY` si no está agotada. {@see AnthropicMessagesClient} pasa a la siguiente cuando una llega a su
 *   límite.
 *
 * Fuera de la tenancy (comandos de central) solo hay las de SAID. La lista se lee de la base en cada llamada.
 */
class AnthropicApiKeyResolver
{
    public function __construct(
        private readonly AssistantSettings $settings,
        private readonly AssistantApiKeys $keys,
        private readonly Workspace $workspace,
    ) {
    }

    /**
     * La primera de {@see self::candidates()}.
     *
     * @throws AnthropicRequestFailed
     */
    public function resolve(): ResolvedApiKey
    {
        return $this->candidates()[0];
    }

    /**
     * Las llaves con las que se puede mandar un pedido ahora, en orden; nunca vacía.
     *
     * @return non-empty-list<ResolvedApiKey>
     *
     * @throws AnthropicApiKeyRejected la propia del market ya fue rechazada
     * @throws AnthropicKeysExhausted hay llaves de SAID, pero ninguna disponible
     * @throws AnthropicRequestFailed no hay ninguna llave configurada
     */
    public function candidates(): array
    {
        if ($this->workspace->id() !== null && $this->settings->keySource() === AssistantKeySourceEnum::Own) {
            $own = $this->settings->ownKey();

            if ($own->status === AssistantApiKeyStatusEnum::Invalid) {
                throw new AnthropicApiKeyRejected('The market API key was rejected by Anthropic: '.$own->last_error);
            }

            return [new ResolvedApiKey($own->api_key, AssistantKeySourceEnum::Own, $own)];
        }

        $general = $this->settings->generalKeys();
        $now = now();
        $candidates = $general
            ->filter(fn (AssistantApiKey $key): bool => $key->isAvailable($now))
            ->map(fn (AssistantApiKey $key): ResolvedApiKey => new ResolvedApiKey($key->api_key, AssistantKeySourceEnum::Said, $key))
            ->values()
            ->all();

        $env = AnthropicSettings::apiKey();
        $envExhausted = $env !== '' && $this->keys->envExhaustedUntil() !== null;

        if ($env !== '' && ! $envExhausted) {
            $candidates[] = new ResolvedApiKey($env, AssistantKeySourceEnum::Said, null);
        }

        if ($candidates !== []) {
            return $candidates;
        }

        if ($general->isNotEmpty() || $envExhausted) {
            throw new AnthropicKeysExhausted('No SAID Anthropic key is available.');
        }

        throw new AnthropicRequestFailed('ANTHROPIC_API_KEY is not configured.');
    }
}
