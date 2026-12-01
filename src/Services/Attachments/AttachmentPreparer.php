<?php

namespace SchoolAid\Assistant\Services\Attachments;

use SchoolAid\Assistant\Enums\AssistantAttachmentKindEnum;
use SchoolAid\Assistant\Support\AssistantNaming;
use DOMDocument;
use DOMElement;
use DOMXPath;
use GdImage;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use PhpOffice\PhpSpreadsheet\RichText\RichText;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use Throwable;
use ZipArchive;

/**
 * Prepara lo que lee el modelo de un archivo ya revisado ({@see AttachmentInspector}). Sin dependencias nuevas:
 *
 * - **Imagen** (GD): se aplica la orientación EXIF (si está `exif`), se escala al lado largo `image_max_edge` y se
 *   reencoda en JPEG calidad 85, o PNG si tiene transparencia; de un GIF animado queda el primer cuadro. El derivado
 *   no lleva EXIF (GD no lo escribe): ni GPS ni cámara. Un JPEG cortado (sin el fin de imagen después del último
 *   escaneo) o una imagen que GD no decodifica no se lee.
 * - **.docx** (`ZipArchive` + `DOMDocument`): el texto de `word/document.xml`, con los títulos como `#` y las tablas
 *   como filas `celda | celda`. Las imágenes del documento no se leen.
 * - **.xlsx** (PhpSpreadsheet): por hoja `## Hoja: <nombre>` y sus filas en CSV, con los topes `max_sheet_rows` del
 *   perfil y `xlsx_max_cells` (revisado antes de cargar, con el índice de las hojas). Se leen los formatos de número
 *   para que una fecha salga como fecha y no como el número de serie de Excel; de una fórmula se toma el último valor
 *   que guardó Excel, sin calcularla.
 * - **csv, txt, md**: el texto ya en UTF-8 (las filas de un CSV cuentan contra `max_sheet_rows`).
 * - **PDF**: va tal cual; se cuentan las páginas ({@see PdfPageCounter}) contra `max_pdf_pages`.
 */
class AttachmentPreparer
{
    private const JPEG_QUALITY = 85;

    /**
     * Lado de la copia chica en la que se busca transparencia.
     */
    private const ALPHA_SAMPLE_EDGE = 256;

    private const WORD_NAMESPACE = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

    public function __construct(private readonly PdfPageCounter $pages)
    {
    }

    /**
     * @param  array{max_pdf_pages: int, max_sheet_rows: int}  $limits  los del perfil de la persona
     *
     * @throws AttachmentRejected
     */
    public function prepare(InspectedAttachment $file, array $limits): PreparedAttachment
    {
        return match ($file->kind) {
            AssistantAttachmentKindEnum::Image => $this->image($file),
            AssistantAttachmentKindEnum::Pdf => $this->pdf($file, $limits),
            AssistantAttachmentKindEnum::Docx => $this->text($this->docxText($file->path)),
            AssistantAttachmentKindEnum::Sheet => $file->extension === 'csv'
                ? $this->csv((string) $file->text, $limits)
                : $this->xlsx($file->path, $limits),
            AssistantAttachmentKindEnum::Text => $this->text((string) $file->text),
        };
    }

    /**
     * @param  array{max_pdf_pages: int}  $limits
     *
     * @throws AttachmentRejected
     */
    private function pdf(InspectedAttachment $file, array $limits): PreparedAttachment
    {
        $content = (string) file_get_contents($file->path);
        $pages = $this->pages->count($content);

        if ($pages !== null && $pages > $limits['max_pdf_pages']) {
            throw AttachmentRejected::tooManyPages($pages, $limits['max_pdf_pages']);
        }

        return new PreparedAttachment($content, 'application/pdf', pages: $pages);
    }

    /**
     * @throws AttachmentRejected
     */
    private function text(string $text): PreparedAttachment
    {
        if (trim($text) === '') {
            throw AttachmentRejected::unreadable('no_text');
        }

        return new PreparedAttachment($text, 'text/plain', $text, 'text/plain');
    }

    /**
     * @param  array{max_sheet_rows: int}  $limits
     *
     * @throws AttachmentRejected
     */
    private function csv(string $text, array $limits): PreparedAttachment
    {
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, $text);
        rewind($stream);
        $rows = 0;

        while (($record = fgetcsv($stream, escape: '\\')) !== false) {
            if ($record !== [null] && implode('', array_map('strval', $record)) !== '') {
                $rows++;
            }
        }

        fclose($stream);

        if ($rows > $limits['max_sheet_rows']) {
            throw AttachmentRejected::tooManyRows($rows, $limits['max_sheet_rows']);
        }

        $prepared = $this->text($text);

        return new PreparedAttachment($prepared->data, 'text/plain', $prepared->prepared, 'text/plain', rows: $rows);
    }

    /**
     * @throws AttachmentRejected
     */
    private function image(InspectedAttachment $file): PreparedAttachment
    {
        $bytes = (string) file_get_contents($file->path);

        if ($file->mimeType === 'image/jpeg' && ! $this->jpegIsComplete($bytes)) {
            throw AttachmentRejected::unreadable('image');
        }

        $size = @getimagesizefromstring($bytes);

        if ($size === false || $size[0] < 1 || $size[1] < 1) {
            throw AttachmentRejected::unreadable('image');
        }

        if ($size[0] * $size[1] > (int) AssistantNaming::config('attachments.image_max_pixels')) {
            throw AttachmentRejected::tooManyPixels($size[0], $size[1]);
        }

        $image = $this->quietly(fn () => imagecreatefromstring($bytes));

        if (! $image instanceof GdImage) {
            throw AttachmentRejected::unreadable('image');
        }

        if (! imageistruecolor($image)) {
            imagepalettetotruecolor($image);
        }

        if ($file->mimeType === 'image/jpeg') {
            $image = $this->oriented($image, $file->path);
        }

        $image = $this->scaled($image, (int) AssistantNaming::config('attachments.image_max_edge'));
        $transparent = $file->mimeType !== 'image/jpeg' && $this->hasTransparency($image);

        ob_start();
        $transparent ? imagepng($image, null, 9) : imagejpeg($image, null, self::JPEG_QUALITY);
        $encoded = (string) ob_get_clean();
        $mime = $transparent ? 'image/png' : 'image/jpeg';

        return new PreparedAttachment($encoded, $mime, $encoded, $mime);
    }

    /**
     * El fin de imagen (`FFD9`) va después del último escaneo (`FFDA`): un JPEG cortado no lo tiene, y la miniatura
     * EXIF del principio trae el suyo antes. GD abre un JPEG cortado sin avisar (rellena de gris lo que falta).
     */
    private function jpegIsComplete(string $bytes): bool
    {
        $scan = strrpos($bytes, "\xFF\xDA");
        $end = strrpos($bytes, "\xFF\xD9");

        return $scan !== false && $end !== false && $end > $scan;
    }

    private function oriented(GdImage $image, string $path): GdImage
    {
        if (! function_exists('exif_read_data')) {
            return $image;
        }

        $exif = @exif_read_data($path);
        $orientation = is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;

        if (in_array($orientation, [2, 4, 5, 7], true)) {
            imageflip($image, IMG_FLIP_HORIZONTAL);
        }

        $angle = match ($orientation) {
            3, 4 => 180,
            5, 6 => -90,
            7, 8 => 90,
            default => 0,
        };

        if ($angle === 0) {
            return $image;
        }

        $rotated = imagerotate($image, $angle, 0);

        return $rotated instanceof GdImage ? $rotated : $image;
    }

    private function scaled(GdImage $image, int $maxEdge): GdImage
    {
        $width = imagesx($image);
        $height = imagesy($image);
        $longest = max($width, $height);

        if ($maxEdge < 1 || $longest <= $maxEdge) {
            return $image;
        }

        $ratio = $maxEdge / $longest;

        return $this->resampled($image, max(1, (int) round($width * $ratio)), max(1, (int) round($height * $ratio)));
    }

    private function resampled(GdImage $image, int $width, int $height): GdImage
    {
        $copy = imagecreatetruecolor($width, $height);
        imagealphablending($copy, false);
        imagesavealpha($copy, true);
        imagefill($copy, 0, 0, imagecolorallocatealpha($copy, 0, 0, 0, 127));
        imagecopyresampled($copy, $image, 0, 0, 0, 0, $width, $height, imagesx($image), imagesy($image));

        return $copy;
    }

    /**
     * Busca algún píxel con alfa en una copia chica (un recorrido de la imagen entera sería lento).
     */
    private function hasTransparency(GdImage $image): bool
    {
        $width = imagesx($image);
        $height = imagesy($image);
        $ratio = min(1, self::ALPHA_SAMPLE_EDGE / max($width, $height));
        $sample = $ratio < 1 ? $this->resampled($image, max(1, (int) round($width * $ratio)), max(1, (int) round($height * $ratio))) : $image;

        for ($y = 0; $y < imagesy($sample); $y++) {
            for ($x = 0; $x < imagesx($sample); $x++) {
                if (((imagecolorat($sample, $x, $y) >> 24) & 0x7F) > 0) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * El texto de `word/document.xml`: párrafos y tablas en el orden del documento. Un título (estilo `Heading N`, o
     * `TtuloN` / `TítuloN` en un Word en español, o `Title`) lleva N `#`; un elemento de lista, `- `.
     *
     * @throws AttachmentRejected
     */
    private function docxText(string $path): string
    {
        $zip = new ZipArchive;

        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw AttachmentRejected::unreadable('damaged');
        }

        $xml = $zip->getFromName('word/document.xml');
        $zip->close();

        $document = new DOMDocument;

        if (! is_string($xml) || ! $this->quietly(fn () => $document->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT))) {
            throw AttachmentRejected::unreadable('damaged');
        }

        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('w', self::WORD_NAMESPACE);
        $lines = [];

        foreach ($xpath->query('//w:body//w:p[not(ancestor::w:tbl)] | //w:body//w:tbl[not(ancestor::w:tbl)]') ?: [] as $node) {
            if (! $node instanceof DOMElement) {
                continue;
            }

            if ($node->localName === 'tbl') {
                foreach ($xpath->query('./w:tr', $node) ?: [] as $row) {
                    $cells = [];

                    foreach ($xpath->query('./w:tc', $row) ?: [] as $cell) {
                        $cells[] = trim(implode(' ', array_map(
                            fn (DOMElement $paragraph): string => $this->paragraphText($xpath, $paragraph),
                            iterator_to_array($xpath->query('.//w:p', $cell) ?: []),
                        )));
                    }

                    $lines[] = implode(' | ', $cells);
                }

                $lines[] = '';

                continue;
            }

            $text = $this->paragraphText($xpath, $node);

            if (trim($text) === '') {
                continue;
            }

            $lines[] = $this->paragraphPrefix($xpath, $node).$text;
        }

        return trim(implode("\n", $lines));
    }

    private function paragraphText(DOMXPath $xpath, DOMElement $paragraph): string
    {
        $text = '';

        foreach ($xpath->query('.//w:t | .//w:tab | .//w:br | .//w:cr', $paragraph) ?: [] as $piece) {
            $text .= match ($piece->localName) {
                't' => $piece->textContent,
                'tab' => "\t",
                default => "\n",
            };
        }

        return $text;
    }

    private function paragraphPrefix(DOMXPath $xpath, DOMElement $paragraph): string
    {
        $style = (string) ($xpath->query('./w:pPr/w:pStyle', $paragraph)?->item(0)?->getAttributeNS(self::WORD_NAMESPACE, 'val') ?? '');

        if (preg_match('/^(?:heading|t[ií]?tulo)\s*(\d)$/iu', $style, $level) === 1) {
            return str_repeat('#', max(1, min(6, (int) $level[1]))).' ';
        }

        if (preg_match('/^(?:title|t[ií]?tulo)$/iu', $style) === 1) {
            return '# ';
        }

        return $xpath->query('./w:pPr/w:numPr', $paragraph)?->length > 0 ? '- ' : '';
    }

    /**
     * @param  array{max_sheet_rows: int}  $limits
     *
     * @throws AttachmentRejected
     */
    private function xlsx(string $path, array $limits): PreparedAttachment
    {
        $maxRows = $limits['max_sheet_rows'];
        $maxCells = (int) AssistantNaming::config('attachments.xlsx_max_cells');
        $reader = new Xlsx;

        try {
            $info = $reader->listWorksheetInfo($path);
        } catch (Throwable) {
            throw AttachmentRejected::unreadable('damaged');
        }

        $declaredRows = array_sum(array_map(fn (array $sheet): int => (int) ($sheet['totalRows'] ?? 0), $info));
        $cells = array_sum(array_map(
            fn (array $sheet): int => min((int) ($sheet['totalRows'] ?? 0), $maxRows + 1) * (int) ($sheet['totalColumns'] ?? 0),
            $info,
        ));

        if ($cells > $maxCells) {
            throw AttachmentRejected::tooManyCells($maxCells);
        }

        $reader->setReadEmptyCells(false);
        $reader->setReadFilter(new class($maxRows + 1) implements IReadFilter
        {
            public function __construct(private readonly int $rows)
            {
            }

            /**
             * @param  string  $columnAddress
             * @param  int  $row
             * @param  string  $worksheetName
             */
            public function readCell($columnAddress, $row, $worksheetName = ''): bool
            {
                return $row <= $this->rows;
            }
        });

        try {
            $book = $reader->load($path);
        } catch (Throwable) {
            throw AttachmentRejected::unreadable('damaged');
        }

        $sections = [];
        $rows = 0;

        foreach ($book->getWorksheetIterator() as $sheet) {
            $lines = [];

            foreach ($sheet->getRowIterator() as $row) {
                $values = [];

                foreach ($row->getCellIterator() as $cell) {
                    $values[] = $this->cellText($cell);
                }

                while ($values !== [] && end($values) === '') {
                    array_pop($values);
                }

                if ($values === []) {
                    continue;
                }

                $rows++;
                $lines[] = $this->csvLine($values);
            }

            if ($rows > $maxRows) {
                throw AttachmentRejected::tooManyRows(max($rows, $declaredRows), $maxRows);
            }

            if ($lines !== []) {
                $sections[] = "## Hoja: {$sheet->getTitle()}\n".implode("\n", $lines);
            }
        }

        $book->disconnectWorksheets();
        $prepared = $this->text(implode("\n\n", $sections));

        return new PreparedAttachment($prepared->data, 'text/plain', $prepared->prepared, 'text/plain', rows: $rows);
    }

    /**
     * El valor como lo ve la persona en Excel: con su formato de número (fechas, porcentajes) y, en una fórmula, el
     * último valor guardado.
     */
    private function cellText(Cell $cell): string
    {
        $value = $cell->isFormula() ? $cell->getOldCalculatedValue() : $cell->getValue();

        if ($value instanceof RichText) {
            return $value->getPlainText();
        }

        if (is_int($value) || is_float($value)) {
            $format = $cell->getStyle()->getNumberFormat()->getFormatCode() ?? NumberFormat::FORMAT_GENERAL;

            return (string) NumberFormat::toFormattedString($value, $format);
        }

        if (is_bool($value)) {
            return $value ? 'TRUE' : 'FALSE';
        }

        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * @param  list<string>  $values
     */
    private function csvLine(array $values): string
    {
        $stream = fopen('php://memory', 'r+');
        fputcsv($stream, $values, escape: '\\');
        rewind($stream);
        $line = rtrim((string) stream_get_contents($stream), "\n");
        fclose($stream);

        return $line;
    }

    /**
     * Corre `$callback` sin dejar que los avisos de GD o de libxml salgan como errores.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T|false
     */
    private function quietly(callable $callback): mixed
    {
        set_error_handler(fn (): bool => true);

        try {
            return $callback();
        } catch (Throwable) {
            return false;
        } finally {
            restore_error_handler();
        }
    }
}
