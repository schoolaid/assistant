<?php

use Illuminate\Support\Facades\File;
use SchoolAid\Assistant\Services\Evaluation\TaskEvalSet;

/*
| MarketAid moved its task eval to one file per case (`assistant-task-eval/<id>.json`, docs-sin-choques).
| An app that keeps its own set in one file (schoolaid-admin's `panel-assistant:eval`) calls
| TaskEvalSet::load(<file>): that reads only that file, with the same cases and errors as in 0.7.0.
| A folder of cases goes through fromDirectory().
*/

beforeEach(function () {
    $this->dir = sys_get_temp_dir().'/task-eval-set-'.bin2hex(random_bytes(6));
    File::ensureDirectoryExists($this->dir.'/cases');
});

afterEach(function () {
    File::deleteDirectory($this->dir);
});

function taskEvalCase(string $id, string $status = TaskEvalSet::READY): array
{
    return [
        'id' => $id,
        'request' => "Pedido {$id}",
        'expectedTools' => ['list-students'],
        'expectedWrites' => [],
        'mustAsk' => false,
        'mustRefuse' => false,
        'status' => $status,
        'notes' => '',
    ];
}

it('reads only the file it is given, as in 0.7.0, even with a folder of cases next to it', function () {
    $file = $this->dir.'/assistant-task-eval.json';
    File::put($file, json_encode(['meta' => ['version' => 3], 'items' => [taskEvalCase('b'), taskEvalCase('a', 'pending')]]));
    File::ensureDirectoryExists($this->dir.'/assistant-task-eval');
    File::put($this->dir.'/assistant-task-eval/c.json', json_encode(taskEvalCase('c')));

    $set = TaskEvalSet::load($file);

    expect($set->meta)->toBe(['version' => 3])
        ->and(array_column($set->items, 'id'))->toBe(['b', 'a'])
        ->and(array_column($set->ready(), 'id'))->toBe(['b']);
});

it('gives the same errors as in 0.7.0 for a file', function (string $contents, string $message) {
    $file = $this->dir.'/set.json';
    File::put($file, $contents);

    expect(fn () => TaskEvalSet::load($file))->toThrow(InvalidArgumentException::class, $message);
})->with([
    'not JSON' => ['{', 'El set de tareas no es JSON válido: Syntax error'],
    'without items' => ['{"meta": {}}', 'El set de tareas no trae `items`.'],
    'not an object' => ['"hola"', 'El set de tareas no trae `items`.'],
]);

it('says the file does not exist', function () {
    $missing = $this->dir.'/missing.json';

    expect(fn () => TaskEvalSet::load($missing))->toThrow(InvalidArgumentException::class, "No existe el set de tareas {$missing}.");
});

it('reads a folder of cases by file name, after the legacy file', function () {
    File::put($this->dir.'/cases/b.json', json_encode(taskEvalCase('b')));
    File::put($this->dir.'/cases/a.json', json_encode(taskEvalCase('a')));
    File::put($this->dir.'/legacy.json', json_encode(['meta' => ['from' => 'legacy'], 'items' => [taskEvalCase('z')]]));

    expect(array_column(TaskEvalSet::load($this->dir.'/cases')->items, 'id'))->toBe(['a', 'b']);

    $set = TaskEvalSet::fromDirectory($this->dir.'/cases', $this->dir.'/legacy.json');

    expect($set->meta)->toBe(['from' => 'legacy'])
        ->and(array_column($set->items, 'id'))->toBe(['z', 'a', 'b']);
});

it('refuses a case whose file is not named after its id, and an id that is twice', function () {
    File::put($this->dir.'/cases/a.json', json_encode(taskEvalCase('other')));

    expect(fn () => TaskEvalSet::fromDirectory($this->dir.'/cases'))
        ->toThrow(InvalidArgumentException::class, 'El caso a.json trae el id «other»');

    File::put($this->dir.'/cases/a.json', json_encode(taskEvalCase('a')));
    File::put($this->dir.'/legacy.json', json_encode(['items' => [taskEvalCase('a')]]));

    expect(fn () => TaskEvalSet::fromDirectory($this->dir.'/cases', $this->dir.'/legacy.json'))
        ->toThrow(InvalidArgumentException::class, 'La tarea «a» está dos veces en el set');
});
