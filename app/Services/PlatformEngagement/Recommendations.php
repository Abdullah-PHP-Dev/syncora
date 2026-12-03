<?php

namespace App\Services\PlatformEngagement;

/**
 * The rule-based {{ recommendation }}: one or two next steps picked from the recipient's own
 * verified figures (the business report values already resolved for this email). No figure is
 * ever stated that isn't in those values, and a recipient without figures (a team member, or
 * report data unavailable) gets the general tip. Also the fallback whenever AI is off, over its
 * monthly limit, unavailable or its answer fails validation.
 */
class Recommendations
{
    /** Figures the rules (and the AI prompt) may use. */
    public const INPUTS = [
        'posts_published', 'scheduled_posts', 'total_engagements', 'total_views', 'total_reach', 'connected_accounts',
        'leads_generated', 'deals_created', 'deals_won', 'open_deals', 'crm_tasks_due', 'crm_activities_completed',
        'posts_published_last_7_days', 'scheduled_posts_next_7_days',
    ];

    /** @param array<string, string> $vars the email's variable values */
    public function text(array $vars, string $locale): string
    {
        $tips = array_slice($this->rules($vars), 0, 2);
        if (! $tips) {
            $tips = ['general'];
        }

        return implode(' ', array_map(fn ($key) => __('engagement.recommendations.'.$key, [], $locale), $tips));
    }

    /** The verified inputs: only figures that are known (non-empty) for this recipient. */
    public static function inputs(array $vars): array
    {
        $out = [];
        foreach (self::INPUTS as $name) {
            $value = trim((string) ($vars[$name] ?? ''));
            if ($value !== '') {
                $out[$name] = $value;
            }
        }

        return $out;
    }

    /** @return string[] rule keys, most useful first */
    private function rules(array $vars): array
    {
        $n = fn (string $name) => ($v = str_replace(',', '', trim((string) ($vars[$name] ?? '')))) === '' ? null : (float) $v;
        $tips = [];

        if ($n('connected_accounts') === 0.0) {
            $tips[] = 'connect_account';
        }
        $scheduled = $n('scheduled_posts') ?? $n('scheduled_posts_next_7_days');
        if ($scheduled === 0.0) {
            $tips[] = 'schedule_posts';
        }
        $published = $n('posts_published') ?? $n('posts_published_last_7_days');
        if ($published === 0.0 && $n('connected_accounts') !== 0.0) {
            $tips[] = 'publish_again';
        }
        if (($n('open_deals') ?? 0) > 0 && ($n('crm_tasks_due') ?? 0) > 0) {
            $tips[] = 'follow_up_deals';
        }
        if (($n('leads_generated') ?? 0) > 0 && ($n('deals_created') ?? 1) === 0.0) {
            $tips[] = 'convert_leads';
        }
        if (($published ?? 0) > 0 && ($n('total_engagements') ?? 0) > 0) {
            $tips[] = 'reuse_best_post';
        }

        return $tips;
    }
}
