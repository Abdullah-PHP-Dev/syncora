<?php

namespace App\Jobs\PlatformEngagement;

use App\Services\PlatformEngagement\Analytics\EventRecorder;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Verified, normalized provider events → stored once each (safe to retry: duplicates are ignored). */
class RecordEngagementEvents implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public array $backoff = [30, 120];

    /** @param array<int, array> $events normalized by SendGridEvents::normalize */
    public function __construct(public array $events) {}

    public function handle(EventRecorder $recorder): void
    {
        foreach ($this->events as $event) {
            $recorder->record($event);
        }
    }
}
