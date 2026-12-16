<?php

use Composer\InstalledVersions;
use Composer\Semver\VersionParser;
use SchoolAid\Assistant\Contracts\PanelScope;
use SchoolAid\Assistant\Contracts\ToolCallLog;
use SchoolAid\Assistant\Contracts\ToolSource;
use SchoolAid\Assistant\Contracts\WritePreviews;
use SchoolAid\Assistant\Services\Tools\AssistantToolBridge;
use SchoolAid\Assistant\Support\AssistantNaming;
use SchoolAid\Assistant\Tests\Fixtures\FakePanelScope;
use SchoolAid\Assistant\Tests\Fixtures\FakeWritePreviews;
use SchoolAid\Assistant\Tests\Fixtures\McpToolsSource;
use SchoolAid\Assistant\Tests\Fixtures\RecordingToolCallLog;

require_once dirname(__DIR__).'/Fixtures/TurnDoubles.php';
require_once dirname(__DIR__).'/Fixtures/McpTools.php';

/*
| The engine's bridge runs an app's laravel/mcp tools in process. These run real tools through it
| against the installed laravel/mcp: 1.x reads `Request::get()` with dot notation, answers
| `Response::json()` with a Text subclass and adds `annotations` to `toArray()`; a thrown exception
| still comes back to the model as an error result with only the class.
*/

beforeEach(function (): void {
    $this->log = new RecordingToolCallLog();

    $this->app->instance(ToolCallLog::class, $this->log);
    $this->app->singleton(ToolSource::class, McpToolsSource::class);
    $this->app->singleton(WritePreviews::class, FakeWritePreviews::class);
    $this->app->singleton(PanelScope::class, FakePanelScope::class);

    config([AssistantNaming::name().'.tool_search.enabled' => false]);

    $this->bridge = $this->app->make(AssistantToolBridge::class);
});

it('runs on a laravel/mcp without the OAuth redirect and SSRF advisories', function (): void {
    // PKSA-5q4v (< 0.9.6) and PKSA-dy2g (< 1.2.1); composer.json asks for ^1.4.
    expect(InstalledVersions::satisfies(new VersionParser(), 'laravel/mcp', '^1.4'))->toBeTrue();
});

it('sends the model only the name, description and input schema of a tool', function (): void {
    $definition = collect($this->bridge->definitions())->firstWhere('name', 'list-sales');

    expect(array_keys($definition))->toBe(['name', 'description', 'input_schema'])
        ->and($definition['description'])->toBe('Lista ventas por estado.')
        ->and(array_keys((array) $definition['input_schema']['properties']))->toBe(['filters']);
});

it('reads a nested argument with dot notation, as the tool reads it over MCP', function (): void {
    $result = $this->bridge->call('list-sales', ['filters' => ['status' => 'paid']], 'run-1');

    expect($result->isError)->toBeFalse()
        ->and($result->payload)->toBe(['status' => 'paid', 'filters' => ['status' => 'paid']]);
});

it('reads the text and payload of a structured response', function (): void {
    $result = $this->bridge->call('sales-totals', [], 'run-1');

    expect($result->isError)->toBeFalse()
        ->and($result->text)->toBe('{"total":3,"currency":"GTQ"}')
        ->and($result->payload)->toBe(['total' => 3, 'currency' => 'GTQ']);
});

it('turns a thrown exception into an error result with only its class', function (): void {
    $result = $this->bridge->call('failing-tool', [], 'run-1');

    expect($result->isError)->toBeTrue()
        ->and($result->text)->toBe('La tool falló (RuntimeException).')
        ->and($this->log->rows)->toBe([
            ['tool' => 'failing-tool', 'isError' => true, 'exception' => 'RuntimeException: database down'],
        ]);
});

it('turns a validation error into an error result with its message', function (): void {
    $result = $this->bridge->call('validating-tool', ['amount' => 'many'], 'run-1');

    expect($result->isError)->toBeTrue()
        ->and($result->text)->toContain('amount');

    expect($this->bridge->call('validating-tool', ['amount' => 5], 'run-1')->text)->toBe('ok 5');
});
