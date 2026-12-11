<?php

namespace SchoolAid\Assistant\Models;

use SchoolAid\Assistant\Models\Concerns\HasAssistantTable;
use SchoolAid\Assistant\Models\Concerns\InWorkspace;
use SchoolAid\Assistant\Support\PanelUsers;
use SchoolAid\Assistant\Database\Factories\AssistantConversationShareFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * El enlace de solo lectura a una conversación ({@see \SchoolAid\Assistant\Services\Sharing\AssistantConversationSharing}).
 *
 * - `token`: lo único que va en el enlace (40 caracteres aleatorios); nunca el id de la conversación.
 * - `up_to_message_id`: el último mensaje visible que había al compartir; el enlace no muestra los posteriores hasta
 *   que el autor vuelve a compartir (`shared_at` es esa última vez).
 * - `revoked_at`: el autor dejó de compartir; el token queda muerto para siempre (410). Compartir otra vez crea otro.
 *
 * @property int $id
 * @property int $conversation_id
 * @property int $user_id
 * @property string $token
 * @property int $up_to_message_id
 * @property \Illuminate\Support\Carbon $shared_at
 * @property \Illuminate\Support\Carbon|null $revoked_at
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 */
class AssistantConversationShare extends Model
{
    use HasFactory, HasAssistantTable, InWorkspace;

    public const TABLE = 'conversation_shares';

    public const TOKEN_LENGTH = 40;

    protected $fillable = ['conversation_id', 'user_id', 'token', 'up_to_message_id', 'shared_at', 'revoked_at'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'up_to_message_id' => 'integer',
            'shared_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    protected static function newFactory(): AssistantConversationShareFactory
    {
        return AssistantConversationShareFactory::new();
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(AssistantConversation::class, 'conversation_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(PanelUsers::model());
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $query->whereNull('revoked_at');
    }

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }
}
