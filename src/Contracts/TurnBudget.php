<?php

namespace SchoolAid\Assistant\Contracts;

use SchoolAid\Assistant\Services\Anthropic\AnthropicResponse;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * A qué presupuesto va el gasto de un turno. El staff gasta contra el tope del market y el suyo por usuario
 * ({@see \SchoolAid\Assistant\Services\Usage\AssistantBudget}); otra audiencia aporta el suyo.
 */
interface TurnBudget
{
    /**
     * Falla antes de abrir un turno si la persona ya no puede enviar.
     *
     * @throws \Throwable una excepción que se presenta sola (la del staff: AssistantBudgetExceeded)
     */
    public function ensureCanSend(Authenticatable $user): void;

    /**
     * Registra lo que costó una respuesta del modelo y devuelve el costo en USD.
     */
    public function recordTurnUsage(AnthropicResponse $response, PanelSnapshot $context): float;
}
