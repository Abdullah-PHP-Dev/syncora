<?php

namespace App\Http\Controllers\Admin\PlatformEngagement;

use App\Http\Controllers\Controller;
use App\Mail\EngagementMail;
use App\Models\Bundle;
use App\Models\PlatformEngagement\EngagementCampaign;
use App\Models\PlatformEngagement\EngagementCategory;
use App\Models\PlatformEngagement\EngagementExecution;
use App\Models\PlatformEngagement\EngagementTemplate;
use App\Services\Notifications\Links;
use App\Services\PlatformEngagement\AudienceResolver;
use App\Services\PlatformEngagement\CampaignRenderer;
use App\Services\PlatformEngagement\CampaignRunner;
use App\Services\PlatformEngagement\EngagementSettings;
use App\Services\PlatformEngagement\EngagementTemplates;
use App\Services\PlatformEngagement\Reports\BusinessReport;
use App\Services\PlatformEngagement\Reports\ReportPeriod;
use App\Services\PlatformEngagement\ScheduleCalculator;
use App\Services\PlatformEngagement\VariableRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Campaigns: create, edit, preview, test, activate / pause / resume, run now, dry run, archive. Platform admin only. */
class CampaignController extends Controller
{
    public function __construct(
        private ScheduleCalculator $schedule,
        private AudienceResolver $audience,
        private CampaignRunner $runner,
        private EngagementTemplates $templates,
        private BusinessReport $report,
    ) {}

    public function index(Request $request)
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'], 'status' => ['nullable', Rule::in(EngagementCampaign::STATUSES)],
            'category' => ['nullable', 'integer'],
        ]);
        $campaigns = EngagementCampaign::with('category')
            ->when($filters['q'] ?? null, fn ($q, $term) => $q->where('name', 'like', '%'.addcslashes($term, '%_\\').'%'))
            ->when($filters['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->when($filters['category'] ?? null, fn ($q, $id) => $q->where('engagement_category_id', $id))
            ->orderByRaw("CASE status WHEN 'active' THEN 0 WHEN 'paused' THEN 1 WHEN 'draft' THEN 2 WHEN 'completed' THEN 3 ELSE 4 END")->latest('id')
            ->paginate(20)->withQueryString();
        $last = EngagementExecution::whereIn('engagement_campaign_id', $campaigns->pluck('id'))->latest('id')->get()->unique('engagement_campaign_id')->keyBy('engagement_campaign_id');

        return view('admin.platform-engagement.campaigns.index', [
            'campaigns' => $campaigns, 'last' => $last, 'filters' => $filters,
            'categories' => EngagementCategory::orderBy('sort_order')->get(), 'schedule' => $this->schedule,
        ]);
    }

    public function create()
    {
        $campaign = new EngagementCampaign([
            'status' => 'draft', 'recipient_mode' => 'owners', 'audience' => ['plan' => 'all'],
            'schedule' => ['type' => 'weekly', 'days' => [0], 'time' => '09:00'],
            'timezone' => EngagementSettings::get('timezone'), 'send_mode' => 'campaign_time', 'default_locale' => 'en',
            'catch_up_hours' => (int) EngagementSettings::get('catch_up_hours'),
        ]);

        return view('admin.platform-engagement.campaigns.form', $this->formData($campaign));
    }

    public function store(Request $request)
    {
        $campaign = EngagementCampaign::create($this->payload($request) + ['status' => 'draft', 'created_by' => $request->user()->id, 'updated_by' => $request->user()->id]);
        $this->templates->audit($request->user(), $campaign, 'campaign_created', ['name' => $campaign->name]);

        return redirect()->route('admin.platform-engagement.campaigns.show', $campaign)->with('success', __('engagement.flash.created'));
    }

    public function show(EngagementCampaign $campaign)
    {
        $campaign->load('category', 'template.contents', 'creator');

        return view('admin.platform-engagement.campaigns.show', [
            'campaign' => $campaign, 'schedule' => $this->schedule,
            'analytics' => app(\App\Services\PlatformEngagement\Analytics\CampaignStats::class)->for(['campaign' => $campaign->id]),
            'readiness' => $campaign->isEditable() ? $this->runner->readiness($campaign) : [],
            'upcoming' => $campaign->status === 'archived' ? [] : $this->schedule->upcoming($campaign, 5),
            'executions' => $campaign->executions()->latest('id')->paginate(15),
        ]);
    }

    public function edit(EngagementCampaign $campaign)
    {
        abort_unless($campaign->isEditable(), 422, __('engagement.errors.not_editable'));

        return view('admin.platform-engagement.campaigns.form', $this->formData($campaign));
    }

    public function update(Request $request, EngagementCampaign $campaign)
    {
        abort_unless($campaign->isEditable(), 422, __('engagement.errors.not_editable'));
        $before = $campaign->only(['name', 'engagement_category_id', 'engagement_template_id', 'recipient_mode', 'audience', 'schedule', 'timezone', 'send_mode', 'default_locale', 'sender_name', 'sender_email', 'starts_at', 'ends_at', 'catch_up_hours', 'ignore_caps', 'report_period', 'skip_without_data', 'trigger', 'ai_recommendation']);
        $campaign->fill($this->payload($request) + ['updated_by' => $request->user()->id]);
        if ($campaign->status === 'active') {
            // A running campaign keeps running on its new schedule (an already-run period is never repeated: run keys).
            $campaign->load('category', 'template.contents');
            if ($problems = $this->runner->readiness($campaign)) {
                throw ValidationException::withMessages(['campaign' => $problems]);
            }
            $next = $this->schedule->nextOccurrence($campaign, now());
            $campaign->next_run_at = $this->schedule->dueAt($campaign, $next);
        }
        $campaign->save();
        $changes = collect($campaign->only(array_keys($before)))->filter(fn ($v, $k) => json_encode($v) !== json_encode($before[$k]))
            ->map(fn ($v, $k) => ['from' => $before[$k], 'to' => $v])->all();
        $this->templates->audit($request->user(), $campaign, 'campaign_edited', ['changes' => $changes]);

        return redirect()->route('admin.platform-engagement.campaigns.show', $campaign)->with('success', __('engagement.flash.saved'));
    }

    public function activate(Request $request, EngagementCampaign $campaign)
    {
        abort_unless(in_array($campaign->status, ['draft', 'paused'], true), 422, __('engagement.errors.not_editable'));
        $resume = $campaign->status === 'paused';
        $this->runner->activate($campaign, $request->user());

        return back()->with('success', __($resume ? 'engagement.flash.resumed' : 'engagement.flash.activated', ['next' => $this->localTime($campaign->next_run_at, $campaign)]));
    }

    public function pause(Request $request, EngagementCampaign $campaign)
    {
        $this->runner->pause($campaign, $request->user());

        return back()->with('success', __('engagement.flash.paused'));
    }

    public function archive(Request $request, EngagementCampaign $campaign)
    {
        $this->runner->archive($campaign, $request->user());

        return redirect()->route('admin.platform-engagement.campaigns.index')->with('success', __('engagement.flash.archived'));
    }

    public function destroy(Request $request, EngagementCampaign $campaign)
    {
        abort_unless($campaign->status === 'draft' && ! $campaign->executions()->exists(), 422, __('engagement.errors.delete_draft_only'));
        $this->templates->audit($request->user(), $campaign, 'campaign_deleted', ['name' => $campaign->name]);
        $campaign->delete();

        return redirect()->route('admin.platform-engagement.campaigns.index')->with('success', __('engagement.flash.deleted'));
    }

    public function duplicate(Request $request, EngagementCampaign $campaign)
    {
        $copy = $campaign->replicate(['status', 'next_run_at', 'last_run_at', 'created_by', 'updated_by']);
        $copy->forceFill(['name' => mb_substr(__('engagement.copy_of', ['name' => $campaign->name]), 0, 150), 'status' => 'draft',
            'created_by' => $request->user()->id, 'updated_by' => $request->user()->id])->save();
        $this->templates->audit($request->user(), $copy, 'campaign_duplicated', ['from' => $campaign->id]);

        return redirect()->route('admin.platform-engagement.campaigns.edit', $copy)->with('success', __('engagement.flash.duplicated'));
    }

    /** "Run now": the confirmation states the recipient count, so it must be sent back. */
    public function runNow(Request $request, EngagementCampaign $campaign)
    {
        $request->validate(['confirm_count' => ['required', 'integer', 'min:0']]);
        $execution = $this->runner->runNow($campaign, $request->user());

        return redirect()->route('admin.platform-engagement.executions.show', $execution)->with('success', __('engagement.flash.run_started'));
    }

    /** Dry run: recipients, exclusions with reasons, rendered subjects and the next run times. Nothing is sent or stored. */
    public function dryRun(Request $request, EngagementCampaign $campaign)
    {
        $at = $request->filled('at') ? CarbonImmutable::createFromFormat('Y-m-d H:i', $request->validate(['at' => ['date_format:Y-m-d H:i']])['at'], $campaign->timezone) : null;

        return view('admin.platform-engagement.campaigns.dry-run', ['campaign' => $campaign, 'report' => $this->runner->dryRun($campaign, $at), 'at' => $at, 'schedule' => $this->schedule]);
    }

    /** Unsaved form → recipient estimate and next run times (editor helper). */
    public function estimate(Request $request)
    {
        $campaign = new EngagementCampaign($this->payload($request, false));
        $campaign->setRelation('category', EngagementCategory::find($campaign->engagement_category_id));
        $campaign->created_at = now();
        $estimate = $this->audience->estimate($campaign);

        return response()->json([
            'eligible' => $estimate['eligible'], 'excluded' => collect($estimate['excluded'])->mapWithKeys(fn ($n, $r) => [__('engagement.reasons.'.$r) => $n]),
            'schedule' => $this->schedule->describe($campaign->schedule, app()->getLocale()),
            'upcoming' => array_map(fn ($o) => $o->locale(app()->getLocale())->translatedFormat('D j M Y, H:i').' ('.$o->timezoneName.')', $this->schedule->upcoming($campaign, 5)),
        ]);
    }

    /** A test email with sample data (never a customer's), clearly marked as a test. */
    public function test(Request $request, EngagementCampaign $campaign, VariableRegistry $variables, CampaignRenderer $renderer)
    {
        $data = $request->validate(['email' => ['required', 'email:rfc', 'max:191'], 'locale' => ['required', Rule::in(config('engagement.locales'))]]);
        $campaign->load('category', 'template.contents');
        $found = $renderer->contentFor($campaign->template, $data['locale'], true);
        if (! $found) {
            return back()->withErrors(['email' => __('engagement.errors.no_template_content')]);
        }
        [$content, $locale] = $found;
        try {
            Links::withPublicRoot(function () use ($campaign, $content, $locale, $variables, $renderer, $data) {
                $layout = $renderer->layout($campaign, $content, $variables->sample($locale), $locale, ['test' => true]);
                $layout['subject'] = '['.__('platform_emails.test_prefix').'] '.$layout['subject'];
                $this->runner->mailer()->to($data['email'])->send(new EngagementMail($layout, $locale, $this->runner->sender($campaign), 'slz-eng-test-'.$campaign->id));
            });
        } catch (\Throwable $e) {
            report($e);

            return back()->withErrors(['email' => __('platform_emails.test_failed')]);
        }
        $this->templates->audit($request->user(), $campaign, 'campaign_test_sent', ['to' => $data['email'], 'locale' => $locale]);

        return back()->with('success', __('platform_emails.test_sent', ['email' => $data['email']]));
    }

    private function payload(Request $request, bool $strict = true): array
    {
        $data = $request->validate([
            'name' => [$strict ? 'required' : 'nullable', 'string', 'max:150'],
            'description' => ['nullable', 'string', 'max:500'],
            'engagement_category_id' => ['required', 'integer', Rule::exists('engagement_categories', 'id')],
            'engagement_template_id' => ['nullable', 'integer', Rule::exists('engagement_templates', 'id')],
            'recipient_mode' => ['required', Rule::in(EngagementCampaign::RECIPIENT_MODES)],
            'audience' => ['required', 'array'],
            'schedule' => ['required', 'array'],
            'timezone' => ['required', 'timezone:all'],
            'send_mode' => ['required', Rule::in(EngagementCampaign::SEND_MODES)],
            'default_locale' => ['required', Rule::in(config('engagement.locales'))],
            'sender_name' => ['nullable', 'string', 'max:120'],
            'sender_email' => ['nullable', 'email:rfc', 'max:191', Rule::in($this->runner->allowedSenders())],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date', 'after:starts_at'],
            'catch_up_hours' => ['required', 'integer', 'between:0,168'],
            'ignore_caps' => ['nullable', 'boolean'],
            'report_period' => ['nullable', Rule::in(ReportPeriod::TYPES)],
            'skip_without_data' => ['nullable', 'array'],
            'skip_without_data.*' => ['string', Rule::in($this->report->countNames())],
            'trigger' => ['nullable', 'array'],
            'ai_recommendation' => ['nullable', 'boolean'],
        ], ['sender_email.in' => __('engagement.errors.sender_not_allowed')]);

        // Nested input is read from the request and whitelisted field by field (validate() keeps only top-level keys).
        $audienceInput = (array) $request->input('audience', []);
        $scheduleInput = (array) $request->input('schedule', []);
        $tz = $data['timezone'];

        return [
            'name' => (string) ($data['name'] ?? ''), 'description' => $data['description'] ?? null,
            'engagement_category_id' => (int) $data['engagement_category_id'], 'engagement_template_id' => $data['engagement_template_id'] ?? null,
            'recipient_mode' => $data['recipient_mode'], 'audience' => $this->audience->normalize(array_filter($audienceInput, fn ($v) => $v !== null && $v !== '')),
            'schedule' => $this->schedule->normalize(array_filter($scheduleInput, fn ($v) => $v !== null && $v !== '')),
            'timezone' => $tz, 'send_mode' => $data['send_mode'], 'default_locale' => $data['default_locale'],
            'sender_name' => $data['sender_name'] ?? null, 'sender_email' => $data['sender_email'] ?? null,
            // Dates are entered in the campaign's timezone.
            'starts_at' => ! empty($data['starts_at']) ? ScheduleCalculator::db(CarbonImmutable::parse($data['starts_at'], $tz)) : null,
            'ends_at' => ! empty($data['ends_at']) ? ScheduleCalculator::db(CarbonImmutable::parse($data['ends_at'], $tz)) : null,
            'catch_up_hours' => (int) $data['catch_up_hours'], 'ignore_caps' => (bool) ($data['ignore_caps'] ?? false),
            'report_period' => $data['report_period'] ?? 'auto',
            'skip_without_data' => array_values(array_unique($data['skip_without_data'] ?? [])) ?: null,
            'trigger' => app(\App\Services\PlatformEngagement\LifecycleTriggers::class)->normalize(array_filter((array) $request->input('trigger', []), fn ($v) => $v !== null && $v !== '')),
            'ai_recommendation' => (bool) ($data['ai_recommendation'] ?? false),
        ];
    }

    private function formData(EngagementCampaign $campaign): array
    {
        return [
            'campaign' => $campaign,
            'categories' => EngagementCategory::where('is_active', true)->orWhere('id', $campaign->engagement_category_id)->orderBy('sort_order')->get(),
            'templates' => EngagementTemplate::with('contents')->orderBy('name')->get(),
            'bundles' => Bundle::orderBy('sort_order')->get(['id', 'name_en', 'name_ar', 'is_free']),
            'senders' => $this->runner->allowedSenders(),
            'timezones' => timezone_identifiers_list(),
            'reportFigures' => $this->report->countNames(),
            'segments' => \App\Models\PlatformEngagement\EngagementSegment::orderBy('name')->get(['id', 'name']),
            'aiEnabled' => \App\Services\PlatformEngagement\AiRecommendations::enabled(),
        ];
    }

    private function localTime($at, EngagementCampaign $campaign): string
    {
        return $at ? $this->schedule->occurrenceFor($campaign, $at)->locale(app()->getLocale())->translatedFormat('D j M Y, H:i').' ('.$campaign->timezone.')' : '—';
    }
}
