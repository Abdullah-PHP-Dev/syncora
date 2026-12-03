<?php

namespace App\Services\PlatformEngagement;

use App\Models\PlatformEngagement\EngagementCampaign;
use App\Models\User;
use App\Support\Gemini\RetryPolicy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * AI-written {{ recommendation }} for campaigns that enable it.
 *
 *  - Input: only the recipient's own verified figures (Recommendations::inputs - the business report
 *    values resolved through ReportScope) and the report period. No name, email or free text.
 *  - Output is checked: plain text, short, no links, and every number in it must be one of the input
 *    figures - otherwise it is discarded and the rule-based text is used. AI never adds a metric.
 *  - Cached per person + inputs + language (engagement_ai_contents), so retries, test sends and the
 *    same figures next time never pay twice. The table is also the monthly generation counter.
 *  - Off unless the administrator enables it; a monthly generation limit; any failure, timeout,
 *    missing key or a recipient without figures falls back to the rule-based text.
 *  - Uses the platform's existing Gemini key (admin setting gemini_api_key), sent as a header so
 *    it can never appear in an error message or log.
 */
class AiRecommendations
{
    public const PROMPT_VERSION = 1;

    public function __construct(private Recommendations $rules) {}

    public static function enabled(): bool
    {
        return (bool) EngagementSettings::get('ai_enabled');
    }

    /** Does this campaign want AI text, and does its template use {{ recommendation }}? */
    public static function wanted(EngagementCampaign $campaign, array $content): bool
    {
        return (bool) $campaign->ai_recommendation && str_contains(json_encode($content, JSON_UNESCAPED_UNICODE), 'recommendation');
    }

    /**
     * @return array{text: string, source: string} source: ai | cached | fallback:<why>
     *  $generate = false (dry run, previews): a cached text or the fallback, never a new call.
     */
    public function for(User $person, EngagementCampaign $campaign, array $vars, string $locale, bool $generate = true): array
    {
        $fallback = fn (string $why) => ['text' => $this->rules->text($vars, $locale), 'source' => 'fallback:'.$why];
        if (! self::enabled()) {
            return $fallback('disabled');
        }
        $inputs = Recommendations::inputs($vars);
        if (! $inputs) {
            return $fallback('no_figures');
        }
        $inputs = ['report_period' => (string) ($vars['report_period_label'] ?? '')] + $inputs;
        $model = (string) config('engagement.ai.model');
        $hash = hash('sha256', json_encode([$inputs, $model, self::PROMPT_VERSION], JSON_UNESCAPED_UNICODE));
        $cached = DB::table('engagement_ai_contents')->where('user_id', $person->id)->where('input_hash', $hash)->where('locale', $locale)->value('content');
        if ($cached !== null) {
            return ['text' => $cached, 'source' => 'cached'];
        }
        if (! $generate) {
            return $fallback('not_generated_yet');
        }
        if ($this->usedThisMonth() >= max(0, (int) EngagementSettings::get('ai_monthly_limit'))) {
            return $fallback('monthly_limit');
        }
        $key = adminSetting('gemini_api_key');
        if (! $key) {
            return $fallback('no_api_key');
        }

        try {
            $response = Http::timeout((int) config('engagement.ai.timeout', 15))
                ->withHeaders(['x-goog-api-key' => $key])
                ->retry(1, fn ($attempt, $e) => RetryPolicy::delayMs($attempt, $e), fn ($e) => RetryPolicy::isRetryable($e), throw: false)
                ->post('https://generativelanguage.googleapis.com/v1beta/models/'.$model.':generateContent', [
                    'contents' => [['role' => 'user', 'parts' => [['text' => $this->prompt($inputs, $locale)]]]],
                    'generationConfig' => [
                        'temperature' => 0.4, 'maxOutputTokens' => 300,
                        'response_mime_type' => 'application/json',
                        'response_schema' => ['type' => 'OBJECT', 'properties' => ['recommendation' => ['type' => 'STRING']], 'required' => ['recommendation']],
                    ],
                ]);
        } catch (\Throwable $e) {
            Log::warning('Engagement AI recommendation failed.', ['user' => $person->id, 'error' => class_basename($e)]);

            return $fallback('error');
        }
        $data = json_decode((string) $response->json('candidates.0.content.parts.0.text'), true);
        if (! $response->successful() || ! is_array($data)) {
            Log::warning('Engagement AI recommendation failed.', ['user' => $person->id, 'status' => $response->status()]);

            return $fallback('error');
        }
        $text = $this->clean((string) ($data['recommendation'] ?? ''));
        if (! $this->valid($text, $inputs)) {
            Log::info('Engagement AI recommendation rejected by validation.', ['user' => $person->id]);

            return $fallback('rejected');
        }

        $promptTokens = (int) $response->json('usageMetadata.promptTokenCount', 0);
        $outputTokens = (int) $response->json('usageMetadata.candidatesTokenCount', 0);
        DB::table('engagement_ai_contents')->insertOrIgnore([[
            'user_id' => $person->id, 'engagement_campaign_id' => $campaign->id, 'input_hash' => $hash, 'locale' => $locale,
            'content' => $text, 'model' => mb_substr($model, 0, 60), 'prompt_tokens' => $promptTokens, 'output_tokens' => $outputTokens,
            'cost_usd' => self::cost($promptTokens, $outputTokens), 'created_at' => now(),
        ]]);

        return ['text' => $text, 'source' => 'ai'];
    }

    /** USD for these tokens at the administrator's prices (per million tokens), or null when no price is set. */
    public static function cost(int $promptTokens, int $outputTokens): ?float
    {
        $in = (float) EngagementSettings::get('ai_input_price');
        $out = (float) EngagementSettings::get('ai_output_price');
        if ($in <= 0 && $out <= 0) {
            return null;
        }

        return round(($promptTokens * $in + $outputTokens * $out) / 1_000_000, 6);
    }

    /** Estimate for a run: at most the remaining monthly generations, at the typical token counts. */
    public function estimate(int $recipients): array
    {
        $remaining = max(0, (int) EngagementSettings::get('ai_monthly_limit') - $this->usedThisMonth());
        $calls = min($recipients, $remaining);
        $tokensIn = (int) config('engagement.ai.estimated_prompt_tokens', 450);
        $tokensOut = (int) config('engagement.ai.estimated_output_tokens', 120);
        $cost = self::cost($calls * $tokensIn, $calls * $tokensOut);

        return ['enabled' => self::enabled(), 'calls' => $calls, 'remaining' => $remaining, 'over_limit' => max(0, $recipients - $remaining),
            'cost_usd' => $cost, 'model' => (string) config('engagement.ai.model')];
    }

    /** This month's generations, tokens and recorded cost (Settings page). */
    public function usage(): array
    {
        $row = DB::table('engagement_ai_contents')->where('created_at', '>=', now()->startOfMonth())
            ->selectRaw('COUNT(*) as calls, COALESCE(SUM(prompt_tokens), 0) as prompt_tokens, COALESCE(SUM(output_tokens), 0) as output_tokens, SUM(cost_usd) as cost')->first();

        return ['calls' => (int) $row->calls, 'prompt_tokens' => (int) $row->prompt_tokens, 'output_tokens' => (int) $row->output_tokens,
            'cost_usd' => $row->cost !== null ? (float) $row->cost : null, 'limit' => (int) EngagementSettings::get('ai_monthly_limit')];
    }

    public function usedThisMonth(): int
    {
        return DB::table('engagement_ai_contents')->where('created_at', '>=', now()->startOfMonth())->count();
    }

    private function prompt(array $inputs, string $locale): string
    {
        return 'You write one short recommendation for a small business that uses a social media management and CRM platform. '
            .'Write in '.($locale === 'ar' ? 'Arabic' : 'English').', 1-3 sentences, plain text, no greeting, no links, no emojis. '
            .'Base it only on these figures (JSON; a missing figure means unknown - do not guess it):'."\n"
            .json_encode($inputs, JSON_UNESCAPED_UNICODE)."\n"
            .'Rules: do not state any number that is not one of the figures above (write numbers exactly as given, or no numbers at all); '
            .'never invent results, percentages, prices, dates or promises; suggest a concrete next step inside the platform '
            .'(plan and schedule posts, connect accounts, follow up leads and deals, reuse content that performed well).';
    }

    private function clean(string $text): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', strip_tags($text)) ?? '');

        return trim($text, " \"'");
    }

    /** Short, no links, and no number that isn't one of the input figures. */
    public function valid(string $text, array $inputs): bool
    {
        if ($text === '' || mb_strlen($text) > 600 || preg_match('~https?://|www\.|\{\{|\}\}|<|>~iu', $text)) {
            return false;
        }
        $allowed = [];
        foreach ($inputs as $value) {
            foreach (self::numbers((string) $value) as $number) {
                $allowed[$number] = true;
            }
        }
        foreach (self::numbers($text) as $number) {
            if (! isset($allowed[$number])) {
                return false;
            }
        }

        return true;
    }

    /** Every number in a text, normalized: Arabic-Indic digits → 0-9, thousands separators removed. */
    public static function numbers(string $text): array
    {
        $text = strtr($text, ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9', '٬' => ',', '٫' => '.']);
        preg_match_all('/\d[\d,]*(?:\.\d+)?/u', $text, $m);

        return array_values(array_unique(array_map(function (string $n) {
            $n = str_replace(',', '', $n);
            if (str_contains($n, '.')) {
                $n = rtrim(rtrim($n, '0'), '.');
            }
            $n = ltrim($n, '0');

            return $n === '' || $n[0] === '.' ? '0'.$n : $n;
        }, $m[0])));
    }
}
