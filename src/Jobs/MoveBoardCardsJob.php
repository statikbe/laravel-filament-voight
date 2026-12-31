<?php

namespace Statikbe\FilamentVoight\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Statikbe\FilamentVoight\Services\BoardService;

/**
 * Moves the cards of vulnerability boards after an audit run opened or fixed those vulnerabilities in an environment.
 * Takes ids, so a run deleted in the meantime does not lose the moves.
 */
class MoveBoardCardsJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 3;

    /**
     * @param  array<int, string>  $vulnerabilityIds
     */
    public function __construct(
        public string $environmentId,
        public array $vulnerabilityIds,
        public string $auditRunId,
    ) {
        $this->afterCommit();
    }

    public function handle(BoardService $boards): void
    {
        $boards->moveCardsAutomatically($this->environmentId, $this->vulnerabilityIds, $this->auditRunId);
    }
}
