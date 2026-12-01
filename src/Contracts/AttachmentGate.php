<?php

namespace SchoolAid\Assistant\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Lo que el host responde de los adjuntos del chat, porque cada producto tiene sus permisos y su gente
 * ({@see \SchoolAid\Assistant\Services\Attachments\AssistantAttachmentAccess} junta las respuestas con la llave de
 * despliegue y el interruptor del espacio):
 *
 * - `isPlatformStaff()`: la persona es de la plataforma (SAID). Adjunta con el perfil `extended` y sin depender del
 *   interruptor del espacio.
 * - `hasAttachPermission()`: el espacio le dio el permiso de adjuntar. Solo cuenta con el interruptor del espacio
 *   encendido.
 * - `platformStaffIds()`: de unos ids de usuario del espacio, los de la plataforma. Es lo mismo que `isPlatformStaff()`
 *   sin cargar a cada persona: el tope de una conversación sale del perfil de su autor, y el listado de conversaciones
 *   lo resuelve para su página entera.
 *
 * Un host que no lo liga a algo suyo queda apagado: la implementación por omisión niega todo.
 */
interface AttachmentGate
{
    public function isPlatformStaff(Authenticatable $user): bool;

    public function hasAttachPermission(Authenticatable $user): bool;

    /**
     * @param  list<int|string>  $userIds
     * @return list<int|string>
     */
    public function platformStaffIds(array $userIds): array;
}
