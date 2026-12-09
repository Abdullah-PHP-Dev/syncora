<?php

namespace App\Jobs\Outreach;

use App\Services\Outreach\OutreachEvents;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Verified, normalized provider events → stored once each (duplicates are ignored, so retries are safe). */
class RecordOutreachEvents implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public array $backoff = [30, 120];

    public function __construct(public array $events) {}

    public function handle(OutreachEvents $events): void
    {
        foreach ($this->events as $event) {
            $events->record($event);
        }
    }
}
