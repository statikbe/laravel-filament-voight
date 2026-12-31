<?php

namespace Statikbe\FilamentVoight\Support;

use Statikbe\FilamentVoight\Facades\FilamentVoight;

/**
 * Remembers the ids of the runs whose findings are current, as the correlated subquery is slow on
 * shared hosting. Bound as scoped, so every request and every queued job starts fresh.
 */
class CurrentAuditRuns
{
    /** @var list<string>|null */
    private ?array $ids = null;

    /**
     * @return list<string>
     */
    public function ids(): array
    {
        return $this->ids ??= array_values(FilamentVoight::config()->getAuditRunModel()::latestCompletedIdsPerEnvironment()->pluck('id')->all());
    }

    public function forget(): void
    {
        $this->ids = null;
    }
}
