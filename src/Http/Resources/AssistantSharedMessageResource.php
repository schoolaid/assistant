<?php

namespace SchoolAid\Assistant\Http\Resources;

use SchoolAid\Assistant\Models\AssistantMessage;
use Illuminate\Http\Request;

/**
 * Un mensaje de una conversación compartida: la forma de {@see AssistantMessageResource} sin lo interno ni lo que solo
 * sirve a su autor.
 *
 * - Sin `helpful`.
 * - `confirmation`: solo `summary`, `details`, `status`, `undone` y `entities` (sin el id, la tool, el `preview`, el
 *   `result`, el vencimiento ni el deshacer).
 * - `file`: solo `format`, `title`, `filename`, `rows` y `status`: la exportación se hizo con los permisos del autor y
 *   no se baja desde el enlace.
 * - `attachments` y `cited_attachments`: `download_url` apunta a la descarga del enlace
 *   (`…/shared/{token}/attachments/{id}/download`, el token de la ruta en curso), o null si ya no se baja.
 * - `entities` y los de la tarjeta se etiquetan con quien lee (sus permisos y su sucursal), como en el chat normal.
 *
 * @mixin AssistantMessage
 */
class AssistantSharedMessageResource extends AssistantMessageResource
{
    private const CONFIRMATION_KEYS = ['summary', 'details', 'status', 'undone', 'entities'];

    private const FILE_KEYS = ['format', 'title', 'filename', 'rows', 'status'];

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $message = parent::toArray($request);
        unset($message['helpful']);

        $confirmation = $message['confirmation'];
        $file = $message['file'];

        return [
            ...$message,
            'attachments' => array_map(fn (array $file): array => $this->sharedFile($request, $file), $message['attachments']),
            'cited_attachments' => array_map(fn (array $file): array => $this->sharedFile($request, $file), $message['cited_attachments']),
            'confirmation' => $confirmation === null ? null : array_intersect_key($confirmation->resolve($request), array_flip(self::CONFIRMATION_KEYS)),
            'file' => $file === null ? null : array_intersect_key($file->resolve($request), array_flip(self::FILE_KEYS)),
        ];
    }

    /**
     * @param  array<string, mixed>  $file
     * @return array<string, mixed>
     */
    private function sharedFile(Request $request, array $file): array
    {
        $prefix = trim((string) $request->route()?->getPrefix(), '/');
        $token = (string) $request->route('token');

        return [
            ...$file,
            'download_url' => $file['download_url'] === null || $prefix === '' || $token === ''
                ? null
                : "/{$prefix}/shared/{$token}/attachments/{$file['id']}/download",
        ];
    }
}
