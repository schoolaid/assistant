<?php

namespace SchoolAid\Assistant\Services\Attachments;

use SchoolAid\Assistant\Enums\AssistantAttachmentKindEnum;

/**
 * El bloque de la Messages API que lleva un adjunto. Es el mismo para `count_tokens` al subirlo y para cada paso que lo
 * reenvía ({@see \SchoolAid\Assistant\Services\Agent\ConversationTranscript}): siempre los mismos bytes del derivado,
 * así que el prefijo de la conversación no cambia y la caché y las firmas de `thinking` siguen valiendo.
 *
 * - imagen → `image` en base64 con el MIME del derivado;
 * - PDF → `document` en base64, con `title`;
 * - .docx, hoja y texto → `document` de texto plano (el texto extraído), con `title`.
 *
 * Sin `citations`: cambian la forma del texto de la respuesta.
 */
final class AttachmentBlocks
{
    /**
     * @param  string  $data  los bytes del derivado (imagen), del PDF original o el texto extraído
     * @return array<string, mixed>
     */
    public static function for(AssistantAttachmentKindEnum $kind, string $data, string $mimeType, string $title): array
    {
        return match ($kind) {
            AssistantAttachmentKindEnum::Image => [
                'type' => 'image',
                'source' => ['type' => 'base64', 'media_type' => $mimeType, 'data' => base64_encode($data)],
            ],
            AssistantAttachmentKindEnum::Pdf => [
                'type' => 'document',
                'source' => ['type' => 'base64', 'media_type' => 'application/pdf', 'data' => base64_encode($data)],
                'title' => $title,
            ],
            default => [
                'type' => 'document',
                'source' => ['type' => 'text', 'media_type' => 'text/plain', 'data' => $data],
                'title' => $title,
            ],
        };
    }
}
