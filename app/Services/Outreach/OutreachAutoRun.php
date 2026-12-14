<?php

namespace App\Services\Outreach;

use App\Models\Outreach\ExternalContactImport;
use App\Models\Outreach\OutreachCampaign;
use App\Services\Outreach\Import\ContactImporter;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Runs pending outreach work right after an admin request's response is sent (Laravel defer), so
 * uploads, imports and launches move on their own without waiting for the scheduler or a worker.
 * The scheduler (outreach:run every minute) stays the safety net for when nobody has a page open.
 * outreach:run holds a lock, so this and the scheduler never run the work at the same time.
 */
class OutreachAutoRun
{
    /** A web run stays short: PHP-FPM workers are shared with visitors. The scheduler does the long runs. */
    public const WEB_SECONDS = 20;

    public static function kick(): void
    {
        if (! config('outreach.auto_run', true) || ContactImporter::queued()) {
            return;
        }
        // At most one kick per 10 seconds (the import page polls every few seconds).
        if (! Cache::add('outreach:auto-run:kick', 1, 10) || ! self::hasWork()) {
            return;
        }
        defer(function () {
            ignore_user_abort(true);
            @set_time_limit(self::WEB_SECONDS + 30);
            rescue(function () {
                Artisan::call('outreach:run', ['--seconds' => self::WEB_SECONDS]);
                // One line per run (runs only when there is work): shows the auto-run is working.
                Log::info('outreach auto-run: '.trim(Artisan::output()));
            }, null, true);
        });
    }

    public static function hasWork(): bool
    {
        return ExternalContactImport::whereIn('status', ['analyzing', 'queued', 'processing'])->exists()
            || OutreachCampaign::where('status', 'scheduled')->where('scheduled_at', '<=', now())->exists()
            || OutreachCampaign::where('status', 'sending')->exists();
    }
}
