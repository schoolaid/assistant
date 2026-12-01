<?php

namespace SchoolAid\Assistant\Services\Attachments;

use SchoolAid\Assistant\Support\AssistantNaming;
use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\JsonResponse;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Un archivo que no se guarda: 422 con la forma de la validación de Laravel más el `code`
 * (`{message, code, errors: {file: [message]}}`) y sin reporte. El `message` es copy para la persona
 * (`assistant.attachments.rejections.<reason>`), con los números del caso: el panel lo muestra tal cual en el chip.
 */
class AttachmentRejected extends RuntimeException implements ShouldntReport
{
    public const TYPE = 'assistant_attachment_type';

    public const TOO_LARGE = 'assistant_attachment_too_large';

    public const UNREADABLE = 'assistant_attachment_unreadable';

    public const TOO_LONG = 'assistant_attachment_too_long';

    /**
     * @param  array<string, string|int>  $replace
     */
    public function __construct(public readonly string $errorCode, public readonly string $reason, public readonly array $replace = [])
    {
        parent::__construct("{$errorCode}: {$reason}");
    }

    /**
     * La extensión no está en la lista de `assistant.attachments.types`.
     */
    public static function type(): self
    {
        return new self(self::TYPE, 'type');
    }

    /**
     * El contenido no es lo que dice la extensión (un .exe renombrado a .pdf, un PNG que se llama .pdf).
     */
    public static function typeMismatch(string $extension): self
    {
        return new self(self::TYPE, 'type_mismatch', ['extension' => strtoupper($extension)]);
    }

    public static function tooLarge(int $bytes, int $max): self
    {
        return new self(self::TOO_LARGE, 'too_large', ['size' => self::bytes($bytes, up: true), 'max' => self::bytes($max)]);
    }

    /**
     * Un .docx o .xlsx que, descomprimido, pasa el tope (una «bomba zip»): se rechaza sin abrir nada.
     */
    public static function tooLargeUncompressed(int $max): self
    {
        return new self(self::TOO_LARGE, 'too_large_uncompressed', ['max' => self::bytes($max)]);
    }

    /**
     * Una imagen con más píxeles de los que se pueden decodificar sin agotar la memoria.
     */
    public static function tooManyPixels(int $width, int $height): self
    {
        return new self(self::TOO_LARGE, 'too_many_pixels', ['width' => $width, 'height' => $height]);
    }

    /**
     * @param  string  $reason  `encrypted_pdf`, `damaged`, `image`, `encoding`, `empty`, `no_text` o `api`
     */
    public static function unreadable(string $reason): self
    {
        return new self(self::UNREADABLE, $reason);
    }

    public static function tooManyPages(int $pages, int $max): self
    {
        return new self(self::TOO_LONG, 'pages', ['pages' => $pages, 'max' => $max]);
    }

    public static function tooManyRows(int $rows, int $max): self
    {
        return new self(self::TOO_LONG, 'rows', ['rows' => self::number($rows), 'max' => self::number($max)]);
    }

    public static function tooManyCells(int $max): self
    {
        return new self(self::TOO_LONG, 'cells', ['max' => self::number($max)]);
    }

    public static function tooManyTokens(int $tokens, int $max): self
    {
        return new self(self::TOO_LONG, 'tokens', ['tokens' => self::number($tokens), 'max' => self::number($max)]);
    }

    /**
     * Un archivo que, aun solo, sumaría al pedido más bytes que `max_request_bytes_per_message`: nunca se podría mandar.
     */
    public static function tooHeavyToSend(int $bytes, int $max): self
    {
        return new self(self::TOO_LARGE, 'request_bytes', ['size' => self::bytes($bytes, up: true), 'max' => self::bytes($max)]);
    }

    /**
     * Un PDF cuyas páginas no se pudieron contar y que pasa `max_pdf_pages` × `pdf_tokens_per_page`.
     */
    public static function tooManyEstimatedPages(int $pages, int $max): self
    {
        return new self(self::TOO_LONG, 'estimated_pages', ['pages' => $pages, 'max' => $max]);
    }

    public function message(): string
    {
        return AssistantNaming::trans("attachments.rejections.{$this->reason}", $this->replace);
    }

    public function render(): JsonResponse
    {
        $message = $this->message();

        return response()->json([
            'message' => $message,
            'code' => $this->errorCode,
            'errors' => ['file' => [$message]],
        ], Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    /**
     * «14 MB», «10,5 MB», «820 KB». `$up` redondea hacia arriba, para que un archivo apenas sobre el tope no se lea
     * igual que el tope.
     */
    public static function bytes(int $bytes, bool $up = false): string
    {
        $round = fn (float $value): float => $up ? ceil($value * 10) / 10 : floor($value * 10) / 10;

        if ($bytes >= 1024 * 1024) {
            return self::decimal($round($bytes / (1024 * 1024))).' MB';
        }

        return self::decimal($round(max(1, $bytes) / 1024)).' KB';
    }

    public static function number(int $value): string
    {
        return number_format($value, 0, self::decimalSeparator(), self::decimalSeparator() === ',' ? ' ' : ',');
    }

    private static function decimal(float $value): string
    {
        return floor($value) === $value
            ? (string) (int) $value
            : number_format($value, 1, self::decimalSeparator(), '');
    }

    private static function decimalSeparator(): string
    {
        return str_starts_with((string) app()->getLocale(), 'es') ? ',' : '.';
    }
}
