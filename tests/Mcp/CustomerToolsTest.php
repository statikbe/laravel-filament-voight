<?php

use Illuminate\Support\Facades\Gate;
use Statikbe\FilamentVoight\Mcp\Tools\CreateCustomerTool;
use Statikbe\FilamentVoight\Mcp\Tools\ListCustomersTool;
use Statikbe\FilamentVoight\Mcp\VoightLocalServer;
use Statikbe\FilamentVoight\Mcp\VoightServer;
use Statikbe\FilamentVoight\Models\Customer;
use Statikbe\FilamentVoight\Models\Project;
use Statikbe\FilamentVoight\Models\Team;
use Statikbe\FilamentVoight\Tests\Support\ConfigurableProjectPolicy;

beforeEach(function () {
    $this->myTeam = Team::factory()->create();
    $this->user = mcpUser($this->myTeam);
});

afterEach(function () {
    ConfigurableProjectPolicy::$abilities = [];
});

describe('list_customers', function () {
    it('lists every customer, counting only the projects the caller can see', function () {
        $mine = Customer::factory()->create(['name' => 'Mine']);
        $theirs = Customer::factory()->create(['name' => 'Theirs']);
        Customer::factory()->create(['name' => 'Another']);
        Project::factory()->for($this->myTeam)->for($mine)->create();
        Project::factory()->for(Team::factory())->for($mine)->create();
        Project::factory()->for(Team::factory())->for($theirs)->create();

        $result = structuredContent(VoightServer::actingAs($this->user)->tool(ListCustomersTool::class));

        expect(array_column($result['customers'], 'project_count', 'name'))->toBe(['Another' => 0, 'Mine' => 1, 'Theirs' => 0])
            ->and($result['customers'][1])->toBe(['id' => $mine->id, 'name' => 'Mine', 'slug' => $mine->slug, 'tags' => [], 'project_count' => 1])
            ->and($result['total'])->toBe(3);

        $local = structuredContent(VoightLocalServer::tool(ListCustomersTool::class));

        expect(array_column($local['customers'], 'project_count', 'name'))->toBe(['Another' => 0, 'Mine' => 2, 'Theirs' => 1]);
    });

    it('searches part of the name or slug', function () {
        Customer::factory()->create(['name' => 'Acme Belgium', 'slug' => 'acme-be']);
        Customer::factory()->create(['name' => 'Globex', 'slug' => 'globex']);

        $names = fn (string $search): array => array_column(
            structuredContent(VoightServer::actingAs($this->user)->tool(ListCustomersTool::class, ['search' => $search]))['customers'],
            'name',
        );

        expect($names('belg'))->toBe(['Acme Belgium'])
            ->and($names('acme-be'))->toBe(['Acme Belgium'])
            ->and($names('nope'))->toBe([]);
    });

    it('pages', function () {
        Customer::factory()->create(['name' => 'A']);
        Customer::factory()->create(['name' => 'B']);

        $first = structuredContent(VoightServer::actingAs($this->user)->tool(ListCustomersTool::class, ['limit' => 1]));
        $second = structuredContent(VoightServer::actingAs($this->user)->tool(ListCustomersTool::class, ['limit' => 1, 'offset' => 1]));

        expect($first)->toMatchArray(['total' => 2, 'truncated' => true, 'next_offset' => 1])
            ->and($first['customers'][0]['name'])->toBe('A')
            ->and($second)->toMatchArray(['total' => 2, 'truncated' => false, 'next_offset' => null])
            ->and($second['customers'][0]['name'])->toBe('B');
    });
});

describe('create_customer', function () {
    it('creates a customer', function () {
        $result = structuredContent(VoightServer::actingAs($this->user)->tool(CreateCustomerTool::class, ['name' => ' Acme ']));
        $customer = Customer::query()->sole();

        expect($result['customer'])->toBe(['id' => $customer->id, 'name' => 'Acme', 'slug' => 'acme', 'tags' => [], 'project_count' => 0])
            ->and($result['next_step'])->toContain('create_project', $customer->id);
    });

    it('refuses a name that exists, ignoring case and surrounding spaces', function (string $existing, string $name) {
        $customer = Customer::factory()->create(['name' => $existing]);

        VoightServer::actingAs($this->user)->tool(CreateCustomerTool::class, ['name' => $name])
            ->assertHasErrors(["Customer `{$existing}` already exists (id `{$customer->id}`)"]);

        expect(Customer::query()->count())->toBe(1);
    })->with([['Acme', ' acme '], ['Électro', 'Électro']]);

    it('refuses a blank name', function () {
        VoightServer::actingAs($this->user)->tool(CreateCustomerTool::class, ['name' => '   '])->assertHasErrors(['name']);

        expect(Customer::query()->count())->toBe(0);
    });
});

describe('authorization', function () {
    it('follows the customer policy', function () {
        Gate::policy(Customer::class, ConfigurableProjectPolicy::class);
        ConfigurableProjectPolicy::$abilities = ['viewAny' => false, 'create' => false];

        VoightServer::actingAs($this->user)->tool(ListCustomersTool::class)->assertHasErrors(['not allowed']);
        VoightServer::actingAs($this->user)->tool(CreateCustomerTool::class, ['name' => 'Acme'])->assertHasErrors(['not allowed']);
        expect(Customer::query()->count())->toBe(0);

        VoightLocalServer::tool(ListCustomersTool::class)->assertHasNoErrors();
        VoightLocalServer::tool(CreateCustomerTool::class, ['name' => 'Acme'])->assertHasNoErrors();
    });

    it('does not depend on the project policy', function () {
        Gate::policy(Project::class, ConfigurableProjectPolicy::class);
        ConfigurableProjectPolicy::$abilities = ['viewAny' => false, 'create' => false];

        VoightServer::actingAs($this->user)->tool(ListCustomersTool::class)->assertHasNoErrors();
        VoightServer::actingAs($this->user)->tool(CreateCustomerTool::class, ['name' => 'Acme'])->assertHasNoErrors();
    });

    it('requires a user on the remote server', function () {
        VoightServer::tool(ListCustomersTool::class)->assertHasErrors(['Unauthenticated']);
        VoightServer::tool(CreateCustomerTool::class, ['name' => 'Acme'])->assertHasErrors(['Unauthenticated']);
    });
});
