<?php

namespace SchoolAid\Assistant\Services\Attachments;

use SchoolAid\Assistant\Enums\AssistantAttachmentStatusEnum;
use SchoolAid\Assistant\Models\AssistantAttachment;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

/**
 * Para una tool del host que usa un archivo del chat (p. ej. adjuntarlo a una nota): el modelo le pasa el id de la
 * etiqueta del archivo y esto lo resuelve **volviendo a revisar** todo, porque un id que escribió el modelo no puede dar
 * acceso a nada que no sea de la persona. Las tools corren como la persona del turno
 * ({@see \SchoolAid\Assistant\Contracts\PanelScope::run()}), así que el dueño es el usuario autenticado.
 */
class AssistantAttachmentResolver
{
    /**
     * El archivo, si es de la persona del turno, de este espacio, está `ready` y no venció; null si no (también con un
     * id que no es un uuid).
     */
    public function forCurrentUser(string $id): ?AssistantAttachment
    {
        $user = Auth::user();

        if ($user === null || ! Str::isUuid($id)) {
            return null;
        }

        $attachment = AssistantAttachment::query()->ownedBy($user)->find($id);

        return $attachment !== null && $attachment->visibleStatus() === AssistantAttachmentStatusEnum::Ready
            ? $attachment
            : null;
    }

    /**
     * El original (`$original`) o el derivado que lee el modelo, como stream; null si el objeto ya no está.
     *
     * @return resource|null
     */
    public function readStream(AssistantAttachment $attachment, bool $original = true)
    {
        $path = $original ? $attachment->path : ($attachment->prepared_path ?? $attachment->path);

        return AssistantAttachmentUploader::disk()->readStream($path);
    }
}
