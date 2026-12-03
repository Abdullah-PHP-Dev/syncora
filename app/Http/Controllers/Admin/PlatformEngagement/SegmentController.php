<?php

namespace App\Http\Controllers\Admin\PlatformEngagement;

use App\Http\Controllers\Controller;
use App\Models\Bundle;
use App\Models\PlatformEngagement\EngagementCampaign;
use App\Models\PlatformEngagement\EngagementCategory;
use App\Models\PlatformEngagement\EngagementSegment;
use App\Services\PlatformEngagement\AudienceResolver;
use App\Services\PlatformEngagement\EngagementTemplates;
use App\Services\PlatformEngagement\SegmentRules;
use Illuminate\Http\Request;

/** Saved audience segments (whitelisted rules). Super-admin only, every change audited. */
class SegmentController extends Controller
{
    public function __construct(private SegmentRules $rules, private AudienceResolver $audience, private EngagementTemplates $templates) {}

    public function index()
    {
        $segments = EngagementSegment::with('editor:id,name')->orderBy('name')->get();
        $usage = EngagementCampaign::where('status', '!=', 'archived')->get(['id', 'audience'])
            ->groupBy(fn ($c) => (int) ($c->audience['segment_id'] ?? 0))->map->count();

        return view('admin.platform-engagement.segments.index', ['segments' => $segments, 'usage' => $usage]);
    }

    public function create()
    {
        return view('admin.platform-engagement.segments.form', $this->formData(new EngagementSegment(['rules' => ['match' => 'all', 'conditions' => []]])));
    }

    public function store(Request $request)
    {
        $segment = EngagementSegment::create($this->payload($request) + ['created_by' => $request->user()->id, 'updated_by' => $request->user()->id]);
        $this->templates->audit($request->user(), $segment, 'segment_created', ['rules' => $segment->rules]);

        return redirect()->route('admin.platform-engagement.segments.edit', $segment)->with('success', __('engagement.flash.saved'));
    }

    public function edit(EngagementSegment $segment)
    {
        return view('admin.platform-engagement.segments.form', $this->formData($segment) + ['count' => $this->count($segment)]);
    }

    public function update(Request $request, EngagementSegment $segment)
    {
        $before = $segment->rules;
        $segment->update($this->payload($request) + ['updated_by' => $request->user()->id]);
        $this->templates->audit($request->user(), $segment, 'segment_updated', ['from' => $before, 'to' => $segment->rules]);

        return back()->with('success', __('engagement.flash.saved'));
    }

    public function destroy(Request $request, EngagementSegment $segment)
    {
        $used = EngagementCampaign::where('status', '!=', 'archived')->get(['audience'])->contains(fn ($c) => (int) ($c->audience['segment_id'] ?? 0) === $segment->id);
        abort_if($used, 422, __('engagement.segments.in_use'));
        $this->templates->audit($request->user(), $segment, 'segment_deleted', ['name' => $segment->name, 'rules' => $segment->rules]);
        $segment->delete();

        return redirect()->route('admin.platform-engagement.segments.index')->with('success', __('engagement.flash.deleted'));
    }

    private function payload(Request $request): array
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:150'], 'description' => ['nullable', 'string', 'max:255'], 'match' => ['required', 'in:all,any'], 'conditions' => ['required', 'array']]);

        // Nested rules are read from the request and whitelisted field by field.
        return ['name' => $data['name'], 'description' => $data['description'] ?? null,
            'rules' => $this->rules->normalize(['match' => $data['match'], 'conditions' => (array) $request->input('conditions', [])])];
    }

    /** Account owners in the segment right now (before consent and suppression). */
    private function count(EngagementSegment $segment): array
    {
        $campaign = new EngagementCampaign(['recipient_mode' => 'owners', 'audience' => ['plan' => 'all', 'segment_id' => $segment->id]]);
        $campaign->setRelation('category', new EngagementCategory(['consent_basis' => EngagementCategory::OPT_OUT, 'is_active' => true]));
        $estimate = $this->audience->estimate($campaign);

        return ['total' => $estimate['eligible'] + $estimate['excluded_total'], 'reachable' => $estimate['eligible']];
    }

    private function formData(EngagementSegment $segment): array
    {
        return [
            'segment' => $segment,
            'fields' => collect(SegmentRules::FIELDS)->map(fn ($f) => ['ops' => $f[0], 'type' => $f[1], 'choices' => $f[2]])->all(),
            'bundles' => Bundle::orderBy('sort_order')->get(['id', 'name_en', 'name_ar'])->map(fn ($b) => ['id' => $b->id, 'name' => app()->getLocale() === 'ar' ? ($b->name_ar ?: $b->name_en) : $b->name_en])->all(),
        ];
    }
}
