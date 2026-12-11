<?php

namespace SchoolAid\Assistant\Http\Resources;

use SchoolAid\Assistant\Models\AssistantAttachment;
use SchoolAid\Assistant\Models\AssistantConversation;
use SchoolAid\Assistant\Models\AssistantConversationShare;
use SchoolAid\Assistant\Services\Sharing\AssistantConversationSharing;
use SchoolAid\Assistant\Support\AssistantPlace;
use SchoolAid\Assistant\Support\ConversationLimit;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * `active_turn`: `{id, status}` del turno más nuevo en curso (`queued` o `running`) o `null`: a cuál hacerle poll al reabrir.
 * `outcome`: `done` si alguna escritura de la conversación quedó hecha (confirmada y sin un deshacer confirmado), si no
 * `query` (solo lecturas, o vistas previas rechazadas, vencidas o fallidas).
 * `closed`: la conversación ya no admite otro turno, la misma regla del 409 `assistant_conversation_too_long`
 * ({@see ConversationLimit::reached()}): el panel ofrece una nueva. Una colección la resuelve para toda la página de una
 * vez ({@see self::newCollection()}); una conversación recién creada la trae dada ({@see self::withClosed()}).
 * `next_attachment_numbers`: `{image, document}`, los números que tomaría el siguiente archivo nuevo de cada serie
 * ({@see AssistantAttachment::nextNumbersFor()}; `{image: 1, document: 1}` sin archivos): el panel muestra en el borrador
 * el número que tendrá cada archivo, en el orden del envío. Una colección los lee en una consulta.
 * `share`: el enlace activo de solo lectura ({@see AssistantConversationShareResource}) o null. Una colección los lee en
 * dos consultas ({@see AssistantConversationSharing::activeSharesOf()} y `currentEach()`). El chat central no comparte:
 * no trae la llave.
 *
 * @mixin AssistantConversation
 */
class AssistantConversationResource extends JsonResource
{
    public const OUTCOME_DONE = 'done';

    public const OUTCOME_QUERY = 'query';

    private ?bool $closed = null;

    /**
     * El enlace ya resuelto por la colección: `false` si no se resolvió (null es «sin enlace»).
     */
    private AssistantConversationShareResource|false|null $share = false;

    /**
     * @var array{image: int, document: int}|null
     */
    private ?array $nextAttachmentNumbers = null;

    /**
     * @return array{id: int, status: string}|null
     */
    public static function activeTurnOf(AssistantConversation $conversation): ?array
    {
        $turn = $conversation->activeTurn;

        return $turn === null ? null : ['id' => $turn->id, 'status' => $turn->status->value];
    }

    /**
     * `closed` de todas las conversaciones de la colección con las dos consultas de {@see ConversationLimit::reachedEach()}.
     *
     * @param  mixed  $resource
     */
    protected static function newCollection($resource): AnonymousResourceCollection
    {
        $collection = parent::newCollection($resource);
        $closed = app(ConversationLimit::class)->reachedEach(
            $collection->collection->map(fn (self $conversation): int => (int) $conversation->id)->values()->all(),
        );

        $next = AssistantAttachment::nextNumbersFor(
            $collection->collection->map(fn (self $conversation): int => (int) $conversation->id)->values()->all(),
        );

        $shares = AssistantPlace::isPlatform() ? [] : self::sharesOf($collection->collection->map(fn (self $conversation): int => (int) $conversation->id)->values()->all());

        foreach ($collection->collection as $conversation) {
            $conversation->withClosed($closed[(int) $conversation->id]);
            $conversation->nextAttachmentNumbers = $next[(int) $conversation->id];
            $conversation->share = $shares[(int) $conversation->id] ?? null;
        }

        return $collection;
    }

    /**
     * `closed` ya resuelto: sin consultar {@see ConversationLimit}.
     */
    public function withClosed(bool $closed): static
    {
        $this->closed = $closed;

        return $this;
    }

    /**
     * @return array{id: int, title: string|null, outcome: string, closed: bool, active_turn: array{id: int, status: string}|null, next_attachment_numbers: array{image: int, document: int}, share?: AssistantConversationShareResource|null, created_at: string|null, updated_at: string|null}
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'outcome' => $this->resource->hasKeptWrite() ? self::OUTCOME_DONE : self::OUTCOME_QUERY,
            'closed' => $this->closed ?? app(ConversationLimit::class)->reached((int) $this->id),
            'active_turn' => self::activeTurnOf($this->resource),
            'next_attachment_numbers' => $this->nextAttachmentNumbers ?? AssistantAttachment::nextNumbersFor([(int) $this->id])[(int) $this->id],
            ...(AssistantPlace::isPlatform() ? [] : ['share' => $this->share === false ? self::sharesOf([(int) $this->id])[(int) $this->id] : $this->share]),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @param  list<int>  $conversationIds
     * @return array<int, AssistantConversationShareResource|null>
     */
    private static function sharesOf(array $conversationIds): array
    {
        $sharing = app(AssistantConversationSharing::class);
        $shares = $sharing->activeSharesOf($conversationIds);
        $current = $sharing->currentEach(array_values(array_filter($shares)));

        return array_map(
            fn (?AssistantConversationShare $share): ?AssistantConversationShareResource => $share === null
                ? null
                : (new AssistantConversationShareResource($share))->withCurrent($current[(int) $share->conversation_id]),
            $shares,
        );
    }
}
