<?php

namespace App\Jobs\Growth;

use App\Services\Growth\GrowthAnalyzer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** One short step of a growth analysis; queues the next one. The analyzer claims steps, so a repeated job is harmless. */
class RunGrowthStep implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 3;

    public int $timeout = 80;

    public array $backoff = [5, 20];

    public function __construct(public int $analysisId, public ?string $only = null)
    {
        $this->onQueue(config('growth.queue'));
    }

    public function handle(GrowthAnalyzer $analyzer): void
    {
        if ($analyzer->step($this->analysisId, $this->only)) {
            self::dispatch($this->analysisId, $this->only);
        }
    }
}
