<?php

use Livewire\Livewire;
use Statikbe\FilamentVoight\Enums\AuditRunTrigger;
use Statikbe\FilamentVoight\Mcp\McpAccess;
use Statikbe\FilamentVoight\Models\AuditFinding;
use Statikbe\FilamentVoight\Models\AuditRun;
use Statikbe\FilamentVoight\Models\Environment;
use Statikbe\FilamentVoight\Models\Vulnerability;
use Statikbe\FilamentVoight\Notifications\AuditSummary;
use Statikbe\FilamentVoight\Resources\PackageResource\Schemas\PackageInfolistSchema;
use Statikbe\FilamentVoight\Services\BoardService;
use Statikbe\FilamentVoight\Services\Mcp\CurrentFindings;
use Statikbe\FilamentVoight\Services\RecordEnvironmentAuditRunsService;
use Statikbe\FilamentVoight\Widgets\ActiveFindingsWidget;

beforeEach(function () {
    $this->actingAs(mcpUser());
    $this->environment = Environment::factory()->create(['name' => 'production']);
    $this->vulnerability = Vulnerability::factory()->critical()->create();
    $this->finding = mcpFinding($this->environment, $this->vulnerability);
});

it('keeps the findings of the last completed run current while a later run failed or is running', function (string $state) {
    AuditRun::factory()->for($this->environment)->{$state}()->create(['started_at' => now()]);
    $project = $this->environment->project;
    $board = app(BoardService::class)->create(auth()->user(), 'Upgrade', [$project->id], criteria: ['vulnerability_id' => $this->vulnerability->id]);
    $activeFindings = new ReflectionMethod(PackageInfolistSchema::class, 'activeFindingsLabel');

    expect(AuditFinding::constrainToCurrent(AuditFinding::query())->pluck('id')->all())->toBe([$this->finding->id])
        ->and($board->affectedProjectIds())->toBe([$project->id])
        ->and(AuditSummary::fromProjectOutstanding($project, 0.0)->totalFindings)->toBe(1)
        ->and(CurrentFindings::query(McpAccess::local())->count())->toBe(1)
        ->and($activeFindings->invoke(null, $this->finding->package))->toBe('1');

    Livewire::test(ActiveFindingsWidget::class)->assertCanSeeTableRecords([$this->finding]);
})->with(['failed', 'running']);

it('sees a run recorded earlier in the same process', function () {
    expect(AuditFinding::constrainToCurrent(AuditFinding::query())->exists())->toBeTrue();

    app(RecordEnvironmentAuditRunsService::class)->record($this->environment, [], [], [], AuditRunTrigger::PostSync);

    expect(AuditFinding::constrainToCurrent(AuditFinding::query())->exists())->toBeFalse();
});
