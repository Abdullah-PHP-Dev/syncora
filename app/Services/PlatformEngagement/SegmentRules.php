<?php

namespace App\Services\PlatformEngagement;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Saved audience segments: a whitelist of fields, each with its own operators and value type.
 * Rules are validated here and evaluated in PHP against facts the AudienceResolver loads with
 * fixed queries - nothing an administrator types ever becomes SQL.
 *
 * {match: "all"|"any", conditions: [{field, op, value}, …]} (max 10 conditions)
 * Business fields (plan, accounts, posts) describe the account owner's business; a team member
 * included by the campaign is matched on their owner's business and their own person fields.
 */
class SegmentRules
{
    /** field => [operators, value type, extra] */
    public const FIELDS = [
        'plan_status' => [['is', 'is_not'], 'choice', ['active', 'trial', 'expired', 'none']],
        'plan' => [['in', 'not_in'], 'bundles', null],
        'locale' => [['is', 'is_not'], 'choice', ['en', 'ar', 'none']],
        'signed_up_days_ago' => [['gt', 'lt'], 'days', null],
        'last_active_days_ago' => [['gt', 'lt'], 'days', null],
        'connected_accounts' => [['gte', 'lt'], 'count', null],
        'posts_published_30_days' => [['gte', 'lt'], 'count', null],
    ];

    public const BUSINESS_COUNTS = ['connected_accounts', 'posts_published_30_days'];

    public const MAX_CONDITIONS = 10;

    public function normalize(array $input): array
    {
        $conditions = array_values(array_filter((array) ($input['conditions'] ?? []), fn ($c) => is_array($c) && ($c['field'] ?? '') !== ''));
        Validator::make(['match' => $input['match'] ?? 'all', 'conditions' => $conditions], [
            'match' => ['required', Rule::in(['all', 'any'])],
            'conditions' => ['required', 'array', 'min:1', 'max:'.self::MAX_CONDITIONS],
            'conditions.*.field' => ['required', Rule::in(array_keys(self::FIELDS))],
        ])->validate();

        $out = [];
        foreach ($conditions as $i => $condition) {
            [$ops, $type, $choices] = self::FIELDS[$condition['field']];
            $op = (string) ($condition['op'] ?? '');
            $value = $condition['value'] ?? null;
            $error = fn () => throw ValidationException::withMessages(["conditions.$i" => __('engagement.segments.invalid_condition', ['n' => $i + 1])]);
            if (! in_array($op, $ops, true)) {
                $error();
            }
            $value = match ($type) {
                'choice' => in_array($value, $choices, true) ? $value : $error(),
                'days' => is_numeric($value) && (int) $value >= 0 && (int) $value <= 3650 ? (int) $value : $error(),
                'count' => is_numeric($value) && (int) $value >= 0 && (int) $value <= 100000 ? (int) $value : $error(),
                'bundles' => $this->bundles((array) $value) ?: $error(),
            };
            $out[] = ['field' => $condition['field'], 'op' => $op, 'value' => $value];
        }

        return ['match' => $input['match'] ?? 'all', 'conditions' => $out];
    }

    /** @param array $facts plan_status, bundle_id, locale, signed_up_days_ago, last_active_days_ago (null = unknown), connected_accounts, posts_published_30_days */
    public function matches(array $rules, array $facts): bool
    {
        $results = array_map(fn ($c) => $this->check($c, $facts), $rules['conditions'] ?? []);
        if (! $results) {
            return true;
        }

        return ($rules['match'] ?? 'all') === 'any' ? in_array(true, $results, true) : ! in_array(false, $results, true);
    }

    public function usesBusinessCounts(array $rules): bool
    {
        return (bool) array_intersect(array_column($rules['conditions'] ?? [], 'field'), self::BUSINESS_COUNTS);
    }

    private function check(array $condition, array $facts): bool
    {
        $fact = $facts[$condition['field']] ?? null;
        $value = $condition['value'];

        return match ($condition['op']) {
            'is' => $fact === $value,
            'is_not' => $fact !== $value,
            'in' => in_array((int) $fact, $value, true),
            'not_in' => ! in_array((int) $fact, $value, true),
            'gt' => $fact !== null && $fact > $value,   // unknown never matches a comparison
            'lt' => $fact !== null && $fact < $value,
            'gte' => $fact !== null && $fact >= $value,
            default => false,
        };
    }

    private function bundles(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));

        return $ids ? DB::table('bundles')->whereIn('id', $ids)->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all() : [];
    }
}
