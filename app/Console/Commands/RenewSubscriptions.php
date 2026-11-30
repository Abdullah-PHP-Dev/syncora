<?php

namespace App\Console\Commands;

use App\Services\SubscriptionRenewalService;
use Illuminate\Console\Command;

/** Charge saved cards for plans that renew automatically today or tomorrow (SubscriptionRenewalService). */
class RenewSubscriptions extends Command
{
    protected $signature = 'subscriptions:renew';

    protected $description = 'Renew subscriptions with automatic renewal on their saved card';

    public function handle(SubscriptionRenewalService $renewals): int
    {
        $counts = $renewals->renewDue();
        $this->info("Renewed {$counts['renewed']}, failed {$counts['failed']}, skipped {$counts['skipped']}.");

        return self::SUCCESS;
    }
}
