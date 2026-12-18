<?php

namespace Statikbe\FilamentVoight\Services\Mcp;

use Illuminate\Database\Eloquent\Builder;
use Statikbe\FilamentVoight\Facades\FilamentVoight;
use Statikbe\FilamentVoight\Mcp\McpAccess;
use Statikbe\FilamentVoight\Mcp\McpToolError;
use Statikbe\FilamentVoight\Models\Customer;

/**
 * Customers are shared across teams: callers find every customer, also those without a project they can see.
 *
 * @phpstan-type CustomerDescription array{id: string, name: string, slug: string, tags: list<array{type: string, tag: string}>, project_count: int}
 */
class CustomerDirectory
{
    /**
     * @return array{customers: array<int, CustomerDescription>, total: int, truncated: bool, next_offset: int|null}
     */
    public function list(McpAccess $access, ?string $search, Page $page): array
    {
        $query = $this->query();

        if (filled($search)) {
            $pattern = '%' . trim($search) . '%';
            $query->where(fn (Builder $customers): Builder => $customers
                ->where('name', 'like', $pattern)
                ->orWhere('slug', 'like', $pattern));
        }

        $total = (clone $query)->count();
        $customers = $query
            ->with('tags')
            ->withCount(['projects' => fn (Builder $projects): Builder => $projects
                ->whereIn('voight_projects.id', $access->visibleProjects()->select('voight_projects.id'))])
            ->orderBy('name')
            ->orderBy('id')
            ->offset($page->offset)
            ->limit($page->limit)
            ->get();

        return [
            'customers' => $customers->map($this->describe(...))->values()->all(),
            ...$page->meta($total),
        ];
    }

    /**
     * `project_count` is 0 unless the customer was loaded with its count.
     *
     * @return CustomerDescription
     */
    public function describe(Customer $customer): array
    {
        return [
            'id' => $customer->id,
            'name' => $customer->name,
            'slug' => $customer->slug,
            'tags' => TagReferences::of($customer),
            'project_count' => (int) $customer->getAttribute('projects_count'),
        ];
    }

    /**
     * By id only: names are not unique, and a slug changes when its customer is renamed.
     *
     * @throws McpToolError
     */
    public function find(string $id): Customer
    {
        return $this->query()->whereKey($id)->first()
            ?? throw new McpToolError("Unknown customer id `{$id}`. Search with `list_customers`, or create it with `create_customer`.");
    }

    /**
     * @throws McpToolError when a customer with this name exists, ignoring case and surrounding spaces
     */
    public function create(string $name): Customer
    {
        $name = trim($name);

        // The exact match covers databases whose lower() only handles ASCII, such as SQLite.
        $existing = $this->query()
            ->where(fn (Builder $customers): Builder => $customers
                ->where('name', $name)
                ->orWhereRaw('lower(name) = ?', [mb_strtolower($name)]))
            ->first();

        if ($existing !== null) {
            throw new McpToolError("Customer `{$existing->name}` already exists (id `{$existing->id}`). Use that customer, or ask for a distinguishing name.");
        }

        return $this->query()->create(['name' => $name]);
    }

    /**
     * @return Builder<Customer>
     */
    private function query(): Builder
    {
        return FilamentVoight::config()->getCustomerModel()::query();
    }
}
