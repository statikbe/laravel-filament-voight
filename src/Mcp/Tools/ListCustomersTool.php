<?php

namespace Statikbe\FilamentVoight\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Statikbe\FilamentVoight\Facades\FilamentVoight;
use Statikbe\FilamentVoight\Mcp\McpAccess;
use Statikbe\FilamentVoight\Services\Mcp\CustomerDirectory;

#[IsReadOnly]
#[IsIdempotent]
class ListCustomersTool extends VoightTool
{
    protected string $name = 'list_customers';

    protected string $title = 'List customers';

    protected string $description = <<<'MARKDOWN'
        Lists or searches customers, ordered by name. Use it to find the `id` to pass as `customer_id` to
        `create_project`. Customers are shared across teams, so all of them are listed; `project_count` only counts
        the projects you can see.
    MARKDOWN;

    public function __construct(private readonly CustomerDirectory $customers) {}

    public function schema(JsonSchema $schema): array
    {
        return [
            'search' => $schema->string()->description('Matches part of the customer name or slug.'),
            'limit' => $this->limitSchema($schema),
            'offset' => $this->offsetSchema($schema),
        ];
    }

    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'customers' => $schema->array()->items($schema->object($this->customerOutputSchema($schema)))->required(),
            ...$this->pagingOutputSchema($schema),
        ];
    }

    protected function run(Request $request, McpAccess $access): Response | ResponseFactory
    {
        $request->validate([
            ...$this->sharedRules(),
            'search' => ['nullable', 'string'],
        ]);

        $access->authorize('viewAny', FilamentVoight::config()->getCustomerModel());

        return Response::structured($this->customers->list($access, $request->get('search'), $this->page($request)));
    }
}
