<?php

namespace App\Http\Controllers\Admin\Outreach;

use App\Http\Controllers\Controller;
use App\Models\Outreach\ExternalContactImport;
use App\Models\Outreach\ExternalContactList;
use App\Models\Outreach\OutreachCampaign;
use App\Models\Outreach\OutreachDelivery;
use App\Models\PlatformEngagement\EngagementTemplate;
use App\Services\Outreach\Import\ContactImporter;
use App\Services\Outreach\OutreachAudience;
use App\Services\Outreach\OutreachAudit;
use App\Services\Outreach\OutreachRenderer;
use App\Services\Outreach\OutreachRunner;
use App\Services\Outreach\OutreachStats;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CampaignController extends Controller
{
    public function __construct(private OutreachRunner $runner, private OutreachAudience $audience, private OutreachRenderer $renderer,
        private OutreachStats $stats, private OutreachAudit $audit) {}

    public function index(Request $request)
    {
        $filters = array_filter($request->only(['q', 'status']));
        $campaigns = OutreachCampaign::with('template:id,name')
            ->when($filters['q'] ?? null, fn ($q, $v) => $q->where('name', 'like', '%'.addcslashes($v, '%_\\').'%'))
            ->when($filters['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->latest('id')->paginate(20)->withQueryString();
        $counts = OutreachDelivery::whereIn('outreach_campaign_id', $campaigns->pluck('id'))
            ->selectRaw("outreach_campaign_id, COUNT(*) as total, SUM(CASE WHEN status = 'sent' THEN 1 ELSE 0 END) as sent")
            ->groupBy('outreach_campaign_id')->get()->keyBy('outreach_campaign_id');

        return view('admin.outreach.campaigns.index', ['campaigns' => $campaigns, 'filters' => $filters, 'counts' => $counts]);
    }

    public function create()
    {
        return $this->form(new OutreachCampaign([
            'locale' => 'en', 'timezone' => config('engagement.defaults.timezone', 'Asia/Riyadh'), 'audience' => ['lists' => [], 'filters' => []],
            'sender_name' => config('outreach.from.name'), 'sender_email' => config('outreach.from.address'),
        ]));
    }

    public function edit(OutreachCampaign $campaign)
    {
        abort_unless($campaign->isEditable(), 422, __('outreach.errors.not_editable'));

        return $this->form($campaign);
    }

    private function form(OutreachCampaign $campaign)
    {
        return view('admin.outreach.campaigns.form', [
            'campaign' => $campaign,
            'templates' => EngagementTemplate::with('contents')->orderBy('name')->get(),
            'lists' => ExternalContactList::withCount('contacts')->orderBy('name')->get(),
            'imports' => ExternalContactImport::where('status', 'completed')->latest('id')->limit(50)->get(['id', 'file_name', 'created_at']),
            'senders' => $this->runner->allowedSenders(),
            'estimate' => $this->audience->estimate((array) $campaign->audience),
        ]);
    }

    public function store(Request $request)
    {
        $campaign = new OutreachCampaign(['status' => 'draft', 'created_by' => $request->user()->id]);
        $this->fill($campaign, $request);
        $this->audit->log($request->user(), $campaign, 'campaign_created');

        return $this->afterSave($request, $campaign);
    }

    public function update(Request $request, OutreachCampaign $campaign)
    {
        abort_unless($campaign->isEditable(), 422, __('outreach.errors.not_editable'));
        $this->fill($campaign, $request);
        $this->audit->log($request->user(), $campaign, 'campaign_updated');

        return $this->afterSave($request, $campaign);
    }

    private function afterSave(Request $request, OutreachCampaign $campaign)
    {
        return redirect()->route('admin.outreach.campaigns.show', $campaign)->with('success', __('outreach.campaigns.saved'));
    }

    private function fill(OutreachCampaign $campaign, Request $request): void
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'], 'description' => ['nullable', 'string', 'max:500'],
            'engagement_template_id' => ['nullable', 'integer', 'exists:engagement_templates,id'],
            'locale' => ['required', Rule::in(config('outreach.locales'))],
            'subject' => ['nullable', 'string', 'max:200'], 'preheader' => ['nullable', 'string', 'max:200'],
            'sender_name' => ['nullable', 'string', 'max:120'],
            'sender_email' => ['nullable', 'email', 'max:191', Rule::in(array_merge($this->runner->allowedSenders(), [null, '']))],
            'reply_to' => ['nullable', 'email', 'max:191'],
            'timezone' => ['required', 'timezone:all'],
            'send_at' => ['nullable', 'date_format:Y-m-d\TH:i'],
        ], ['sender_email.in' => __('outreach.readiness.sender_not_allowed')]);
        foreach (['subject', 'preheader'] as $field) {
            $data[$field] = isset($data[$field]) ? trim(strip_tags($data[$field])) ?: null : null;
        }
        if ($unknown = $this->unknownVariables(($data['subject'] ?? '').' '.($data['preheader'] ?? ''))) {
            throw ValidationException::withMessages(['subject' => __('outreach.readiness.unsupported_variables', ['vars' => implode(', ', $unknown)])]);
        }
        $sendAt = ! empty($data['send_at']) ? CarbonImmutable::createFromFormat('Y-m-d\TH:i', $data['send_at'], $data['timezone'])->utc() : null;
        if ($sendAt && $sendAt->isPast()) {
            throw ValidationException::withMessages(['send_at' => __('outreach.campaigns.send_at_past')]);
        }
        unset($data['send_at']);
        $campaign->fill($data + ['audience' => OutreachAudience::clean((array) $request->input('audience', [])), 'updated_by' => $request->user()->id]);
        $campaign->scheduled_at = $sendAt;
        $campaign->save();
    }

    private function unknownVariables(string $text): array
    {
        preg_match_all('/\{\{\s*([a-zA-Z_][a-zA-Z0-9_]*)\s*\}\}/', $text, $m);

        return array_values(array_diff(array_unique($m[1]), config('outreach.template_variables')));
    }

    public function estimate(Request $request)
    {
        return response()->json($this->audience->estimate(OutreachAudience::clean((array) $request->input('audience', []))));
    }

    public function show(Request $request, OutreachCampaign $campaign)
    {
        $campaign->load('template.contents', 'creator:id,name');
        $editable = in_array($campaign->status, ['draft', 'scheduled'], true);

        return view('admin.outreach.campaigns.show', [
            'campaign' => $campaign,
            'readiness' => $campaign->status === 'draft' ? $this->runner->readiness($campaign) : [],
            'estimate' => $editable ? $this->audience->estimate((array) $campaign->audience) : null,
            'analytics' => $this->stats->for($campaign->id),
            'daily' => $campaign->started_at ? $this->stats->daily($campaign->id) : [],
            'recipients' => OutreachDelivery::where('outreach_campaign_id', $campaign->id)
                ->when(in_array($request->query('status'), ['queued', 'sending', 'sent', 'failed', 'skipped'], true), fn ($q) => $q->where('status', $request->query('status')))
                ->when($request->query('email'), fn ($q, $v) => $q->where('email', 'like', '%'.addcslashes(mb_strtolower($v), '%_\\').'%'))
                ->orderByDesc('id')->paginate(25)->withQueryString(),
            'lists' => ExternalContactList::whereIn('id', (array) ($campaign->audience['lists'] ?? []))->pluck('name'),
            'sender' => $this->runner->sender($campaign),
            'unsupported' => $campaign->template ? array_map(fn ($v) => '{'.'{ '.$v.' }'.'}', $this->renderer->unsupportedVariables($campaign)) : [],
        ]);
    }

    /**
     * Polled by the campaign page while it is scheduled or sending, so the page follows the
     * campaign on its own (each poll also lets KickOutreachWork move the work forward).
     */
    public function status(OutreachCampaign $campaign)
    {
        return response()->json([
            'status' => $campaign->status,
            'live' => OutreachCampaign::isLive($campaign),
            'fingerprint' => OutreachCampaign::fingerprint($campaign),
        ]);
    }

    /** The email with sample values, for the preview frame (never a real contact's data). */
    public function preview(OutreachCampaign $campaign)
    {
        $layout = $this->renderer->preview($campaign->load('template.contents'));
        abort_unless($layout, 404);

        return response()->view('emails.notifications.layout', $layout)->header('Content-Security-Policy', "script-src 'none'; frame-ancestors 'self'");
    }

    public function test(Request $request, OutreachCampaign $campaign)
    {
        $to = $request->validate(['to' => ['required', 'email', 'max:191']])['to'];
        $this->runner->sendTest($campaign, $to, $request->user());

        return back()->with('success', __('outreach.campaigns.test_sent', ['email' => $to]));
    }

    public function launch(Request $request, OutreachCampaign $campaign)
    {
        $at = $campaign->scheduled_at && $campaign->scheduled_at->isFuture() ? $campaign->scheduled_at : null;
        $this->runner->launch($campaign, $request->user(), $at);

        return back()->with('success', $at ? __('outreach.campaigns.scheduled') : __('outreach.campaigns.launched'));
    }

    public function unschedule(Request $request, OutreachCampaign $campaign)
    {
        $this->runner->unschedule($campaign, $request->user());

        return back()->with('success', __('outreach.campaigns.unscheduled'));
    }

    public function pause(Request $request, OutreachCampaign $campaign)
    {
        $this->runner->pause($campaign, $request->user());

        return back()->with('success', __('outreach.campaigns.paused'));
    }

    public function resume(Request $request, OutreachCampaign $campaign)
    {
        $this->runner->resume($campaign, $request->user());

        return back()->with('success', __('outreach.campaigns.resumed'));
    }

    public function cancel(Request $request, OutreachCampaign $campaign)
    {
        $this->runner->cancel($campaign, $request->user());

        return back()->with('success', __('outreach.campaigns.cancelled'));
    }

    public function duplicate(Request $request, OutreachCampaign $campaign)
    {
        $copy = $campaign->replicate(['status', 'scheduled_at', 'started_at', 'completed_at', 'paused_from', 'audience_total', 'audience_excluded', 'error']);
        $copy->forceFill(['name' => mb_substr(__('outreach.campaigns.copy_of', ['name' => $campaign->name]), 0, 150), 'status' => 'draft',
            'created_by' => $request->user()->id, 'updated_by' => $request->user()->id])->save();
        $this->audit->log($request->user(), $copy, 'campaign_duplicated', ['from' => $campaign->id]);

        return redirect()->route('admin.outreach.campaigns.edit', $copy)->with('success', __('outreach.campaigns.duplicated'));
    }

    public function destroy(Request $request, OutreachCampaign $campaign)
    {
        abort_unless($campaign->status === 'draft', 422, __('outreach.errors.only_draft_delete'));
        $this->audit->log($request->user(), null, 'campaign_deleted', ['id' => $campaign->id, 'name' => $campaign->name]);
        $campaign->delete();

        return redirect()->route('admin.outreach.campaigns.index')->with('success', __('outreach.campaigns.deleted'));
    }

    /** Recipient-level delivery status as CSV. */
    public function recipients(Request $request, OutreachCampaign $campaign)
    {
        $this->audit->log($request->user(), $campaign, 'campaign_recipients_exported');

        return response()->streamDownload(function () use ($campaign) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['email', 'status', 'reason', 'sent_at', 'delivered_at', 'opened_at', 'clicked_at', 'bounced_at', 'unsubscribed_at'], ',', '"', '');
            OutreachDelivery::where('outreach_campaign_id', $campaign->id)->chunkById(2000, function ($rows) use ($out) {
                foreach ($rows as $d) {
                    fputcsv($out, array_map([ContactImporter::class, 'csvSafe'], [$d->email, $d->status, $d->reason, $d->sent_at, $d->delivered_at, $d->opened_at, $d->clicked_at, $d->bounced_at, $d->unsubscribed_at]), ',', '"', '');
                }
            });
            fclose($out);
        }, 'campaign-'.$campaign->id.'-recipients.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
