<?php

namespace App\Console\Commands\Outreach;

use App\Services\Outreach\Import\ContactImporter;
use App\Services\Outreach\OutreachRunner;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * Every minute (scheduler). In "cron" mode (default) it does the work itself, so no queue worker
 * is needed: starts due campaigns and resolves their audience, sends due emails (rate + daily
 * limit; nothing while sending is disabled), closes finished campaigns, then analyzes uploaded
 * files and imports confirmed ones until its time budget is used. In "queue" mode it hands the
 * same work to queue jobs. Safe to overlap: duplicates are stopped by claims and unique keys.
 */
class RunOutreach extends Command
{
    protected $signature = 'outreach:run {--seconds= : Time budget (default OUTREACH_RUN_SECONDS)}';

    protected $description = 'Resume contact imports, start due outreach campaigns and dispatch due emails';

    public function handle(OutreachRunner $runner, ContactImporter $importer): int
    {
        $start = microtime(true);
        $budget = max(5, (int) ($this->option('seconds') ?: config('outreach.run_seconds')));
        // One run at a time, whether started by the scheduler, an admin page (OutreachAutoRun) or by hand.
        $lock = Cache::lock('outreach:run', $budget + 60);
        if (! $lock->get()) {
            $this->info('[skip] another outreach:run is in progress');

            return self::SUCCESS;
        }
        try {
            return $this->work($runner, $importer, $start, $budget);
        } finally {
            $lock->release();
        }
    }

    private function work(OutreachRunner $runner, ContactImporter $importer, float $start, int $budget): int
    {
        $resumed = $importer->resumeStale(); // queue mode only
        // Campaigns first (quick, time-sensitive), then imports with the time that is left.
        $started = $runner->startDue();
        $sent = $runner->dispatchDue($start + $budget / 2);
        $runner->finalize();
        $imports = ContactImporter::queued() ? ['analyzed' => 0, 'processed' => 0] : $importer->runPending($start + $budget);
        $this->info(sprintf('[%s] imports: %d analyzed, %d processed, %d resumed · campaigns: %d started · emails: %d %s%s',
            config('outreach.processing'), $imports['analyzed'], $imports['processed'], $resumed, $started, $sent,
            ContactImporter::queued() ? 'dispatched' : 'sent', config('outreach.sending_enabled') ? '' : ' (sending disabled)'));

        return self::SUCCESS;
    }
}
