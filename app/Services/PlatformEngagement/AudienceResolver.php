<?php

namespace App\Services\PlatformEngagement;

use App\Models\Notifications\EmailSuppression;
use App\Models\PlatformEngagement\EngagementCampaign;
use App\Models\PlatformEngagement\EngagementCategory;
use App\Models\Subscription;
use App\Models\User;
use App\Services\PackageAccessService;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Who a campaign reaches, resolved when it runs (never a stored list).
 *
 * People only: account owners (sellers - never the users rows that stand for workspaces,
 * never staff) and, if the campaign asks, their accepted team members. Segments are a
 * whitelist (plan, activity); there is no free-form query. Everyone in the segment who may
 * not be emailed is reported with a reason, so the dry run can show it.
 */
class AudienceResolver
{
    public const PLANS = ['all', 'paid', 'free', 'trial', 'plans', 'no_active_plan'];

    public const STAFF_ROLES = ['admin', 'customer_support', 'developer'];

    /** @var array<int, ?array> segment id => rules (loaded once per run) */
    private array $segments = [];

    public function __construct(private PreferenceService $preferences, private PackageAccessService $access, private SegmentRules $rules, private LifecycleTriggers $triggers) {}

    public function normalize(array $input): array
    {
        $data = Validator::make($input, [
            'plan' => ['required', Rule::in(self::PLANS)],
            'bundle_ids' => ['required_if:plan,plans', 'array'],
            'bundle_ids.*' => ['integer'],
            'active_within_days' => ['nullable', 'integer', 'between:1,365'],
            'inactive_for_days' => ['nullable', 'integer', 'between:1,365'],
            'segment_id' => ['nullable', 'integer', Rule::exists('engagement_segments', 'id')],
        ])->validate();

        return array_filter([
            'plan' => $data['plan'],
            'bundle_ids' => $data['plan'] === 'plans' ? array_values(array_map('intval', $data['bundle_ids'] ?? [])) : null,
            'active_within_days' => isset($data['active_within_days']) ? (int) $data['active_within_days'] : null,
            'inactive_for_days' => isset($data['inactive_for_days']) ? (int) $data['inactive_for_days'] : null,
            'segment_id' => isset($data['segment_id']) ? (int) $data['segment_id'] : null,
        ], fn ($v) => $v !== null);
    }

    /**
     * Calls $fn(User $person, ?string $reason, ?string $episode) for everyone in the segment, in chunks.
     * $reason is null when the person may be emailed, otherwise why not. $episode is set for a
     * lifecycle-triggered campaign (LifecycleTriggers): only people who are in the stage now and
     * haven't had it for this episode are included.
     */
    public function each(EngagementCampaign $campaign, callable $fn): void
    {
        $category = $campaign->category;
        $seen = [];
        $this->segments = []; // always the segment as saved now (long-running workers)
        $this->owners()->chunkById(max(50, (int) EngagementSettings::get('batch_size')), function (Collection $owners) use ($campaign, $category, $fn, &$seen) {
            $members = $campaign->recipient_mode === 'owners_and_team' ? $this->teamMembers($owners->pluck('id')->all()) : collect();
            foreach ($this->evaluate($owners, $members, $campaign, $category) as [$person, $reason, $episode]) {
                $email = mb_strtolower(trim((string) $person->email));
                if (isset($seen['u'.$person->id]) || ($email !== '' && isset($seen['e'.$email]))) {
                    continue; // one email per person and per address
                }
                $seen['u'.$person->id] = $seen['e'.$email] = true;
                $fn($person, $reason, $episode);
            }
        });
    }

    /** Counts for the editor and the "Run now" confirmation. */
    public function estimate(EngagementCampaign $campaign, int $samples = 0): array
    {
        $eligible = 0;
        $excluded = [];
        $list = [];
        $this->each($campaign, function (User $person, ?string $reason, ?string $episode = null) use (&$eligible, &$excluded, &$list, $samples) {
            $reason ? $excluded[$reason] = ($excluded[$reason] ?? 0) + 1 : $eligible++;
            if (count($list) < $samples) {
                $list[] = ['id' => $person->id, 'name' => $person->name, 'email' => $person->email, 'locale' => $this->locale($person), 'reason' => $reason];
            }
        });
        arsort($excluded);

        return ['eligible' => $eligible, 'excluded' => $excluded, 'excluded_total' => array_sum($excluded), 'samples' => $list];
    }

    /** Re-checked right before sending: consent, suppression and account state may have changed since the run started. */
    public function reasonFor(User $person, EngagementCampaign $campaign): ?string
    {
        $category = $campaign->category;
        $choice = $this->preferences->choices([$person->id], $category)->get($person->id);

        return $this->eligibility($person, $category, $choice, EmailSuppression::blocks($person->email));
    }

    /** Re-checked right before sending a triggered campaign: still in the same stage and episode? */
    public function stillInTrigger(User $person, EngagementCampaign $campaign, ?string $episode): bool
    {
        if (! LifecycleTriggers::isTriggered($campaign)) {
            return true;
        }
        $isUpgrade = ($campaign->trigger['type'] ?? '') === 'upgrade';
        $recent = $isUpgrade && isset($this->triggers->recentTransactional([$person->id])[$person->id]);
        $now = $this->triggers->episode($campaign, $person, true, $this->access->subscription($person), $this->lastActive($person), $recent);

        return $now !== null && $now === $episode;
    }

    /** The latest of last_active_at and the last sign-in (null = unknown). */
    public function lastActive(User $person): ?Carbon
    {
        return $this->activity(collect([$person]))[$person->id] ?? null;
    }

    public function locale(User $person): string
    {
        $locale = $person->locale ?: $person->ui_locale;

        return in_array($locale, config('engagement.locales'), true) ? $locale : '';
    }

    private function owners()
    {
        return User::query()->whereNull('workspace_owner_id')
            ->whereHas('roles', fn ($q) => $q->where('name', 'seller'))
            ->whereDoesntHave('roles', fn ($q) => $q->whereIn('name', self::STAFF_ROLES));
    }

    /** @return Collection<int, array{0: User, 1: int}> accepted members with their owner's id */
    private function teamMembers(array $ownerIds): Collection
    {
        if (! Schema::hasTable('seller_team_members')) {
            return collect();
        }
        $rows = DB::table('seller_team_members')->whereIn('owner_id', $ownerIds)->whereNotNull('accepted_at')->whereNotNull('user_id')->get(['owner_id', 'user_id']);
        $people = User::whereIn('id', $rows->pluck('user_id'))->whereNull('workspace_owner_id')
            ->whereDoesntHave('roles', fn ($q) => $q->whereIn('name', self::STAFF_ROLES))->get()->keyBy('id');

        return $rows->filter(fn ($r) => $people->has($r->user_id))->map(fn ($r) => [$people[$r->user_id], (int) $r->owner_id])->values();
    }

    /** @return array<int, array{0: User, 1: ?string, 2: ?string}> person, reason, episode */
    private function evaluate(Collection $owners, Collection $members, EngagementCampaign $campaign, EngagementCategory $category): array
    {
        $audience = $campaign->audience ?: ['plan' => 'all'];
        $subscriptions = Subscription::with('bundle')->whereIn('user_id', $owners->pluck('id'))->orderByDesc('id')->get()->unique('user_id')->keyBy('user_id');
        $people = $owners->map(fn (User $u) => [$u, $u->id])->concat($members);
        $ids = $people->map(fn ($p) => $p[0]->id)->unique()->all();
        $activity = $this->activity($people->map(fn ($p) => $p[0]));
        $choices = $this->preferences->choices($ids, $category);
        $suppressed = EmailSuppression::whereIn('email', $people->map(fn ($p) => mb_strtolower(trim((string) $p[0]->email)))->filter()->all())->pluck('email')->flip();

        $segment = $this->segment($audience['segment_id'] ?? null);
        $counts = $segment && $this->rules->usesBusinessCounts($segment) ? $this->businessCounts($owners->pluck('id')->all()) : [];

        $triggered = LifecycleTriggers::isTriggered($campaign);
        $recent = $triggered && ($campaign->trigger['type'] ?? '') === 'upgrade' ? $this->triggers->recentTransactional($owners->pluck('id')->all()) : [];

        $out = [];
        $episodes = [];
        foreach ($people as [$person, $ownerId]) {
            if (! $this->inPlan($audience, $subscriptions->get($ownerId)) || ! $this->inActivity($audience, $activity[$person->id] ?? null)) {
                continue; // outside the segment: not part of this audience at all
            }
            if ($segment && ! $this->rules->matches($segment, $this->facts($person, $subscriptions->get($ownerId), $activity[$person->id] ?? null, $counts[$ownerId] ?? []))) {
                continue;
            }
            $episode = null;
            if ($triggered) {
                $episode = $this->triggers->episode($campaign, $person, $person->id === $ownerId, $subscriptions->get($ownerId), $activity[$person->id] ?? null, isset($recent[$ownerId]));
                if ($episode === null) {
                    continue; // not in the lifecycle stage today
                }
                $episodes[$person->id] = $episode;
            }
            $out[] = [$person, $this->eligibility($person, $category, $choices->get($person->id), $suppressed->has(mb_strtolower(trim((string) $person->email)))), $episode];
        }
        if ($triggered && $campaign->id) {
            // Already had it for this episode: not part of today's audience.
            $handled = $this->triggers->handled($campaign, $episodes);
            $out = array_values(array_filter($out, fn ($row) => ! isset($handled[$row[0]->id])));
        }

        return $out;
    }

    private function eligibility(User $person, EngagementCategory $category, ?bool $choice, bool $suppressed): ?string
    {
        return match (true) {
            $person->is_active === false => 'account_inactive',
            ! filter_var((string) $person->email, FILTER_VALIDATE_EMAIL) => 'invalid_email',
            ! $person->email_verified_at && $person->created_at && $person->created_at->gte(Carbon::parse(config('engagement.verification_since'))) => 'unverified',
            $suppressed => 'suppressed',
            ! $category->is_active => 'category_inactive',
            default => $this->preferences->blockReason($person, $category, $choice),
        };
    }

    private function inPlan(array $audience, ?Subscription $subscription): bool
    {
        $active = $this->access->active($subscription);
        $free = (bool) $subscription?->bundle?->is_free;

        return match ($audience['plan'] ?? 'all') {
            'paid' => $active && $subscription->status === 'active' && ! $free,
            'free' => $active && $free,
            'trial' => $active && $subscription->status === 'trial',
            'plans' => $active && in_array((int) $subscription->bundle_id, $audience['bundle_ids'] ?? [], true),
            'no_active_plan' => ! $active,
            default => true,
        };
    }

    /** A deleted segment means nobody (never "everyone"). */
    private function segment(?int $id): ?array
    {
        if (! $id) {
            return null;
        }
        if (! array_key_exists($id, $this->segments)) {
            $this->segments[$id] = \App\Models\PlatformEngagement\EngagementSegment::find($id)?->rules ?? ['match' => 'all', 'conditions' => [['field' => 'plan_status', 'op' => 'is', 'value' => '__deleted__']]];
        }

        return $this->segments[$id];
    }

    private function facts(User $person, ?Subscription $subscription, ?Carbon $lastActive, array $counts): array
    {
        $locale = $person->locale ?: $person->ui_locale;

        return [
            'plan_status' => ! $subscription ? 'none' : ($this->access->active($subscription) ? ($subscription->status === 'trial' ? 'trial' : 'active') : 'expired'),
            'plan' => $subscription?->bundle_id,
            'locale' => in_array($locale, ['en', 'ar'], true) ? $locale : 'none',
            'signed_up_days_ago' => $person->created_at ? (int) $person->created_at->diffInDays(now(), true) : null,
            'last_active_days_ago' => $lastActive ? (int) $lastActive->diffInDays(now(), true) : null,
            'connected_accounts' => $counts['connected_accounts'] ?? 0,
            'posts_published_30_days' => $counts['posts_published_30_days'] ?? 0,
        ];
    }

    /** @return array<int, array{connected_accounts: int, posts_published_30_days: int}> per owner, over their own account + workspaces */
    private function businessCounts(array $ownerIds): array
    {
        $accountOwner = collect($ownerIds)->mapWithKeys(fn ($id) => [(int) $id => (int) $id])
            ->union(DB::table('users')->whereIn('workspace_owner_id', $ownerIds)->pluck('workspace_owner_id', 'id')->map(fn ($v) => (int) $v));
        $ids = $accountOwner->keys()->all();
        $grouped = fn ($query) => $query->whereIn('user_id', $ids)->groupBy('user_id')->selectRaw('user_id, COUNT(*) as n')->pluck('n', 'user_id');
        $accounts = Schema::hasTable('social_accounts') ? $grouped(DB::table('social_accounts')->where('is_token_valid', true)) : collect();
        $posts = Schema::hasTable('posts') && Schema::hasColumn('posts', 'published_at')
            ? $grouped(DB::table('posts')->whereIn('status', ['completed', 'published'])->where('published_at', '>=', ScheduleCalculator::db(now()->subDays(30)))) : collect();

        $out = [];
        foreach ($accountOwner as $accountId => $ownerId) {
            $out[$ownerId]['connected_accounts'] = ($out[$ownerId]['connected_accounts'] ?? 0) + (int) ($accounts[$accountId] ?? 0);
            $out[$ownerId]['posts_published_30_days'] = ($out[$ownerId]['posts_published_30_days'] ?? 0) + (int) ($posts[$accountId] ?? 0);
        }

        return $out;
    }

    /** Unknown activity (never signed in since tracking began) is in neither activity segment. */
    private function inActivity(array $audience, ?Carbon $lastActive): bool
    {
        if (! empty($audience['active_within_days']) && (! $lastActive || $lastActive->lt(now()->subDays($audience['active_within_days'])))) {
            return false;
        }
        if (! empty($audience['inactive_for_days']) && (! $lastActive || $lastActive->gte(now()->subDays($audience['inactive_for_days'])))) {
            return false;
        }

        return true;
    }

    /** @return array<int, Carbon|null> the latest of last_active_at and the last sign-in */
    private function activity(Collection $people): array
    {
        $logins = Schema::hasTable('user_login_devices')
            ? DB::table('user_login_devices')->whereIn('user_id', $people->pluck('id'))->groupBy('user_id')->selectRaw('user_id, MAX(last_seen_at) as seen')->pluck('seen', 'user_id')
            : collect();
        $hasColumn = Schema::hasColumn('users', 'last_active_at');

        return $people->mapWithKeys(function (User $u) use ($logins, $hasColumn) {
            $dates = array_filter([$hasColumn ? $u->last_active_at : null, $logins[$u->id] ?? null]);

            return [$u->id => $dates ? collect($dates)->map(fn ($d) => Carbon::parse($d))->max() : null];
        })->all();
    }
}
