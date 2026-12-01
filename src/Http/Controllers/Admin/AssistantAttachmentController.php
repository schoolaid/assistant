<?php

namespace SchoolAid\Assistant\Http\Controllers\Admin;

use SchoolAid\Assistant\Http\Controllers\AssistantController;
use SchoolAid\Assistant\Http\Requests\StoreAssistantAttachmentRequest;
use SchoolAid\Assistant\Http\Resources\AssistantAttachmentResource;
use SchoolAid\Assistant\Models\AssistantAttachment;
use SchoolAid\Assistant\Services\AssistantRequestRefused;
use SchoolAid\Assistant\Services\Attachments\AssistantAttachmentUploader;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Los archivos que la persona adjunta en el chat. Cada uno es solo de quien lo subió y del espacio donde lo subió: uno
 * ajeno responde 404, como si no existiera. Se bajan con la sesión del panel, nunca con un enlace público.
 */
class AssistantAttachmentController extends AssistantController
{
    public function __construct(private readonly AssistantAttachmentUploader $uploader)
    {
    }

    /**
     * 201 con el archivo listo para mandar. Los rechazos: 422 de {@see \SchoolAid\Assistant\Services\Attachments\AttachmentRejected}
     * (`{message, code, errors}`) y 403/409/429/503 de {@see AssistantRequestRefused}.
     */
    public function store(StoreAssistantAttachmentRequest $request): JsonResponse
    {
        $attachment = $this->uploader->upload($request->user(), $request->file('file'));

        return (new AssistantAttachmentResource($attachment))
            ->response()
            ->setStatusCode(HttpResponse::HTTP_CREATED);
    }

    /**
     * Quitar un chip del composer: borra los objetos y la fila. 409 `assistant_attachment_in_use` si ya va en un mensaje.
     */
    public function destroy(Request $request, string $attachment): Response
    {
        $model = $this->owned($request, $attachment);

        if ($model->message_id !== null) {
            throw AssistantRequestRefused::attachmentInUse();
        }

        $disk = AssistantAttachmentUploader::disk();

        foreach (array_filter([$model->path, $model->prepared_path]) as $path) {
            $disk->delete($path);
        }

        $model->delete();

        return response()->noContent();
    }

    /**
     * El original, con su MIME detectado. 410 `assistant_attachment_expired` si venció.
     */
    public function download(Request $request, string $attachment): StreamedResponse
    {
        $model = $this->owned($request, $attachment);

        if ($model->isExpired() || ! AssistantAttachmentUploader::disk()->exists($model->path)) {
            throw AssistantRequestRefused::attachmentExpired();
        }

        return AssistantAttachmentUploader::disk()->download($model->path, $model->filename, ['Content-Type' => $model->mime_type]);
    }

    private function owned(Request $request, string $id): AssistantAttachment
    {
        return AssistantAttachment::query()->ownedBy($request->user())->findOrFail($id);
    }
}
