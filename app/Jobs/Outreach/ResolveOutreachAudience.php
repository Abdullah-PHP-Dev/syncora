<?php

namespace App\Jobs\Outreach;

use App\Services\Outreach\OutreachRunner;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Turns a campaign's audience into one delivery row per eligible contact (claimed first: a retry is harmless). */
class ResolveOutreachAudience implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(public int $campaignId) {}

    public function handle(OutreachRunner $runner): void
    {
        $runner->resolve($this->campaignId);
    }
}
