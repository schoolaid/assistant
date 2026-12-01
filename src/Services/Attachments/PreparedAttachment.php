<?php

namespace SchoolAid\Assistant\Services\Attachments;

/**
 * Lo que lee el modelo de un adjunto ({@see AttachmentPreparer}): `prepared` son los bytes del derivado que se guardan
 * (la imagen reencodada o el texto extraído; null en un PDF, que va tal cual) y `data` lo que va en el bloque.
 */
final class PreparedAttachment
{
    public function __construct(
        public readonly string $data,
        public readonly string $blockMimeType,
        public readonly ?string $prepared = null,
        public readonly ?string $preparedMimeType = null,
        public readonly ?int $pages = null,
        public readonly ?int $rows = null,
    ) {
    }
}
