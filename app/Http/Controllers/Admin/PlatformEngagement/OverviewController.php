<?php

namespace App\Http\Controllers\Admin\PlatformEngagement;

use App\Http\Controllers\Controller;
use App\Models\PlatformEngagement\EngagementCampaign;
use App\Models\PlatformEngagement\EngagementDelivery;
use App\Models\PlatformEngagement\EngagementExecution;
use App\Services\PlatformEngagement\ScheduleCalculator;

/**
 * Overview. Only what is really known: "sent" = accepted by the mail server. Delivered,
 * opens and clicks need provider events (Phase 3) and are shown as not available.
 */
class OverviewController extends Controller
{
    public function __invoke(ScheduleCalculator $schedule)
    {
        $since = now()->subDays(30);
        $deliveries = EngagementDelivery::where('created_at', '>=', $since)->selectRaw('status, COUNT(*) as n')->groupBy('status')->pluck('n', 'status');

        return view('admin.platform-engagement.overview', [
            'stats' => [
                'campaigns' => EngagementCampaign::where('status', '!=', 'archived')->count(),
                'active' => EngagementCampaign::where('status', 'active')->count(),
                'sent' => (int) ($deliveries['sent'] ?? 0),
                'queued' => (int) (($deliveries['queued'] ?? 0) + ($deliveries['sending'] ?? 0)),
                'failed' => (int) ($deliveries['failed'] ?? 0),
                'skipped' => (int) ($deliveries['skipped'] ?? 0),
            ],
            'upcoming' => EngagementCampaign::with('category')->where('status', 'active')->whereNotNull('next_run_at')->orderBy('next_run_at')->limit(8)->get(),
            'recent' => EngagementExecution::with('campaign:id,name')->latest('id')->limit(8)->get(),
            'schedule' => $schedule,
            'mailer' => config('engagement.mailer') ?: config('mail.default'),
        ]);
    }
}
