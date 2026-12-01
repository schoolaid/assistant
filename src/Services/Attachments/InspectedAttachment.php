<?php

namespace SchoolAid\Assistant\Services\Attachments;

use SchoolAid\Assistant\Enums\AssistantAttachmentKindEnum;

/**
 * Un archivo que pasó {@see AttachmentInspector}: qué es de verdad (por su contenido, no por lo que dijo el navegador),
 * su nombre limpio y, si es texto, ya en UTF-8.
 */
final class InspectedAttachment
{
    public function __construct(
        public readonly string $path,
        public readonly string $filename,
        public readonly string $extension,
        public readonly AssistantAttachmentKindEnum $kind,
        public readonly string $mimeType,
        public readonly int $sizeBytes,
        public readonly string $sha256,
        public readonly ?string $text = null,
    ) {
    }
}
