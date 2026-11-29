<?php

namespace SchoolAid\Assistant\Support;

use SchoolAid\Assistant\Contracts\Workspace;
use RuntimeException;

/**
 * El lugar donde corre el motor: dentro de un espacio de trabajo (un market) o, fuera de todos, en la plataforma (la
 * central). El lugar de la plataforma solo existe sin `workspace_column`: un host de una sola base no tiene «fuera de un
 * espacio» (spec §5.1). Su consumo se guarda bajo {@see self::PLATFORM_KEY} y su config es la sección
 * {@see self::PLATFORM_CONFIG}.
 */
final class AssistantPlace
{
    public const PLATFORM_KEY = '@central';

    public const PLATFORM_CONFIG = 'central';

    public static function isPlatform(): bool
    {
        return AssistantNaming::baseConfig('workspace_column') === null
            && app()->bound(Workspace::class)
            && app(Workspace::class)->id() === null;
    }

    /**
     * El id del espacio de trabajo o, en la plataforma, {@see self::PLATFORM_KEY}.
     *
     * @throws RuntimeException si no hay espacio y tampoco es la plataforma
     */
    public static function key(): string
    {
        $id = app()->bound(Workspace::class) ? app(Workspace::class)->id() : null;

        if ($id !== null) {
            return $id;
        }

        if (self::isPlatform()) {
            return self::PLATFORM_KEY;
        }

        throw new RuntimeException('El asistente corre dentro de un espacio de trabajo.');
    }
}
