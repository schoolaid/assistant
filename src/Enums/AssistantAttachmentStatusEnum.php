<?php

namespace SchoolAid\Assistant\Enums;

/**
 * Estado de un archivo que la persona adjuntó en el chat: `ready` se puede mandar y leer; `rejected` lo rechazó la
 * Messages API al mandarlo (el motivo en `error`; el transcript pone un texto fijo en su lugar); `expired` lo borró
 * `assistant:prune` al vencer (`assistant.attachments.ttl_days`). La fila de uno vencido queda: el historial lo nombra.
 */
enum AssistantAttachmentStatusEnum: string
{
    case Ready = 'ready';
    case Rejected = 'rejected';
    case Expired = 'expired';
}
