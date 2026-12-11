<?php

namespace SchoolAid\Assistant\Http\Resources;

use SchoolAid\Assistant\Models\AssistantConversationShare;
use SchoolAid\Assistant\Services\Sharing\AssistantConversationSharing;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * El enlace activo de una conversación, como lo ve su autor. La URL la arma el panel con `token` en su propio host.
 * `shared_at`: la última vez que compartió (cuando se corrió el corte). `is_current`: no hay mensajes visibles después de
 * `up_to_message_id` ({@see AssistantConversationSharing::isCurrent()}); si es false, el enlace no muestra lo último. Es la
 * respuesta del 200 de compartir y el `share` de la conversación.
 *
 * @mixin AssistantConversationShare
 */
class AssistantConversationShareResource extends JsonResource
{
    private ?bool $current = null;

    /**
     * `is_current` ya resuelto ({@see AssistantConversationSharing::currentEach()}): sin una consulta por enlace.
     */
    public function withCurrent(bool $current): static
    {
        $this->current = $current;

        return $this;
    }

    /**
     * @return array{token: string, shared_at: string|null, up_to_message_id: int, is_current: bool}
     */
    public function toArray(Request $request): array
    {
        return [
            'token' => $this->token,
            'shared_at' => $this->shared_at?->toIso8601String(),
            'up_to_message_id' => $this->up_to_message_id,
            'is_current' => $this->current ?? app(AssistantConversationSharing::class)->isCurrent($this->resource),
        ];
    }
}
