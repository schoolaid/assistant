<?php

namespace SchoolAid\Assistant\Http\Controllers\Admin;

use SchoolAid\Assistant\Http\Controllers\AssistantController;
use SchoolAid\Assistant\Http\Resources\AssistantSharedConversationResource;
use SchoolAid\Assistant\Models\AssistantAttachment;
use SchoolAid\Assistant\Models\AssistantConversationShare;
use SchoolAid\Assistant\Models\AssistantMessage;
use SchoolAid\Assistant\Services\AssistantRequestRefused;
use SchoolAid\Assistant\Services\Attachments\AssistantAttachmentUploader;
use SchoolAid\Assistant\Services\Sharing\AssistantConversationSharing;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Leer una conversación compartida: cualquier persona con sesión en el panel del mismo market, sin el permiso del
 * asistente ni la policy de dueño (la app monta estas rutas fuera de la doble llave). El token vive en la base del
 * market, así que el de otro market responde 404 solo.
 */
class AssistantSharedConversationController extends AssistantController
{
    public function __construct(private readonly AssistantConversationSharing $sharing)
    {
    }

    /**
     * 200 con los mensajes visibles hasta el corte, del más viejo al más nuevo, sin paginar (la conversación ya tiene
     * tope por `max_conversation_input_tokens`). 404 `assistant_share_not_found`, 410 `assistant_share_revoked`.
     */
    public function show(string $token): AssistantSharedConversationResource
    {
        $share = $this->sharing->resolve($token);

        return new AssistantSharedConversationResource($share, $this->messagesOf($share));
    }

    /**
     * El original de un archivo que va (subido o citado) en un mensaje hasta el corte; otro responde 404. 410
     * `assistant_share_revoked` si el enlace se revocó, 410 `assistant_attachment_expired` si el archivo venció.
     */
    public function download(string $token, string $attachment): StreamedResponse
    {
        $share = $this->sharing->resolve($token);
        $model = $this->sharedAttachment($share, $attachment);

        if ($model === null) {
            abort(404);
        }

        if ($model->isExpired() || ! AssistantAttachmentUploader::disk()->exists($model->path)) {
            throw AssistantRequestRefused::attachmentExpired();
        }

        return AssistantAttachmentUploader::disk()->download($model->path, $model->filename, ['Content-Type' => $model->mime_type]);
    }

    /**
     * @return Collection<int, AssistantMessage>
     */
    private function messagesOf(AssistantConversationShare $share): Collection
    {
        return $this->messagesUpToCut($share)
            ->with('confirmation.undoOffer')
            ->orderBy('id')
            ->get();
    }

    /**
     * Un archivo de un mensaje `user` hasta el corte: subido en él (`message_id`) o citado (`payload.cited_attachments`).
     */
    private function sharedAttachment(AssistantConversationShare $share, string $id): ?AssistantAttachment
    {
        $model = AssistantAttachment::query()
            ->where('conversation_id', $share->conversation_id)
            ->find($id);

        if ($model === null) {
            return null;
        }

        $messages = $this->messagesUpToCut($share)->where('role', 'user')->get(['id', 'role', 'payload']);

        foreach ($messages as $message) {
            $payload = (array) $message->payload;
            $ids = array_map('strval', [...(array) ($payload['attachments'] ?? []), ...(array) ($payload['cited_attachments'] ?? [])]);

            if (in_array($model->id, $ids, true)) {
                return $model;
            }
        }

        return null;
    }

    /**
     * @return Builder<AssistantMessage>
     */
    private function messagesUpToCut(AssistantConversationShare $share): Builder
    {
        return AssistantMessage::query()
            ->where('conversation_id', $share->conversation_id)
            ->visibleInPanel()
            ->where('id', '<=', $share->up_to_message_id);
    }
}
