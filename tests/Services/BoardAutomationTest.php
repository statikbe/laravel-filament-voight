<?php

use Statikbe\FilamentVoight\Enums\BoardColumn;
use Statikbe\FilamentVoight\Enums\SyncWarning;
use Statikbe\FilamentVoight\Jobs\MoveBoardCardsJob;
use Statikbe\FilamentVoight\Models\AuditFinding;
use Statikbe\FilamentVoight\Models\AuditRun;
use Statikbe\FilamentVoight\Models\Board;
use Statikbe\FilamentVoight\Models\BoardCardMove;
use Statikbe\FilamentVoight\Models\DependencySync;
use Statikbe\FilamentVoight\Models\Environment;
use Statikbe\FilamentVoight\Models\EnvironmentPackage;
use Statikbe\FilamentVoight\Models\EnvironmentVulnerability;
use Statikbe\FilamentVoight\Models\Project;
use Statikbe\FilamentVoight\Models\Vulnerability;
use Statikbe\FilamentVoight\Models\VulnerablePackageRange;
use Statikbe\FilamentVoight\Services\BoardService;

beforeEach(function () {
    $this->owner = mcpUser();
    $this->project = Project::factory()->create();
    $this->vulnerability = Vulnerability::factory()->create();
    $this->board = app(BoardService::class)->create($this->owner, 'Patch it', [$this->project->id], criteria: ['vulnerability_id' => $this->vulnerability->id]);
});

/**
 * Environments with the state of the vulnerability; null means a scan never found it.
 *
 * @param  array<string, bool|string|null>  $states  environment name => is fixed, or "unscanned" or "no upload"
 */
function vulnerabilityHistory(array $states): void
{
    foreach ($states as $name => $isFixed) {
        $environment = Environment::factory()->for(test()->project)->create(['name' => $name]);

        if (is_bool($isFixed)) {
            EnvironmentVulnerability::factory()->for($environment)->for(test()->vulnerability)->create(['fixed_at' => $isFixed ? now() : null]);

            continue;
        }

        if ($isFixed !== 'unscanned') {
            if ($isFixed === null) {
                DependencySync::factory()->for($environment)->create(['synced_at' => now()->subHour()]);
            }

            // Also without an upload: the nightly sweep records a completed run then.
            AuditRun::factory()->for($environment)->create();
        }
    }
}

function installVulnerablePackage(Environment $environment, string $version): void
{
    $installed = EnvironmentPackage::factory()->for($environment)->create(['version' => $version]);
    VulnerablePackageRange::factory()->for($installed->package)->for(test()->vulnerability)->create();
}

function runAutomation(string $environmentName): AuditRun
{
    $environment = Environment::query()->where('name', $environmentName)->sole();
    $auditRun = AuditRun::factory()->for($environment)->create();

    MoveBoardCardsJob::dispatchSync($environment->id, [test()->vulnerability->id], $auditRun->id);

    return $auditRun;
}

function cardColumn(Board $board): string
{
    return $board->projects()->sole()->pivot->column;
}

it('moves the card to where the environments say it belongs', function (array $states, string $changed, BoardColumn $from, BoardColumn $to) {
    vulnerabilityHistory($states);
    $this->board->projects()->updateExistingPivot($this->project->id, ['column' => $from]);

    $auditRun = runAutomation($changed);
    runAutomation($changed);

    expect(cardColumn($this->board))->toBe($to->value);

    if ($from === $to) {
        expect(BoardCardMove::query()->exists())->toBeFalse();

        return;
    }

    $move = BoardCardMove::query()->sole();
    expect($move->from_column)->toBe($from->value)
        ->and($move->to_column)->toBe($to->value)
        ->and($move->is_automatic)->toBeTrue()
        ->and($move->user_id)->toBeNull()
        ->and($move->audit_run_id)->toBe($auditRun->id);
})->with([
    'production fixed' => [['production' => true], 'production', BoardColumn::ToDo, BoardColumn::Done],
    'production fixed, staging open' => [['production' => true, 'staging' => false], 'production', BoardColumn::ToDo, BoardColumn::Done],
    'staging fixed, production open' => [['production' => false, 'staging' => true], 'staging', BoardColumn::ToDo, BoardColumn::InProgress],
    'staging fixed, production never had it' => [['production' => null, 'staging' => true], 'staging', BoardColumn::ToDo, BoardColumn::Done],
    'staging fixed, production never scanned' => [['production' => 'unscanned', 'staging' => true], 'staging', BoardColumn::ToDo, BoardColumn::InProgress],
    'staging fixed, production without upload' => [['production' => 'no upload', 'staging' => true], 'staging', BoardColumn::ToDo, BoardColumn::InProgress],
    'one of two productions fixed' => [['production' => true, 'live' => false], 'production', BoardColumn::ToDo, BoardColumn::InProgress],
    'no production environment' => [['staging' => true], 'staging', BoardColumn::ToDo, BoardColumn::InProgress],
    'back in production' => [['production' => false], 'production', BoardColumn::Done, BoardColumn::ToDo],
    'back in production, staging fixed' => [['production' => false, 'staging' => true], 'production', BoardColumn::Done, BoardColumn::InProgress],
    'back in staging only' => [['production' => true, 'staging' => false], 'staging', BoardColumn::Done, BoardColumn::Done],
    'open in production, card not done' => [['production' => false], 'production', BoardColumn::InProgress, BoardColumn::InProgress],
]);

it('treats a custom column like in progress', function (bool $isFixed, BoardColumn | string $expected) {
    vulnerabilityHistory(['production' => $isFixed, 'staging' => true]);
    if (! $isFixed) {
        // Staging fixed, production open: the automatic result is "in progress".
        $changed = 'staging';
    }
    app(BoardService::class)->saveColumns($this->board, [['name' => 'Review']], $this->owner);
    [$review] = array_column($this->board->refresh()->customColumns(), 'id');
    $this->board->projects()->updateExistingPivot($this->project->id, ['column' => $review]);

    runAutomation($changed ?? 'production');

    expect(cardColumn($this->board))->toBe($expected === 'custom' ? $review : $expected->value);
})->with([
    'stays when only a part is fixed' => [false, 'custom'],
    'still moves to done' => [true, BoardColumn::Done],
]);

it('needs a conclusive last scan of a production environment without history', function (Closure $change) {
    vulnerabilityHistory(['production' => null, 'staging' => true]);
    $change(Environment::query()->where('name', 'production')->sole());

    runAutomation('staging');

    expect(cardColumn($this->board))->toBe(BoardColumn::InProgress->value);
})->with([
    'the last upload has warnings' => [fn (Environment $production) => $production->dependencySyncs()->update(['warnings' => [['code' => SyncWarning::LockfileUnreadable->value, 'context' => []]]])],
    'the last upload failed' => [fn (Environment $production) => DependencySync::factory()->for($production)->failed()->create(['created_at' => now()->addMinute()])],
    'the last upload is not scanned yet' => [fn (Environment $production) => DependencySync::factory()->for($production)->create(['created_at' => now()->addMinute()])],
    'the installed version is a branch' => [fn (Environment $production) => installVulnerablePackage($production, 'dev-main')],
    'the installed version is a numbered branch' => [fn (Environment $production) => installVulnerablePackage($production, '2.x-dev')],
    'the installed version is a git locator' => [fn (Environment $production) => installVulnerablePackage($production, 'github:lodash/lodash#abc')],
]);

it('keeps the card out of done when the last run of production found the vulnerability, before a history was kept', function () {
    vulnerabilityHistory(['production' => null, 'staging' => true]);
    $production = Environment::query()->where('name', 'production')->sole();
    AuditFinding::factory()->for($production->auditRuns()->sole())->for($this->vulnerability)->create();

    runAutomation('staging');

    expect(cardColumn($this->board))->toBe(BoardColumn::InProgress->value)
        ->and($production->environmentVulnerabilities()->exists())->toBeFalse();
});

it('leaves archived boards and boards of something else alone', function () {
    vulnerabilityHistory(['production' => true]);
    $this->board->update(['archived_at' => now()]);
    $other = app(BoardService::class)->create($this->owner, 'Other', [$this->project->id], criteria: ['vulnerability_id' => Vulnerability::factory()->create()->id]);
    $byPackage = app(BoardService::class)->create($this->owner, 'By package', [$this->project->id], criteria: ['package_id' => ['x']]);

    runAutomation('production');

    foreach ([$this->board, $other, $byPackage] as $board) {
        expect(cardColumn($board))->toBe(BoardColumn::ToDo->value);
    }
});

it('keeps the history of a deleted run', function () {
    vulnerabilityHistory(['production' => true]);
    runAutomation('production')->delete();

    expect(BoardCardMove::query()->sole()->is_automatic)->toBeTrue()
        ->and(BoardCardMove::query()->sole()->audit_run_id)->toBeNull();
});
