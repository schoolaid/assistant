<?php

use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use SchoolAid\Assistant\Contracts\Instructions;
use SchoolAid\Assistant\Contracts\LinkReading;
use SchoolAid\Assistant\Contracts\OutputRequests;
use SchoolAid\Assistant\Contracts\PanelScope;
use SchoolAid\Assistant\Contracts\TurnBudget;
use SchoolAid\Assistant\Contracts\WritePreviews;
use SchoolAid\Assistant\Enums\AssistantTurnStatusEnum;
use SchoolAid\Assistant\Enums\StepOutcomeEnum;
use SchoolAid\Assistant\Models\AssistantConversation;
use SchoolAid\Assistant\Models\AssistantMessage;
use SchoolAid\Assistant\Models\AssistantTenantSetting;
use SchoolAid\Assistant\Models\AssistantTurn;
use SchoolAid\Assistant\Services\Agent\AssistantTurnRunner;
use SchoolAid\Assistant\Services\Agent\WebFetchTool;
use SchoolAid\Assistant\Services\Audience\AudienceContracts;
use SchoolAid\Assistant\Services\Settings\AssistantLinks;
use SchoolAid\Assistant\Services\Tools\ToolBridge;
use SchoolAid\Assistant\Support\AssistantTurnSteps;
use SchoolAid\Assistant\Tests\Fixtures\FakeInstructions;
use SchoolAid\Assistant\Tests\Fixtures\HostServiceProvider;
use SchoolAid\Assistant\Tests\Fixtures\ScriptedTurn;

/*
| Reading the links a person pastes, with Anthropic's `web_fetch` server tool, in a single-database
| app: the switch is a row per workspace on the platform table, off by default; the tool and its
| instructions go in the request only while it is on; what was read is stored and sent back as it
| came; a 400 because the key's organization turned web fetch off is retried without the tool.
| The API is scripted with the block shapes of a real answer (MarketAid, 2026-11-28, example.com).
*/

uses(ScriptedTurn::class);

const LINKS_MIGRATION = '2026_11_28_120000_add_links_to_assistant_tenant_settings.php';

const LINK_COLUMNS = ['links_enabled', 'links_unavailable_at', 'links_last_error'];

beforeEach(function () {
    $this->bindTurnDoubles();
});

function linksMigration(): Migration
{
    return require dirname(__DIR__, 2).'/database/migrations/'.LINKS_MIGRATION;
}

/**
 * The platform settings table as an app that has not run the links migration yet has it.
 */
function settingsBeforeLinks(): void
{
    foreach (LINK_COLUMNS as $column) {
        Schema::table('panel_assistant_tenant_settings', fn (Blueprint $table) => $table->dropColumn($column));
    }
}

function switchLinks(string $workspace, bool $enabled): void
{
    app(AssistantLinks::class)->setEnabled($workspace, $enabled);
}

/**
 * @param  array<string, mixed>  $request
 * @return list<string>
 */
function toolNames(array $request): array
{
    return array_column($request['tools'], 'name');
}

/**
 * What an answer that read https://example.com and cited it brings.
 *
 * @return list<array<string, mixed>>
 */
function readExampleContent(string $id = 'srvtoolu_example'): array
{
    return [
        ['type' => 'server_tool_use', 'id' => $id, 'name' => 'web_fetch', 'input' => ['url' => 'https://example.com']],
        ['type' => 'web_fetch_tool_result', 'tool_use_id' => $id, 'content' => [
            'type' => 'web_fetch_result',
            'url' => 'https://example.com',
            'retrieved_at' => '2026-11-28T18:49:16+00:00',
            'content' => [
                'type' => 'document',
                'source' => ['type' => 'text', 'media_type' => 'text/plain', 'data' => "title: Example Domain\n\nThis domain is for use in documentation examples without needing permission."],
                'title' => 'Example Domain',
                'citations' => ['enabled' => true],
            ],
        ]],
        ['type' => 'text', 'text' => 'La página dice que '],
        ['type' => 'text', 'text' => 'el dominio sirve para ejemplos en documentación', 'citations' => [[
            'type' => 'char_location', 'cited_text' => 'This domain is for use in documentation examples without needing permission.',
            'document_index' => 0, 'document_title' => 'Example Domain', 'start_char_index' => 22, 'end_char_index' => 100,
        ]]],
        ['type' => 'text', 'text' => '.'],
    ];
}

/**
 * The API's 400 when the organization of the key turned web fetch off.
 */
function webFetchDisabled(): Illuminate\Http\Client\Response|GuzzleHttp\Promise\PromiseInterface
{
    return Http::response(['type' => 'error', 'error' => ['type' => 'invalid_request_error', 'message' => 'web fetch is not enabled for this organization']], 400);
}

describe('when it is declared', function () {
    it('declares nothing without a row or with the switch off', function () {
        $this->scriptApi([$this->textResponse('Hola.'), $this->textResponse('Hola.')]);

        $this->step($this->personTurn($this->conversation(), 'Hola'));
        switchLinks(self::WORKSPACE, false);
        $this->step($this->personTurn($this->conversation(), 'Hola'));

        foreach ($this->sentRequests() as $request) {
            expect(toolNames($request))->not->toContain('web_fetch')
                ->and($request['system'][0]['text'])->toBe(FakeInstructions::SYSTEM);
        }

        expect($this->sentRequests())->toHaveCount(2);
    });

    it('declares web_fetch with its limits, and its instructions after the system prompt, with the switch on', function () {
        switchLinks(self::WORKSPACE, true);
        $this->scriptApi([$this->textResponse('Hola.')]);

        $this->step($this->personTurn($this->conversation(), 'Hola'));

        $request = $this->sentRequests()[0];
        $names = toolNames($request);
        $sorted = $names;
        sort($sorted, SORT_STRING);

        expect(collect($request['tools'])->firstWhere('name', 'web_fetch'))->toBe([
            'type' => 'web_fetch_20250910',
            'name' => 'web_fetch',
            'max_uses' => 3,
            'max_content_tokens' => 20000,
            'citations' => ['enabled' => true],
            'url_sources' => ['client_tool_results' => ['type' => 'none'], 'server_tool_results' => ['type' => 'none']],
        ])
            ->and($names)->toBe($sorted)
            ->and($request['system'][0]['text'])->toBe(FakeInstructions::SYSTEM."\n\n".WebFetchTool::INSTRUCTIONS);
    });

    it('takes the tool limits and instructions from the config under the name of the app', function () {
        switchLinks(self::WORKSPACE, true);
        config([
            HostServiceProvider::NAME.'.links.max_uses' => 2,
            HostServiceProvider::NAME.'.tool_descriptions.web_fetch' => 'Lee solo los links de la persona.',
        ]);
        $this->scriptApi([$this->textResponse('Hola.')]);

        $this->step($this->personTurn($this->conversation(), 'Hola'));

        $request = $this->sentRequests()[0];

        expect(collect($request['tools'])->firstWhere('name', 'web_fetch')['max_uses'])->toBe(2)
            ->and($request['system'][0]['text'])->toBe(FakeInstructions::SYSTEM."\n\nLee solo los links de la persona.");
    });

    it('switches each school on its own', function () {
        switchLinks('1', true);

        $offered = fn (string $workspace): bool => $this->workspace()->run($workspace, fn (): bool => app(LinkReading::class)->offered());

        expect($offered('1'))->toBeTrue()
            ->and($offered('2'))->toBeFalse()
            ->and(AssistantTenantSetting::query()->pluck('tenant_id')->all())->toBe(['1']);
    });

    it('merges the engine defaults for links under the name of the app', function () {
        expect(config(HostServiceProvider::NAME.'.links'))->toBe([
            'tool_version' => 'web_fetch_20250910',
            'max_uses' => 3,
            'max_content_tokens' => 20000,
            'citations' => true,
            'retry_after_hours' => 24,
        ]);
    });
});

describe('reading a link', function () {
    it('stores what the model read, joins the cited answer and sends it back as it came', function () {
        switchLinks(self::WORKSPACE, true);
        $read = readExampleContent();
        $this->scriptApi([
            $this->apiResponse($read, 'end_turn', 6, 159),
            $this->textResponse('Era de example.com.'),
        ]);
        $conversation = $this->conversation();
        $first = $this->personTurn($conversation, '¿Qué dice https://example.com?');

        $outcome = $this->step($first);
        $reply = $this->inWorkspace(fn (): AssistantMessage => AssistantMessage::query()->where('turn_id', $first->id)->where('role', 'assistant')->sole());
        $steps = $this->inWorkspace(fn (): array => app(AssistantTurnSteps::class)->for(AssistantTurn::query()->findOrFail($first->id)));
        $this->step($this->personTurn($conversation, '¿De qué dominio era?'));
        $second = $this->sentRequests()[1];

        expect($outcome)->toBe(StepOutcomeEnum::Completed)
            ->and($reply->content)->toEqual($read)
            ->and($reply->display_text)->toBe('La página dice que el dominio sirve para ejemplos en documentación.')
            ->and(array_column($steps, 'status'))->toBe(['done'])
            ->and(array_column($steps, 'tool'))->toBe(['web_fetch'])
            ->and(collect($second['messages'])->firstWhere('role', 'assistant'))->toEqual(['role' => 'assistant', 'content' => $read])
            ->and(toolNames($second))->toContain('web_fetch');
    });

    it('shows a link the API could not open as a failed step', function () {
        switchLinks(self::WORKSPACE, true);
        $this->scriptApi([$this->apiResponse([
            ['type' => 'server_tool_use', 'id' => 'srvtoolu_private', 'name' => 'web_fetch', 'input' => ['url' => 'https://docs.google.com/document/d/privado']],
            ['type' => 'web_fetch_tool_result', 'tool_use_id' => 'srvtoolu_private', 'content' => ['type' => 'web_fetch_tool_result_error', 'error_code' => 'url_not_accessible']],
            ['type' => 'text', 'text' => 'No pude abrir ese link (pide inicio de sesión o no es público). Copia aquí el texto que necesitas.'],
        ])]);
        $turn = $this->personTurn($this->conversation(), 'Resume https://docs.google.com/document/d/privado');

        $this->step($turn);

        $steps = $this->inWorkspace(fn (): array => app(AssistantTurnSteps::class)->for(AssistantTurn::query()->findOrFail($turn->id)));

        expect(array_column($steps, 'status'))->toBe(['error']);
    });

    it('keeps the read blocks in the history once the switch is off', function () {
        switchLinks(self::WORKSPACE, true);
        $read = readExampleContent();
        $this->scriptApi([$this->apiResponse($read), $this->textResponse('Era de example.com.')]);
        $conversation = $this->conversation();
        $this->step($this->personTurn($conversation, '¿Qué dice https://example.com?'));
        switchLinks(self::WORKSPACE, false);

        $this->step($this->personTurn($conversation, '¿De qué dominio era?'));
        $second = $this->sentRequests()[1];

        expect(toolNames($second))->not->toContain('web_fetch')
            ->and(collect($second['messages'])->firstWhere('role', 'assistant'))->toEqual(['role' => 'assistant', 'content' => $read]);
    });
});

describe('when the organization of the key turned web fetch off', function () {
    it('retries the call without web_fetch, finishes the turn and stops offering it in that school only', function () {
        Exceptions::fake();
        switchLinks('1', true);
        switchLinks('2', true);
        $this->scriptApi([
            fn () => webFetchDisabled(),
            $this->textResponse('No puedo abrir links aquí.'),
            $this->textResponse('Hola.'),
        ]);
        $conversation = $this->conversation();
        $turn = $this->personTurn($conversation, '¿Qué dice https://example.com?');

        $outcome = $this->step($turn);
        $this->step($this->personTurn($conversation, '¿Y ahora?'));

        [$rejected, $retried, $next] = $this->sentRequests();
        $row = AssistantTenantSetting::query()->where('tenant_id', '1')->sole();

        Exceptions::assertNothingReported();

        expect($outcome)->toBe(StepOutcomeEnum::Completed)
            ->and($this->inWorkspace(fn () => AssistantTurn::query()->findOrFail($turn->id)->status))->toBe(AssistantTurnStatusEnum::Completed)
            ->and(toolNames($rejected))->toContain('web_fetch')
            ->and(toolNames($retried))->not->toContain('web_fetch')
            ->and($retried['system'][0]['text'])->toBe(FakeInstructions::SYSTEM)
            ->and(toolNames($next))->not->toContain('web_fetch')
            ->and($row->links_enabled)->toBeTrue()
            ->and($row->links_unavailable_at)->not->toBeNull()
            ->and($row->links_last_error)->toContain('web fetch is not enabled')
            ->and($this->workspace()->run('2', fn (): bool => app(LinkReading::class)->offered()))->toBeTrue();
    });

    it('takes the read blocks and their citations out of the history only for the retry', function () {
        switchLinks(self::WORKSPACE, true);
        $read = readExampleContent();
        $this->scriptApi([
            $this->apiResponse($read),
            fn () => webFetchDisabled(),
            $this->textResponse('Era de example.com.'),
        ]);
        $conversation = $this->conversation();
        $this->step($this->personTurn($conversation, '¿Qué dice https://example.com?'));

        $this->step($this->personTurn($conversation, '¿De qué dominio era?'));
        [, $rejected, $retried] = $this->sentRequests();

        expect(collect($rejected['messages'])->firstWhere('role', 'assistant')['content'])->toEqual($read)
            ->and(collect($retried['messages'])->firstWhere('role', 'assistant')['content'])->toEqual([
                ['type' => 'text', 'text' => 'La página dice que '],
                ['type' => 'text', 'text' => 'el dominio sirve para ejemplos en documentación'],
                ['type' => 'text', 'text' => '.'],
            ]);
    });

    it('tries again after retry_after_hours, or as soon as the switch is turned on again', function () {
        $links = app(AssistantLinks::class);
        switchLinks(self::WORKSPACE, true);

        $this->inWorkspace(fn () => $links->markUnavailable('web fetch is not enabled'));
        expect($this->inWorkspace(fn (): bool => $links->offered()))->toBeFalse();

        $this->travel(25)->hours();
        expect($this->inWorkspace(fn (): bool => $links->offered()))->toBeTrue();

        $this->inWorkspace(fn () => $links->markUnavailable('web fetch is not enabled'));
        switchLinks(self::WORKSPACE, true);
        expect($this->inWorkspace(fn (): bool => $links->offered()))->toBeTrue();
    });
});

describe('the app', function () {
    it('cannot build the runner without a LinkReading', function () {
        $this->app->offsetUnset(LinkReading::class);

        expect(fn () => app(AssistantTurnRunner::class))->toThrow(BindingResolutionException::class);
    });

    it('cannot build the runner for an audience of its own that brings no links reading', function () {
        $audiences = app(AudienceContracts::class);
        $conversation = (new AssistantConversation())->forceFill(['audience' => 'customer']);
        $overrides = [
            'tools' => app(ToolBridge::class),
            'scope' => app(PanelScope::class),
            'instructions' => app(Instructions::class),
            'previews' => app(WritePreviews::class),
            'exports' => app(OutputRequests::class),
            'budget' => app(TurnBudget::class),
        ];

        $audiences->register('customer', fn (): array => $overrides);
        expect(fn () => $audiences->make(AssistantTurnRunner::class, $conversation))->toThrow(LogicException::class, '«links»');

        $audiences->register('customer', fn (): array => [...$overrides, 'links' => new class implements LinkReading
        {
            public function offered(): bool
            {
                return false;
            }

            public function rejected(string $error): void
            {
            }
        }]);
        expect($audiences->make(AssistantTurnRunner::class, $conversation))->toBeInstanceOf(AssistantTurnRunner::class);
    });

    it('keeps answering, without links, before the migration adds the columns', function () {
        settingsBeforeLinks();
        AssistantTenantSetting::query()->create(['tenant_id' => self::WORKSPACE, 'own_key_allowed' => true]);
        $this->scriptApi([$this->textResponse('Hola.')]);

        $outcome = $this->step($this->personTurn($this->conversation(), '¿Qué dice https://example.com?'));

        expect($outcome)->toBe(StepOutcomeEnum::Completed)
            ->and(toolNames($this->sentRequests()[0]))->not->toContain('web_fetch')
            ->and($this->inWorkspace(fn (): array => app(AssistantLinks::class)->state()))
            ->toBe(['enabled' => false, 'available' => false, 'unavailable_at' => null, 'last_error' => null]);
    });
});

describe('the migration', function () {
    it('adds the link columns to the settings of an app that already migrated, switched off', function () {
        settingsBeforeLinks();
        DB::table('panel_assistant_tenant_settings')->insert(['tenant_id' => '1', 'own_key_allowed' => true, 'created_at' => now(), 'updated_at' => now()]);

        linksMigration()->up();

        $row = DB::table('panel_assistant_tenant_settings')->sole();

        foreach (LINK_COLUMNS as $column) {
            expect(Schema::hasColumn('panel_assistant_tenant_settings', $column))->toBeTrue($column);
        }

        expect((bool) $row->own_key_allowed)->toBeTrue()
            ->and((bool) $row->links_enabled)->toBeFalse()
            ->and($row->links_unavailable_at)->toBeNull()
            ->and($row->links_last_error)->toBeNull();
    });

    it('finishes a run that stopped after the first column', function () {
        settingsBeforeLinks();
        Schema::table('panel_assistant_tenant_settings', fn (Blueprint $table) => $table->boolean('links_enabled')->default(false));

        linksMigration()->up();

        foreach (LINK_COLUMNS as $column) {
            expect(Schema::hasColumn('panel_assistant_tenant_settings', $column))->toBeTrue($column);
        }
    });

    it('changes nothing in the schema when it runs again', function () {
        DB::flushQueryLog();
        DB::enableQueryLog();

        linksMigration()->up();

        $changes = collect(DB::getQueryLog())->pluck('query')
            ->filter(fn (string $query): bool => preg_match('/^\s*(alter|create|drop|insert)\b/i', $query) === 1);

        expect($changes->values()->all())->toBe([]);
    });

    it('undoes itself and keeps the rows', function () {
        DB::table('panel_assistant_tenant_settings')->insert(['tenant_id' => '1', 'own_key_allowed' => true, 'links_enabled' => true, 'created_at' => now(), 'updated_at' => now()]);

        linksMigration()->down();

        foreach (LINK_COLUMNS as $column) {
            expect(Schema::hasColumn('panel_assistant_tenant_settings', $column))->toBeFalse($column);
        }

        expect((bool) DB::table('panel_assistant_tenant_settings')->value('own_key_allowed'))->toBeTrue();
    });
});
