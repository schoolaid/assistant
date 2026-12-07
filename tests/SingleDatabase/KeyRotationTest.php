<?php

use Illuminate\Http\Client\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use SchoolAid\Assistant\Enums\AssistantApiKeyStatusEnum;
use SchoolAid\Assistant\Enums\AssistantTurnStatusEnum;
use SchoolAid\Assistant\Http\AssistantRoutes;
use SchoolAid\Assistant\Models\AssistantApiKey;
use SchoolAid\Assistant\Models\AssistantConversation;
use SchoolAid\Assistant\Models\AssistantTurn;
use SchoolAid\Assistant\Services\Settings\AssistantSettings;
use SchoolAid\Assistant\Tests\Fixtures\FakeUser;
use SchoolAid\Assistant\Tests\Fixtures\ScriptedTurn;

/*
| The platform's keys in order, with rotation: when Anthropic says a key reached its spend limit, the
| engine marks it `exhausted_until` and goes on with the next one (the next platform key, then
| `ANTHROPIC_API_KEY`). The engine writes two columns the sync does not bring, `position` and
| `exhausted_until`, on the platform's `api_keys` table: the package's own migration adds them.
*/

uses(ScriptedTurn::class);

const ROTATION_MIGRATION = '2026_12_05_100000_add_rotation_to_assistant_api_keys.php';

beforeEach(function () {
    config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
});

function rotationMigration(): object
{
    return require dirname(__DIR__, 2).'/database/migrations/'.ROTATION_MIGRATION;
}

it('adds position and exhausted_until to the platform keys, puts the existing platform key first, and runs again without changes', function () {
    rotationMigration()->down();

    expect(Schema::hasColumns('panel_assistant_api_keys', ['position']))->toBeFalse()
        ->and(Schema::hasColumns('panel_assistant_api_keys', ['exhausted_until']))->toBeFalse();

    $row = ['api_key' => 'encrypted', 'last4' => '0000', 'status' => 'valid', 'created_at' => now(), 'updated_at' => now()];
    DB::table('panel_assistant_api_keys')->insert([['tenant_id' => null, ...$row], ['tenant_id' => '1', ...$row]]);

    rotationMigration()->up();
    rotationMigration()->up();

    expect(DB::table('panel_assistant_api_keys')->orderBy('id')->pluck('position')->all())->toBe([1, null])
        ->and(DB::table('panel_assistant_api_keys')->whereNotNull('exhausted_until')->count())->toBe(0);

    rotationMigration()->down();
    rotationMigration()->down();

    expect(Schema::hasColumn('panel_assistant_api_keys', 'position'))->toBeFalse();
});

it('marks the platform key that reached its spend limit and answers the turn with the next key', function () {
    Queue::fake();
    $this->bindTurnDoubles();
    FakeUser::createTable();
    Route::middleware(SubstituteBindings::class)->prefix('api')
        ->group(fn () => AssistantRoutes::panel('panel-assistant', 'api.panel-assistant.'));
    Route::getRoutes()->refreshNameLookups();
    Gate::before(fn (): bool => true);
    $person = FakeUser::query()->create(['name' => 'Ana']);
    $this->actingAs($person);

    $general = AssistantApiKey::query()->create([
        'tenant_id' => null,
        'position' => 1,
        'api_key' => 'sk-ant-general-1111',
        'last4' => '1111',
        'status' => AssistantApiKeyStatusEnum::Valid,
    ]);
    $conversation = $this->inWorkspace(fn (): AssistantConversation => AssistantConversation::factory()->create(['user_id' => $person->getKey()]));
    $this->workspace()->run('1', fn () => $this->postJson("/api/panel-assistant/conversations/{$conversation->id}/messages", ['content' => 'Hola']))
        ->assertAccepted();
    $turn = $this->inWorkspace(fn (): AssistantTurn => AssistantTurn::query()->where('conversation_id', $conversation->id)->sole());

    $this->scriptApi([
        fn () => Http::response(['type' => 'error', 'error' => [
            'type' => 'invalid_request_error',
            'message' => 'You have reached your specified API usage limits. You will regain access on 2099-01-01 at 00:00 UTC.',
        ]], 400),
        $this->textResponse('Hola, Ana.'),
    ]);
    $this->step($turn);

    $keys = collect(Http::recorded())
        ->map(fn (array $pair): Request => $pair[0])
        ->filter(fn (Request $request): bool => str_ends_with($request->url(), '/v1/messages'))
        ->map(fn (Request $request): string => $request->header('x-api-key')[0])
        ->values()->all();

    expect($keys)->toBe(['sk-ant-general-1111', 'sk-test'])
        ->and($this->inWorkspace(fn () => AssistantTurn::query()->findOrFail($turn->id)->status))->toBe(AssistantTurnStatusEnum::Completed)
        ->and($general->fresh()->exhausted_until?->toIso8601String())->toBe('2099-01-01T00:00:00+00:00')
        ->and($general->fresh()->status)->toBe(AssistantApiKeyStatusEnum::Valid)
        ->and(app(AssistantSettings::class)->generalKeys()->pluck('id')->all())->toBe([$general->id]);
});

it('sorts last a platform key that an older version saved after the migration, without a position', function () {
    $this->bindTurnDoubles();
    $first = AssistantApiKey::query()->create(['tenant_id' => null, 'position' => 1, 'api_key' => 'sk-ant-first-1111', 'last4' => '1111', 'status' => AssistantApiKeyStatusEnum::Valid]);
    // What 0.5.x writes on the migrated table: it does not know `position`.
    $older = DB::table('panel_assistant_api_keys')->insertGetId([
        'tenant_id' => null, 'api_key' => encrypt('sk-ant-older-2222', false), 'last4' => '2222', 'status' => 'valid',
        'created_at' => now()->subDay(), 'updated_at' => now()->subDay(),
    ]);
    $second = AssistantApiKey::query()->create(['tenant_id' => null, 'position' => 2, 'api_key' => 'sk-ant-second-3333', 'last4' => '3333', 'status' => AssistantApiKeyStatusEnum::Valid]);

    expect(app(AssistantSettings::class)->generalKeys()->pluck('id')->all())->toBe([$first->id, $second->id, $older])
        ->and(app(AssistantSettings::class)->generalKeys()->last()->api_key)->toBe('sk-ant-older-2222');
});
