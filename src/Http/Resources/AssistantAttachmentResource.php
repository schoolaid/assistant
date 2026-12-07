<?php

namespace SchoolAid\Assistant\Http\Resources;

use SchoolAid\Assistant\Enums\AssistantAttachmentStatusEnum;
use SchoolAid\Assistant\Models\AssistantAttachment;
use SchoolAid\Assistant\Services\Attachments\AssistantAttachments;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Un archivo adjunto como lo ve el panel: el chip del composer después de subirlo y, en el historial
 * ({@see self::brief()}), el de cada mensaje. Uno vencido sale `expired` aunque `assistant:prune` no lo haya borrado
 * todavía. `download_url` (la ruta de descarga bajo el mismo prefijo de la request: `web-api/assistant`,
 * `central-api/assistant/chat`…) es null si el archivo venció o la API lo rechazó.
 *
 * `number` y `label`: su número en la conversación y su etiqueta en el idioma de la request («Imagen 2», «Document 1»,
 * {@see AssistantAttachments::panelLabel()}), la misma que lee el modelo; null si todavía no se mandó o se mandó antes de
 * la numeración. `expires_at` va en las dos formas: el panel no ofrece citar uno vencido.
 *
 * @mixin AssistantAttachment
 */
class AssistantAttachmentResource extends JsonResource
{
    private bool $brief = false;

    /**
     * La forma del historial: sin `tokens` (el chip del mensaje muestra páginas o filas).
     */
    public function brief(): static
    {
        $this->brief = true;

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $status = $this->resource->visibleStatus();

        return [
            'id' => $this->id,
            'filename' => $this->filename,
            'kind' => $this->kind->value,
            'mime_type' => $this->mime_type,
            'size' => $this->size_bytes,
            'pages' => $this->pages,
            'rows' => $this->rows,
            ...($this->brief ? [] : ['tokens' => $this->tokens]),
            'status' => $status->value,
            'number' => $this->number,
            'label' => AssistantAttachments::panelLabel($this->resource),
            'expires_at' => $this->expires_at?->toIso8601String(),
            'download_url' => $status === AssistantAttachmentStatusEnum::Ready ? $this->downloadUrl($request) : null,
        ];
    }

    private function downloadUrl(Request $request): ?string
    {
        $prefix = trim((string) $request->route()?->getPrefix(), '/');

        return $prefix === '' ? null : "/{$prefix}/attachments/{$this->id}/download";
    }
}
