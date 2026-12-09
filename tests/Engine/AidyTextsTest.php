<?php

use SchoolAid\Assistant\Services\Agent\AssistantTurnRunner;
use SchoolAid\Assistant\Services\Exports\AssistantExportPdf;
use SchoolAid\Assistant\Support\AssistantNaming;

/*
| The chat is called «Aidy» to the person who uses it. What the engine says on its own (the messages
| that close a turn, the PDFs' footers, who signs a file) and the translations an app publishes name
| it so. Classes, keys, routes and the role `assistant` of a message keep their names: they are not
| read by anyone in the panel.
*/

/**
 * @return list<array{0: string, 1: string}>  dotted key => text, of every text in a locale's file
 */
function assistantTranslations(string $locale): array
{
    $texts = [];
    $walk = function (array $values, string $prefix) use (&$walk, &$texts): void {
        foreach ($values as $key => $value) {
            is_array($value) ? $walk($value, $prefix.$key.'.') : $texts[] = [$prefix.$key, (string) $value];
        }
    };

    $walk(require dirname(__DIR__, 2)."/resources/lang/{$locale}/assistant.php", '');

    return $texts;
}

it('names Aidy in what the engine says on its own', function (string $text) {
    expect($text)->toContain('Aidy')
        ->not->toMatch('/asistente|assistant/i');
})->with([
    'the key that stopped working' => AssistantTurnRunner::API_KEY_REJECTED_MESSAGE,
    'no key left' => AssistantTurnRunner::KEYS_EXHAUSTED_MESSAGE,
    'the document footer' => AssistantExportPdf::DOCUMENT_FOOTER,
    'the table footer' => AssistantExportPdf::TABLE_FOOTER,
    'who signs a file' => AssistantNaming::DEFAULT_EXPORT_CREATOR,
]);

it('says the expired file is asked again to Aidy', function () {
    $controller = (string) file_get_contents(dirname(__DIR__, 2).'/src/Http/Controllers/Admin/AssistantExportController.php');

    expect($controller)->toContain("'El archivo venció: pídeselo de nuevo a Aidy.'")
        ->not->toContain('al asistente');
});

it('has no text that calls it the assistant', function (string $locale) {
    $old = array_values(array_filter(
        assistantTranslations($locale),
        fn (array $text): bool => preg_match('/asistente|assistant/i', $text[1]) === 1,
    ));

    expect($old)->toBe([]);
})->with(['es', 'en']);

it('names Aidy where the person reads who refuses, waits or failed', function (string $locale, string $key) {
    $texts = array_column(assistantTranslations($locale), 1, 0);

    expect($texts)->toHaveKey($key)
        ->and($texts[$key])->toContain('Aidy');
})->with(['es', 'en'])->with([
    'access.assistant_disabled',
    'access.assistant_permission_denied',
    'access.assistant_budget_exceeded',
    'errors.assistant_turn_in_progress',
    'errors.assistant_api_key_invalid',
    'errors.assistant_attachments_denied',
    'errors.assistant_cited_attachment_rejected_file',
    'validation.feedback_not_an_answer',
]);
