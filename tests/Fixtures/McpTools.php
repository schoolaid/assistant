<?php

namespace SchoolAid\Assistant\Tests\Fixtures;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use RuntimeException;
use SchoolAid\Assistant\Contracts\ToolCallLog;
use SchoolAid\Assistant\Contracts\ToolSource;
use SchoolAid\Assistant\Services\Tools\ToolCallResult;

/*
| Real laravel/mcp tools, as an app's MCP server has them, for running the engine's bridge in
| process against the installed laravel/mcp (tests/Engine/McpToolBridgeTest.php).
*/

final class NestedFilterTool extends Tool
{
    protected string $name = 'list-sales';

    protected string $title = 'Ventas';

    protected string $description = 'Lista ventas por estado.';

    public function schema(JsonSchema $schema): array
    {
        return [
            'filters' => $schema->object([
                'status' => $schema->string(),
            ]),
            'confirmationToken' => $schema->string(),
        ];
    }

    public function handle(Request $request): Response
    {
        return Response::json([
            'status' => $request->get('filters.status'),
            'filters' => $request->get('filters'),
        ]);
    }
}

final class StructuredTotalsTool extends Tool
{
    protected string $name = 'sales-totals';

    protected string $description = 'Totales de ventas.';

    public function handle(Request $request): ResponseFactory
    {
        return Response::structured(['total' => 3, 'currency' => 'GTQ']);
    }
}

final class FailingTool extends Tool
{
    protected string $name = 'failing-tool';

    protected string $description = 'Siempre falla.';

    public function handle(Request $request): Response
    {
        throw new RuntimeException('database down');
    }
}

final class ValidatingTool extends Tool
{
    protected string $name = 'validating-tool';

    protected string $description = 'Pide un monto entero.';

    public function schema(JsonSchema $schema): array
    {
        return ['amount' => $schema->integer()->required()];
    }

    public function handle(Request $request): Response
    {
        $validated = $request->validate(['amount' => 'required|integer']);

        return Response::text('ok '.$validated['amount']);
    }
}

final class McpToolsSource implements ToolSource
{
    public function toolClasses(): array
    {
        return [NestedFilterTool::class, StructuredTotalsTool::class, FailingTool::class, ValidatingTool::class];
    }

    public function extraToolClasses(): array
    {
        return [];
    }

    public function instructions(): string
    {
        return '';
    }

    public function isWrite(Tool $tool): bool
    {
        return false;
    }

    public function actionClasses(Tool $tool): ?array
    {
        return null;
    }

    public function actionClassOf(Tool $tool, array $arguments): ?string
    {
        return null;
    }
}

final class RecordingToolCallLog implements ToolCallLog
{
    /**
     * @var list<array{tool: string, isError: bool, exception: string|null}>
     */
    public array $rows = [];

    public function record(string $tool, array $arguments, string $runId, ToolCallResult $result, int $durationMs, ?string $exceptionDetail): void
    {
        $this->rows[] = ['tool' => $tool, 'isError' => $result->isError, 'exception' => $exceptionDetail];
    }
}
