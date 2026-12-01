<?php

namespace SchoolAid\Assistant\Services\Attachments;

use SchoolAid\Assistant\Contracts\AttachmentGate;
use SchoolAid\Assistant\Services\Settings\AssistantGlobalSettings;
use SchoolAid\Assistant\Services\Settings\AssistantSettings;
use SchoolAid\Assistant\Support\AssistantNaming;
use SchoolAid\Assistant\Support\AssistantPlace;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Quién adjunta archivos en el chat y con qué topes. La regla, en este orden:
 *
 * 1. La llave global ({@see self::deployed()}: la de la configuración central o, sin ella, la de la env) apagada →
 *    nadie (`disabled`).
 * 2. En el lugar de la plataforma (la central) o si la persona es de la plataforma ({@see AttachmentGate::isPlatformStaff()})
 *    → sí, con el perfil `extended` y sin mirar el interruptor del espacio.
 * 3. Si no: el interruptor del espacio (`assistant_tenant_settings.attachments_enabled`, lo decide la plataforma;
 *    apagado → `disabled`) y el permiso de adjuntar ({@see AttachmentGate::hasAttachPermission()}; sin él →
 *    `permission_denied`), con el perfil `standard`.
 *
 * Los topes de cada perfil están en `assistant.attachments.profiles`.
 */
class AssistantAttachmentAccess
{
    public const DISABLED = 'disabled';

    public const PERMISSION_DENIED = 'permission_denied';

    public const STANDARD = 'standard';

    public const EXTENDED = 'extended';

    public function __construct(
        private readonly AttachmentGate $gate,
        private readonly AssistantSettings $settings,
    ) {
    }

    /**
     * La llave global, la de arriba de todo (el nombre viene de cuando era solo la de despliegue): la que la plataforma
     * guarda en la configuración central para todos los espacios o, mientras nadie la guarde,
     * `assistant.attachments.enabled` (de la env) ({@see AssistantGlobalSettings}). Apagada, además de que nadie
     * adjunta, los archivos que las conversaciones ya mandaron dejan de ir al modelo ({@see AssistantAttachments::expand()}).
     * Se pide al contenedor en cada llamada: así un objeto de larga vida no guarda la lectura de un job viejo.
     */
    public function deployed(): bool
    {
        return app(AssistantGlobalSettings::class)->attachmentsEnabled();
    }

    /**
     * El motivo por el que la persona no puede adjuntar (`disabled` / `permission_denied`), o null si puede.
     */
    public function denialFor(?Authenticatable $user): ?string
    {
        if (! $this->deployed()) {
            return self::DISABLED;
        }

        if ($user === null) {
            return self::PERMISSION_DENIED;
        }

        if ($this->isPlatformPerson($user)) {
            return null;
        }

        if (! $this->settings->attachmentsEnabled()) {
            return self::DISABLED;
        }

        return $this->gate->hasAttachPermission($user) ? null : self::PERMISSION_DENIED;
    }

    public function profileFor(Authenticatable $user): string
    {
        return $this->isPlatformPerson($user) ? self::EXTENDED : self::STANDARD;
    }

    /**
     * Los topes del perfil de la persona.
     *
     * @return array{max_bytes: int, max_text_bytes: int, max_files: int, max_pdf_pages: int, max_sheet_rows: int, max_tokens_per_message: int, max_conversation_input_tokens: int|null, max_request_bytes_per_message: int, max_conversation_request_bytes: int}
     */
    public function limitsFor(Authenticatable $user): array
    {
        return self::profileLimits($this->profileFor($user));
    }

    /**
     * Si el tope de la conversación puede cambiar según su autor: con la llave global encendida y algún perfil con
     * un tope distinto del global. Si no, {@see \SchoolAid\Assistant\Support\ConversationLimit} no lee autores (ni
     * una consulta más en cada listado mientras los adjuntos están apagados).
     */
    public function conversationCapsVary(): bool
    {
        if (! $this->deployed()) {
            return false;
        }

        $global = (int) AssistantNaming::config('max_conversation_input_tokens');

        foreach ([self::STANDARD, self::EXTENDED] as $profile) {
            $cap = self::profileLimits($profile)['max_conversation_input_tokens'];

            if ($cap !== null && $cap !== $global) {
                return true;
            }
        }

        return false;
    }

    /**
     * El tope de entrada de las conversaciones de unos autores ({@see \SchoolAid\Assistant\Support\ConversationLimit}),
     * por id: el `max_conversation_input_tokens` de su perfil, o el global si el perfil no fija uno. Con la llave de
     * despliegue apagada, el global para todos: los perfiles son de los adjuntos y no cambian nada mientras no existan.
     *
     * @param  list<int|string>  $userIds
     * @return array<int|string, int>
     */
    public function conversationCaps(array $userIds): array
    {
        $global = (int) AssistantNaming::config('max_conversation_input_tokens');
        $userIds = array_values(array_unique($userIds));
        $caps = array_fill_keys($userIds, $global);

        if ($userIds === [] || ! $this->deployed()) {
            return $caps;
        }

        $standard = self::profileLimits(self::STANDARD)['max_conversation_input_tokens'] ?? $global;
        $extended = self::profileLimits(self::EXTENDED)['max_conversation_input_tokens'] ?? $global;
        $staff = AssistantPlace::isPlatform() ? $userIds : $this->gate->platformStaffIds($userIds);

        foreach ($userIds as $userId) {
            $caps[$userId] = in_array($userId, $staff, false) ? $extended : $standard;
        }

        return $caps;
    }

    /**
     * @return array{max_bytes: int, max_text_bytes: int, max_files: int, max_pdf_pages: int, max_sheet_rows: int, max_tokens_per_message: int, max_conversation_input_tokens: int|null, max_request_bytes_per_message: int, max_conversation_request_bytes: int}
     */
    public static function profileLimits(string $profile): array
    {
        $limits = (array) AssistantNaming::config("attachments.profiles.{$profile}", []);

        return [
            'max_bytes' => (int) ($limits['max_bytes'] ?? 0),
            'max_text_bytes' => (int) ($limits['max_text_bytes'] ?? 0),
            'max_files' => (int) ($limits['max_files'] ?? 0),
            'max_pdf_pages' => (int) ($limits['max_pdf_pages'] ?? 0),
            'max_sheet_rows' => (int) ($limits['max_sheet_rows'] ?? 0),
            'max_tokens_per_message' => (int) ($limits['max_tokens_per_message'] ?? 0),
            'max_conversation_input_tokens' => isset($limits['max_conversation_input_tokens']) ? (int) $limits['max_conversation_input_tokens'] : null,
            'max_request_bytes_per_message' => (int) ($limits['max_request_bytes_per_message'] ?? 0),
            'max_conversation_request_bytes' => (int) ($limits['max_conversation_request_bytes'] ?? 0),
        ];
    }

    /**
     * Lo que lee el composer del panel (en `suggestions`): si puede adjuntar y, si puede, los topes de su perfil y los
     * tipos con su tamaño máximo. Así el panel no calcula roles.
     *
     * @return array<string, mixed>
     */
    public function panelState(?Authenticatable $user): array
    {
        $denial = $this->denialFor($user);

        if ($denial !== null || $user === null) {
            return ['can_attach' => false, 'reason' => $denial ?? self::PERMISSION_DENIED];
        }

        $profile = $this->profileFor($user);
        $limits = self::profileLimits($profile);
        $types = [];
        $extensions = [];

        foreach ((array) AssistantNaming::config('attachments.types', []) as $kind => $type) {
            $kindExtensions = array_values(array_map('strtolower', (array) ($type['extensions'] ?? [])));
            $extensions = [...$extensions, ...$kindExtensions];
            $groups = [
                [array_values(array_diff($kindExtensions, AttachmentInspector::TEXT_EXTENSIONS)), $limits['max_bytes']],
                [array_values(array_intersect($kindExtensions, AttachmentInspector::TEXT_EXTENSIONS)), $limits['max_text_bytes']],
            ];

            foreach ($groups as [$group, $maxBytes]) {
                if ($group !== []) {
                    $types[] = ['kind' => (string) $kind, 'extensions' => $group, 'max_bytes' => $maxBytes];
                }
            }
        }

        return [
            'can_attach' => true,
            'profile' => $profile,
            'max_files' => $limits['max_files'],
            'max_bytes' => $limits['max_bytes'],
            'max_pdf_pages' => $limits['max_pdf_pages'],
            'per_hour' => (int) AssistantNaming::config('attachments.per_hour'),
            'accept' => implode(',', array_map(fn (string $extension): string => ".{$extension}", array_values(array_unique($extensions)))),
            'types' => $types,
        ];
    }

    private function isPlatformPerson(Authenticatable $user): bool
    {
        return AssistantPlace::isPlatform() || $this->gate->isPlatformStaff($user);
    }
}
