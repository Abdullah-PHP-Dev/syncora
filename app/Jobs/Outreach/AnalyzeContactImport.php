<?php

namespace App\Jobs\Outreach;

use App\Services\Outreach\Import\ContactImporter;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Reads an uploaded file and stages its rows for the preview (re-runnable: it starts from scratch). */
class AnalyzeContactImport implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(public int $importId, public bool $keepMapping = false) {}

    public function handle(ContactImporter $importer): void
    {
        $importer->analyze($this->importId, $this->keepMapping);
    }
}
