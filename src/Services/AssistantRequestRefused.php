<?php

namespace SchoolAid\Assistant\Services;

use SchoolAid\Assistant\Services\Attachments\AttachmentRejected;
use SchoolAid\Assistant\Services\Entities\AssistantEntityRef;
use SchoolAid\Assistant\Services\Entities\AssistantMentions;
use SchoolAid\Assistant\Support\AssistantNaming;
use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\JsonResponse;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Un pedido al asistente que el panel rechaza con una respuesta normal, no un error: `{message, code}` con su status
 * (`docs/rules/14-responses-errors.md`) y sin reporte. El mensaje es `assistant.errors.<code>`.
 */
class AssistantRequestRefused extends RuntimeException implements ShouldntReport
{
    public const TURN_IN_PROGRESS = 'assistant_turn_in_progress';

    public const CONVERSATION_TOO_LONG = 'assistant_conversation_too_long';

    public const CONFIRMATION_FORBIDDEN = 'assistant_confirmation_forbidden';

    public const CHOICE_NOT_AVAILABLE = 'assistant_choice_not_available';

    public const API_KEY_INVALID = 'assistant_api_key_invalid';

    public const MENTION_NOT_AVAILABLE = 'assistant_mention_not_available';

    public const ATTACHMENTS_DENIED = 'assistant_attachments_denied';

    public const ATTACHMENTS_PER_HOUR = 'assistant_attachments_per_hour';

    public const ATTACHMENT_COUNT_FAILED = 'assistant_attachment_count_failed';

    public const ATTACHMENT_IN_USE = 'assistant_attachment_in_use';

    public const ATTACHMENT_EXPIRED = 'assistant_attachment_expired';

    public const ATTACHMENT_NOT_AVAILABLE = 'assistant_attachment_not_available';

    public const ATTACHMENTS_TOO_LONG = 'assistant_attachments_too_long';

    public const ATTACHMENTS_DONT_FIT = 'assistant_attachments_dont_fit';

    public const CITED_ATTACHMENT_NOT_AVAILABLE = 'assistant_cited_attachment_not_available';

    public const SHARE_EMPTY = 'assistant_share_empty';

    public const SHARE_NOT_FOUND = 'assistant_share_not_found';

    public const SHARE_REVOKED = 'assistant_share_revoked';

    /**
     * @param  list<AssistantEntityRef>  $mentions  los registros adjuntos que no se pudieron resolver; van en la respuesta
     * @param  list<string>  $attachments  los ids de los archivos adjuntos que no se pueden mandar; van en la respuesta
     * @param  array<string, string|int>  $replace  los números del mensaje
     * @param  string|null  $messageKey  el texto, si no es el del código (un mismo código con otro motivo)
     * @param  list<string>  $citedAttachments  los ids de los archivos citados que no se pueden mandar; van en la respuesta
     */
    public function __construct(
        public readonly string $errorCode,
        public readonly int $status,
        public readonly array $mentions = [],
        public readonly array $attachments = [],
        public readonly array $replace = [],
        public readonly ?string $messageKey = null,
        public readonly array $citedAttachments = [],
    ) {
        parent::__construct($errorCode);
    }

    /**
     * La conversación tiene un paso en cola o en curso, o una confirmación que se está ejecutando.
     */
    public static function turnInProgress(): self
    {
        return new self(self::TURN_IN_PROGRESS, Response::HTTP_CONFLICT);
    }

    /**
     * La última respuesta llegó a `assistant.max_conversation_input_tokens`: el panel ofrece una conversación nueva.
     */
    public static function conversationTooLong(): self
    {
        return new self(self::CONVERSATION_TOO_LONG, Response::HTTP_CONFLICT);
    }

    /**
     * Quien confirma no es quien pidió la acción (el usuario guardado en el contexto del turno).
     */
    public static function confirmationForbidden(): self
    {
        return new self(self::CONFIRMATION_FORBIDDEN, Response::HTTP_FORBIDDEN);
    }

    /**
     * La opción elegida no está en la última pregunta con opciones sin contestar de la conversación, o no se puede
     * elegir.
     */
    public static function choiceNotAvailable(): self
    {
        return new self(self::CHOICE_NOT_AVAILABLE, Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    /**
     * Anthropic rechazó la llave propia del market: no se abre un turno que fallaría, ni se usa la de SAID. Se destraba
     * cuando el market cambia o quita su llave en la configuración del asistente.
     */
    public static function apiKeyInvalid(): self
    {
        return new self(self::API_KEY_INVALID, Response::HTTP_CONFLICT);
    }

    /**
     * Un registro adjunto al mensaje no existe, se borró, queda fuera del alcance de la persona o de un módulo que no
     * puede ver, o es de un tipo que la app no conoce. La respuesta dice cuáles (`mentions`).
     *
     * @param  list<AssistantEntityRef>  $refs
     */
    public static function mentionNotAvailable(array $refs): self
    {
        return new self(self::MENTION_NOT_AVAILABLE, Response::HTTP_UNPROCESSABLE_ENTITY, array_values($refs));
    }

    /**
     * Falta la llave global de los adjuntos, el interruptor del espacio o el permiso de adjuntar
     * ({@see \SchoolAid\Assistant\Services\Attachments\AssistantAttachmentAccess}), al subir o al mandar.
     */
    public static function attachmentsDenied(): self
    {
        return new self(self::ATTACHMENTS_DENIED, Response::HTTP_FORBIDDEN);
    }

    /**
     * La persona ya subió `assistant.attachments.per_hour` archivos en la última hora en este espacio.
     */
    public static function attachmentsPerHour(int $perHour): self
    {
        return new self(self::ATTACHMENTS_PER_HOUR, Response::HTTP_TOO_MANY_REQUESTS, replace: ['max' => $perHour]);
    }

    /**
     * `count_tokens` no respondió (sin conexión, 429, 5xx, ya con su reintento): el archivo no se guardó y se puede
     * volver a subir.
     */
    public static function attachmentCountFailed(): self
    {
        return new self(self::ATTACHMENT_COUNT_FAILED, Response::HTTP_SERVICE_UNAVAILABLE);
    }

    /**
     * El archivo ya va en un mensaje: no se quita.
     */
    public static function attachmentInUse(): self
    {
        return new self(self::ATTACHMENT_IN_USE, Response::HTTP_CONFLICT);
    }

    /**
     * Compartir una conversación sin mensajes visibles: el enlace no tendría nada que mostrar.
     */
    public static function shareEmpty(): self
    {
        return new self(self::SHARE_EMPTY, Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    /**
     * Un enlace compartido que no existe en este market, o cuya conversación se borró.
     */
    public static function shareNotFound(): self
    {
        return new self(self::SHARE_NOT_FOUND, Response::HTTP_NOT_FOUND);
    }

    /**
     * Un enlace compartido que su autor dejó de compartir: queda muerto para siempre.
     */
    public static function shareRevoked(): self
    {
        return new self(self::SHARE_REVOKED, Response::HTTP_GONE);
    }

    public static function attachmentExpired(): self
    {
        return new self(self::ATTACHMENT_EXPIRED, Response::HTTP_GONE);
    }

    /**
     * Un archivo del mensaje no es de la persona, es de otro espacio, venció, la API lo rechazó o ya se mandó. La
     * respuesta dice cuáles (`attachments`).
     *
     * @param  list<string>  $ids
     */
    public static function attachmentNotAvailable(array $ids): self
    {
        return new self(self::ATTACHMENT_NOT_AVAILABLE, Response::HTTP_UNPROCESSABLE_ENTITY, attachments: array_values($ids));
    }

    /**
     * Los archivos del mensaje juntos pasan `max_tokens_per_message` del perfil de la persona.
     */
    public static function attachmentsTooLong(int $tokens, int $max): self
    {
        return new self(self::ATTACHMENTS_TOO_LONG, Response::HTTP_UNPROCESSABLE_ENTITY, replace: [
            'tokens' => AttachmentRejected::number($tokens),
            'max' => AttachmentRejected::number($max),
        ]);
    }

    /**
     * Los archivos juntos suman al pedido más bytes que `max_request_bytes_per_message` del perfil. El mismo código que
     * el tope de tokens (el panel muestra el `message`): la salida es la misma, mandarlos por separado.
     */
    public static function attachmentsTooHeavy(int $bytes, int $max): self
    {
        return new self(self::ATTACHMENTS_TOO_LONG, Response::HTTP_UNPROCESSABLE_ENTITY, replace: [
            'size' => AttachmentRejected::bytes($bytes, up: true),
            'max' => AttachmentRejected::bytes($max),
        ], messageKey: 'assistant_attachments_too_heavy');
    }

    /**
     * Los archivos no caben en lo que queda de la conversación del perfil del autor: la entrada de la última respuesta
     * más sus tokens pasa el tope de entrada, o los bytes de los archivos que la conversación todavía manda en cada
     * pedido más los suyos pasan `max_conversation_request_bytes`.
     */
    public static function attachmentsDontFit(): self
    {
        return new self(self::ATTACHMENTS_DONT_FIT, Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    /**
     * Un archivo citado (`cited_attachments`) no es de la persona, no se mandó en esta conversación, venció o la API lo
     * rechazó. La respuesta dice cuáles (`cited_attachments`); el texto, por qué cuando es suyo (`$messageKey`).
     *
     * @param  list<string>  $ids
     * @param  array<string, string|int>  $replace
     */
    public static function citedAttachmentNotAvailable(array $ids, ?string $messageKey = null, array $replace = []): self
    {
        return new self(
            self::CITED_ATTACHMENT_NOT_AVAILABLE,
            Response::HTTP_UNPROCESSABLE_ENTITY,
            replace: $replace,
            messageKey: $messageKey,
            citedAttachments: array_values($ids),
        );
    }

    public function render(): JsonResponse
    {
        return response()->json([
            'message' => AssistantNaming::trans('errors.'.($this->messageKey ?? $this->errorCode), $this->replace),
            'code' => $this->errorCode,
            ...($this->mentions === [] ? [] : ['mentions' => AssistantMentions::toPayload($this->mentions)]),
            ...($this->attachments === [] ? [] : ['attachments' => $this->attachments]),
            ...($this->citedAttachments === [] ? [] : ['cited_attachments' => $this->citedAttachments]),
        ], $this->status);
    }
}
