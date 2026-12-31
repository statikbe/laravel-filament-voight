<?php

use Filament\Actions\Testing\TestAction;
use Filament\QueryBuilder\Forms\Components\RuleBuilder;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Statikbe\FilamentVoight\Enums\BoardColumn;
use Statikbe\FilamentVoight\Enums\EnvironmentStage;
use Statikbe\FilamentVoight\Enums\Severity;
use Statikbe\FilamentVoight\Models\AuditRun;
use Statikbe\FilamentVoight\Models\Board;
use Statikbe\FilamentVoight\Models\Environment;
use Statikbe\FilamentVoight\Models\EnvironmentPackage;
use Statikbe\FilamentVoight\Models\Package;
use Statikbe\FilamentVoight\Models\Project;
use Statikbe\FilamentVoight\Models\Vulnerability;
use Statikbe\FilamentVoight\Resources\BoardResource;
use Statikbe\FilamentVoight\Resources\PackageResource\Pages\ViewPackage;
use Statikbe\FilamentVoight\Resources\PackageResource\RelationManagers\InstallationsRelationManager;
use Statikbe\FilamentVoight\Resources\ProjectResource\Pages\ListProjects;
use Statikbe\FilamentVoight\Resources\VulnerabilityResource\Pages\ViewVulnerability;
use Statikbe\FilamentVoight\Support\BoardCriteria;
use Statikbe\FilamentVoight\Support\CurrentAuditRuns;

beforeEach(function () {
    $this->owner = mcpUser();
    $this->actingAs($this->owner);
});

function installOn(Project $project, Package $package, string $version, string $environment = 'production'): EnvironmentPackage
{
    return EnvironmentPackage::factory()
        ->for(Environment::factory()->for($project)->create(['name' => $environment]))
        ->for($package)
        ->create(['version' => $version]);
}

function installationsTable(Package $package): Testable
{
    return Livewire::test(InstallationsRelationManager::class, [
        'ownerRecord' => $package,
        'pageClass' => ViewPackage::class,
    ]);
}

/**
 * @param  array<string, mixed>  $settings
 * @return array{package_id: list<string>, severities: list<string>, min_operator: string, min_version: string|null, max_operator: string, max_version: string|null}
 */
function boardCriteria(Package $package, array $settings = []): array
{
    return [
        'package_id' => [$package->id],
        'severities' => [],
        'min_operator' => '>',
        'min_version' => null,
        'max_operator' => '<',
        'max_version' => null,
        ...$settings,
    ];
}

/**
 * An "or" block holding the given rules as one group.
 *
 * @param  array<string, array<string, mixed>>  $rules
 * @return array<string, array<string, mixed>>
 */
function orBlock(array $rules): array
{
    return ['or-block' => [
        'type' => RuleBuilder::OR_BLOCK_NAME,
        'data' => [RuleBuilder::OR_BLOCK_GROUPS_REPEATER_NAME => ['group' => ['rules' => $rules]]],
    ]];
}

it('creates a board from every filtered installation, one card per project', function () {
    $package = Package::factory()->create();
    [$zebra, $acme, $safe] = collect(['Zebra', 'Acme', 'Safe'])->map(fn (string $name): Project => Project::factory()->create(['name' => $name]));
    installOn($zebra, $package, '1.2.0');
    installOn($zebra, $package, '1.3.0', 'staging');
    installOn($acme, $package, '1.4.0');
    installOn($safe, $package, '2.0.0');
    $member = mcpUser();

    $component = installationsTable($package)
        ->set('tableDeferredFilters.queryBuilder.rules', queryBuilderRule('installed_version', 'inRange', ['max_operator' => '<', 'max_version' => '2.0.0']))
        ->call('applyTableFilters')
        ->callAction(TestAction::make('createBoard')->table(), ['name' => 'Upgrade it', 'members' => [$member->id]])
        ->assertHasNoFormErrors();

    $board = Board::query()->sole();
    $component->assertRedirect(BoardResource::getUrl('view', ['record' => $board]));

    expect($board->name)->toBe('Upgrade it')
        ->and($board->created_by)->toBe($this->owner->id)
        ->and($board->members->modelKeys())->toBe([$member->id])
        ->and($board->criteria)->toBe(boardCriteria($package, ['max_version' => '2.0.0']))
        ->and($board->projects()->orderByPivot('position')->pluck('name')->all())->toBe(['Acme', 'Zebra'])
        ->and($board->projects->pluck('pivot.column')->unique()->all())->toBe([BoardColumn::ToDo->value]);
});

it('stores no criteria for a version the filter form rejects and the table skipped', function () {
    $package = Package::factory()->create();
    installOn(Project::factory()->create(), $package, '1.0.0');
    installOn(Project::factory()->create(), $package, '3.0.0');

    installationsTable($package)
        ->set('tableDeferredFilters.queryBuilder.rules', queryBuilderRule('installed_version', 'inRange', ['max_operator' => '<', 'max_version' => '2.0.0 ']))
        ->call('applyTableFilters')
        ->callAction(TestAction::make('createBoard')->table(), ['name' => 'Unfiltered']);

    $board = Board::query()->sole();
    expect($board->projects()->count())->toBe(2)
        ->and($board->criteria)->toBeNull();
});

it('takes the filtered installations of all pages', function () {
    $package = Package::factory()->create();
    foreach (range(1, 12) as $ignored) {
        installOn(Project::factory()->create(), $package, '1.0.0');
    }

    installationsTable($package)->callAction(TestAction::make('createBoard')->table(), ['name' => 'All']);

    expect(Board::query()->sole()->projects()->count())->toBe(12);
});

it('narrows the cards by other installation filters but keeps only the package in the criteria', function () {
    $package = Package::factory()->create();
    $production = Project::factory()->create();
    installOn($production, $package, '1.0.0');
    installOn(Project::factory()->create(), $package, '1.0.0', 'staging');

    installationsTable($package)
        ->set('tableDeferredFilters.queryBuilder.rules', queryBuilderRule('environment_stage', 'is', ['values' => [EnvironmentStage::Production->value]]))
        ->call('applyTableFilters')
        ->callAction(TestAction::make('createBoard')->table(), ['name' => 'Production only']);

    $board = Board::query()->sole();
    expect($board->projects->modelKeys())->toBe([$production->id])
        ->and($board->criteria)->toBe(boardCriteria($package));
});

it('disables the action when no installation matches', function () {
    installationsTable(Package::factory()->create())
        ->assertActionDisabled(TestAction::make('createBoard')->table());
});

it('requires a name and refuses unknown members and the owner as a member', function (Closure $data, string $field) {
    $package = Package::factory()->create();
    installOn(Project::factory()->create(), $package, '1.0.0');

    installationsTable($package)
        ->callAction(TestAction::make('createBoard')->table(), $data($this->owner->id))
        ->assertHasFormErrors([$field]);

    expect(Board::query()->count())->toBe(0);
})->with([
    'no name' => [fn (int $ownerId): array => ['name' => ''], 'name'],
    'unknown member' => [fn (int $ownerId): array => ['name' => 'Board', 'members' => [99999]], 'members.0'],
    'owner' => [fn (int $ownerId): array => ['name' => 'Board', 'members' => [$ownerId]], 'members.0'],
]);

it('creates a board from selected projects with the package filter as criteria', function () {
    $package = Package::factory()->create();
    [$first, $second, $unselected] = Project::factory()->count(3)->create()
        ->each(fn (Project $project) => installOn($project, $package, '1.0.0'));

    Livewire::test(ListProjects::class)
        ->set('tableDeferredFilters.queryBuilder.rules', queryBuilderRule('installed_package', 'installed', [
            'package_id' => [$package->id],
            'severities' => [],
            'min_operator' => '>=',
            'min_version' => '1.0.0',
        ]))
        ->call('applyTableFilters')
        ->selectTableRecords([$first->id, $second->id])
        ->callAction(TestAction::make('createBoard')->table()->bulk(), ['name' => 'Selected'])
        ->assertRedirect();

    $board = Board::query()->sole();
    expect($board->projects->modelKeys())->toEqualCanonicalizing([$first->id, $second->id])
        ->and($board->criteria)->toBe(boardCriteria($package, ['min_operator' => '>=', 'min_version' => '1.0.0']));
});

it('creates a board without criteria from an unfiltered projects table', function () {
    $project = Project::factory()->create();

    Livewire::test(ListProjects::class)
        ->selectTableRecords([$project->id])
        ->callAction(TestAction::make('createBoard')->table()->bulk(), ['name' => 'Plain']);

    expect(Board::query()->sole()->criteria)->toBeNull();
});

it('reads severities from the projects filter', function () {
    $rules = queryBuilderRule('installed_package', 'installed', ['package_id' => ['a', 'b'], 'severities' => [Severity::Critical->value]]);

    expect(BoardCriteria::fromProjectFilters(['rules' => $rules]))->toMatchArray([
        'package_id' => ['a', 'b'],
        'severities' => [Severity::Critical->value],
    ]);
});

it('has no criteria when the projects filter does not map to one package rule', function (Closure $rules) {
    expect(BoardCriteria::fromProjectFilters(['rules' => $rules()]))->toBeNull();
})->with([
    'no rules' => [fn (): array => []],
    'inverse' => [fn (): array => queryBuilderRule('installed_package', 'installed.inverse', ['package_id' => ['a']])],
    'no package chosen' => [fn (): array => queryBuilderRule('installed_package', 'installed', ['package_id' => []])],
    'not a version' => [fn (): array => queryBuilderRule('installed_package', 'installed', ['package_id' => ['a'], 'min_version' => 'dev-main'])],
    'two rules' => [fn (): array => [
        ...queryBuilderRule('installed_package', 'installed', ['package_id' => ['a']]),
        ...queryBuilderRule('installed_package', 'installed', ['package_id' => ['b']]),
    ]],
    'or group' => [fn (): array => orBlock(queryBuilderRule('installed_package', 'installed', ['package_id' => ['a']]))],
]);

it('has no criteria when the installations filter does not map to one version range', function (Closure $rules) {
    expect(BoardCriteria::fromInstallationFilters('a', ['rules' => $rules()]))->toBeNull();
})->with([
    'inverse' => [fn (): array => queryBuilderRule('installed_version', 'inRange.inverse', ['min_version' => '1.0.0'])],
    'or group' => [fn (): array => orBlock(queryBuilderRule('installed_version', 'inRange', ['min_version' => '1.0.0']))],
    'two rules' => [fn (): array => [
        ...queryBuilderRule('installed_version', 'inRange', ['min_version' => '1.0.0']),
        ...queryBuilderRule('installed_version', 'inRange', ['max_version' => '2.0.0']),
    ]],
]);

it('creates a board from a vulnerability with the currently affected projects', function () {
    [$affected, $stale, $other] = collect(['Affected', 'Stale', 'Other'])->map(fn (string $name): Project => Project::factory()->create(['name' => $name]));
    $vulnerability = Vulnerability::factory()->create();
    $environment = Environment::factory()->for($affected)->create();
    mcpFinding($environment, $vulnerability);
    $staleEnvironment = Environment::factory()->for($stale)->create();
    mcpFinding($staleEnvironment, $vulnerability);
    AuditRun::factory()->for($staleEnvironment)->create(['started_at' => now()->addHour()]);
    mcpFinding(Environment::factory()->for($other)->create(), Vulnerability::factory()->create());

    Livewire::test(ViewVulnerability::class, ['record' => $vulnerability->id])
        ->callAction('createBoard', ['name' => 'Patch it'])
        ->assertHasNoFormErrors()
        ->assertRedirect();

    $board = Board::query()->sole();
    expect($board->criteria)->toBe(['vulnerability_id' => $vulnerability->id])
        ->and($board->projects->modelKeys())->toBe([$affected->id])
        ->and($board->criteriaSummary())->toBe($vulnerability->source_id)
        ->and($board->affectedProjectIds())->toBe([$affected->id])
        ->and($board->affectedInstallIds())->toBe([]);

    AuditRun::factory()->for($environment)->create(['started_at' => now()->addHour()]);
    app(CurrentAuditRuns::class)->forget();

    expect($board->affectedProjectIds())->toBe([]);

    $vulnerability->delete();

    expect($board->affectedProjectIds())->toBeNull()
        ->and($board->criteriaSummary())->toBeNull();
});

it('disables the action for a vulnerability that affects no project', function () {
    Livewire::test(ViewVulnerability::class, ['record' => Vulnerability::factory()->create()->id])
        ->assertActionDisabled('createBoard');
});
