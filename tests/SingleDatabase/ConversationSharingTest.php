<?php

use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use SchoolAid\Assistant\Enums\AssistantMessageKindEnum;
use SchoolAid\Assistant\Http\AssistantRoutes;
use SchoolAid\Assistant\Models\AssistantConversation;
use SchoolAid\Assistant\Models\AssistantConversationShare;
use SchoolAid\Assistant\Models\AssistantMessage;
use SchoolAid\Assistant\Tests\Fixtures\FakeUser;
use SchoolAid\Assistant\Tests\Fixtures\HostServiceProvider;
use SchoolAid\Assistant\Tests\Fixtures\ScriptedTurn;

/*
| Sharing a conversation by a read-only link, as a single-database app: the share is a workspace row
| (the package's migration 2026_12_07_120000 gives it the workspace column), so a token is read only
| in the workspace where it was created. MarketAid's suite covers the rest of the rules (who shares,
| the cut, the files of a shared message).
*/

uses(ScriptedTurn::class);

const SHARES_MIGRATION = '2026_12_07_120000_create_assistant_conversation_shares_table.php';

beforeEach(function () {
    Queue::fake();
    $this->bindTurnDoubles();
    FakeUser::createTable();

    Route::middleware(SubstituteBindings::class)->prefix('api')->group(function (): void {
        AssistantRoutes::panel('panel-assistant', 'api.panel-assistant.');
        AssistantRoutes::shared('panel-assistant', 'api.panel-assistant.');
    });
    Route::getRoutes()->refreshNameLookups();
    Gate::before(fn (): bool => true);
    // Who shared is read through the app's panel user model.
    config([HostServiceProvider::NAME.'.user_model' => FakeUser::class]);

    // What `vendor:publish --tag=assistant-lang` leaves in the app: lang/es/panel_assistant.php.
    app('translator')->addLines(
        collect(Arr::dot(require dirname(__DIR__, 2).'/resources/lang/es/assistant.php'))
            ->mapWithKeys(fn (mixed $line, string $key): array => [HostServiceProvider::NAME.'.'.$key => $line])
            ->all(),
        'es',
    );
    app()->setLocale('es');

    $this->author = FakeUser::query()->create(['name' => 'Ana Autora']);
    $this->actingAs($this->author);
    $this->conversation = $this->workspace()->run('7', fn (): AssistantConversation => AssistantConversation::factory()->create([
        'user_id' => $this->author->getKey(),
        'title' => 'Buses de hoy',
    ]));
});

function sharingMigration(): object
{
    return require dirname(__DIR__, 2).'/database/migrations/'.SHARES_MIGRATION;
}

function shareMessage(AssistantConversation $conversation, string $role, string $text): AssistantMessage
{
    return test()->workspace()->run('7', fn (): AssistantMessage => AssistantMessage::factory()->create([
        'conversation_id' => $conversation->id,
        'role' => $role,
        'kind' => AssistantMessageKindEnum::Text,
        'content' => [['type' => 'text', 'text' => $text]],
        'display_text' => $text,
    ]));
}

function sharingCall(string $workspaceId, string $method, string $path): TestResponse
{
    return test()->workspace()->run($workspaceId, fn (): TestResponse => test()->json($method, "/api/panel-assistant/{$path}"));
}

it('creates the shares table with the workspace column under the app name, and runs again without changes', function () {
    expect(Schema::hasColumns('panel_assistant_conversation_shares', ['school_id', 'conversation_id', 'user_id', 'token', 'up_to_message_id', 'shared_at', 'revoked_at']))->toBeTrue();

    sharingMigration()->up();
    sharingMigration()->down();
    sharingMigration()->down();

    expect(Schema::hasTable('panel_assistant_conversation_shares'))->toBeFalse();

    sharingMigration()->up();

    expect(Schema::hasTable('panel_assistant_conversation_shares'))->toBeTrue();
});

it('shares a conversation frozen at its last message, stores it in its workspace and shows it on the conversation', function () {
    shareMessage($this->conversation, 'user', '¿Qué buses salen hoy?');
    $answer = shareMessage($this->conversation, 'assistant', 'Salen tres.');

    $token = sharingCall('7', 'POST', "conversations/{$this->conversation->id}/share")
        ->assertOk()
        ->assertJsonPath('data.up_to_message_id', $answer->id)
        ->assertJsonPath('data.is_current', true)
        ->json('data.token');

    $share = $this->workspace()->run('7', fn (): AssistantConversationShare => AssistantConversationShare::query()->sole());

    expect(strlen($token))->toBe(AssistantConversationShare::TOKEN_LENGTH)
        ->and($share->getAttribute('school_id'))->toBe('7')
        ->and($share->user_id)->toBe($this->author->getKey());

    sharingCall('7', 'GET', 'conversations')
        ->assertOk()
        ->assertJsonPath('data.0.share.token', $token)
        ->assertJsonPath('data.0.share.is_current', true);

    shareMessage($this->conversation, 'user', '¿Y mañana?');

    sharingCall('7', 'GET', "conversations/{$this->conversation->id}/messages")
        ->assertOk()
        ->assertJsonPath('conversation.share.token', $token)
        ->assertJsonPath('conversation.share.is_current', false);
});

it('reads a shared conversation up to the cut only in its own workspace', function () {
    shareMessage($this->conversation, 'user', '¿Qué buses salen hoy?');
    shareMessage($this->conversation, 'assistant', 'Salen tres.');
    $token = sharingCall('7', 'POST', "conversations/{$this->conversation->id}/share")->assertOk()->json('data.token');
    shareMessage($this->conversation, 'user', 'Esto vino después de compartir.');

    sharingCall('7', 'GET', "shared/{$token}")
        ->assertOk()
        ->assertJsonPath('data.title', 'Buses de hoy')
        ->assertJsonPath('data.shared_by.name', 'Ana Autora')
        ->assertJsonCount(2, 'data.messages')
        ->assertJsonPath('data.messages.0.text', '¿Qué buses salen hoy?');

    sharingCall('8', 'GET', "shared/{$token}")
        ->assertNotFound()
        ->assertJsonPath('code', 'assistant_share_not_found')
        ->assertJsonPath('message', 'No encontré esta conversación compartida. Revisa el enlace.');
});

it('neither shares nor stops sharing a conversation of another workspace', function () {
    shareMessage($this->conversation, 'user', 'Hola');

    sharingCall('8', 'POST', "conversations/{$this->conversation->id}/share")->assertNotFound();
    sharingCall('8', 'DELETE', "conversations/{$this->conversation->id}/share")->assertNotFound();

    expect($this->workspace()->run('7', fn (): int => AssistantConversationShare::query()->count()))->toBe(0);
});

it('refuses to share a conversation without messages', function () {
    sharingCall('7', 'POST', "conversations/{$this->conversation->id}/share")
        ->assertUnprocessable()
        ->assertJsonPath('code', 'assistant_share_empty')
        ->assertJsonPath('message', 'No hay mensajes que compartir todavía: escribe algo en la conversación primero.');
});

it('kills the token for good when the author stops sharing, and shares again with another one', function () {
    shareMessage($this->conversation, 'user', 'Hola');
    $token = sharingCall('7', 'POST', "conversations/{$this->conversation->id}/share")->assertOk()->json('data.token');

    sharingCall('7', 'DELETE', "conversations/{$this->conversation->id}/share")->assertNoContent();

    sharingCall('7', 'GET', "shared/{$token}")
        ->assertStatus(410)
        ->assertJsonPath('code', 'assistant_share_revoked')
        ->assertJsonPath('message', 'Este enlace ya no está disponible: quien lo compartió dejó de compartirlo.');

    sharingCall('7', 'GET', "conversations/{$this->conversation->id}/messages")
        ->assertOk()
        ->assertJsonPath('conversation.share', null);

    $again = sharingCall('7', 'POST', "conversations/{$this->conversation->id}/share")->assertOk()->json('data.token');

    expect($again)->not->toBe($token);
});
