<?php

namespace Statikbe\FilamentVoight\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Statikbe\FilamentVoight\Models\NightlySweep;

/**
 * The nightly scan recorded its results for every environment in the sweep.
 * Fired after those results are committed, and not when the sweep fails.
 */
class NightlyScanCompleted
{
    use Dispatchable;
    use SerializesModels;

    public function __construct(
        public NightlySweep $sweep,
    ) {}
}
