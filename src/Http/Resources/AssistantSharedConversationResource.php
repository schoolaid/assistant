<?php

namespace SchoolAid\Assistant\Http\Resources;

use SchoolAid\Assistant\Models\AssistantConversationShare;
use SchoolAid\Assistant\Models\AssistantMessage;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Una conversación compartida como la lee otra persona del staff: el título, quién la compartió (solo el nombre), cuándo
 * (`shared_at`, la última vez que se corrió el corte) y sus mensajes visibles hasta el corte, del más viejo al más nuevo
 * ({@see AssistantSharedMessageResource}). Nunca el id de la conversación.
 *
 * @mixin AssistantConversationShare
 */
class AssistantSharedConversationResource extends JsonResource
{
    /**
     * @param  Collection<int, AssistantMessage>  $messages
     */
    public function __construct(AssistantConversationShare $share, private readonly Collection $messages)
    {
        parent::__construct($share);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'title' => $this->conversation?->title,
            'shared_by' => ['name' => $this->user?->name],
            'shared_at' => $this->shared_at?->toIso8601String(),
            'messages' => AssistantSharedMessageResource::collection($this->messages),
        ];
    }
}
