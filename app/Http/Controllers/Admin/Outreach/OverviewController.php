<?php

namespace App\Http\Controllers\Admin\Outreach;

use App\Http\Controllers\Controller;
use App\Models\Outreach\ExternalContact;
use App\Models\Outreach\ExternalContactImport;
use App\Models\Outreach\OutreachCampaign;
use App\Services\Outreach\OutreachStats;

class OverviewController extends Controller
{
    public function __invoke(OutreachStats $stats)
    {
        $kpis = [
            'total' => ExternalContact::count(),
            'new' => ExternalContact::where('created_at', '>=', now()->subDays(30))->count(),
            'eligible' => ExternalContact::eligible()->count(),
            'unsubscribed' => ExternalContact::where('status', 'unsubscribed')->count(),
            'invalid' => ExternalContact::whereIn('status', ['bounced', 'complained'])->count(),
            'invalid_rows' => (int) ExternalContactImport::where('status', 'completed')->where('created_at', '>=', now()->subDays(30))->sum('invalid_rows'),
        ];

        return view('admin.outreach.overview', [
            'kpis' => $kpis,
            'imports' => ExternalContactImport::with('creator')->latest('id')->limit(5)->get(),
            'campaigns' => OutreachCampaign::latest('id')->limit(5)->get(),
            'recent' => ExternalContact::latest('id')->limit(6)->get(),
            'analytics' => $stats->for(),
        ]);
    }
}
