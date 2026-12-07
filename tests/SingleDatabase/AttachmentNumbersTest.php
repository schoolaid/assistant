<?php

use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Arr;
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
use SchoolAid\Assistant\Http\AssistantRoutes;
use SchoolAid\Assistant\Models\AssistantAttachment;
use SchoolAid\Assistant\Models\AssistantConversation;
use SchoolAid\Assistant\Models\AssistantMessage;
use SchoolAid\Assistant\Models\AssistantTenantSetting;
use SchoolAid\Assistant\Models\AssistantTurn;
use SchoolAid\Assistant\Models\Scopes\WorkspaceScope;
use SchoolAid\Assistant\Services\Attachments\AssistantAttachmentUploader;
use SchoolAid\Assistant\Services\Settings\AssistantGlobalSettings;
use SchoolAid\Assistant\Tests\Fixtures\AppAttachmentGate;
use SchoolAid\Assistant\Tests\Fixtures\FakeUser;
use SchoolAid\Assistant\Tests\Fixtures\HostServiceProvider;
use SchoolAid\Assistant\Tests\Fixtures\ScriptedTurn;

/*
| «Imagen N» and quoting a file of an earlier message, on the package's schema, in a single-database
| app with another name for the assistant. The engine numbers what is sent in `number`, a column the
| sync does not bring: the package's own migration adds it. The panel reads the number in `label`,
| from the translations the app publishes. MarketAid's suites cover the engine's rules (the series,
| the caps, every reason a quote fails); these cover what the package and an app that installs it own.
*/

uses(ScriptedTurn::class);

const NUMBER_MIGRATION = '2026_12_05_120000_add_number_to_assistant_attachments_table.php';

beforeEach(function () {
    Queue::fake();
    Storage::fake('s3');
    $this->bindTurnDoubles();
    FakeUser::createTable();

    Route::middleware(SubstituteBindings::class)->prefix('api')
        ->group(fn () => AssistantRoutes::panel('panel-assistant', 'api.panel-assistant.'));
    Route::getRoutes()->refreshNameLookups();
    Gate::before(fn (): bool => true);

    // What `vendor:publish --tag=assistant-lang` leaves in the app: lang/es/panel_assistant.php.
    app('translator')->addLines(
        collect(Arr::dot(require dirname(__DIR__, 2).'/resources/lang/es/assistant.php'))
            ->mapWithKeys(fn (mixed $line, string $key): array => [HostServiceProvider::NAME.'.'.$key => $line])
            ->all(),
        'es',
    );
    app()->setLocale('es');

    $this->person = FakeUser::query()->create(['name' => 'Ana']);
    $this->actingAs($this->person);

    $gate = new AppAttachmentGate;
    $gate->permitted = [(int) $this->person->getKey()];
    app()->instance(AttachmentGate::class, $gate);
    config([HostServiceProvider::NAME.'.attachments.enabled' => true]);
    app(AssistantGlobalSettings::class)->forget();

    foreach (['1', '2'] as $workspace) {
        AssistantTenantSetting::query()->create(['tenant_id' => $workspace, 'attachments_enabled' => true]);
        $this->workspace()->run($workspace, fn () => RateLimiter::clear(AssistantAttachmentUploader::rateLimiterKey($this->person)));
    }

    Http::fake(['api.anthropic.com/v1/messages/count_tokens' => Http::response(['input_tokens' => 1500])]);
});

function numberedPng(int $red): string
{
    $image = imagecreatetruecolor(40, 30);
    imagefill($image, 0, 0, imagecolorallocate($image, $red, 128, 0));
    ob_start();
    imagepng($image);

    return (string) ob_get_clean();
}

function uploadTo(string $workspace, string $name, string $bytes): string
{
    return test()->workspace()->run($workspace, fn (): TestResponse => test()->post(
        '/api/panel-assistant/attachments',
        ['file' => UploadedFile::fake()->createWithContent($name, $bytes)],
        ['Accept' => 'application/json'],
    ))->assertCreated()->json('data.id');
}

function callIn(string $workspace, string $method, string $uri, array $body = []): TestResponse
{
    return test()->workspace()->run($workspace, fn (): TestResponse => test()->json($method, $uri, $body));
}

function conversationIn(string $workspace): AssistantConversation
{
    return test()->workspace()->run($workspace, fn (): AssistantConversation => AssistantConversation::factory()->create(['user_id' => test()->person->getKey()]));
}

/**
 * Sends a message and lets the step that answers it run, so the conversation can take the next one.
 */
function sendAndAnswer(AssistantConversation $conversation, array $body, string $answer = 'Listo.'): AssistantMessage
{
    callIn('1', 'POST', "/api/panel-assistant/conversations/{$conversation->id}/messages", $body)->assertAccepted();

    $turn = test()->inWorkspace(fn (): AssistantTurn => AssistantTurn::query()->where('conversation_id', $conversation->id)->latest('id')->firstOrFail());
    test()->scriptApi([test()->textResponse($answer)]);
    test()->step($turn);

    return test()->inWorkspace(fn (): AssistantMessage => AssistantMessage::query()
        ->where('conversation_id', $conversation->id)->where('role', 'user')->latest('id')->firstOrFail());
}

/**
 * Every text block of the person's messages in the last request to the API.
 *
 * @return list<string>
 */
function sentTexts(): array
{
    $requests = test()->sentRequests();
    $last = end($requests);

    return collect($last['messages'])->where('role', 'user')
        ->flatMap(fn (array $message): array => is_array($message['content']) ? $message['content'] : [['type' => 'text', 'text' => $message['content']]])
        ->where('type', 'text')->pluck('text')->values()->all();
}

describe('the migration of number', function () {
    it('adds a nullable number after message_id to the attachments of the app, and runs again without changes', function () {
        $migration = require dirname(__DIR__, 2).'/database/migrations/'.NUMBER_MIGRATION;

        expect(Schema::hasColumn('panel_assistant_attachments', 'number'))->toBeTrue();

        $migration->up();
        $migration->down();

        expect(Schema::hasColumn('panel_assistant_attachments', 'number'))->toBeFalse();

        $migration->down();
        $migration->up();

        $column = collect(Schema::getColumns('panel_assistant_attachments'))->firstWhere('name', 'number');

        expect($column['nullable'])->toBeTrue()
            ->and($column['type_name'])->toBe('integer');
    });

    it('leaves an app without the attachments table alone', function () {
        Schema::drop('panel_assistant_attachments');
        $migration = require dirname(__DIR__, 2).'/database/migrations/'.NUMBER_MIGRATION;

        $migration->up();
        $migration->down();

        expect(Schema::hasTable('panel_assistant_attachments'))->toBeFalse();
    });
});

describe('Imagen N', function () {
    it('numbers what is sent per conversation, in two series, and shows the same label to the person and the model', function () {
        $conversation = conversationIn('1');

        callIn('1', 'GET', '/api/panel-assistant/conversations')
            ->assertOk()
            ->assertJsonPath('data.0.next_attachment_numbers', ['image' => 1, 'document' => 1]);

        $first = uploadTo('1', 'pizarron.png', numberedPng(10));
        $notes = uploadTo('1', 'acta.txt', "Acuerdos del consejo.\n");
        $second = uploadTo('1', 'horario.png', numberedPng(200));

        callIn('1', 'GET', "/api/panel-assistant/attachments/{$first}/download")->assertOk();
        $message = sendAndAnswer($conversation, ['content' => '¿Qué ves?', 'attachments' => [$first, $notes, $second]]);

        $numbers = $this->inWorkspace(fn () => AssistantAttachment::query()->pluck('number', 'id')->all());

        expect($numbers)->toBe([$first => 1, $notes => 1, $second => 2] + $numbers)
            ->and(collect(sentTexts())->filter(fn (string $text): bool => str_starts_with($text, '[Imagen ') || str_starts_with($text, '[Documento '))->map(fn (string $text): string => explode('·', $text)[0])->values()->all())
            ->toBe(['[Imagen 1 («pizarron.png») ', '[Documento 1 («acta.txt») ', '[Imagen 2 («horario.png») ']);

        $history = callIn('1', 'GET', "/api/panel-assistant/conversations/{$conversation->id}/messages")
            ->assertOk()
            ->assertJsonPath('conversation.next_attachment_numbers', ['image' => 3, 'document' => 2]);
        $sent = collect($history->json('data'))->firstWhere('id', $message->id);

        expect(array_map(fn (array $file): array => Arr::only($file, ['id', 'number', 'label']), $sent['attachments']))->toBe([
            ['id' => $first, 'number' => 1, 'label' => 'Imagen 1'],
            ['id' => $notes, 'number' => 1, 'label' => 'Documento 1'],
            ['id' => $second, 'number' => 2, 'label' => 'Imagen 2'],
        ])
            ->and($sent['attachments'][2]['download_url'])->toBe("/api/panel-assistant/attachments/{$second}/download")
            ->and($sent['cited_attachments'])->toBe([]);
    });

    it('leaves a file uploaded and not sent without a number', function () {
        $id = uploadTo('1', 'pizarron.png', numberedPng(10));

        expect($this->inWorkspace(fn () => AssistantAttachment::query()->findOrFail($id)->number))->toBeNull();
    });
});

describe('quoting a file of an earlier message', function () {
    it('sends it to the model again with its number, without uploading it, and lists it apart from what was uploaded', function () {
        $conversation = conversationIn('1');
        $image = uploadTo('1', 'pizarron.png', numberedPng(10));
        sendAndAnswer($conversation, ['content' => '¿Qué dice?', 'attachments' => [$image]]);

        $message = sendAndAnswer($conversation, ['content' => '¿Y la fecha de la Imagen 1?', 'cited_attachments' => [$image]]);

        expect($message->payload['cited_attachments'])->toBe([$image])
            ->and($message->payload['attachments'] ?? [])->toBe([])
            ->and($this->inWorkspace(fn () => AssistantAttachment::query()->count()))->toBe(1)
            ->and(collect(sentTexts())->filter(fn (string $text): bool => str_contains($text, 'citada de un mensaje anterior'))->values()->all())
            ->toHaveCount(1)
            ->and(collect(sentTexts())->first(fn (string $text): bool => str_contains($text, 'citada de un mensaje anterior')))
            ->toStartWith('[Imagen 1 («pizarron.png», citada de un mensaje anterior)');

        $history = callIn('1', 'GET', "/api/panel-assistant/conversations/{$conversation->id}/messages")
            ->assertOk()
            ->assertJsonPath('conversation.next_attachment_numbers', ['image' => 2, 'document' => 1]);
        $quoting = collect($history->json('data'))->firstWhere('id', $message->id);

        expect($quoting['attachments'])->toBe([])
            ->and($quoting['cited_attachments'])->toHaveCount(1)
            ->and($quoting['cited_attachments'][0])->toMatchArray(['id' => $image, 'number' => 1, 'label' => 'Imagen 1', 'status' => 'ready']);
    });

    it('says which one expired and for how long files last, in the words of the app', function () {
        $conversation = conversationIn('1');
        $image = uploadTo('1', 'pizarron.png', numberedPng(10));
        sendAndAnswer($conversation, ['attachments' => [$image]]);
        $this->inWorkspace(fn () => AssistantAttachment::query()->whereKey($image)->update(['expires_at' => now()->subMinute()]));

        callIn('1', 'POST', "/api/panel-assistant/conversations/{$conversation->id}/messages", ['content' => 'Otra vez', 'cited_attachments' => [$image]])
            ->assertStatus(422)
            ->assertExactJson([
                'message' => 'La Imagen 1 ya venció: los archivos del chat duran 30 días. Vuelve a subirla.',
                'code' => 'assistant_cited_attachment_not_available',
                'cited_attachments' => [$image],
            ]);
    });

    it('keeps a quote inside its workspace and its conversation, without saying why', function () {
        $conversation = conversationIn('1');
        $image = uploadTo('1', 'pizarron.png', numberedPng(10));
        sendAndAnswer($conversation, ['attachments' => [$image]]);

        $otherConversation = conversationIn('1');
        $otherWorkspace = conversationIn('2');

        foreach (['1' => $otherConversation, '2' => $otherWorkspace] as $workspace => $target) {
            callIn($workspace, 'POST', "/api/panel-assistant/conversations/{$target->id}/messages", ['content' => '¿Y esta?', 'cited_attachments' => [$image]])
                ->assertStatus(422)
                ->assertExactJson([
                    'message' => 'Uno de los archivos que citaste no está disponible en esta conversación. Quítalo y vuelve a enviar.',
                    'code' => 'assistant_cited_attachment_not_available',
                    'cited_attachments' => [$image],
                ]);
        }

        expect(AssistantMessage::query()->withoutGlobalScope(WorkspaceScope::class)->whereIn('conversation_id', [$otherConversation->id, $otherWorkspace->id])->count())->toBe(0);
    });

    it('does not take a file attached and quoted at once', function () {
        $conversation = conversationIn('1');
        $image = uploadTo('1', 'pizarron.png', numberedPng(10));

        callIn('1', 'POST', "/api/panel-assistant/conversations/{$conversation->id}/messages", ['attachments' => [$image], 'cited_attachments' => [$image]])
            ->assertStatus(422)
            ->assertJsonPath('errors', ['cited_attachments.0' => ['Un archivo no puede ir adjunto y citado a la vez.']]);

        expect(DB::table('panel_assistant_messages')->count())->toBe(0);
    });
});
