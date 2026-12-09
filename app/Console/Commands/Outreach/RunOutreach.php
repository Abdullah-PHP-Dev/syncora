<?php

namespace App\Console\Commands\Outreach;

use App\Services\Outreach\Import\ContactImporter;
use App\Services\Outreach\OutreachRunner;
use Illuminate\Console\Command;

/**
 * Every minute: resume contact imports whose worker stopped, start campaigns that are due,
 * hand due emails to the outreach queue (rate + daily limit; nothing while sending is
 * disabled) and close finished campaigns. Safe to overlap: duplicates are stopped by claims
 * and unique keys, not by timing.
 */
class RunOutreach extends Command
{
    protected $signature = 'outreach:run';

    protected $description = 'Resume contact imports, start due outreach campaigns and dispatch due emails';

    public function handle(OutreachRunner $runner, ContactImporter $importer): int
    {
        $resumed = $importer->resumeStale();
        $started = $runner->startDue();
        $dispatched = $runner->dispatchDue();
        $runner->finalize();
        $this->info("Resumed {$resumed} import(s), started {$started} campaign(s), dispatched {$dispatched} email(s)".(config('outreach.sending_enabled') ? '.' : ' (sending disabled).'));

        return self::SUCCESS;
    }
}
