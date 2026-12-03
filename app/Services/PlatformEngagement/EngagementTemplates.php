<?php

namespace App\Services\PlatformEngagement;

use App\Models\PlatformEngagement\EngagementTemplate;
use App\Models\PlatformEngagement\EngagementTemplateContent;
use App\Models\PlatformEngagement\EngagementTemplateVersion;
use App\Models\User;
use App\Services\PlatformEmails\TemplateValidator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Engagement template content per language: drafts, publishing and version history.
 *
 * Validation reuses the transactional validator (known fields and blocks only, HTMLPurifier
 * for custom HTML, unknown {{ variables }} rejected) with the engagement variable list, then
 * adds: links and images must be HTTPS (or a variable), optionally on approved hosts, and a
 * block may carry a whitelisted "show only if" condition. Content is data, never Blade or PHP.
 */
class EngagementTemplates
{
    public function __construct(private TemplateValidator $validator, private VariableRegistry $variables) {}

    public function validate(array $input): array
    {
        $conditions = [];
        foreach (array_values((array) ($input['blocks'] ?? [])) as $i => $block) {
            $if = is_array($block) ? ($block['show_if'] ?? null) : null;
            if (is_array($if) && ! empty($if['var'])) {
                if (! in_array($if['var'], $this->variables->names(), true) || ! in_array($if['op'] ?? 'filled', VariableRegistry::OPERATORS, true)) {
                    throw ValidationException::withMessages(['blocks' => __('engagement.validation.condition')]);
                }
                $conditions[$i] = ['var' => $if['var'], 'op' => $if['op'] ?? 'filled', 'value' => mb_substr(trim(strip_tags((string) ($if['value'] ?? ''))), 0, 60)];
            }
        }

        $content = $this->validator->clean($input, $this->variables->names());
        foreach ($conditions as $i => $condition) {
            if (isset($content['blocks'][$i])) {
                $content['blocks'][$i]['show_if'] = $condition;
            }
        }
        $this->checkUrls($content);

        return $content;
    }

    public function find(EngagementTemplate $template, string $locale): ?EngagementTemplateContent
    {
        return EngagementTemplateContent::where('engagement_template_id', $template->id)->where('locale', $locale)->first();
    }

    /** What the editor opens: the draft, else the published content, else a blank starter. */
    public function editable(EngagementTemplate $template, string $locale): array
    {
        $row = $this->find($template, $locale);

        return $row?->draft ?? $row?->content ?? self::blank($locale);
    }

    public function saveDraft(EngagementTemplate $template, string $locale, array $input, User $by): EngagementTemplateContent
    {
        $content = $this->validate($input);
        $row = EngagementTemplateContent::firstOrNew(['engagement_template_id' => $template->id, 'locale' => $locale]);
        $row->forceFill(['draft' => $content, 'updated_by' => $by->id])->save();
        $template->forceFill(['updated_by' => $by->id])->save();

        return $row;
    }

    public function publish(EngagementTemplate $template, string $locale, array $input, User $by): EngagementTemplateContent
    {
        $content = $this->validate($input);

        return DB::transaction(function () use ($template, $locale, $content, $by) {
            $row = EngagementTemplateContent::where('engagement_template_id', $template->id)->where('locale', $locale)->lockForUpdate()->first()
                ?? new EngagementTemplateContent(['engagement_template_id' => $template->id, 'locale' => $locale]);
            $row->forceFill(['content' => $content, 'draft' => null, 'version' => (int) $row->version + 1, 'published_at' => now(), 'updated_by' => $by->id])->save();
            EngagementTemplateVersion::create(['engagement_template_content_id' => $row->id, 'version' => $row->version, 'action' => 'published', 'content' => $content, 'created_by' => $by->id]);
            $template->forceFill(['updated_by' => $by->id])->save();
            $this->audit($by, $template, 'template_published', ['locale' => $locale, 'version' => $row->version]);

            return $row;
        });
    }

    /** Discards the draft (the published version stays). */
    public function discardDraft(EngagementTemplate $template, string $locale): void
    {
        EngagementTemplateContent::where('engagement_template_id', $template->id)->where('locale', $locale)->update(['draft' => null]);
    }

    public function restore(EngagementTemplate $template, string $locale, int $versionId, User $by): EngagementTemplateContent
    {
        $row = $this->find($template, $locale);
        $version = $row ? EngagementTemplateVersion::where('engagement_template_content_id', $row->id)->findOrFail($versionId) : abort(404);
        $restored = $this->publish($template, $locale, $version->content ?? [], $by);
        EngagementTemplateVersion::where('engagement_template_content_id', $restored->id)->where('version', $restored->version)->update(['action' => 'restored']);

        return $restored;
    }

    /** Copies one language's current content into another as a draft (to translate). */
    public function duplicateLocale(EngagementTemplate $template, string $from, string $to, User $by): void
    {
        $this->saveDraft($template, $to, $this->editable($template, $from), $by);
    }

    public function duplicate(EngagementTemplate $template, User $by): EngagementTemplate
    {
        return DB::transaction(function () use ($template, $by) {
            $copy = EngagementTemplate::create(['name' => mb_substr(__('engagement.copy_of', ['name' => $template->name]), 0, 150), 'description' => $template->description, 'created_by' => $by->id, 'updated_by' => $by->id]);
            foreach ($template->contents as $row) {
                EngagementTemplateContent::create(['engagement_template_id' => $copy->id, 'locale' => $row->locale, 'draft' => $row->draft ?? $row->content, 'updated_by' => $by->id]);
            }
            $this->audit($by, $copy, 'template_duplicated', ['from' => $template->id]);

            return $copy;
        });
    }

    public static function blank(string $locale): array
    {
        return [
            'subject' => '', 'preheader' => '', 'heading' => '', 'blocks' => [['type' => 'text', 'text' => $locale === 'ar' ? 'مرحبًا {{ first_name }}،' : 'Hi {{ first_name }},']],
            'cta_text' => '', 'cta_url' => '{{ dashboard_url }}', 'secondary_text' => '', 'secondary_url' => '', 'footer' => '',
        ];
    }

    public function audit(User $by, $subject, string $action, array $properties = []): void
    {
        // Who did what, when, and what changed (spatie activity_log, log name "platform_engagement").
        rescue(function () use ($by, $subject, $action, $properties) {
            $log = activity('platform_engagement')->causedBy($by)->withProperties($properties);
            ($subject ? $log->performedOn($subject) : $log)->log($action);
        }, null, false);
    }

    /** HTTPS only (mailto for links); a {{ variable }} link is one of the registry's links. Approved hosts when configured. */
    private function checkUrls(array $content): void
    {
        $urls = [$content['cta_url'] ?? '', $content['secondary_url'] ?? ''];
        foreach ($content['blocks'] as $block) {
            $urls[] = $block['url'] ?? '';
            if (($block['type'] ?? '') === 'text' && preg_match_all('/\[[^\]]+\]\(([^)\s]+)\)/u', (string) ($block['text'] ?? ''), $m)) {
                array_push($urls, ...$m[1]);
            }
            if (($block['type'] ?? '') === 'html' && preg_match_all('/(?:href|src)="([^"]*)"/i', (string) ($block['html'] ?? ''), $m)) {
                array_push($urls, ...array_map('html_entity_decode', $m[1]));
            }
        }
        $hosts = config('engagement.allowed_url_hosts', []);
        foreach (array_filter(array_map('trim', $urls)) as $url) {
            if (preg_match('/^\{\{\s*[a-z_]+\s*\}\}/i', $url) || preg_match('/^mailto:[^\s<>"]+$/i', $url)) {
                continue;
            }
            $host = parse_url($url, PHP_URL_HOST);
            if (! preg_match('#^https://#i', $url) || ! $host || ($hosts && ! in_array(mb_strtolower($host), array_map('mb_strtolower', $hosts), true))) {
                throw ValidationException::withMessages(['urls' => __('engagement.validation.https_only', ['url' => mb_substr($url, 0, 80)])]);
            }
        }
    }
}
