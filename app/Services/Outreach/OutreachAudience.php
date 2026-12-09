<?php

namespace App\Services\Outreach;

use App\Models\Outreach\ExternalContact;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * A campaign's audience: contacts in the chosen lists (none = all contacts), narrowed by a
 * whitelist of filters. Only eligible contacts ever become recipients (ExternalContact::eligible).
 */
class OutreachAudience
{
    public const FILTERS = ['location', 'has_website', 'has_phone', 'import_id', 'created_from', 'created_to'];

    /** Validated audience array from request input. */
    public static function clean(array $input): array
    {
        $lists = array_values(array_unique(array_map('intval', array_filter((array) ($input['lists'] ?? []), fn ($v) => ctype_digit((string) $v)))));
        $f = (array) ($input['filters'] ?? []);
        $date = fn ($v) => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : null;

        return ['lists' => $lists, 'filters' => array_filter([
            'location' => mb_substr(trim(strip_tags((string) ($f['location'] ?? ''))), 0, 100) ?: null,
            'has_website' => ! empty($f['has_website']) ? true : null,
            'has_phone' => ! empty($f['has_phone']) ? true : null,
            'import_id' => ctype_digit((string) ($f['import_id'] ?? '')) ? (int) $f['import_id'] : null,
            'created_from' => $date($f['created_from'] ?? null),
            'created_to' => $date($f['created_to'] ?? null),
        ], fn ($v) => $v !== null)];
    }

    /** Every contact the audience selects, eligible or not. */
    public function query(array $audience): Builder
    {
        $lists = (array) ($audience['lists'] ?? []);
        $f = (array) ($audience['filters'] ?? []);

        return ExternalContact::query()
            ->when($lists, fn ($q) => $q->whereExists(fn ($s) => $s->select(DB::raw(1))->from('external_contact_list_members')
                ->whereColumn('external_contact_list_members.external_contact_id', 'external_contacts.id')
                ->whereIn('external_contact_list_members.external_contact_list_id', $lists)))
            ->when($f['location'] ?? null, fn ($q, $v) => $q->where('location', 'like', '%'.addcslashes($v, '%_\\').'%'))
            ->when($f['has_website'] ?? null, fn ($q) => $q->whereNotNull('website')->where('website', '!=', ''))
            ->when($f['has_phone'] ?? null, fn ($q) => $q->whereNotNull('phone')->where('phone', '!=', ''))
            ->when($f['import_id'] ?? null, fn ($q, $v) => $q->where('external_contact_import_id', $v))
            ->when($f['created_from'] ?? null, fn ($q, $v) => $q->where('created_at', '>=', $v.' 00:00:00'))
            ->when($f['created_to'] ?? null, fn ($q, $v) => $q->where('created_at', '<=', $v.' 23:59:59'));
    }

    /** @return array{total: int, eligible: int, excluded: int} */
    public function estimate(array $audience): array
    {
        $total = $this->query($audience)->count();
        $eligible = $this->query($audience)->eligible()->count();

        return ['total' => $total, 'eligible' => $eligible, 'excluded' => $total - $eligible];
    }
}
