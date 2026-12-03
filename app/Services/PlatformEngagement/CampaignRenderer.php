<?php

namespace App\Services\PlatformEngagement;

use App\Mail\PlatformNotificationMail;
use App\Models\PlatformEngagement\EngagementCampaign;
use App\Models\PlatformEngagement\EngagementTemplate;
use App\Services\PlatformEmails\TemplateRenderer;

/**
 * Builds one engagement email: picks the recipient's language (else the fallback language),
 * drops blocks whose "show only if" condition is false, and renders the rest with the same
 * safe renderer the transactional templates use (plain substitution, escaped, no Blade),
 * inside the locked branded layout.
 */
class CampaignRenderer
{
    public function __construct(private TemplateRenderer $renderer) {}

    /** @return array{0: array, 1: string}|null published content and its language */
    public function contentFor(?EngagementTemplate $template, string $locale, bool $useDraft = false): ?array
    {
        if (! $template) {
            return null;
        }
        $template->loadMissing('contents');
        foreach (array_unique(array_filter([$locale, EngagementSettings::get('fallback_locale'), 'en'])) as $candidate) {
            $row = $template->content($candidate);
            $content = $useDraft ? ($row?->draft ?? $row?->content) : $row?->content;
            if ($content) {
                return [$content, $candidate];
            }
        }

        return null;
    }

    public function visible(array $block, array $vars): bool
    {
        $if = $block['show_if'] ?? null;
        if (! is_array($if) || empty($if['var'])) {
            return true;
        }
        $value = trim((string) ($vars[$if['var']] ?? ''));

        return match ($if['op'] ?? 'filled') {
            'empty' => $value === '' || $value === '0',
            'gt' => is_numeric($value) && (float) $value > (float) ($if['value'] ?? 0),
            'eq' => $value === trim((string) ($if['value'] ?? '')),
            default => $value !== '' && $value !== '0',
        };
    }

    /** Layout data for the branded email view. */
    public function layout(EngagementCampaign $campaign, array $content, array $vars, string $locale, array $extra = []): array
    {
        $content['blocks'] = array_values(array_filter($content['blocks'] ?? [], fn ($b) => $this->visible($b, $vars)));
        $rendered = $this->renderer->render($content, $vars, $locale);

        return PlatformNotificationMail::layoutData($locale, 'info', [
            'subject' => $rendered['subject'], 'preheader' => $rendered['preheader'], 'headline' => $rendered['headline'], 'cta' => $rendered['cta'],
        ], array_merge([
            'blocks_html' => $rendered['blocks_html'], 'secondary' => $rendered['secondary'], 'footer_custom' => $rendered['footer'],
            'cta_url' => $rendered['cta_url'], 'chip' => $campaign->category?->name($locale),
            'category' => $campaign->category?->name($locale),
            'manage_url' => $vars['preferences_url'] ?? null, 'unsubscribe_url' => $vars['unsubscribe_url'] ?? null,
        ], $extra));
    }
}
