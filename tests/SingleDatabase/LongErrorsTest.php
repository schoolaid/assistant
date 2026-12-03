<?php

use SchoolAid\Assistant\Enums\AssistantApiKeyStatusEnum;
use SchoolAid\Assistant\Models\AssistantApiKey;
use SchoolAid\Assistant\Models\AssistantTenantSetting;
use SchoolAid\Assistant\Services\Settings\AssistantApiKeys;
use SchoolAid\Assistant\Services\Settings\AssistantLinks;

/*
| Anthropic's error is kept on the platform tables in `varchar(500)` columns: `links_last_error` when it
| rejects `web_fetch`, `last_error` when it rejects the key. With MySQL in strict mode a longer value is
| not stored and the mark is lost (a real turn found it with a 659-character answer, SchoolAid, 2026-11-29).
| SQLite does not enforce the width, so these tests measure what is written: at most 500 characters,
| cut by character and not by byte, so a multibyte error stays valid UTF-8. (`Str::limit()` measures
| width: a wide character counts two, so the multibyte error ends shorter, and the old cut passed it.)
*/

const LONG_ERROR_WORKSPACE = '1';

dataset('long Anthropic errors', [
    'a bad tool version (659 characters)' => [
        'Anthropic answered HTTP 400: tools.1: Input tag \'web_fetch_20250910\' found using \'type\' does not match any of the expected tags: '
        .str_repeat("'bash_20250124', 'custom', 'text_editor_20250124', 'web_search_20250305', ", 7),
    ],
    'multibyte (over 600 characters)' => [str_repeat('Anthropic rechazó la petición: niño, acción, 数据 🚫 ', 20)],
]);

/**
 * @param  string  $error  What Anthropic answered, longer than the column.
 */
function expectCutToTheColumn(?string $stored, string $error): void
{
    expect(mb_strlen($error))->toBeGreaterThan(600)
        ->and($stored)->not->toBeNull()
        ->and(mb_strlen($stored))->toBeLessThanOrEqual(500)
        ->and(mb_check_encoding($stored, 'UTF-8'))->toBeTrue()
        ->and($stored)->toStartWith(mb_substr($error, 0, 100))
        ->and($stored)->toEndWith('...');
}

it('keeps the links mark with a long error, cut to the 500 characters of the column', function (string $error) {
    $links = app(AssistantLinks::class);
    $links->setEnabled(LONG_ERROR_WORKSPACE, true);

    $this->workspace()->run(LONG_ERROR_WORKSPACE, fn () => $links->markUnavailable($error));

    $row = AssistantTenantSetting::query()->where('tenant_id', LONG_ERROR_WORKSPACE)->sole();
    expectCutToTheColumn($row->links_last_error, $error);

    expect($row->links_unavailable_at)->not->toBeNull()
        ->and($this->workspace()->run(LONG_ERROR_WORKSPACE, fn (): bool => $links->offered()))->toBeFalse()
        ->and($this->workspace()->run(LONG_ERROR_WORKSPACE, fn (): array => $links->state()))
        ->toMatchArray(['enabled' => true, 'available' => false]);
})->with('long Anthropic errors');

it('marks the key invalid with a long error, cut to the 500 characters of the column', function (string $error) {
    config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
    $key = AssistantApiKey::query()->create([
        'tenant_id' => LONG_ERROR_WORKSPACE,
        'api_key' => 'sk-ant-test-0000',
        'last4' => '0000',
        'status' => AssistantApiKeyStatusEnum::Valid,
        'verified_at' => now(),
    ]);

    app(AssistantApiKeys::class)->markInvalid($key, $error);

    $key->refresh();
    expectCutToTheColumn($key->last_error, $error);

    expect($key->status)->toBe(AssistantApiKeyStatusEnum::Invalid);
})->with('long Anthropic errors');
