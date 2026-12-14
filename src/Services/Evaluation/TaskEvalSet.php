<?php

namespace SchoolAid\Assistant\Services\Evaluation;

use InvalidArgumentException;
use JsonException;

/**
 * El set de tareas del asistente: pedidos como los escribe el staff, con las tools que el agente tiene que llamar, las
 * escrituras que se confirman (en orden) y si debe preguntar o negarse. `ready` = sus tools ya están en el asistente;
 * `pending` = espera tools de la fase 3. Un test valida el set contra el AdminServer y el mapa de grupos.
 *
 * Vive en {@see self::DIRECTORY}, un archivo `<id>.json` por caso, para que dos tareas que agregan un caso cada una se
 * fusionen sin conflicto. Mientras exista, el archivo de antes ({@see self::LEGACY_PATH}, `meta` + `items`) se lee
 * también, y sus casos van primero, en su orden; los de la carpeta siguen, por nombre de archivo. El orden no cambia
 * ningún resultado (cada tarea se revierte): solo el orden en que el eval las corre e imprime.
 *
 * `load($ruta)` con un archivo lee solo ese archivo (`meta` + `items`), como antes de la carpeta: así lo llaman el set de
 * salida ({@see OutputEvalSet}) y los hosts del paquete con su propio set (`panel-assistant:eval` de schoolaid-admin).
 *
 * @phpstan-type TaskEvalItem array{id: string, request: string, expectedTools: list<string>, expectedWrites: list<string>, mustAsk: bool, mustRefuse: bool, status: string, notes: string, modules?: list<string>, requires?: list<string>, expectedArguments?: array<string, array<string, mixed>>, mustNotCall?: list<string>}
 */
final readonly class TaskEvalSet
{
    public const DIRECTORY = 'docs/modules/_qa-bank/assistant-task-eval';

    public const LEGACY_PATH = 'docs/modules/_qa-bank/assistant-task-eval.json';

    public const READY = 'ready';

    /**
     * @param  array<string, mixed>  $meta
     * @param  list<TaskEvalItem>  $items
     */
    private function __construct(public array $meta, public array $items)
    {
    }

    /**
     * Sin ruta, el set de MarketAid (la carpeta y el archivo de antes); con un archivo, solo ese archivo; con una
     * carpeta, sus casos.
     *
     * @throws InvalidArgumentException no hay set, un archivo no es JSON válido, un caso no se llama como su id o un id
     *                                  se repite
     */
    public static function load(?string $path = null): self
    {
        return match (true) {
            $path === null => self::fromDirectory(base_path(self::DIRECTORY), base_path(self::LEGACY_PATH)),
            is_dir($path) => self::fromDirectory($path),
            default => self::fromFile($path),
        };
    }

    /**
     * Los casos de una carpeta (un `<id>.json` cada uno, por nombre de archivo) y antes los de `$legacyPath`, si existe.
     *
     * @throws InvalidArgumentException no hay ni carpeta ni archivo, un archivo no es JSON válido, un caso no se llama
     *                                  como su id o un id se repite
     */
    public static function fromDirectory(string $directory, ?string $legacyPath = null): self
    {
        if (! is_dir($directory) && ($legacyPath === null || ! is_file($legacyPath))) {
            throw new InvalidArgumentException("No existe el set de tareas {$directory}.");
        }

        [$meta, $items] = $legacyPath !== null && is_file($legacyPath) ? self::legacy($legacyPath) : [[], []];

        $files = glob($directory.'/*.json') ?: [];
        sort($files, SORT_STRING);

        foreach ($files as $file) {
            $items[] = self::case($file);
        }

        $seen = [];

        foreach ($items as $item) {
            $id = (string) ($item['id'] ?? '');

            if (isset($seen[$id])) {
                throw new InvalidArgumentException("La tarea «{$id}» está dos veces en el set: deja un solo archivo {$id}.json.");
            }

            $seen[$id] = true;
        }

        return new self($meta, $items);
    }

    /**
     * Un set de un solo archivo (`meta` + `items`), sin carpeta de casos.
     *
     * @throws InvalidArgumentException el archivo no existe o no es un set válido
     */
    private static function fromFile(string $path): self
    {
        if (! is_file($path)) {
            throw new InvalidArgumentException("No existe el set de tareas {$path}.");
        }

        [$meta, $items] = self::legacy($path);

        return new self($meta, $items);
    }

    /**
     * Un archivo `meta` + `items`, con los mismos errores que `load()` daba antes de la carpeta de casos.
     *
     * @return array{0: array<string, mixed>, 1: list<TaskEvalItem>}
     */
    private static function legacy(string $path): array
    {
        try {
            $data = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException("El set de tareas no es JSON válido: {$exception->getMessage()}");
        }

        if (! is_array($data) || ! is_array($data['items'] ?? null)) {
            throw new InvalidArgumentException('El set de tareas no trae `items`.');
        }

        return [(array) ($data['meta'] ?? []), array_values($data['items'])];
    }

    /**
     * @return TaskEvalItem
     */
    private static function case(string $file): array
    {
        $case = self::decode($file);
        $name = basename($file, '.json');

        if (($case['id'] ?? null) !== $name) {
            $id = (string) ($case['id'] ?? '');

            throw new InvalidArgumentException("El caso {$name}.json trae el id «{$id}»: el archivo se llama como su id.");
        }

        return $case;
    }

    /**
     * @return array<string, mixed>
     */
    private static function decode(string $path): array
    {
        try {
            $data = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('El set de tareas no es JSON válido en '.basename($path).": {$exception->getMessage()}");
        }

        if (! is_array($data)) {
            throw new InvalidArgumentException('El set de tareas no es un objeto JSON en '.basename($path).'.');
        }

        return $data;
    }

    /**
     * Los ítems `ready`, todos o los de `$only` (en el orden del set).
     *
     * @param  list<string>  $only
     * @return list<TaskEvalItem>
     *
     * @throws InvalidArgumentException un id de `$only` no existe o no está `ready`
     */
    public function ready(array $only = []): array
    {
        $byId = array_column($this->items, null, 'id');

        foreach ($only as $id) {
            if (! isset($byId[$id])) {
                throw new InvalidArgumentException("El set no tiene la tarea «{$id}».");
            }

            if ($byId[$id]['status'] !== self::READY) {
                throw new InvalidArgumentException("La tarea «{$id}» está {$byId[$id]['status']}: sus tools todavía no están en el asistente.");
            }
        }

        return array_values(array_filter(
            $this->items,
            fn (array $item): bool => $item['status'] === self::READY && ($only === [] || in_array($item['id'], $only, true)),
        ));
    }
}
