<?php

use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use SchoolAid\Assistant\Contracts\AttachmentGate;
use SchoolAid\Assistant\Contracts\PlatformGrant;
use SchoolAid\Assistant\Enums\AssistantAttachmentStatusEnum;
use SchoolAid\Assistant\Enums\AssistantTurnStatusEnum;
use SchoolAid\Assistant\Jobs\RunAssistantStep;
use SchoolAid\Assistant\Http\AssistantRoutes;
use SchoolAid\Assistant\Models\AssistantAttachment;
use SchoolAid\Assistant\Models\AssistantConversation;
use SchoolAid\Assistant\Models\AssistantGlobalSetting;
use SchoolAid\Assistant\Models\AssistantMessage;
use SchoolAid\Assistant\Models\AssistantTenantSetting;
use SchoolAid\Assistant\Models\AssistantTurn;
use SchoolAid\Assistant\Models\Scopes\WorkspaceScope;
use SchoolAid\Assistant\Services\AssistantMessageSender;
use SchoolAid\Assistant\Services\Agent\AssistantTurnRunner;
use SchoolAid\Assistant\Services\Attachments\AssistantAttachmentAccess;
use SchoolAid\Assistant\Services\Attachments\AssistantAttachmentUploader;
use SchoolAid\Assistant\Services\Settings\AssistantGlobalSettings;
use SchoolAid\Assistant\Services\Settings\AssistantSettingsUpdater;
use SchoolAid\Assistant\Support\ConversationLimit;
use SchoolAid\Assistant\Support\DenyAllAttachmentGate;
use SchoolAid\Assistant\Tests\Fixtures\AppAttachmentGate;
use SchoolAid\Assistant\Tests\Fixtures\FakeUser;
use SchoolAid\Assistant\Tests\Fixtures\HostServiceProvider;
use SchoolAid\Assistant\Tests\Fixtures\ScriptedTurn;

/*
| Files and images a person attaches in the chat, in a single-database app with another name for
| the assistant: off by default (the global switch, the workspace's switch and the app's
| `AttachmentGate`, which the package binds to one that denies everything), stored once on the
| private disk with the workspace where they were uploaded, sent by reference and expanded into the
| real block in every step. MarketAid's suites cover the engine's checks (types, sizes, tokens, the
| 400); these cover what the package and an app that installs it own.
*/

uses(ScriptedTurn::class);

const ATTACHMENTS_MIGRATION = '2026_11_28_130100_add_attachments_enabled_to_assistant_tenant_settings.php';

const GLOBAL_SETTINGS_MIGRATION = '2026_11_29_100000_create_assistant_global_settings_table.php';

beforeEach(function () {
    Queue::fake();
    Storage::fake('s3');
    $this->bindTurnDoubles();
    FakeUser::createTable();

    Route::middleware(SubstituteBindings::class)->prefix('api')
        ->group(fn () => AssistantRoutes::panel('panel-assistant', 'api.panel-assistant.'));
    Route::getRoutes()->refreshNameLookups();

    // The app's policy: every conversation the person can reach is theirs.
    Gate::before(fn (): bool => true);

    $this->person = FakeUser::query()->create(['name' => 'Ana']);
    $this->actingAs($this->person);

    foreach (['1', '2'] as $workspace) {
        $this->workspace()->run($workspace, fn () => RateLimiter::clear(AssistantAttachmentUploader::rateLimiterKey($this->person)));
    }

    Http::fake(['api.anthropic.com/v1/messages/count_tokens' => Http::response(['input_tokens' => 1500])]);
});

/**
 * The app's gate (the person has the permission) and every switch on: the env's default and the
 * workspace's.
 */
function attachmentsOnFor(FakeUser $person, string ...$workspaces): AppAttachmentGate
{
    $gate = new AppAttachmentGate;
    $gate->permitted = [(int) $person->getKey()];
    app()->instance(AttachmentGate::class, $gate);

    config([HostServiceProvider::NAME.'.attachments.enabled' => true]);
    app(AssistantGlobalSettings::class)->forget();

    foreach ($workspaces as $workspace) {
        AssistantTenantSetting::query()->updateOrCreate(['tenant_id' => $workspace], ['attachments_enabled' => true]);
    }

    return $gate;
}

function uploadIn(string $workspace, string $name, string $bytes): TestResponse
{
    return test()->workspace()->run($workspace, fn (): TestResponse => test()->post(
        '/api/panel-assistant/attachments',
        ['file' => UploadedFile::fake()->createWithContent($name, $bytes)],
        ['Accept' => 'application/json'],
    ));
}

/**
 * What `GET {prefix}/suggestions` answers under `attachments` for the person, in a workspace.
 *
 * @return array<string, mixed>
 */
function panelStateIn(string $workspace): array
{
    return test()->workspace()->run($workspace, fn (): array => app(AssistantAttachmentAccess::class)->panelState(test()->person));
}

function inSchool(string $workspace, string $method, string $uri, array $body = []): TestResponse
{
    return test()->workspace()->run($workspace, fn (): TestResponse => test()->json($method, $uri, $body));
}

/**
 * A PDF of `$pages` blank pages that the engine's page counter reads.
 */
function tinyPdf(int $pages = 2): string
{
    $kids = implode(' ', array_map(fn (int $index): string => (3 + $index).' 0 R', range(0, $pages - 1)));
    $body = "%PDF-1.7\n%\xE2\xE3\xCF\xD3\n1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n";
    $body .= "2 0 obj\n<< /Type /Pages /Kids [{$kids}] /Count {$pages} >>\nendobj\n";

    foreach (range(0, $pages - 1) as $index) {
        $body .= (3 + $index)." 0 obj\n<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] >>\nendobj\n";
    }

    return $body."xref\n0 1\n0000000000 65535 f \ntrailer\n<< /Size ".(3 + $pages)." /Root 1 0 R >>\nstartxref\n".strlen($body)."\n%%EOF\n";
}

function tinyPng(): string
{
    $image = imagecreatetruecolor(40, 30);
    imagefill($image, 0, 0, imagecolorallocate($image, 0, 128, 0));
    ob_start();
    imagepng($image);

    return (string) ob_get_clean();
}

/**
 * A query error with the SQLSTATE of a missing table on MySQL, as the engine sees it between the
 * deploy and the migration.
 */
function missingTableOnMysql(string $table): QueryException
{
    $previous = new PDOException("SQLSTATE[42S02]: Base table or view not found: 1146 Table 'schoolaid.{$table}' doesn't exist");
    (new ReflectionProperty(Exception::class, 'code'))->setValue($previous, '42S02');

    return new QueryException('testing', "select * from `{$table}`", [], $previous);
}

describe('what the package installs', function () {
    it('merges the attachment defaults under the name of the app, off', function () {
        expect(config('panel_assistant.attachments.enabled'))->toBeFalse()
            ->and(config('panel_assistant.attachments.disk'))->toBe('s3')
            ->and(config('panel_assistant.attachments.memory_limit'))->toBe('384M')
            ->and(config('panel_assistant.attachments.profiles.standard.max_bytes'))->toBe(10 * 1024 * 1024)
            ->and(config('panel_assistant.attachments.profiles.standard.max_tokens_per_message'))->toBe(90000)
            ->and(config('panel_assistant.attachments.profiles.standard.max_request_bytes_per_message'))->toBe(20 * 1024 * 1024)
            ->and(config('panel_assistant.attachments.profiles.extended.max_conversation_input_tokens'))->toBe(400000)
            ->and(config('panel_assistant.attachments.profiles.extended.max_conversation_request_bytes'))->toBe(64 * 1024 * 1024)
            ->and(array_keys(config('panel_assistant.attachments.types')))->toBe(['image', 'pdf', 'docx', 'sheet', 'text']);
    });

    it('binds an AttachmentGate that denies everything, and reads the global settings once per scope', function () {
        $settings = app(AssistantGlobalSettings::class);

        expect(app(AttachmentGate::class))->toBeInstanceOf(DenyAllAttachmentGate::class)
            ->and(app(DenyAllAttachmentGate::class)->platformStaffIds([1, 2, 3]))->toBe([])
            ->and(app(AssistantGlobalSettings::class))->toBe($settings);

        app()->forgetScopedInstances();

        expect(app(AssistantGlobalSettings::class))->not->toBe($settings);
    });

    it('builds the runner, the sender and the conversation limit with what the package binds', function () {
        expect(app(AssistantTurnRunner::class))->toBeInstanceOf(AssistantTurnRunner::class)
            ->and(app(AssistantMessageSender::class))->toBeInstanceOf(AssistantMessageSender::class)
            ->and(app(ConversationLimit::class))->toBeInstanceOf(ConversationLimit::class);
    });

    it('keeps attachments off with the default gate, even with every switch on', function () {
        config([HostServiceProvider::NAME.'.attachments.enabled' => true]);
        AssistantTenantSetting::query()->create(['tenant_id' => '1', 'attachments_enabled' => true]);

        expect(panelStateIn('1'))->toBe(['can_attach' => false, 'reason' => 'permission_denied']);

        uploadIn('1', 'notas.txt', "Hola\n")
            ->assertForbidden()
            ->assertJsonPath('code', 'assistant_attachments_denied');

        expect(AssistantAttachment::query()->withoutGlobalScope(WorkspaceScope::class)->count())->toBe(0);
        Http::assertNothingSent();
    });
});

describe('the global switch', function () {
    it('follows the env until the platform saves it, then the saved row, both ways', function () {
        $settings = app(AssistantGlobalSettings::class);

        expect($settings->attachmentsEnabled())->toBeFalse()
            ->and($settings->attachmentsState())->toMatchArray(['enabled' => false, 'source' => 'env', 'env_enabled' => false, 'updated_by' => null]);

        $settings->setAttachmentsEnabled(true, 'said@example.com');

        expect($settings->attachmentsEnabled())->toBeTrue()
            ->and($settings->attachmentsState())->toMatchArray(['enabled' => true, 'source' => 'central', 'env_enabled' => false, 'updated_by' => 'said@example.com'])
            ->and(DB::table('panel_assistant_global_settings')->count())->toBe(1);

        config([HostServiceProvider::NAME.'.attachments.enabled' => true]);
        $settings->setAttachmentsEnabled(false, 'said@example.com');

        expect($settings->attachmentsEnabled())->toBeFalse()
            ->and(DB::table('panel_assistant_global_settings')->count())->toBe(1);
    });

    it('sees a switch saved by another process at its next request or job, not within the current one', function () {
        $settings = app(AssistantGlobalSettings::class);
        expect($settings->attachmentsEnabled())->toBeFalse();

        AssistantGlobalSetting::query()->create(['key' => AssistantGlobalSettings::ATTACHMENTS_ENABLED, 'value' => true]);

        expect(app(AssistantGlobalSettings::class)->attachmentsEnabled())->toBeFalse();

        app()->forgetScopedInstances();

        expect(app(AssistantGlobalSettings::class)->attachmentsEnabled())->toBeTrue();
    });

    it('reads the env before the migration creates its table, on MySQL, and the chat keeps answering', function () {
        $conversation = $this->inWorkspace(fn (): AssistantConversation => AssistantConversation::factory()->create(['user_id' => $this->person->getKey()]));
        DB::connection()->beforeExecuting(function (string $query): void {
            if (str_contains($query, 'panel_assistant_global_settings')) {
                throw missingTableOnMysql('panel_assistant_global_settings');
            }
        });

        expect(app(AssistantGlobalSettings::class)->attachmentsEnabled())->toBeFalse()
            ->and(panelStateIn('1'))->toBe(['can_attach' => false, 'reason' => 'disabled']);

        config([HostServiceProvider::NAME.'.attachments.enabled' => true]);
        app()->forgetScopedInstances();

        expect(app(AssistantGlobalSettings::class)->attachmentsState())->toMatchArray(['enabled' => true, 'source' => 'env']);

        inSchool('1', 'POST', "/api/panel-assistant/conversations/{$conversation->id}/messages", ['content' => 'Hola'])->assertAccepted();
        $turn = $this->inWorkspace(fn (): AssistantTurn => AssistantTurn::query()->where('conversation_id', $conversation->id)->sole());
        $this->scriptApi([$this->textResponse('Hola, Ana.')]);

        $this->inWorkspace(fn () => app()->call([new RunAssistantStep($turn->id), 'handle']));

        expect($this->inWorkspace(fn () => AssistantTurn::query()->findOrFail($turn->id)->status))->toBe(AssistantTurnStatusEnum::Completed)
            ->and($this->sentRequests())->toHaveCount(1);
    });

    it('throws on SQLite without its table: an app whose tests run on SQLite creates it in its test schema', function () {
        Schema::drop('panel_assistant_global_settings');

        expect(fn () => app(AssistantGlobalSettings::class)->attachmentsEnabled())->toThrow(QueryException::class);
    });

    it('stops the files a conversation already sent from reaching the model when it is switched off', function () {
        attachmentsOnFor($this->person, '1');
        $conversation = $this->inWorkspace(fn (): AssistantConversation => AssistantConversation::factory()->create(['user_id' => $this->person->getKey()]));
        $id = uploadIn('1', 'notas.txt', "Las notas del consejo.\n")->assertCreated()->json('data.id');
        inSchool('1', 'POST', "/api/panel-assistant/conversations/{$conversation->id}/messages", ['content' => 'Léelo', 'attachments' => [$id]])->assertAccepted();
        $turn = $this->inWorkspace(fn (): AssistantTurn => AssistantTurn::query()->where('conversation_id', $conversation->id)->sole());

        app(AssistantGlobalSettings::class)->setAttachmentsEnabled(false, 'said@example.com');
        app()->forgetScopedInstances();
        $this->scriptApi([$this->textResponse('No lo tengo.')]);
        $this->step($turn);

        $sent = json_encode($this->sentRequests()[0], JSON_UNESCAPED_UNICODE);

        expect($sent)->not->toContain('Las notas del consejo.')
            ->and($sent)->toContain('notas.txt')
            ->and($sent)->not->toContain('attachment_ref');
    });
});

describe('in a single database', function () {
    it('stores an upload with the workspace where it was made, on the private disk, and counts its tokens', function () {
        attachmentsOnFor($this->person, '1');
        $pdf = tinyPdf(3);

        $response = uploadIn('1', 'Acta 2026.pdf', $pdf)
            ->assertCreated()
            ->assertJsonPath('data.kind', 'pdf')
            ->assertJsonPath('data.pages', 3)
            ->assertJsonPath('data.tokens', 1500)
            ->assertJsonPath('data.status', 'ready');

        $attachment = AssistantAttachment::query()->withoutGlobalScope(WorkspaceScope::class)->findOrFail($response->json('data.id'));

        expect($attachment->getAttribute('school_id'))->toBe('1')
            ->and($attachment->user_id)->toBe($this->person->getKey())
            ->and($attachment->path)->toStartWith('assistant-attachments/1/')
            ->and($attachment->request_bytes)->toBeGreaterThan(strlen($pdf))
            ->and($response->json('data.download_url'))->toBe("/api/panel-assistant/attachments/{$attachment->id}/download");

        expect(Storage::disk('s3')->get($attachment->path))->toBe($pdf);
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/messages/count_tokens')
            && $request['model'] === 'claude-sonnet-5-5');
    });

    it('keeps an upload inside its workspace: another one neither downloads, deletes nor sends it', function () {
        attachmentsOnFor($this->person, '1', '2');
        $id = uploadIn('1', 'notas.txt', "Hola\n")->assertCreated()->json('data.id');
        $theirs = $this->workspace()->run('2', fn (): AssistantConversation => AssistantConversation::factory()->create(['user_id' => $this->person->getKey()]));

        inSchool('2', 'GET', "/api/panel-assistant/attachments/{$id}/download")->assertNotFound();
        inSchool('2', 'DELETE', "/api/panel-assistant/attachments/{$id}")->assertNotFound();
        inSchool('2', 'POST', "/api/panel-assistant/conversations/{$theirs->id}/messages", ['content' => 'Léelo', 'attachments' => [$id]])
            ->assertStatus(422)
            ->assertJsonPath('code', 'assistant_attachment_not_available')
            ->assertJsonPath('attachments', [$id]);

        inSchool('1', 'GET', "/api/panel-assistant/attachments/{$id}/download")->assertOk();
        inSchool('1', 'DELETE', "/api/panel-assistant/attachments/{$id}")->assertNoContent();

        expect(AssistantAttachment::query()->withoutGlobalScope(WorkspaceScope::class)->count())->toBe(0);
    });

    it('sends a file by reference, lists it with the history and gives the model the real block in the step', function () {
        attachmentsOnFor($this->person, '1');
        $conversation = $this->inWorkspace(fn (): AssistantConversation => AssistantConversation::factory()->create(['user_id' => $this->person->getKey()]));
        $pdf = tinyPdf(2);
        $id = uploadIn('1', 'Acta.pdf', $pdf)->assertCreated()->json('data.id');

        inSchool('1', 'POST', "/api/panel-assistant/conversations/{$conversation->id}/messages", ['attachments' => [$id]])->assertAccepted();

        $message = $this->inWorkspace(fn (): AssistantMessage => AssistantMessage::query()->where('conversation_id', $conversation->id)->where('role', 'user')->sole());
        $types = array_column($message->content, 'type');

        expect($types)->toContain('attachment_ref')
            ->and(json_encode($message->content))->not->toContain(base64_encode($pdf))
            ->and($message->payload['attachments'])->toBe([$id])
            ->and($message->getAttribute('school_id'))->toBe('1');

        inSchool('1', 'GET', "/api/panel-assistant/conversations/{$conversation->id}/messages")
            ->assertOk()
            ->assertJsonPath('data.0.attachments.0.id', $id)
            ->assertJsonPath('data.0.attachments.0.filename', 'Acta.pdf')
            ->assertJsonPath('data.0.attachments.0.status', 'ready');

        $turn = $this->inWorkspace(fn (): AssistantTurn => AssistantTurn::query()->where('conversation_id', $conversation->id)->sole());
        $this->scriptApi([$this->textResponse('Son dos páginas en blanco.')]);
        $this->step($turn);

        $blocks = collect($this->sentRequests()[0]['messages'][0]['content']);
        $document = $blocks->firstWhere('type', 'document');

        expect($blocks->pluck('type')->all())->not->toContain('attachment_ref')
            ->and($document['source'])->toBe(['type' => 'base64', 'media_type' => 'application/pdf', 'data' => base64_encode($pdf)])
            ->and($document['title'])->toBe('Acta.pdf')
            ->and($this->inWorkspace(fn () => AssistantAttachment::query()->findOrFail($id)->accepted_at))->not->toBeNull();
    });

    it('gives the platform staff the extended profile with the workspace switched off', function () {
        $gate = attachmentsOnFor($this->person);
        $gate->permitted = [];
        $gate->staff = [(int) $this->person->getKey()];

        expect(panelStateIn('1'))->toMatchArray(['can_attach' => true, 'profile' => 'extended', 'max_bytes' => 25 * 1024 * 1024]);

        uploadIn('1', 'foto.png', tinyPng())->assertCreated()->assertJsonPath('data.kind', 'image');
    });

    it('asks the app for the workspace switch and the permission, in that order', function () {
        $gate = attachmentsOnFor($this->person);

        expect(panelStateIn('1'))->toBe(['can_attach' => false, 'reason' => 'disabled']);

        // The PATCH of the app's platform screen (schoolaid-admin: `attachmentsEnabled`) writes through the updater.
        app()->instance(PlatformGrant::class, new class implements PlatformGrant
        {
            public function current(string $workspaceId): array
            {
                throw new LogicException('Only the switch changes: the grant is not read.');
            }

            public function apply(string $workspaceId, bool $enabled, float $monthlyBudgetUsd): void
            {
                throw new LogicException('Only the switch changes: the grant is not written.');
            }
        });
        app(AssistantSettingsUpdater::class)->updateTenant('1', null, null, [], attachmentsEnabled: true);
        $gate->permitted = [];

        expect(panelStateIn('1'))->toBe(['can_attach' => false, 'reason' => 'permission_denied']);

        $gate->permitted = [(int) $this->person->getKey()];

        expect(panelStateIn('1'))->toMatchArray(['can_attach' => true, 'profile' => 'standard', 'max_files' => 5])
            ->and(panelStateIn('2'))->toBe(['can_attach' => false, 'reason' => 'disabled']);
    });

    it('asks the app for the platform staff of a page of authors in one call', function () {
        $gate = attachmentsOnFor($this->person, '1');
        $gate->staff = [5];

        expect(app(AssistantAttachmentAccess::class)->conversationCaps([5, 6, 5]))
            ->toBe([5 => 400000, 6 => 150000])
            ->and($gate->staffLookups)->toBe(1);
    });

    it('prunes in every workspace what was uploaded and never sent, objects first', function () {
        attachmentsOnFor($this->person, '1', '2');
        $mine = uploadIn('1', 'a.txt', "uno\n")->assertCreated()->json('data.id');
        $theirs = uploadIn('2', 'b.txt', "dos\n")->assertCreated()->json('data.id');
        $paths = AssistantAttachment::query()->withoutGlobalScope(WorkspaceScope::class)->pluck('path')->all();

        $this->travel(25)->hours();
        Artisan::call('assistant:prune');

        expect(AssistantAttachment::query()->withoutGlobalScope(WorkspaceScope::class)->whereIn('id', [$mine, $theirs])->count())->toBe(0);

        foreach ($paths as $path) {
            Storage::disk('s3')->assertMissing($path);
        }
    });

    it('marks an expired file and drops its objects, keeping its row for the history', function () {
        attachmentsOnFor($this->person, '1');
        $conversation = $this->inWorkspace(fn (): AssistantConversation => AssistantConversation::factory()->create(['user_id' => $this->person->getKey()]));
        $id = uploadIn('1', 'a.txt', "uno\n")->assertCreated()->json('data.id');
        inSchool('1', 'POST', "/api/panel-assistant/conversations/{$conversation->id}/messages", ['content' => 'Léelo', 'attachments' => [$id]])->assertAccepted();

        $this->travel(31)->days();
        Artisan::call('assistant:prune', ['--days' => 180]);

        $attachment = AssistantAttachment::query()->withoutGlobalScope(WorkspaceScope::class)->findOrFail($id);

        expect($attachment->status)->toBe(AssistantAttachmentStatusEnum::Expired);
        Storage::disk('s3')->assertDirectoryEmpty('assistant-attachments/1');
    });
});

describe('the migrations', function () {
    it('add the workspace switch to the platform settings, off, once', function () {
        expect(Schema::hasColumn('panel_assistant_tenant_settings', 'attachments_enabled'))->toBeTrue();

        AssistantTenantSetting::query()->create(['tenant_id' => '1']);
        expect(AssistantTenantSetting::query()->sole()->attachments_enabled)->toBeFalse();

        $migration = require dirname(__DIR__, 2).'/database/migrations/'.ATTACHMENTS_MIGRATION;
        $alters = 0;
        DB::listen(function ($query) use (&$alters): void {
            $alters += str_starts_with(strtolower($query->sql), 'alter table') ? 1 : 0;
        });

        $migration->up();
        expect($alters)->toBe(0);

        $migration->down();
        expect(Schema::hasColumn('panel_assistant_tenant_settings', 'attachments_enabled'))->toBeFalse()
            ->and(AssistantTenantSetting::query()->count())->toBe(1);

        $migration->up();
        expect(Schema::hasColumn('panel_assistant_tenant_settings', 'attachments_enabled'))->toBeTrue();
    });

    it('create the global settings table once and drop it', function () {
        $migration = require dirname(__DIR__, 2).'/database/migrations/'.GLOBAL_SETTINGS_MIGRATION;
        app(AssistantGlobalSettings::class)->setAttachmentsEnabled(true, null);

        $migration->up();
        expect(DB::table('panel_assistant_global_settings')->count())->toBe(1);

        $migration->down();
        expect(Schema::hasTable('panel_assistant_global_settings'))->toBeFalse();
    });

    it('give the attachments table a numeric workspace column when the app says its ids are numeric', function () {
        Schema::drop('panel_assistant_attachments');
        config([HostServiceProvider::NAME.'.workspace_column_type' => 'integer']);

        (require dirname(__DIR__, 2).'/database/migrations/2026_11_28_130000_create_assistant_attachments_table.php')->up();

        expect(Schema::getColumnType('panel_assistant_attachments', 'school_id'))->toBe('integer')
            ->and(Schema::hasColumns('panel_assistant_attachments', ['request_bytes', 'accepted_at', 'expires_at', 'sha256']))->toBeTrue();
    });
});
