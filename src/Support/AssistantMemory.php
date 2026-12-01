<?php

namespace SchoolAid\Assistant\Support;

use SchoolAid\Assistant\Services\Settings\AssistantGlobalSettings;
use Closure;

/**
 * El `memory_limit` del trabajo que carga archivos adjuntos en la memoria: un paso del turno (arma el historial entero,
 * con cada PDF e imagen en base64, y lo vuelve JSON) y la subida (lee, prepara y cuenta los tokens del archivo). Con
 * los topes de bytes del perfil un paso ocupa ≈ 80 MB más el doble de `max_conversation_request_bytes`, que no cabe en
 * los 128M por omisión de PHP. Ver docs/modules/assistant/dev/adjuntos.md («Memoria»).
 */
final class AssistantMemory
{
    /**
     * Corre `$callback` con `assistant.attachments.memory_limit`, si la llave global de los adjuntos está encendida
     * (la de la configuración central o, sin ella, la de la env: {@see AssistantGlobalSettings}) y ese valor sube el
     * actual: nunca lo baja (`-1` es sin límite). Con la llave apagada no hace falta: la subida se rechaza antes y el paso
     * no lleva ningún archivo, ni los que la conversación mandó con ella encendida (van como texto fijo,
     * {@see \SchoolAid\Assistant\Services\Attachments\AssistantAttachments::expand()}). Al terminar lo devuelve a
     * como estaba si lo que ocupa el proceso ya cabe en el anterior; si no, lo deja (bajarlo por debajo de lo usado da
     * un warning) y el proceso lo suelta al reiniciarse.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult
     */
    public static function during(Closure $callback): mixed
    {
        $previous = self::raise();

        try {
            return $callback();
        } finally {
            if ($previous !== null && memory_get_usage(true) < self::bytes($previous)) {
                ini_set('memory_limit', $previous);
            }
        }
    }

    /**
     * «384M», «1G», «134217728» en bytes; `-1` (sin límite) es el máximo.
     */
    public static function bytes(string $value): int
    {
        $value = trim($value);
        $number = (int) $value;

        if ($number <= 0) {
            return PHP_INT_MAX;
        }

        return match (strtolower(substr($value, -1))) {
            'g' => $number * 1024 ** 3,
            'm' => $number * 1024 ** 2,
            'k' => $number * 1024,
            default => $number,
        };
    }

    /**
     * El límite anterior, si lo subió.
     */
    private static function raise(): ?string
    {
        if (! app(AssistantGlobalSettings::class)->attachmentsEnabled()) {
            return null;
        }

        $wanted = trim((string) AssistantNaming::config('attachments.memory_limit'));
        $current = (string) ini_get('memory_limit');

        if ($wanted === '' || self::bytes($wanted) <= self::bytes($current)) {
            return null;
        }

        return ini_set('memory_limit', $wanted) === false ? null : $current;
    }
}
