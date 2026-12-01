<?php

namespace SchoolAid\Assistant\Services\Attachments;

use SchoolAid\Assistant\Enums\AssistantAttachmentKindEnum;
use SchoolAid\Assistant\Models\AssistantAttachment;
use SchoolAid\Assistant\Support\AssistantNaming;
use ZipArchive;

/**
 * Revisa un archivo antes de guardarlo, sin confiar en el nombre ni en el MIME del navegador. En este orden:
 *
 * 1. La extensión está en `assistant.attachments.types` (si no, `assistant_attachment_type`).
 * 2. El tamaño, contra `max_bytes` del perfil o `max_text_bytes` para los de texto (csv, txt, md).
 * 3. El contenido es lo que dice la extensión, por sus primeros bytes: JPEG `FFD8FF`, PNG `89 50 4E 47`, GIF
 *    `GIF87a/89a`, WebP `RIFF….WEBP`, PDF `%PDF-`, y .docx/.xlsx un zip con `[Content_Types].xml` y su parte principal
 *    (`word/document.xml` / `xl/workbook.xml`). Un texto no puede empezar como un binario conocido.
 * 4. Lo que no se puede leer: un PDF con contraseña (`/Encrypt`) o cortado (sin `%%EOF` al final), un zip que no abre,
 *    un .docx o .xlsx con contraseña (se guardan como un archivo OLE, no como zip), un texto con bytes NUL o que no es
 *    UTF-8 ni Windows-1252. Un .docx o .xlsx que descomprimido pasa `docx_max_uncompressed_bytes` se rechaza leyendo
 *    solo el índice del zip, sin abrir ninguna parte.
 *
 * El MIME que se guarda es el detectado aquí. finfo no se usa: para estos formatos no dice más que la firma, y con un
 * texto en Windows-1252 o con líneas largas suele responder `application/octet-stream`.
 */
class AttachmentInspector
{
    /**
     * Las extensiones que se leen como texto: van con `max_text_bytes` y se convierten a UTF-8.
     */
    public const TEXT_EXTENSIONS = ['csv', 'txt', 'md'];

    public const DOCX_MIME = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';

    public const XLSX_MIME = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    private const ZIP_MAX_ENTRIES = 5000;

    /**
     * Firmas de binarios que un archivo de texto no puede tener al principio.
     */
    private const BINARY_SIGNATURES = ["%PDF-", "\x89PNG", "\xFF\xD8\xFF", 'GIF8', 'RIFF', "PK\x03\x04", 'MZ', "\x7FELF", "\xD0\xCF\x11\xE0"];

    /**
     * Bytes que Windows-1252 no define: un texto con ellos no es Windows-1252.
     */
    private const CP1252_UNDEFINED = ["\x81", "\x8D", "\x8F", "\x90", "\x9D"];

    /**
     * @param  array{max_bytes: int, max_text_bytes: int}  $limits  los del perfil de la persona
     *
     * @throws AttachmentRejected
     */
    public function inspect(string $path, string $originalName, array $limits): InspectedAttachment
    {
        $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        $kind = $this->kindFor($extension) ?? throw AttachmentRejected::type();
        $size = (int) @filesize($path);

        if ($size <= 0) {
            throw AttachmentRejected::unreadable('empty');
        }

        $isText = in_array($extension, self::TEXT_EXTENSIONS, true);
        $max = $isText ? $limits['max_text_bytes'] : $limits['max_bytes'];

        if ($size > $max) {
            throw AttachmentRejected::tooLarge($size, $max);
        }

        $head = (string) @file_get_contents($path, false, null, 0, 1024);
        $text = null;

        $mimeType = match (true) {
            $isText => $this->textMime($extension, $head),
            $kind === AssistantAttachmentKindEnum::Image => $this->imageMime($head, $extension),
            $kind === AssistantAttachmentKindEnum::Pdf => $this->pdfMime($path, $head, $extension),
            $kind === AssistantAttachmentKindEnum::Docx => $this->officeMime($path, $head, $extension, 'word/document.xml', self::DOCX_MIME),
            default => $this->officeMime($path, $head, $extension, 'xl/workbook.xml', self::XLSX_MIME),
        };

        if ($isText) {
            $text = $this->utf8Text((string) file_get_contents($path));
        }

        return new InspectedAttachment(
            $path,
            AssistantAttachment::cleanFilename($originalName, $extension),
            $extension,
            $kind,
            $mimeType,
            $size,
            (string) hash_file('sha256', $path),
            $text,
        );
    }

    public function kindFor(string $extension): ?AssistantAttachmentKindEnum
    {
        foreach ((array) AssistantNaming::config('attachments.types', []) as $kind => $type) {
            if (in_array($extension, array_map('strtolower', (array) ($type['extensions'] ?? [])), true)) {
                return AssistantAttachmentKindEnum::tryFrom((string) $kind);
            }
        }

        return null;
    }

    /**
     * Un texto en UTF-8 (sin BOM) o en Windows-1252 (se convierte), con saltos de línea `\n`.
     *
     * @throws AttachmentRejected
     */
    public function utf8Text(string $bytes): string
    {
        if (str_contains($bytes, "\0")) {
            throw AttachmentRejected::unreadable('encoding');
        }

        if (str_starts_with($bytes, "\xEF\xBB\xBF")) {
            $bytes = substr($bytes, 3);
        }

        if (! mb_check_encoding($bytes, 'UTF-8')) {
            foreach (self::CP1252_UNDEFINED as $undefined) {
                if (str_contains($bytes, $undefined)) {
                    throw AttachmentRejected::unreadable('encoding');
                }
            }

            $bytes = (string) mb_convert_encoding($bytes, 'UTF-8', 'Windows-1252');
        }

        return str_replace(["\r\n", "\r"], "\n", $bytes);
    }

    /**
     * @throws AttachmentRejected
     */
    private function textMime(string $extension, string $head): string
    {
        foreach (self::BINARY_SIGNATURES as $signature) {
            if (str_starts_with($head, $signature)) {
                throw AttachmentRejected::typeMismatch($extension);
            }
        }

        return match ($extension) {
            'csv' => 'text/csv',
            'md' => 'text/markdown',
            default => 'text/plain',
        };
    }

    /**
     * Cualquier imagen de la lista vale con cualquier extensión de imagen (una foto .png que en verdad es JPEG se lee
     * igual); lo que manda es el contenido.
     *
     * @throws AttachmentRejected
     */
    private function imageMime(string $head, string $extension): string
    {
        return match (true) {
            str_starts_with($head, "\xFF\xD8\xFF") => 'image/jpeg',
            str_starts_with($head, "\x89PNG\r\n\x1A\n") => 'image/png',
            str_starts_with($head, 'GIF87a'), str_starts_with($head, 'GIF89a') => 'image/gif',
            str_starts_with($head, 'RIFF') && substr($head, 8, 4) === 'WEBP' => 'image/webp',
            default => throw AttachmentRejected::typeMismatch($extension),
        };
    }

    /**
     * @throws AttachmentRejected
     */
    private function pdfMime(string $path, string $head, string $extension): string
    {
        if (! str_contains($head, '%PDF-')) {
            throw AttachmentRejected::typeMismatch($extension);
        }

        $content = (string) file_get_contents($path);

        if (preg_match('#/Encrypt\s*(?:\d+\s+\d+\s+R|<<)#', $content) === 1) {
            throw AttachmentRejected::unreadable('encrypted_pdf');
        }

        if (! str_contains(substr($content, -2048), '%%EOF')) {
            throw AttachmentRejected::unreadable('damaged');
        }

        return 'application/pdf';
    }

    /**
     * Un .docx o .xlsx: un zip con su parte principal. Con contraseña, Office lo guarda como un archivo OLE (la firma de
     * los .doc y .xls viejos).
     *
     * @throws AttachmentRejected
     */
    private function officeMime(string $path, string $head, string $extension, string $mainPart, string $mime): string
    {
        if (str_starts_with($head, "\xD0\xCF\x11\xE0")) {
            throw AttachmentRejected::unreadable('protected_office');
        }

        if (! str_starts_with($head, "PK\x03\x04")) {
            throw AttachmentRejected::typeMismatch($extension);
        }

        $zip = new ZipArchive;

        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw AttachmentRejected::unreadable('damaged');
        }

        try {
            $max = (int) AssistantNaming::config('attachments.docx_max_uncompressed_bytes');

            if ($zip->numFiles > self::ZIP_MAX_ENTRIES) {
                throw AttachmentRejected::tooLargeUncompressed($max);
            }

            $uncompressed = 0;

            for ($index = 0; $index < $zip->numFiles; $index++) {
                $uncompressed += (int) ($zip->statIndex($index)['size'] ?? 0);

                if ($uncompressed > $max) {
                    throw AttachmentRejected::tooLargeUncompressed($max);
                }
            }

            if ($zip->locateName('[Content_Types].xml') === false || $zip->locateName($mainPart) === false) {
                throw AttachmentRejected::typeMismatch($extension);
            }
        } finally {
            $zip->close();
        }

        return $mime;
    }
}
