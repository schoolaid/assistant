<?php

use SchoolAid\Assistant\Enums\AssistantApiKeyStatusEnum;
use SchoolAid\Assistant\Models\AssistantApiKey;
use SchoolAid\Assistant\Services\Settings\AssistantApiKeys;
use SchoolAid\Assistant\Services\Settings\AssistantSettingsRejected;

/*
| The platform gives back an exhausted key before its date (for example, after raising its limit in
| Anthropic's console): AssistantApiKeys::reactivateGeneral() clears `exhausted_until` and the error
| the mark left, in the same position. A key Anthropic rejected cannot come back; a workspace's own
| key is not the platform's.
*/

beforeEach(function () {
    config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
});

function reactivationKey(?string $tenantId, AssistantApiKeyStatusEnum $status, ?int $position, bool $exhausted): AssistantApiKey
{
    return AssistantApiKey::query()->create([
        'tenant_id' => $tenantId,
        'position' => $position,
        'api_key' => 'sk-ant-'.str_repeat((string) ($position ?? 9), 8),
        'last4' => str_repeat((string) ($position ?? 9), 4),
        'status' => $status,
        'exhausted_until' => $exhausted ? now()->addDays(10) : null,
        'last_error' => $exhausted ? 'usage limit' : null,
    ]);
}

it('gives back an exhausted platform key in its position', function () {
    reactivationKey(null, AssistantApiKeyStatusEnum::Valid, 1, false);
    $exhausted = reactivationKey(null, AssistantApiKeyStatusEnum::Valid, 2, true);

    expect(app(AssistantApiKeys::class)->reactivateGeneral($exhausted->id, 'staff:5'))->toBeTrue();

    $exhausted->refresh();

    expect($exhausted->exhausted_until)->toBeNull()
        ->and($exhausted->last_error)->toBeNull()
        ->and($exhausted->position)->toBe(2)
        ->and($exhausted->updated_by)->toBe('staff:5');
});

it('leaves a key that is not exhausted as it is', function () {
    $key = reactivationKey(null, AssistantApiKeyStatusEnum::Valid, 1, false);
    $updatedAt = $key->updated_at;

    $this->travel(5)->minutes();

    expect(app(AssistantApiKeys::class)->reactivateGeneral($key->id, 'staff:5'))->toBeTrue()
        ->and($key->refresh()->updated_at->equalTo($updatedAt))->toBeTrue()
        ->and($key->updated_by)->toBeNull();
});

it('refuses a key Anthropic rejected', function () {
    $invalid = reactivationKey(null, AssistantApiKeyStatusEnum::Invalid, 1, true);

    expect(fn () => app(AssistantApiKeys::class)->reactivateGeneral($invalid->id, 'staff:5'))
        ->toThrow(AssistantSettingsRejected::class);

    expect($invalid->refresh()->exhausted_until)->not->toBeNull();
});

it('says false for a workspace\'s own key or an id that does not exist', function () {
    $own = reactivationKey('1', AssistantApiKeyStatusEnum::Valid, null, true);

    expect(app(AssistantApiKeys::class)->reactivateGeneral($own->id, 'staff:5'))->toBeFalse()
        ->and(app(AssistantApiKeys::class)->reactivateGeneral(999, 'staff:5'))->toBeFalse()
        ->and($own->refresh()->exhausted_until)->not->toBeNull();
});

/*
| A platform key that is already on the list, in any state, is refused before Anthropic is asked
| (MarketAid's `llaves-asistente-repetida`). Its text, `settings.assistant_api_key_duplicate` with
| `:last4`, comes from the app's published translations.
*/

it('refuses a platform key that is already on the list, without asking Anthropic', function () {
    \Illuminate\Support\Facades\Http::fake();
    $existing = reactivationKey(null, AssistantApiKeyStatusEnum::Invalid, 1, false);

    try {
        app(AssistantApiKeys::class)->add('  '.$existing->api_key.' ', 'staff:5');
        $this->fail('The repeated key was saved.');
    } catch (AssistantSettingsRejected $rejected) {
        expect($rejected->errorCode)->toBe(AssistantSettingsRejected::API_KEY_DUPLICATE)
            ->and($rejected->httpStatus)->toBe(422)
            ->and(array_keys($rejected->errors))->toBe(['api_key']);
    }

    \Illuminate\Support\Facades\Http::assertNothingSent();
    expect(AssistantApiKey::query()->whereNull('tenant_id')->count())->toBe(1);
});
