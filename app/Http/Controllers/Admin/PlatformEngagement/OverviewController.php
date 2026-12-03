<?php

namespace App\Http\Controllers\Admin\PlatformEngagement;

use App\Http\Controllers\Controller;
use App\Models\PlatformEngagement\EngagementCampaign;
use App\Models\PlatformEngagement\EngagementExecution;
use App\Services\PlatformEngagement\Analytics\CampaignStats;
use App\Services\PlatformEngagement\ScheduleCalculator;

/**
 * Overview (last 30 days). Only what is really known: "sent" = accepted by the mail server;
 * delivered, bounces, complaints, opens and clicks only from verified provider events.
 */
class OverviewController extends Controller
{
    public function __invoke(ScheduleCalculator $schedule, CampaignStats $stats)
    {
        return view('admin.platform-engagement.overview', [
            'stats' => [
                'campaigns' => EngagementCampaign::where('status', '!=', 'archived')->count(),
                'active' => EngagementCampaign::where('status', 'active')->count(),
            ],
            'analytics' => $stats->for(['since' => now()->subDays(30)]),
            'upcoming' => EngagementCampaign::with('category')->where('status', 'active')->whereNotNull('next_run_at')->orderBy('next_run_at')->limit(8)->get(),
            'recent' => EngagementExecution::with('campaign:id,name')->latest('id')->limit(8)->get(),
            'schedule' => $schedule,
            'mailer' => config('engagement.mailer') ?: config('mail.default'),
        ]);
    }
}
