<?php

namespace SchoolAid\Assistant\Services\Attachments;

use SchoolAid\Assistant\Enums\AssistantAttachmentKindEnum;
use SchoolAid\Assistant\Enums\AssistantAttachmentStatusEnum;
use SchoolAid\Assistant\Models\AssistantAttachment;
use SchoolAid\Assistant\Services\Anthropic\AnthropicApiKeyRejected;
use SchoolAid\Assistant\Services\Anthropic\AnthropicKeysExhausted;
use SchoolAid\Assistant\Services\Anthropic\AnthropicMessagesClient;
use SchoolAid\Assistant\Services\Anthropic\AnthropicRequestFailed;
use SchoolAid\Assistant\Services\AssistantRequestRefused;
use SchoolAid\Assistant\Services\Settings\AssistantSettings;
use SchoolAid\Assistant\Support\AssistantMemory;
use SchoolAid\Assistant\Support\AssistantNaming;
use SchoolAid\Assistant\Support\AssistantPlace;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Sube un archivo del chat: lo revisa, lo prepara, cuenta sus tokens y lo guarda antes de que se mande. En este orden:
 *
 * 1. Las llaves ({@see AssistantAttachmentAccess}: 403 `assistant_attachments_denied`) y la llave propia del market
 *    rechazada (409 `assistant_api_key_invalid`: `count_tokens` la necesita).
 * 2. El tope por hora (`assistant.attachments.per_hour`, por espacio + persona; 429): cuenta cada intento que pasó las
 *    llaves, también los que se rechazan después, porque cada uno puede llamar a `count_tokens`.
 * 3. {@see AttachmentInspector} y {@see AttachmentPreparer} (422 con su `code`).
 * 4. Lo que el bloque que leerá el modelo ({@see AttachmentBlocks}) suma al pedido, en JSON (`request_bytes`): uno que
 *    solo ya pasa `max_request_bytes_per_message` del perfil nunca se podría mandar (422 `too_large`).
 * 5. `count_tokens` con ese bloque, un solo mensaje y sin tools. Un 400 es que la API no lo puede leer (422
 *    `unreadable`, el motivo de la API solo al log); una falla pasajera, 503 `assistant_attachment_count_failed`. Los tokens no pueden pasar `max_tokens_per_message` del perfil, ni, en un PDF
 *    cuyas páginas no se pudieron contar, `max_pdf_pages` × `pdf_tokens_per_page`.
 * 6. El original y el derivado van al disco privado, en `{directory}/{lugar}/{Y}/{m}/{id}/{original|prepared}`, y se
 *    crea la fila `ready`. Si algo falla después de escribir, se borra lo escrito.
 *
 * De 3 a 6 corre con el `memory_limit` de los adjuntos ({@see AssistantMemory}): un PDF de 25 MB pasa por varias copias
 * (leído, en base64, en el JSON de `count_tokens`) y no cabe en los 128M por omisión de PHP.
 */
class AssistantAttachmentUploader
{
    public function __construct(
        private readonly AssistantAttachmentAccess $access,
        private readonly AssistantSettings $settings,
        private readonly AttachmentInspector $inspector,
        private readonly AttachmentPreparer $preparer,
        private readonly AnthropicMessagesClient $client,
    ) {
    }

    /**
     * @throws AssistantRequestRefused
     * @throws AttachmentRejected
     */
    public function upload(Authenticatable $user, UploadedFile $file): AssistantAttachment
    {
        if ($this->access->denialFor($user) !== null) {
            throw AssistantRequestRefused::attachmentsDenied();
        }

        if ($this->settings->ownKeyRejected()) {
            throw AssistantRequestRefused::apiKeyInvalid();
        }

        $this->countAttempt($user);

        return AssistantMemory::during(function () use ($user, $file): AssistantAttachment {
            $limits = $this->access->limitsFor($user);
            $inspected = $this->inspector->inspect((string) $file->getRealPath(), $file->getClientOriginalName(), $limits);
            $prepared = $this->preparer->prepare($inspected, $limits);
            $block = AttachmentBlocks::for($inspected->kind, $prepared->data, $prepared->blockMimeType, $inspected->filename);
            $requestBytes = strlen((string) json_encode($block));

            if ($requestBytes > $limits['max_request_bytes_per_message']) {
                throw AttachmentRejected::tooHeavyToSend($requestBytes, $limits['max_request_bytes_per_message']);
            }

            $tokens = $this->countTokens($inspected, $block);
            unset($block);

            $this->ensureFits($inspected->kind, $prepared, $tokens, $limits);

            return $this->store($user, $inspected, $prepared, $tokens, $requestBytes);
        });
    }

    /**
     * La llave del limitador: el lugar y la persona (los ids de usuario se repiten entre bases).
     */
    public static function rateLimiterKey(Authenticatable $user): string
    {
        return AssistantNaming::name().'-attachments|'.AssistantPlace::key().'|'.$user->getAuthIdentifier();
    }

    /**
     * @throws AssistantRequestRefused
     */
    private function countAttempt(Authenticatable $user): void
    {
        $perHour = max(1, (int) AssistantNaming::config('attachments.per_hour'));
        $key = self::rateLimiterKey($user);

        if (RateLimiter::tooManyAttempts($key, $perHour)) {
            throw AssistantRequestRefused::attachmentsPerHour($perHour);
        }

        RateLimiter::hit($key, 3600);
    }

    /**
     * @throws AssistantRequestRefused
     * @throws AttachmentRejected
     */
    /**
     * @param  array<string, mixed>  $block
     */
    private function countTokens(InspectedAttachment $inspected, array $block): int
    {
        try {
            return $this->client->countTokens(['messages' => [['role' => 'user', 'content' => [$block]]]]);
        } catch (AnthropicApiKeyRejected) {
            throw AssistantRequestRefused::apiKeyInvalid();
        } catch (AnthropicKeysExhausted) {
            throw AssistantRequestRefused::attachmentCountFailed();
        } catch (AnthropicRequestFailed $failure) {
            if ($failure->status === 400 || $failure->status === 413) {
                Log::warning('Anthropic count_tokens rejected an assistant attachment.', [
                    'kind' => $inspected->kind->value,
                    'mime_type' => $inspected->mimeType,
                    'size_bytes' => $inspected->sizeBytes,
                    'error' => Str::limit($failure->getMessage(), 500),
                ]);

                throw AttachmentRejected::unreadable('api');
            }

            report($failure);

            throw AssistantRequestRefused::attachmentCountFailed();
        }
    }

    /**
     * @param  array{max_pdf_pages: int, max_tokens_per_message: int}  $limits
     *
     * @throws AttachmentRejected
     */
    private function ensureFits(AssistantAttachmentKindEnum $kind, PreparedAttachment $prepared, int $tokens, array $limits): void
    {
        if ($kind === AssistantAttachmentKindEnum::Pdf && $prepared->pages === null) {
            $perPage = max(1, (int) AssistantNaming::config('attachments.pdf_tokens_per_page'));

            if ($tokens > $limits['max_pdf_pages'] * $perPage) {
                throw AttachmentRejected::tooManyEstimatedPages((int) ceil($tokens / $perPage), $limits['max_pdf_pages']);
            }
        }

        if ($tokens > $limits['max_tokens_per_message']) {
            throw AttachmentRejected::tooManyTokens($tokens, $limits['max_tokens_per_message']);
        }
    }

    private function store(Authenticatable $user, InspectedAttachment $inspected, PreparedAttachment $prepared, int $tokens, int $requestBytes): AssistantAttachment
    {
        $id = (string) Str::uuid();
        $disk = self::disk();
        $directory = trim((string) AssistantNaming::config('attachments.directory'), '/').'/'.AssistantPlace::key().'/'.now()->format('Y/m')."/{$id}";
        $written = [];

        try {
            $stream = fopen($inspected->path, 'rb');
            $disk->writeStream("{$directory}/original", $stream);

            if (is_resource($stream)) {
                fclose($stream);
            }

            $written[] = "{$directory}/original";

            if ($prepared->prepared !== null) {
                $disk->put("{$directory}/prepared", $prepared->prepared);
                $written[] = "{$directory}/prepared";
            }

            return AssistantAttachment::query()->create([
                'id' => $id,
                'user_id' => $user->getAuthIdentifier(),
                'filename' => $inspected->filename,
                'kind' => $inspected->kind,
                'mime_type' => $inspected->mimeType,
                'size_bytes' => $inspected->sizeBytes,
                'sha256' => $inspected->sha256,
                'path' => "{$directory}/original",
                'prepared_path' => $prepared->prepared !== null ? "{$directory}/prepared" : null,
                'prepared_mime_type' => $prepared->preparedMimeType,
                'pages' => $prepared->pages,
                'rows' => $prepared->rows,
                'tokens' => $tokens,
                'request_bytes' => $requestBytes,
                'status' => AssistantAttachmentStatusEnum::Ready,
                'expires_at' => now()->addDays(max(1, (int) AssistantNaming::config('attachments.ttl_days'))),
            ]);
        } catch (Throwable $exception) {
            foreach ($written as $path) {
                $disk->delete($path);
            }

            throw $exception;
        }
    }

    public static function disk(): Filesystem
    {
        return Storage::disk((string) AssistantNaming::config('attachments.disk'));
    }
}
