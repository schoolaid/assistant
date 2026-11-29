<?php

namespace SchoolAid\Assistant\Console;

use SchoolAid\Assistant\Support\PanelUsers;
use SchoolAid\Assistant\Contracts\Workspace;
use SchoolAid\Assistant\Contracts\WorkspaceNotFound;
use SchoolAid\Assistant\Enums\AssistantAudienceEnum;
use SchoolAid\Assistant\Enums\AssistantMessageKindEnum;
use SchoolAid\Assistant\Models\AssistantConversation;
use SchoolAid\Assistant\Models\AssistantMessage;
use SchoolAid\Assistant\Services\AssistantSchemaCheck;
use SchoolAid\Assistant\Support\AssistantPlace;
use SchoolAid\Assistant\Support\PrincipalKey;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Las respuestas que el staff marcó «no útil», por market: fecha, usuario, pedido, respuesta y comentario. Así lee
 * SAID la retroalimentación del asistente (spec, «Visibilidad y retroalimentación»): el pedido puede traer datos
 * personales, por eso se queda en el tenant y no va a la central. Cada caso es candidato al eval de tareas. Con
 * `--audience=customer` lista las de las conversaciones de clientes, con el principal (`families:5`) en lugar del usuario.
 * Sin `--tenant`, después de los markets lista las del staff de la central ({@see self::printPlatformFeedback()}).
 */
class AssistantFeedbackCommand extends Command
{
    private const MAX_CHARS = 160;

    protected $signature = 'assistant:feedback
                            {--since=7 : Días hacia atrás}
                            {--tenant= : Tenant a revisar (omitir para revisar todos)}
                            {--audience=staff : Audiencia: staff o customer}';

    protected $description = 'Lista por market las respuestas del asistente que el staff marcó «no útil»';

    public function handle(): int
    {
        $days = (int) $this->option('since');

        if ($days < 1) {
            $this->error('--since debe ser al menos 1.');

            return self::FAILURE;
        }

        $audience = AssistantAudienceEnum::tryFrom((string) $this->option('audience'));

        if ($audience === null) {
            $this->error('--audience debe ser staff o customer.');

            return self::FAILURE;
        }

        $tenantId = $this->option('tenant');
        $workspace = app(Workspace::class);

        if ($tenantId !== null) {
            try {
                $workspace->run((string) $tenantId, fn () => $this->printFeedback($this->marketLabel((string) $tenantId), $days, $audience));
            } catch (WorkspaceNotFound) {
                $this->error("No existe el tenant «{$tenantId}».");

                return self::FAILURE;
            }

            return self::SUCCESS;
        }

        foreach ($workspace->ids() as $id) {
            try {
                $workspace->run($id, fn () => $this->printFeedback($this->marketLabel($id), $days, $audience));
            } catch (Throwable $e) {
                $this->error("Tenant {$id}: no se pudo leer la retroalimentación: {$e->getMessage()}");
                Log::error("assistant:feedback falló para el tenant {$id}", ['exception' => $e]);
            }
        }

        $this->printPlatformFeedback($days, $audience);

        return self::SUCCESS;
    }

    /**
     * La sección de la central, después de los markets y fuera de todos (spec §5.10): solo del staff, porque la central
     * no tiene asistente de clientes, y solo si la base central ya tiene las tablas del asistente. Si el comando corre
     * dentro de un market no hay «fuera» que revisar.
     */
    private function printPlatformFeedback(int $days, AssistantAudienceEnum $audience): void
    {
        if ($audience !== AssistantAudienceEnum::Staff || ! AssistantPlace::isPlatform()) {
            return;
        }

        try {
            if (app(AssistantSchemaCheck::class)->tenantHasTables()) {
                $this->printFeedback('Asistente en central', $days, $audience);
            }
        } catch (Throwable $e) {
            $this->error("Asistente en central: no se pudo leer la retroalimentación: {$e->getMessage()}");
            Log::error('assistant:feedback falló para la central', ['exception' => $e]);
        }
    }

    /**
     * El encabezado de la sección de un market; se arma dentro del market, que es donde se sabe su nombre.
     */
    private function marketLabel(string $tenantId): string
    {
        return "Market {$tenantId} (".(app(Workspace::class)->name() ?? $tenantId).')';
    }

    private function printFeedback(string $label, int $days, AssistantAudienceEnum $audience): void
    {
        $unhelpful = AssistantMessage::query()
            ->with('conversation:id,user_id,audience,owner_type,owner_id')
            ->whereHas('conversation', fn ($conversations) => $conversations->withTrashed()->where('audience', $audience->value))
            ->where('role', 'assistant')
            ->where('helpful', false)
            ->where('updated_at', '>=', now()->subDays($days))
            ->orderBy('id')
            ->get();

        if ($unhelpful->isEmpty()) {
            return;
        }

        $users = $audience === AssistantAudienceEnum::Staff
            ? PanelUsers::query()->whereIn('id', $unhelpful->pluck('conversation.user_id')->filter()->unique())->pluck('name', 'id')
            : collect();
        $requests = $this->requestsByConversation($unhelpful->pluck('conversation_id')->unique());

        $this->line("{$label}: {$unhelpful->count()} respuesta(s) «no útil»");
        $this->table(
            ['Fecha', $audience === AssistantAudienceEnum::Staff ? 'Usuario' : 'Cliente', 'Pedido', 'Respuesta', 'Comentario'],
            $unhelpful->map(fn (AssistantMessage $answer): array => [
                $answer->updated_at?->format('d-m-Y H:i'),
                $audience === AssistantAudienceEnum::Staff
                    ? ($users[$answer->conversation?->user_id] ?? '#'.$answer->conversation?->user_id)
                    : $this->principalOf($answer->conversation),
                $this->short($this->requestBefore($requests->get($answer->conversation_id, collect()), $answer->id)),
                $this->short($answer->display_text),
                $this->short($answer->feedback_comment),
            ])->all(),
        );
    }

    /**
     * Los mensajes escritos por la persona en esas conversaciones, en orden.
     *
     * @param  Collection<int, int>  $conversationIds
     * @return Collection<int, Collection<int, AssistantMessage>>
     */
    private function requestsByConversation(Collection $conversationIds): Collection
    {
        return AssistantMessage::query()
            ->whereIn('conversation_id', $conversationIds)
            ->where('role', 'user')
            ->where('kind', AssistantMessageKindEnum::Text->value)
            ->orderBy('id')
            ->get(['id', 'conversation_id', 'display_text'])
            ->groupBy('conversation_id');
    }

    /**
     * El último pedido de la persona antes de la respuesta calificada.
     *
     * @param  Collection<int, AssistantMessage>  $requests
     */
    private function requestBefore(Collection $requests, int $answerId): ?string
    {
        return $requests->last(fn (AssistantMessage $request): bool => $request->id < $answerId)?->display_text;
    }

    /**
     * Quién es el dueño de una conversación de clientes: `families:5`, nunca el id solo.
     */
    private function principalOf(?AssistantConversation $conversation): string
    {
        $type = (string) $conversation?->owner_type;
        $id = (int) $conversation?->owner_id;

        return is_a($type, Model::class, true) ? PrincipalKey::forModel($type, $id) : "{$type}:{$id}";
    }

    private function short(?string $text): string
    {
        return Str::limit(trim((string) $text), self::MAX_CHARS);
    }
}
