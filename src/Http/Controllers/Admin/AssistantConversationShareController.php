<?php

namespace SchoolAid\Assistant\Http\Controllers\Admin;

use SchoolAid\Assistant\Http\Controllers\AssistantController;
use SchoolAid\Assistant\Http\Resources\AssistantConversationShareResource;
use SchoolAid\Assistant\Models\AssistantConversation;
use SchoolAid\Assistant\Services\Sharing\AssistantConversationSharing;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * El autor comparte su conversación (un enlace de solo lectura para el staff del mismo market) o deja de compartirla.
 * Solo el autor: la policy de la conversación (403 para los demás).
 */
class AssistantConversationShareController extends AssistantController
{
    public function __construct(private readonly AssistantConversationSharing $sharing)
    {
    }

    /**
     * 200 con el enlace ({@see AssistantConversationShareResource}, `is_current` true: el corte es el último mensaje).
     * Crea el enlace o reutiliza el activo y corre el corte al último mensaje visible; 422 `assistant_share_empty` sin
     * mensajes visibles. Siempre 200, también la primera vez (el enlace nuevo o el de siempre es la misma respuesta).
     */
    public function store(Request $request, AssistantConversation $conversation): JsonResponse
    {
        $this->authorize('update', $conversation);

        return (new AssistantConversationShareResource($this->sharing->share($conversation, $request->user())))
            ->withCurrent(true)
            ->response()
            ->setStatusCode(HttpResponse::HTTP_OK);
    }

    /**
     * 204, haya o no un enlace activo. El token revocado responde 410 para siempre.
     */
    public function destroy(AssistantConversation $conversation): Response
    {
        $this->authorize('update', $conversation);

        $this->sharing->revoke($conversation);

        return response()->noContent();
    }
}
