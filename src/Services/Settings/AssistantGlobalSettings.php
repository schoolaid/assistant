<?php

namespace SchoolAid\Assistant\Services\Settings;

use SchoolAid\Assistant\Models\AssistantGlobalSetting;
use SchoolAid\Assistant\Support\AssistantNaming;
use Illuminate\Database\QueryException;

/**
 * Los ajustes del asistente que valen para todos los espacios y que la plataforma cambia sin deploy
 * ({@see AssistantGlobalSetting}, una fila por clave). Hoy uno: la llave de los archivos del chat, la de arriba de todo
 * ({@see \SchoolAid\Assistant\Services\Attachments\AssistantAttachmentAccess::deployed()}). Sin fila manda la config
 * (`assistant.attachments.enabled`, de `ASSISTANT_ATTACHMENTS_ENABLED`): es el valor por omisión. Con fila, la fila,
 * para encender y para apagar.
 *
 * El contenedor la liga `scoped`: lee la tabla una vez por request (Octane) o por job de la cola, con una consulta, y no
 * guarda nada entre ellos. Así un cambio desde la central se nota en el siguiente paso de cada worker sin reiniciarlo, y
 * dentro de un mismo paso el valor no cambia (lo que el transcript mandó y lo que el runner acepta o rechaza coinciden).
 * Quien la use la pide con `app()` en cada llamada, no en su constructor: un objeto de larga vida guardaría la de un job
 * viejo. No usa el caché de Laravel: en un market lleva el tag del tenant y lo que se borrara desde la central no lo
 * alcanzaría.
 *
 * Sin la tabla (entre el deploy y el Job de migraciones) lee como si no hubiera fila.
 */
final class AssistantGlobalSettings
{
    public const ATTACHMENTS_ENABLED = 'attachments_enabled';

    public const SOURCE_CENTRAL = 'central';

    public const SOURCE_ENV = 'env';

    /**
     * SQLSTATE de «la tabla no existe»: MySQL/MariaDB y PostgreSQL.
     */
    private const MISSING_TABLE = ['42S02', '42P01'];

    /**
     * @var array<string, AssistantGlobalSetting>|null
     */
    private ?array $rows = null;

    /**
     * La llave de los archivos del chat en efecto: la guardada desde la central o, sin ella, la de la config.
     */
    public function attachmentsEnabled(): bool
    {
        $row = $this->row(self::ATTACHMENTS_ENABLED);

        return $row !== null ? (bool) $row->value : self::attachmentsDefault();
    }

    /**
     * Lo que muestra la configuración central: la llave en efecto, de dónde sale, el valor por omisión y quién y cuándo
     * la guardó.
     *
     * @return array{enabled: bool, source: string, env_enabled: bool, updated_by: string|null, updated_at: string|null}
     */
    public function attachmentsState(): array
    {
        $row = $this->row(self::ATTACHMENTS_ENABLED);

        return [
            'enabled' => $this->attachmentsEnabled(),
            'source' => $row !== null ? self::SOURCE_CENTRAL : self::SOURCE_ENV,
            'env_enabled' => self::attachmentsDefault(),
            'updated_by' => $row?->updated_by,
            'updated_at' => $row?->updated_at?->toIso8601String(),
        ];
    }

    /**
     * Guarda la llave para todos los espacios. Desde entonces la config ya no manda.
     */
    public function setAttachmentsEnabled(bool $enabled, ?string $updatedBy): void
    {
        AssistantGlobalSetting::query()->updateOrCreate(
            ['key' => self::ATTACHMENTS_ENABLED],
            ['value' => $enabled, 'updated_by' => $updatedBy],
        );

        $this->forget();
    }

    /**
     * Olvida lo leído: la próxima pregunta vuelve a la tabla.
     */
    public function forget(): void
    {
        $this->rows = null;
    }

    private static function attachmentsDefault(): bool
    {
        return (bool) AssistantNaming::config('attachments.enabled');
    }

    private function row(string $key): ?AssistantGlobalSetting
    {
        $this->rows ??= $this->load();

        return $this->rows[$key] ?? null;
    }

    /**
     * @return array<string, AssistantGlobalSetting>
     */
    private function load(): array
    {
        try {
            return AssistantGlobalSetting::query()->get()->keyBy('key')->all();
        } catch (QueryException $exception) {
            if (in_array((string) $exception->getCode(), self::MISSING_TABLE, true)) {
                return [];
            }

            throw $exception;
        }
    }
}
