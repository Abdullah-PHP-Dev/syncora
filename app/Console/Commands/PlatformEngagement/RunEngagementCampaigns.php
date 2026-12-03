<?php

namespace App\Console\Commands\PlatformEngagement;

use App\Services\PlatformEngagement\CampaignRunner;
use Illuminate\Console\Command;

/**
 * Every minute: start campaign runs that are due (one per period), hand due emails to the
 * engagement queue at the configured rate, and close finished runs. Safe to overlap or
 * repeat - duplicates are stopped by unique keys, not by timing.
 */
class RunEngagementCampaigns extends Command
{
    protected $signature = 'engagement:run';

    protected $description = 'Start due Platform Engagement campaign runs and dispatch due emails';

    public function handle(CampaignRunner $runner): int
    {
        $started = $runner->startDue();
        $dispatched = $runner->dispatchDue();
        $runner->finalize();
        $this->info("Started {$started['started']} run(s), missed {$started['missed']}, dispatched {$dispatched} email(s).");

        return self::SUCCESS;
    }
}
