<?php

namespace SchoolAid\Assistant\Database\Factories;

use SchoolAid\Assistant\Enums\AssistantAttachmentKindEnum;
use SchoolAid\Assistant\Enums\AssistantAttachmentStatusEnum;
use SchoolAid\Assistant\Models\AssistantAttachment;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Un adjunto `ready` y sin mandar: un PDF de 2 páginas en `assistant-attachments/…/original`. El test que lea sus
 * bytes los escribe en el disco falso con el mismo `path`.
 *
 * @extends Factory<AssistantAttachment>
 */
class AssistantAttachmentFactory extends Factory
{
    protected $model = AssistantAttachment::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        $id = (string) Str::uuid();

        return [
            'id' => $id,
            'conversation_id' => null,
            'message_id' => null,
            'user_id' => 1,
            'filename' => 'contrato.pdf',
            'kind' => AssistantAttachmentKindEnum::Pdf,
            'mime_type' => 'application/pdf',
            'size_bytes' => 48211,
            'sha256' => hash('sha256', $id),
            'path' => "assistant-attachments/{$id}/original",
            'prepared_path' => null,
            'prepared_mime_type' => null,
            'pages' => 2,
            'rows' => null,
            'tokens' => 4120,
            'request_bytes' => fn (array $attributes): int => self::requestBytes((int) $attributes['size_bytes']),
            'status' => AssistantAttachmentStatusEnum::Ready,
            'error' => null,
            'accepted_at' => null,
            'expires_at' => now()->addDays(30),
        ];
    }

    public function image(): static
    {
        return $this->state(fn (array $attributes): array => [
            'filename' => 'foto.jpg',
            'kind' => AssistantAttachmentKindEnum::Image,
            'mime_type' => 'image/jpeg',
            'prepared_path' => str_replace('/original', '/prepared', (string) $attributes['path']),
            'prepared_mime_type' => 'image/jpeg',
            'pages' => null,
            'tokens' => 1600,
        ]);
    }

    public function text(): static
    {
        return $this->state(fn (array $attributes): array => [
            'filename' => 'notas.txt',
            'kind' => AssistantAttachmentKindEnum::Text,
            'mime_type' => 'text/plain',
            'prepared_path' => str_replace('/original', '/prepared', (string) $attributes['path']),
            'prepared_mime_type' => 'text/plain',
            'pages' => null,
            'tokens' => 300,
        ]);
    }

    public function expired(): static
    {
        return $this->state(fn (): array => ['expires_at' => now()->subDay()]);
    }

    public function rejected(): static
    {
        return $this->state(fn (): array => ['status' => AssistantAttachmentStatusEnum::Rejected, 'error' => 'invalid_request_error']);
    }

    /**
     * Lo que suma al pedido un archivo de `$sizeBytes` en base64 (más el resto del bloque); las pruebas que miden los
     * topes de bytes ponen `size_bytes` y esto lo sigue.
     */
    public static function requestBytes(int $sizeBytes): int
    {
        return (int) ceil($sizeBytes / 3) * 4 + 200;
    }
}
