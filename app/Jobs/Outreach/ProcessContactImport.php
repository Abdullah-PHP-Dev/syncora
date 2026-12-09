<?php

namespace App\Jobs\Outreach;

use App\Services\Outreach\Import\ContactImporter;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Imports confirmed rows for a bounded time, then hands over to the next job. Interrupted
 * work resumes from the saved cursor (outreach:run picks up imports that went quiet).
 */
class ProcessContactImport implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 300;

    public function __construct(public int $importId) {}

    public function handle(ContactImporter $importer): void
    {
        if ($importer->process($this->importId)) {
            self::dispatch($this->importId)->onQueue(config('outreach.queue'));
        }
    }
}
