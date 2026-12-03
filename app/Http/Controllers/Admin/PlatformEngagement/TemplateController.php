<?php

namespace App\Http\Controllers\Admin\PlatformEngagement;

use App\Http\Controllers\Controller;
use App\Mail\EngagementMail;
use App\Models\PlatformEngagement\EngagementCampaign;
use App\Models\PlatformEngagement\EngagementTemplate;
use App\Models\PlatformEngagement\EngagementTemplateVersion;
use App\Services\Notifications\Links;
use App\Services\PlatformEngagement\CampaignRenderer;
use App\Services\PlatformEngagement\CampaignRunner;
use App\Services\PlatformEngagement\EngagementTemplates;
use App\Services\PlatformEngagement\VariableRegistry;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Engagement email templates (EN / AR), edited in the same block editor as the transactional
 * emails. Previews and tests use sample data only.
 */
class TemplateController extends Controller
{
    public function __construct(private EngagementTemplates $templates, private VariableRegistry $variables, private CampaignRenderer $renderer) {}

    private function guard(string $locale): void
    {
        abort_unless(in_array($locale, config('engagement.locales'), true), 404);
    }

    public function index(Request $request)
    {
        $q = (string) ($request->validate(['q' => ['nullable', 'string', 'max:100']])['q'] ?? '');
        $templates = EngagementTemplate::with('contents', 'editor:id,name')
            ->when($q, fn ($query) => $query->where('name', 'like', '%'.addcslashes($q, '%_\\').'%'))
            ->orderBy('name')->paginate(20)->withQueryString();
        $usage = EngagementCampaign::whereIn('engagement_template_id', $templates->pluck('id'))->whereIn('status', ['draft', 'active', 'paused'])
            ->selectRaw('engagement_template_id, COUNT(*) as n')->groupBy('engagement_template_id')->pluck('n', 'engagement_template_id');

        return view('admin.platform-engagement.templates.index', ['templates' => $templates, 'usage' => $usage, 'q' => $q, 'registry' => $this->variables->registry(app()->getLocale())]);
    }

    public function store(Request $request)
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:150'], 'description' => ['nullable', 'string', 'max:255']]);
        $template = EngagementTemplate::create($data + ['created_by' => $request->user()->id, 'updated_by' => $request->user()->id]);
        $this->templates->audit($request->user(), $template, 'template_created', ['name' => $template->name]);

        return redirect()->route('admin.platform-engagement.templates.edit', ['template' => $template, 'locale' => 'en']);
    }

    public function update(Request $request, EngagementTemplate $template)
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:150'], 'description' => ['nullable', 'string', 'max:255']]);
        $template->update($data + ['updated_by' => $request->user()->id]);
        $this->templates->audit($request->user(), $template, 'template_renamed', $data);

        return back()->with('success', __('engagement.flash.saved'));
    }

    public function copy(Request $request, EngagementTemplate $template)
    {
        $copy = $this->templates->duplicate($template->load('contents'), $request->user());

        return redirect()->route('admin.platform-engagement.templates.edit', ['template' => $copy, 'locale' => 'en'])->with('success', __('engagement.flash.duplicated'));
    }

    public function destroy(Request $request, EngagementTemplate $template)
    {
        abort_if(EngagementCampaign::where('engagement_template_id', $template->id)->whereIn('status', ['draft', 'active', 'paused'])->exists(), 422, __('engagement.errors.template_in_use'));
        $this->templates->audit($request->user(), $template, 'template_deleted', ['name' => $template->name]);
        $template->delete();

        return redirect()->route('admin.platform-engagement.templates.index')->with('success', __('engagement.flash.deleted'));
    }

    public function edit(EngagementTemplate $template, string $locale)
    {
        $this->guard($locale);
        $row = $this->templates->find($template, $locale);
        $route = fn ($name, $extra = []) => route('admin.platform-engagement.templates.'.$name, ['template' => $template, 'locale' => $locale] + $extra);

        return view('admin.platform-engagement.templates.edit', [
            'template' => $template, 'locale' => $locale,
            'editor' => [
                'key' => $template->name, 'locale' => $locale, 'locales' => config('engagement.locales'), 'name' => $template->name,
                'module' => __('engagement.title'), 'locked' => false, 'mandatory' => false, 'hide_switch' => true, 'active' => true,
                'custom' => (bool) $row?->content, 'has_draft' => (bool) $row?->draft, 'version' => $row?->version ?? 0,
                'content' => $this->templates->editable($template, $locale),
                'defaults' => EngagementTemplates::blank($locale),
                'variables' => $this->variables->describe($locale),
                'conditions' => $this->variables->names(),
                'blocks' => ['heading', 'text', 'button', 'image', 'card', 'divider', 'html'],
                'urls' => [
                    'draft' => $route('draft'), 'publish' => $route('publish'), 'reset' => $route('discard'), 'preview' => $route('preview'),
                    'test' => $route('test'), 'toggle' => $route('preview'), 'versions' => $route('versions'), 'duplicate' => $route('duplicate'),
                    'restore' => $route('restore', ['version' => '__VERSION__']),
                    'edit' => route('admin.platform-engagement.templates.edit', ['template' => $template, 'locale' => '__LOCALE__']),
                    'index' => route('admin.platform-engagement.templates.index'),
                ],
            ],
        ]);
    }

    public function saveDraft(Request $request, EngagementTemplate $template, string $locale)
    {
        $this->guard($locale);
        $this->templates->saveDraft($template, $locale, $request->all(), $request->user());

        return response()->json(['message' => __('platform_emails.saved_draft')]);
    }

    public function publish(Request $request, EngagementTemplate $template, string $locale)
    {
        $this->guard($locale);
        $row = $this->templates->publish($template, $locale, $request->all(), $request->user());

        return response()->json(['message' => __('platform_emails.published', ['version' => $row->version]), 'version' => $row->version]);
    }

    /** The editor's "Reset" for engagement templates: throw the draft away and go back to the published version. */
    public function discard(Request $request, EngagementTemplate $template, string $locale)
    {
        $this->guard($locale);
        $this->templates->discardDraft($template, $locale);
        $row = $this->templates->find($template, $locale);

        return response()->json(['message' => __('engagement.flash.draft_discarded'), 'content' => $this->templates->editable($template, $locale), 'version' => $row?->version ?? 0]);
    }

    public function duplicate(Request $request, EngagementTemplate $template, string $locale)
    {
        $this->guard($locale);
        $to = $request->validate(['to' => ['required', Rule::in(array_diff(config('engagement.locales'), [$locale]))]])['to'];
        $this->templates->duplicateLocale($template, $locale, $to, $request->user());

        return response()->json(['message' => __('platform_emails.duplicated'), 'redirect' => route('admin.platform-engagement.templates.edit', ['template' => $template, 'locale' => $to])]);
    }

    public function preview(Request $request, EngagementTemplate $template, string $locale)
    {
        $this->guard($locale);
        $layout = $this->sampleLayout($request, $locale);
        $sender = app(CampaignRunner::class)->sender(new EngagementCampaign());

        return response()->json([
            'subject' => $layout['subject'], 'preheader' => $layout['preheader'], 'from_name' => $sender['name'], 'from_email' => $sender['email'],
            'html' => view('emails.notifications.layout', $layout)->render(),
        ]);
    }

    public function test(Request $request, EngagementTemplate $template, string $locale)
    {
        $this->guard($locale);
        $to = $request->validate(['email' => ['required', 'email:rfc', 'max:191']])['email'];
        try {
            Links::withPublicRoot(function () use ($request, $locale, $to) {
                $layout = $this->sampleLayout($request, $locale);
                $layout['test'] = true;
                $layout['subject'] = '['.__('platform_emails.test_prefix').'] '.$layout['subject'];
                $runner = app(CampaignRunner::class);
                $runner->mailer()->to($to)->send(new EngagementMail($layout, $locale, $runner->sender(new EngagementCampaign()), 'slz-eng-test'));
            });
        } catch (\Illuminate\Validation\ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            report($e);

            return response()->json(['message' => __('platform_emails.test_failed')], 422);
        }
        $this->templates->audit($request->user(), $template, 'template_test_sent', ['locale' => $locale, 'to' => $to]);

        return response()->json(['message' => __('platform_emails.test_sent', ['email' => $to])]);
    }

    public function versions(EngagementTemplate $template, string $locale)
    {
        $this->guard($locale);
        $row = $this->templates->find($template, $locale);
        $versions = $row ? EngagementTemplateVersion::with('author:id,name')->where('engagement_template_content_id', $row->id)->latest('id')->limit(30)->get() : collect();

        return response()->json(['versions' => $versions->map(fn ($v) => ['id' => $v->id, 'version' => $v->version, 'action' => $v->action, 'author' => $v->author?->name, 'at' => $v->created_at?->toIso8601String()])]);
    }

    public function restore(Request $request, EngagementTemplate $template, string $locale, int $version)
    {
        $this->guard($locale);
        $row = $this->templates->restore($template, $locale, $version, $request->user());

        return response()->json(['message' => __('platform_emails.restored', ['version' => $row->version]), 'content' => $row->content, 'custom' => true, 'version' => $row->version]);
    }

    /** The editor's current (unsaved) content with sample data. */
    private function sampleLayout(Request $request, string $locale): array
    {
        $content = $this->templates->validate($request->except('email'));
        $campaign = new EngagementCampaign();
        $campaign->setRelation('category', null);

        return $this->renderer->layout($campaign, $content, $this->variables->sample($locale), $locale);
    }
}
