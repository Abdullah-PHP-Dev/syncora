<?php

namespace App\Jobs\PlatformEngagement;

use App\Services\PlatformEngagement\CampaignRunner;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Sends one engagement email. Never retried by the queue: CampaignRunner::send records the
 * attempt and puts a failed send back on the schedule itself, after claiming the row, so the
 * same email can't go out twice.
 */
class SendEngagementEmail implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 120;

    public function __construct(public int $deliveryId) {}

    public function handle(CampaignRunner $runner): void
    {
        $runner->send($this->deliveryId);
    }
}
