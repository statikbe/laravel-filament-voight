<?php

namespace Statikbe\FilamentVoight\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Statikbe\FilamentVoight\Facades\FilamentVoight;
use Statikbe\FilamentVoight\FilamentVoightConfig;
use Statikbe\FilamentVoight\Mcp\McpAccess;
use Statikbe\FilamentVoight\Services\Mcp\CustomerDirectory;

class CreateCustomerTool extends VoightTool
{
    protected string $name = 'create_customer';

    protected string $title = 'Create customer';

    protected string $description = <<<'MARKDOWN'
        Creates a customer. Search with `list_customers` first, also for spelling variants: customers are shared
        across teams. Fails when the name exists, ignoring case; the error gives the existing customer's id.
        Afterwards, pass the new `id` as `customer_id` to `create_project`.
    MARKDOWN;

    public function __construct(private readonly CustomerDirectory $customers) {}

    public function shouldRegister(FilamentVoightConfig $config): bool
    {
        return $config->mcpWriteToolsEnabled();
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->required(),
        ];
    }

    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'customer' => $schema->object($this->customerOutputSchema($schema))->required(),
            'next_step' => $schema->string()->required(),
        ];
    }

    protected function run(Request $request, McpAccess $access): Response | ResponseFactory
    {
        $request->validate(['name' => ['required', 'string', 'max:255']]);

        $access->authorize('create', FilamentVoight::config()->getCustomerModel());

        $customer = $this->customers->create($request->get('name'));

        return Response::structured([
            'customer' => $this->customers->describe($customer),
            'next_step' => "Pass customer_id `{$customer->id}` to `create_project` to attach a new project.",
        ]);
    }
}
