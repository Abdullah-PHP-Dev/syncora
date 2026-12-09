<?php

namespace App\Jobs\Outreach;

use App\Services\Outreach\OutreachRunner;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Sends one outreach email. Never retried by the queue: OutreachRunner::send claims the row
 * before mailing and reschedules temporary failures itself, so an email can't go out twice.
 */
class SendOutreachEmail implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 120;

    public function __construct(public int $deliveryId) {}

    public function handle(OutreachRunner $runner): void
    {
        $runner->send($this->deliveryId);
    }
}
