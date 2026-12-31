<?php

namespace Statikbe\FilamentVoight\Notifications;

use Filament\Resources\Resource as FilamentResource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Statikbe\FilamentVoight\Enums\PackageType;
use Statikbe\FilamentVoight\Enums\Severity;
use Statikbe\FilamentVoight\Facades\FilamentVoight;
use Statikbe\FilamentVoight\Models\AuditFinding;
use Statikbe\FilamentVoight\Models\AuditRun;
use Statikbe\FilamentVoight\Models\Project;
use Statikbe\FilamentVoight\Resources\AuditRunResource;
use Statikbe\FilamentVoight\Resources\ProjectResource;

final readonly class AuditSummary
{
    /**
     * @param  array<string>  $environmentNames
     * @param  array<string, array{label: string, total: int, severityCounts: array<string, int>, fixableCount: int, topFindings: array<int, array{package: string, summary: string, severity: Severity, score: float, installed_version: string|null, fixed_version: string|null}>}>  $sections  keyed by PackageType value in enum order, types without findings omitted; severityCounts keyed by Severity value, critical first, zero buckets omitted
     */
    public function __construct(
        public string $projectName,
        public string $projectCode,
        public array $environmentNames,
        public int $totalFindings,
        public array $sections,
        public string $detailUrl,
        public string $detailLabel,
        public string $projectUrl,
        public Carbon $generatedAt,
    ) {}

    public static function fromAuditRun(AuditRun $auditRun, float $severityThreshold): self
    {
        return self::fromRunFindings($auditRun, self::findingsForRun($auditRun, $severityThreshold));
    }

    /**
     * The run's findings at or above the threshold, ready to be narrowed down
     * before a summary is built from them.
     *
     * @param  array<int, PackageType>|null  $packageTypes  null means every type
     * @return Collection<int, AuditFinding>
     */
    public static function findingsForRun(AuditRun $auditRun, float $severityThreshold, ?array $packageTypes = null): Collection
    {
        return $auditRun->auditFindings()
            ->whereHas('vulnerability', fn (Builder $query): Builder => $query->where('vulnerability_score', '>=', $severityThreshold))
            ->when($packageTypes !== null, fn (Builder $query): Builder => $query->whereHas('package', fn (Builder $query): Builder => $query->whereIn('type', $packageTypes)))
            ->with(['vulnerability', 'package'])
            ->get();
    }

    /**
     * Summarise an explicit subset of a run's findings.
     *
     * @param  Collection<int, AuditFinding>  $findings
     */
    public static function fromRunFindings(AuditRun $auditRun, Collection $findings): self
    {
        return self::build(
            $auditRun->environment->project,
            [$auditRun->environment->name],
            $findings,
            self::alertsPanelUrl(AuditRunResource::class, $auditRun),
            voightTrans('notifications.common.view_audit_run'),
        );
    }

    /**
     * @param  array<int, PackageType>|null  $packageTypes  null means every type
     */
    public static function fromProjectOutstanding(Project $project, float $severityThreshold, ?array $packageTypes = null): self
    {
        $findings = $project->findings()
            ->whereIn('voight_audit_findings.audit_run_id', AuditRun::latestCompletedIdsPerEnvironment())
            ->whereHas('vulnerability', fn (Builder $query): Builder => $query->where('vulnerability_score', '>=', $severityThreshold))
            ->when($packageTypes !== null, fn (Builder $query): Builder => $query->whereHas('package', fn (Builder $query): Builder => $query->whereIn('type', $packageTypes)))
            ->with(['vulnerability', 'package', 'auditRun.environment'])
            ->get();

        $environmentNames = $findings
            ->map(fn (AuditFinding $finding): string => $finding->auditRun->environment->name)
            ->unique()
            ->values()
            ->all();

        // A digest summarises the latest completed run of every environment, so there is no
        // single run it could honestly link to.
        return self::build(
            $project,
            $environmentNames,
            $findings,
            self::alertsPanelUrl(ProjectResource::class, $project),
            voightTrans('notifications.common.view_project'),
        );
    }

    public function hasFindings(): bool
    {
        return $this->totalFindings > 0;
    }

    public function environmentList(): string
    {
        return implode(', ', $this->environmentNames);
    }

    /**
     * Absolute link into the panel that sends the alerts, since notifications are rendered off-request.
     *
     * @param  class-string<FilamentResource>  $resource
     */
    private static function alertsPanelUrl(string $resource, Model $record): string
    {
        return $resource::getUrl(
            'view',
            ['record' => $record],
            isAbsolute: true,
            panel: FilamentVoight::config()->getAlertsPanelId(),
        );
    }

    /**
     * @param  array<string>  $environmentNames
     * @param  Collection<int, AuditFinding>  $findings
     * @param  string  $detailUrl  Where this particular summary came from — a run for immediate alerts, the project for digests.
     * @param  string  $detailLabel  Call to action matching $detailUrl.
     */
    private static function build(
        Project $project,
        array $environmentNames,
        Collection $findings,
        string $detailUrl,
        string $detailLabel,
    ): self {
        $sections = [];

        foreach (PackageType::cases() as $type) {
            $typeFindings = $findings->filter(fn (AuditFinding $finding): bool => $finding->package->type === $type);

            if ($typeFindings->isEmpty()) {
                continue;
            }

            $severityCounts = [];

            foreach ([Severity::Critical, Severity::High, Severity::Medium, Severity::Low, Severity::None] as $severity) {
                $count = $typeFindings
                    ->filter(fn (AuditFinding $finding): bool => $finding->vulnerability->severity === $severity)
                    ->count();

                if ($count > 0) {
                    $severityCounts[$severity->value] = $count;
                }
            }

            $sections[$type->value] = [
                'label' => $type->label(),
                'total' => $typeFindings->count(),
                'severityCounts' => $severityCounts,
                'fixableCount' => $typeFindings->filter(fn (AuditFinding $finding): bool => filled($finding->fixed_version))->count(),
                'topFindings' => $typeFindings
                    ->sortByDesc(fn (AuditFinding $finding): float => (float) $finding->vulnerability->vulnerability_score)
                    ->take(3)
                    ->map(fn (AuditFinding $finding): array => [
                        'package' => $finding->package->name,
                        'summary' => $finding->vulnerability->summary,
                        'severity' => $finding->vulnerability->severity,
                        'score' => (float) $finding->vulnerability->vulnerability_score,
                        'installed_version' => $finding->installed_version,
                        'fixed_version' => $finding->fixed_version,
                    ])
                    ->values()
                    ->all(),
            ];
        }

        return new self(
            projectName: $project->name ?? $project->project_code,
            projectCode: $project->project_code,
            environmentNames: $environmentNames,
            totalFindings: $findings->count(),
            sections: $sections,
            detailUrl: $detailUrl,
            detailLabel: $detailLabel,
            projectUrl: self::alertsPanelUrl(ProjectResource::class, $project),
            generatedAt: now(),
        );
    }
}
