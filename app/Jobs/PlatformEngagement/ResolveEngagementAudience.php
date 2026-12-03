<?php

namespace App\Jobs\PlatformEngagement;

use App\Services\PlatformEngagement\CampaignRunner;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/** Turns one run's audience into delivery rows (CampaignRunner::resolve claims the run first, so a retry is harmless). */
class ResolveEngagementAudience implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(public int $executionId) {}

    public function handle(CampaignRunner $runner): void
    {
        $runner->resolve($this->executionId);
    }
}
