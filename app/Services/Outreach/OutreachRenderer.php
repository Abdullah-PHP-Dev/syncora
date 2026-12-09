<?php

namespace App\Services\Outreach;

use App\Mail\PlatformNotificationMail;
use App\Models\Outreach\ExternalContact;
use App\Models\Outreach\OutreachCampaign;
use App\Models\PlatformEngagement\EngagementTemplate;
use App\Services\Notifications\Links;
use App\Services\PlatformEmails\EmailBranding;
use App\Services\PlatformEmails\TemplateRenderer;
use App\Services\PlatformEngagement\CampaignRenderer;
use Carbon\CarbonImmutable;

/**
 * Builds one outreach email from a Platform Engagement template (same designs, same safe
 * renderer: plain substitution, escaped, no Blade, inside the locked branded layout) with the
 * contact's own values. Templates are only read here, never changed.
 */
class OutreachRenderer
{
    public const SAMPLE = ['name' => 'Sara Ahmed', 'email' => 'sara@example.com', 'website' => 'https://example.com', 'phone' => '+966 50 000 0000', 'location' => 'Riyadh, Saudi Arabia'];

    public function __construct(private CampaignRenderer $engagement, private TemplateRenderer $renderer) {}

    /** @return array{0: array, 1: string}|null published content and its language */
    public function contentFor(?EngagementTemplate $template, string $locale, bool $useDraft = false): ?array
    {
        return $this->engagement->contentFor($template, $locale, $useDraft);
    }

    /** {{ variables }} the campaign's content uses that an external contact can't fill (e.g. subscription plan). */
    public function unsupportedVariables(OutreachCampaign $campaign, ?array $content = null): array
    {
        $content ??= $this->contentFor($campaign->template, $campaign->locale)[0] ?? [];
        $text = json_encode($content, JSON_UNESCAPED_UNICODE).' '.$campaign->subject.' '.$campaign->preheader;
        preg_match_all('/\{\{\s*([a-zA-Z_][a-zA-Z0-9_]*)\s*\}\}/', $text, $m);

        return array_values(array_diff(array_unique($m[1]), config('outreach.template_variables')));
    }

    public function values(array $contact, string $locale, ?string $unsubscribeUrl, ?CarbonImmutable $at = null): array
    {
        $brand = EmailBranding::get();
        $at ??= CarbonImmutable::now(config('engagement.defaults.timezone', 'Asia/Riyadh'));
        $local = $at->locale($locale);

        return array_merge([
            'current_month' => $local->translatedFormat('F'), 'previous_month' => $local->subMonthNoOverflow()->translatedFormat('F'),
            'current_year' => $at->format('Y'), 'current_date' => $local->translatedFormat('j F Y'),
            'application_name' => (string) $brand['app_name'], 'support_email' => (string) $brand['support_email'],
            'login_url' => Links::localized('/login', $locale), 'plans_url' => Links::localized('/subscription/plans', $locale),
            'unsubscribe_url' => (string) $unsubscribeUrl,
        ], array_map('strval', $contact));
    }

    /** Layout data for the branded email view. Always carries the unsubscribe link (footer + List-Unsubscribe). */
    public function layout(OutreachCampaign $campaign, array $content, array $vars, string $locale): array
    {
        foreach (['subject' => 'subject', 'preheader' => 'preheader'] as $field => $key) {
            if (trim((string) $campaign->{$field}) !== '') {
                $content[$key] = (string) $campaign->{$field};
            }
        }
        $content['blocks'] = array_values(array_filter($content['blocks'] ?? [], fn ($b) => is_array($b) && $this->engagement->visible($b, $vars)));
        $rendered = $this->renderer->render($content, $vars, $locale);

        return PlatformNotificationMail::layoutData($locale, 'info', [
            'subject' => $rendered['subject'], 'preheader' => $rendered['preheader'], 'headline' => $rendered['headline'], 'cta' => $rendered['cta'],
        ], [
            'blocks_html' => $rendered['blocks_html'], 'secondary' => $rendered['secondary'], 'footer_custom' => $rendered['footer'],
            'cta_url' => $rendered['cta_url'], 'chip' => null, 'category' => null,
            'manage_url' => null, 'unsubscribe_url' => $vars['unsubscribe_url'] ?: null,
            'outreach_reason' => __('outreach.email.reason', ['app' => $vars['application_name'] ?? 'Socialeaz'], $locale),
        ]);
    }

    /** A preview with sample values (never a real contact's data unless one is given). */
    public function preview(OutreachCampaign $campaign, ?ExternalContact $contact = null): ?array
    {
        $found = $this->contentFor($campaign->template, $campaign->locale, true);
        if (! $found) {
            return null;
        }
        [$content, $locale] = $found;
        $vars = $this->values($contact ? $contact->variables() : self::SAMPLE, $locale, url('/outreach/unsubscribe/sample'));

        return $this->layout($campaign, $content, $vars, $locale) + ['locale' => $locale];
    }
}
