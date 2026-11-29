<?php

use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use SchoolAid\Assistant\Http\AssistantRoutes;
use SchoolAid\Assistant\Providers\AssistantServiceProvider;
use SchoolAid\Assistant\Services\Anthropic\AnthropicSettings;
use SchoolAid\Assistant\Support\AssistantNaming;

it('publishes config, migrations and translations under the name of the app', function () {
    $config = ServiceProvider::pathsToPublish(AssistantServiceProvider::class, 'assistant-config');
    $migrations = ServiceProvider::pathsToPublish(AssistantServiceProvider::class, 'assistant-migrations');
    $translations = ServiceProvider::pathsToPublish(AssistantServiceProvider::class, 'assistant-lang');

    expect(array_values($config))->toBe([config_path('panel_assistant.php')])
        ->and(array_values($migrations))->toBe([database_path('migrations')])
        ->and(array_map('realpath', array_keys($translations)))->each->toBeFile()
        ->and(array_values($translations))->toContain(lang_path('es/panel_assistant.php'), lang_path('en/panel_assistant.php'));
});

it('translates with the published file of the app', function () {
    $lines = require dirname(__DIR__, 2).'/resources/lang/es/assistant.php';

    app('translator')->addLines(
        collect(Illuminate\Support\Arr::dot($lines))->filter(fn ($line) => is_string($line))
            ->mapWithKeys(fn (string $line, string $key) => ["panel_assistant.{$key}" => $line])->all(),
        'es',
    );
    app()->setLocale('es');

    expect(AssistantNaming::trans('validation.content_required'))->not->toStartWith('panel_assistant.')
        ->and(AssistantNaming::trans('step_fallback', ['tool' => 'x']))->not->toStartWith('panel_assistant.');
});

it('carries in both languages the texts of attached records and of the @ search', function (string $locale, string $key) {
    $lines = Illuminate\Support\Arr::dot(require dirname(__DIR__, 2)."/resources/lang/{$locale}/assistant.php");

    expect($lines[$key] ?? null)->toBeString()->not->toBe('')->not->toBe($key);
})->with(['es', 'en'])->with([
    'errors.assistant_mention_not_available',
    'validation.mentions_required',
    'validation.mentions_list',
    'validation.mentions_max',
    'validation.mentions_invalid',
    'validation.mentions_distinct',
    'validation.search_q_string',
    'validation.search_q_max',
    'validation.search_conversation_invalid',
]);

it('carries in both languages the step of reading a link', function (string $locale) {
    $lines = Illuminate\Support\Arr::dot(require dirname(__DIR__, 2)."/resources/lang/{$locale}/assistant.php");

    expect($lines['steps.web_fetch'] ?? null)->toBeString()->not->toBe('')->not->toBe('steps.web_fetch');
})->with(['es', 'en']);

it('carries every text in both languages', function () {
    $keys = fn (string $locale): array => array_keys(array_filter(
        Illuminate\Support\Arr::dot(require dirname(__DIR__, 2)."/resources/lang/{$locale}/assistant.php"),
        fn (mixed $line): bool => is_string($line) && trim($line) !== '',
    ));

    expect(array_values(array_diff($keys('es'), $keys('en'))))->toBe([])
        ->and(array_values(array_diff($keys('en'), $keys('es'))))->toBe([]);
});

it('mounts the panel routes where the app says, throttled under its name', function () {
    Route::prefix('api')->group(fn () => AssistantRoutes::panel('panel-assistant', 'api.panel-assistant.'));
    Route::getRoutes()->refreshNameLookups();

    $send = Route::getRoutes()->getByName('api.panel-assistant.conversations.messages.store');

    expect($send->uri())->toBe('api/panel-assistant/conversations/{conversation}/messages')
        ->and($send->middleware())->toContain('throttle:panel_assistant')
        ->and(RateLimiter::limiter('panel_assistant'))->not->toBeNull()
        ->and(RateLimiter::limiter('assistant'))->toBeNull();
});

it('reads the Anthropic connection from its own config', function () {
    config(['panel_assistant.anthropic.api_key' => 'key-of-the-app']);

    expect(AnthropicSettings::apiKey())->toBe('key-of-the-app')
        ->and(AnthropicSettings::url())->toBe('https://api.anthropic.com/v1')
        ->and(AnthropicSettings::version())->toBe('2023-06-01');
});

it('registers the engine commands for the app to schedule', function () {
    $commands = array_keys(Illuminate\Support\Facades\Artisan::all());

    expect($commands)->toContain('assistant:resume-stale-turns', 'assistant:prune', 'assistant:feedback', 'assistant:knowledge:index');
});
