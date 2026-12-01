<?php

namespace SchoolAid\Assistant\Enums;

/**
 * Qué es un archivo adjunto, por la lista `assistant.attachments.types`. Decide cómo se prepara
 * ({@see \SchoolAid\Assistant\Services\Attachments\AttachmentPreparer}) y qué bloque recibe el modelo: una imagen va
 * como `image`, un PDF como `document` en base64 y lo demás como `document` de texto plano (su texto extraído).
 */
enum AssistantAttachmentKindEnum: string
{
    case Image = 'image';
    case Pdf = 'pdf';
    case Docx = 'docx';
    case Sheet = 'sheet';
    case Text = 'text';

    /**
     * Cómo se nombra el tipo en la etiqueta que lee el modelo. Es texto fijo (va en el historial que se reenvía en cada
     * paso, así que no se traduce).
     */
    public function label(): string
    {
        return match ($this) {
            self::Image => 'imagen',
            self::Pdf => 'PDF',
            self::Docx => 'documento de Word',
            self::Sheet => 'hoja de cálculo',
            self::Text => 'texto',
        };
    }

    /**
     * Se manda como texto extraído (un bloque `document` de texto plano), no como el archivo.
     */
    public function isText(): bool
    {
        return in_array($this, [self::Docx, self::Sheet, self::Text], true);
    }
}
