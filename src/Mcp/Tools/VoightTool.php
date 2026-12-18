<?php

namespace Statikbe\FilamentVoight\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Statikbe\FilamentVoight\Enums\Severity;
use Statikbe\FilamentVoight\Mcp\McpAccess;
use Statikbe\FilamentVoight\Mcp\McpToolError;
use Statikbe\FilamentVoight\Services\Mcp\Page;

/**
 * Tools stay thin: validate, authorize, call a service, shape the response.
 */
abstract class VoightTool extends Tool
{
    public const int DEFAULT_LIMIT = 25;

    public const int MAX_LIMIT = 100;

    public const array SEVERITIES = ['low', 'medium', 'high', 'critical'];

    public function handle(Request $request, McpAccess $access): Response | ResponseFactory
    {
        try {
            return $this->run($request, $access);
        } catch (McpToolError $error) {
            return Response::error($error->getMessage());
        }
    }

    /**
     * @throws McpToolError
     */
    abstract protected function run(Request $request, McpAccess $access): Response | ResponseFactory;

    protected function limitSchema(JsonSchema $schema): Type
    {
        return $schema->integer()->min(1)->max(self::MAX_LIMIT)->default(self::DEFAULT_LIMIT)
            ->description('Maximum number of results (default ' . self::DEFAULT_LIMIT . ', max ' . self::MAX_LIMIT . '). `truncated: true` means more exist.');
    }

    protected function offsetSchema(JsonSchema $schema): Type
    {
        return $schema->integer()->min(0)->default(0)
            ->description('Number of results to skip. Pass the previous response\'s `next_offset` to get the next page.');
    }

    /**
     * The paging fields every list tool returns next to its rows.
     *
     * @return array<string, Type>
     */
    protected function pagingOutputSchema(JsonSchema $schema): array
    {
        return [
            'total' => $schema->integer()->required()->description('Number of results across all pages.'),
            'truncated' => $schema->boolean()->required()->description('true when more results follow this page.'),
            'next_offset' => $schema->integer()->nullable()->required()->description('The `offset` of the next page; null on the last page.'),
        ];
    }

    /**
     * A customer as CustomerDirectory describes it.
     *
     * @return array<string, Type>
     */
    protected static function customerOutputSchema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->string(),
            'name' => $schema->string(),
            'slug' => $schema->string(),
            'tags' => $schema->array()->items($schema->object(['type' => $schema->string(), 'tag' => $schema->string()])),
            'project_count' => $schema->integer()->description('Projects of this customer that you can see.'),
        ];
    }

    protected function minSeveritySchema(JsonSchema $schema): Type
    {
        return $schema->string()->enum(self::SEVERITIES)
            ->description('Only count findings at least this severe: low ≥ 0.1, medium ≥ 4.0, high ≥ 7.0, critical ≥ 9.0 (CVSS score).');
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    protected function sharedRules(): array
    {
        return [
            'limit' => ['nullable', 'integer', 'min:1', 'max:' . self::MAX_LIMIT],
            'offset' => ['nullable', 'integer', 'min:0'],
            'min_severity' => ['nullable', 'string', Rule::in(self::SEVERITIES)],
        ];
    }

    protected function limit(Request $request): int
    {
        return (int) ($request->get('limit') ?? self::DEFAULT_LIMIT);
    }

    protected function page(Request $request, ?int $limit = null): Page
    {
        return new Page((int) ($request->get('offset') ?? 0), $limit ?? $this->limit($request));
    }

    protected function minSeverity(Request $request): ?Severity
    {
        $value = $request->get('min_severity');

        return is_string($value) ? Severity::from($value) : null;
    }
}
