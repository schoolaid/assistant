<?php

namespace SchoolAid\Assistant\Models;

use SchoolAid\Assistant\Enums\AssistantAttachmentKindEnum;
use SchoolAid\Assistant\Enums\AssistantAttachmentStatusEnum;
use SchoolAid\Assistant\Models\Concerns\HasAssistantTable;
use SchoolAid\Assistant\Models\Concerns\InWorkspace;
use SchoolAid\Assistant\Database\Factories\AssistantAttachmentFactory;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasVersion4Uuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * Un archivo que la persona adjuntó en el chat ({@see \SchoolAid\Assistant\Services\Attachments\AssistantAttachmentUploader}).
 *
 * - Es de su dueño (`user_id`) y del espacio donde se subió ({@see InWorkspace}): nadie más lo ve ni lo manda.
 * - `path` es el original y `prepared_path` lo que lee el modelo (la imagen reencodada o el texto extraído); un PDF va
 *   tal cual (`prepared_path` null). Los dos en el disco privado `assistant.attachments.disk`.
 * - `message_id` / `conversation_id` se llenan al mandarlo: uno ya mandado no se manda otra vez ni se borra (sí se
 *   cita en otro mensaje de la misma conversación: `payload.cited_attachments` del mensaje que lo cita).
 * - `number`: su número en la serie de la conversación ({@see AssistantAttachmentKindEnum::series()}: «Imagen 2»,
 *   «Documento 1»), asignado al mandarlo y fijo después; null si se mandó antes de la numeración o no se mandó.
 * - `request_bytes`: lo que el archivo suma al cuerpo de cada pedido a la Messages API (su bloque en JSON: el PDF y la
 *   imagen van en base64). Lo miden los topes de bytes del perfil al mandarlo: cada paso del turno vuelve a armar el
 *   historial entero en la memoria del worker.
 * - `accepted_at`: la primera llamada a la Messages API que lo aceptó. Un 400 en un pedido con adjuntos sin aceptar
 *   los marca `rejected` y el paso se repite sin ellos.
 *
 * @property string $id
 * @property int|null $conversation_id
 * @property int|null $message_id
 * @property int|null $number
 * @property int $user_id
 * @property string $filename
 * @property AssistantAttachmentKindEnum $kind
 * @property string $mime_type
 * @property int $size_bytes
 * @property string $sha256
 * @property string $path
 * @property string|null $prepared_path
 * @property string|null $prepared_mime_type
 * @property int|null $pages
 * @property int|null $rows
 * @property int $tokens
 * @property int $request_bytes
 * @property AssistantAttachmentStatusEnum $status
 * @property string|null $error
 * @property \Illuminate\Support\Carbon|null $accepted_at
 * @property \Illuminate\Support\Carbon $expires_at
 * @property \Illuminate\Support\Carbon|null $created_at
 */
class AssistantAttachment extends Model
{
    use HasFactory, HasVersion4Uuids, HasAssistantTable, InWorkspace;

    public const TABLE = 'attachments';

    protected $fillable = [
        'id', 'conversation_id', 'message_id', 'number', 'user_id', 'filename', 'kind', 'mime_type', 'size_bytes', 'sha256', 'path',
        'prepared_path', 'prepared_mime_type', 'pages', 'rows', 'tokens', 'request_bytes', 'status', 'error', 'accepted_at', 'expires_at',
    ];

    protected static function newFactory(): AssistantAttachmentFactory
    {
        return AssistantAttachmentFactory::new();
    }

    /**
     * @return array<string, mixed>
     */
    protected function casts(): array
    {
        return [
            'kind' => AssistantAttachmentKindEnum::class,
            'status' => AssistantAttachmentStatusEnum::class,
            'number' => 'integer',
            'size_bytes' => 'integer',
            'pages' => 'integer',
            'rows' => 'integer',
            'tokens' => 'integer',
            'request_bytes' => 'integer',
            'accepted_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(AssistantConversation::class, 'conversation_id');
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(AssistantMessage::class, 'message_id');
    }

    /**
     * Los de la persona. El espacio ya lo filtra {@see InWorkspace}.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeOwnedBy(Builder $query, Authenticatable $user): Builder
    {
        return $query->where($this->qualifyColumn('user_id'), $user->getAuthIdentifier());
    }

    /**
     * Vencido aunque `assistant:prune` todavía no haya borrado los objetos.
     */
    public function isExpired(): bool
    {
        return $this->status === AssistantAttachmentStatusEnum::Expired
            || ($this->expires_at !== null && $this->expires_at->isPast());
    }

    /**
     * Se puede mandar en un mensaje: listo, sin vencer y sin mandar todavía.
     */
    public function isUsable(): bool
    {
        return $this->status === AssistantAttachmentStatusEnum::Ready && ! $this->isExpired() && $this->message_id === null;
    }

    /**
     * El estado que ve el panel: uno vencido sale `expired` aunque la poda no haya pasado.
     */
    public function visibleStatus(): AssistantAttachmentStatusEnum
    {
        return $this->status === AssistantAttachmentStatusEnum::Ready && $this->isExpired()
            ? AssistantAttachmentStatusEnum::Expired
            : $this->status;
    }

    /**
     * Su etiqueta en la conversación para el modelo, siempre en español («Imagen 2», «Documento 1»), o null si no tiene
     * número (subido sin mandar, o mandado antes de la numeración).
     */
    public function numberLabel(): ?string
    {
        if ($this->number === null) {
            return null;
        }

        return ($this->kind->series() === AssistantAttachmentKindEnum::SERIES_IMAGE ? 'Imagen ' : 'Documento ').$this->number;
    }

    /**
     * Los números que tomaría el siguiente archivo nuevo de cada serie en cada conversación (`{image: 1, document: 1}`
     * sin archivos numerados), en una consulta.
     *
     * @param  list<int>  $conversationIds
     * @return array<int, array{image: int, document: int}>
     */
    public static function nextNumbersFor(array $conversationIds): array
    {
        $next = [];

        foreach ($conversationIds as $id) {
            $next[(int) $id] = [AssistantAttachmentKindEnum::SERIES_IMAGE => 1, AssistantAttachmentKindEnum::SERIES_DOCUMENT => 1];
        }

        if ($next === []) {
            return [];
        }

        $tops = self::query()
            ->whereIn('conversation_id', array_keys($next))
            ->whereNotNull('number')
            ->groupBy('conversation_id', 'kind')
            ->selectRaw('conversation_id, kind, max(number) as top')
            ->toBase()
            ->get();

        foreach ($tops as $top) {
            $series = AssistantAttachmentKindEnum::from((string) $top->kind)->series();
            $conversationId = (int) $top->conversation_id;
            $next[$conversationId][$series] = max($next[$conversationId][$series], (int) $top->top + 1);
        }

        return $next;
    }

    /**
     * El nombre original sin caracteres que rompan un nombre de archivo ni el texto de la etiqueta.
     */
    public static function cleanFilename(string $original, string $extension): string
    {
        $base = (string) preg_replace('/[\x00-\x1F\x7F]+/u', '', pathinfo($original, PATHINFO_FILENAME));
        $base = trim((string) preg_replace('/[\\\\\/:*?"<>|«»\s]+/u', ' ', $base));
        $base = Str::limit($base !== '' ? $base : 'archivo', 120, '');

        return $base.'.'.Str::lower($extension);
    }
}
