<?php

namespace SchoolAid\Assistant\Services\Sharing;

use SchoolAid\Assistant\Models\AssistantConversation;
use SchoolAid\Assistant\Models\AssistantConversationShare;
use SchoolAid\Assistant\Models\AssistantMessage;
use SchoolAid\Assistant\Services\AssistantRequestRefused;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * El enlace de solo lectura a una conversación ({@see AssistantConversationShare}): compartir, dejar de compartir y
 * resolver un token. Quién puede hacer cada cosa lo deciden las rutas (la policy de dueño para compartir; la sesión del
 * panel del mismo market para leer): aquí solo las reglas del enlace.
 *
 * - Congelado: el enlace muestra hasta el último mensaje visible que había al compartir. Compartir otra vez reutiliza el
 *   token activo y corre el corte; después de revocar, crea otro.
 * - Como mucho un enlace activo por conversación: compartir toma la fila de la conversación con `lockForUpdate`.
 */
class AssistantConversationSharing
{
    /**
     * SQLSTATE de una tabla que no existe.
     */
    private const MISSING_TABLE = '42S02';

    /**
     * El enlace activo con el corte en el último mensaje visible. 422 `assistant_share_empty` sin mensajes visibles.
     */
    public function share(AssistantConversation $conversation, Authenticatable $user): AssistantConversationShare
    {
        return DB::connection($conversation->getConnectionName())->transaction(function () use ($conversation, $user): AssistantConversationShare {
            AssistantConversation::query()->whereKey($conversation->getKey())->lockForUpdate()->first();

            $lastMessageId = $this->lastVisibleMessageId($conversation);

            if ($lastMessageId === null) {
                throw AssistantRequestRefused::shareEmpty();
            }

            $share = $this->activeShareOf($conversation) ?? new AssistantConversationShare([
                'conversation_id' => $conversation->getKey(),
                'token' => Str::random(AssistantConversationShare::TOKEN_LENGTH),
            ]);

            $share->fill([
                'user_id' => $user->getAuthIdentifier(),
                'up_to_message_id' => $lastMessageId,
                'shared_at' => now(),
            ])->save();

            return $share;
        });
    }

    /**
     * Revoca el enlace activo, si hay uno.
     */
    public function revoke(AssistantConversation $conversation): void
    {
        AssistantConversationShare::query()
            ->where('conversation_id', $conversation->getKey())
            ->active()
            ->update(['revoked_at' => now()]);
    }

    /**
     * El enlace de un token y su conversación. 404 `assistant_share_not_found` si no existe (o su conversación se
     * borró; la base compara sin mayúsculas, `hash_equals` no); 410 `assistant_share_revoked` si el autor dejó de compartir.
     */
    public function resolve(string $token): AssistantConversationShare
    {
        $share = AssistantConversationShare::query()
            ->where('token', $token)
            ->with(['conversation', 'user'])
            ->first();

        if ($share === null || ! hash_equals($share->token, $token) || $share->conversation === null) {
            throw AssistantRequestRefused::shareNotFound();
        }

        if ($share->isRevoked()) {
            throw AssistantRequestRefused::shareRevoked();
        }

        return $share;
    }

    /**
     * El enlace activo de la conversación, o null.
     */
    public function activeShareOf(AssistantConversation $conversation): ?AssistantConversationShare
    {
        return $this->activeSharesOf([(int) $conversation->getKey()])[(int) $conversation->getKey()];
    }

    /**
     * El enlace activo de cada conversación, o null, en una consulta. También null en un market que todavía no tiene la
     * tabla (el deploy no corre migraciones): la conversación se sigue leyendo mientras tanto, sin una consulta más para
     * preguntar por la tabla.
     *
     * @param  list<int>  $conversationIds
     * @return array<int, AssistantConversationShare|null>
     */
    public function activeSharesOf(array $conversationIds): array
    {
        $shares = array_fill_keys($conversationIds, null);

        if ($conversationIds === []) {
            return $shares;
        }

        try {
            $rows = AssistantConversationShare::query()
                ->whereIn('conversation_id', $conversationIds)
                ->active()
                ->orderBy('id')
                ->get();
        } catch (QueryException $exception) {
            if ($exception->getCode() === self::MISSING_TABLE) {
                return $shares;
            }

            throw $exception;
        }

        foreach ($rows as $share) {
            $shares[(int) $share->conversation_id] = $share;
        }

        return $shares;
    }

    /**
     * Si la conversación tiene mensajes visibles después del corte: el panel avisa que el enlace no los muestra.
     */
    public function isCurrent(AssistantConversationShare $share): bool
    {
        return $this->currentEach([$share])[(int) $share->conversation_id];
    }

    /**
     * {@see self::isCurrent()} de varios enlaces, por id de conversación, en una consulta.
     *
     * @param  list<AssistantConversationShare>  $shares
     * @return array<int, bool>
     */
    public function currentEach(array $shares): array
    {
        if ($shares === []) {
            return [];
        }

        $last = AssistantMessage::query()
            ->whereIn('conversation_id', array_map(fn (AssistantConversationShare $share): int => (int) $share->conversation_id, $shares))
            ->visibleInPanel()
            ->groupBy('conversation_id')
            ->selectRaw('conversation_id, MAX(id) as last_id')
            ->pluck('last_id', 'conversation_id');
        $current = [];

        foreach ($shares as $share) {
            $current[(int) $share->conversation_id] = (int) ($last[$share->conversation_id] ?? 0) <= $share->up_to_message_id;
        }

        return $current;
    }

    private function lastVisibleMessageId(AssistantConversation $conversation): ?int
    {
        $id = $conversation->messages()->visibleInPanel()->max('id');

        return $id === null ? null : (int) $id;
    }
}
