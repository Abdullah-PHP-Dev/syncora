<?php

namespace App\Http\Controllers\Admin\PlatformEngagement;

use App\Http\Controllers\Controller;
use App\Models\PlatformEngagement\EngagementDelivery;
use App\Models\PlatformEngagement\EngagementExecution;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Run history: each run's counts, why people were skipped, and every delivery. */
class ExecutionController extends Controller
{
    public function index(Request $request)
    {
        $filters = $request->validate(['status' => ['nullable', Rule::in(['pending', 'resolving', 'sending', 'completed', 'failed', 'missed'])], 'campaign' => ['nullable', 'integer']]);
        $executions = EngagementExecution::with('campaign:id,name', 'starter:id,name')
            ->when($filters['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($filters['campaign'] ?? null, fn ($q, $id) => $q->where('engagement_campaign_id', $id))
            ->latest('id')->paginate(25)->withQueryString();

        return view('admin.platform-engagement.executions.index', ['executions' => $executions, 'filters' => $filters]);
    }

    public function show(Request $request, EngagementExecution $execution)
    {
        $filters = $request->validate(['status' => ['nullable', Rule::in(['queued', 'sending', 'sent', 'failed', 'skipped'])], 'reason' => ['nullable', 'string', 'max:40'], 'q' => ['nullable', 'string', 'max:191']]);
        $execution->load('campaign.category', 'starter:id,name');
        $reasons = EngagementDelivery::where('engagement_execution_id', $execution->id)->whereNotNull('reason')
            ->selectRaw('reason, COUNT(*) as n')->groupBy('reason')->orderByDesc('n')->pluck('n', 'reason');
        $deliveries = EngagementDelivery::where('engagement_execution_id', $execution->id)
            ->when($filters['status'] ?? null, fn ($q, $s) => $q->where('status', $s))
            ->when($filters['reason'] ?? null, fn ($q, $r) => $q->where('reason', $r))
            ->when($filters['q'] ?? null, fn ($q, $term) => $q->where('email', 'like', '%'.addcslashes($term, '%_\\').'%'))
            ->orderBy('id')->paginate(50)->withQueryString();

        return view('admin.platform-engagement.executions.show', ['execution' => $execution, 'reasons' => $reasons, 'deliveries' => $deliveries, 'filters' => $filters,
            'analytics' => app(\App\Services\PlatformEngagement\Analytics\CampaignStats::class)->for(['execution' => $execution->id])]);
    }
}
