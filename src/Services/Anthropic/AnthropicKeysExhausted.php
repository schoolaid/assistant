<?php

namespace SchoolAid\Assistant\Services\Anthropic;

/**
 * Ninguna llave de SAID puede llamar a Anthropic ahora: todas las generales están agotadas o rechazadas y
 * `ANTHROPIC_API_KEY` no está o también llegó a su límite. Va sin `status`, para que los manejadores de un 400 (pedido
 * demasiado largo, adjunto ilegible, resumen rechazado) no la tomen por un pedido que Anthropic no pudo leer. El turno
 * falla con {@see \SchoolAid\Assistant\Services\Agent\AssistantTurnRunner::KEYS_EXHAUSTED_MESSAGE}.
 */
final class AnthropicKeysExhausted extends AnthropicRequestFailed
{
    public function __construct(string $message)
    {
        parent::__construct($message);
    }
}
