<?php

namespace App\Services\Subscribers;

use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Seller accounts for the team's Subscribers pages. A seller's workspace accounts
 * (users.workspace_owner_id) are billed to and owned by them, so usage counts
 * include those accounts too.
 */
class SubscriberDirectory
{
    public const STATUSES = ['active', 'trial', 'expired', 'none'];

    public const SORTS = ['newest', 'oldest', 'expiring', 'expires_latest', 'last_payment', 'top_paying', 'name'];

    /** Which date the from/to range applies to. */
    public const DATE_FIELDS = ['joined', 'expires', 'paid'];

    public function sellers(): Builder
    {
        return User::role('seller')->whereNull('users.workspace_owner_id')
            ->whereDoesntHave('roles', fn ($q) => $q->whereIn('name', ['admin', 'customer_support']));
    }

    /** active (paid, in term), trial (free, in term), expired, or none. */
    public function status($subscription): string
    {
        if (! $subscription) {
            return 'none';
        }
        $inTerm = $subscription->is_active && in_array($subscription->status, ['active', 'trial'], true)
            && (! $subscription->end_date || $subscription->end_date->gte(today()));

        return $inTerm ? ($subscription->status === 'trial' ? 'trial' : 'active') : 'expired';
    }

    /** "In term" for a subscription row aliased as s. */
    private function activeSql(string $alias = 's'): string
    {
        return "$alias.is_active = 1 AND $alias.status IN ('active', 'trial') AND ($alias.end_date IS NULL OR $alias.end_date >= ?)";
    }

    public function summary(): array
    {
        $today = now()->toDateString();
        $ids = $this->sellers()->select('users.id');
        $row = DB::table('users as u')->whereIn('u.id', $ids)
            ->leftJoin('subscriptions as s', 's.id', '=', DB::raw('(SELECT MAX(x.id) FROM subscriptions x WHERE x.user_id = u.id)'))
            ->selectRaw('COUNT(*) as total,
                SUM(CASE WHEN s.id IS NOT NULL AND '.$this->activeSql().' AND s.status = \'active\' THEN 1 ELSE 0 END) as paid,
                SUM(CASE WHEN s.id IS NOT NULL AND '.$this->activeSql().' AND s.status = \'trial\' THEN 1 ELSE 0 END) as trial,
                SUM(CASE WHEN s.id IS NOT NULL AND NOT ('.$this->activeSql().') THEN 1 ELSE 0 END) as expired,
                SUM(CASE WHEN s.id IS NULL THEN 1 ELSE 0 END) as none,
                SUM(CASE WHEN u.created_at >= ? THEN 1 ELSE 0 END) as new_this_month,
                SUM(CASE WHEN s.id IS NOT NULL AND '.$this->activeSql().' AND s.end_date <= ? THEN 1 ELSE 0 END) as expiring_soon',
                [$today, $today, $today, now()->startOfMonth(), $today, now()->addDays(7)->toDateString()])->first();

        return [
            'total' => (int) $row->total, 'paid' => (int) $row->paid, 'trial' => (int) $row->trial,
            'expired' => (int) $row->expired, 'none' => (int) $row->none,
            'new_this_month' => (int) $row->new_this_month, 'expiring_soon' => (int) $row->expiring_soon,
            'revenue' => (float) DB::table('wallet_transactions')->whereIn('seller_id', $ids)
                ->where('category', 'subscription')->where('status', 'completed')->selectRaw('SUM(amount - COALESCE(vat, 0)) as total')->value('total'),
        ];
    }

    public function search(array $filters): LengthAwarePaginator
    {
        $today = now()->toDateString();
        $latest = '(SELECT MAX(x.id) FROM subscriptions x WHERE x.user_id = users.id)';
        $accounts = '(SELECT a.id FROM users a WHERE a.id = users.id OR a.workspace_owner_id = users.id)';
        $query = $this->sellers()->with('subscription.bundle')
            ->leftJoin('subscriptions as s', 's.id', '=', DB::raw($latest))
            ->select('users.*')
            ->selectRaw("(SELECT COALESCE(SUM(t.amount - COALESCE(t.vat, 0)), 0) FROM wallet_transactions t WHERE t.seller_id = users.id AND t.category = 'subscription' AND t.status = 'completed') as total_paid")
            ->selectRaw("(SELECT COUNT(*) FROM social_accounts sa WHERE sa.user_id IN $accounts) as accounts_count")
            ->selectRaw("(SELECT COUNT(*) FROM posts p WHERE p.user_id IN $accounts) as posts_count")
            ->selectRaw("(SELECT MAX(t.created_at) FROM wallet_transactions t WHERE t.seller_id = users.id AND t.category = 'subscription' AND t.status = 'completed') as last_paid_at")
            ->selectRaw('(SELECT MAX(d.last_seen_at) FROM user_login_devices d WHERE d.user_id = users.id) as last_seen_at');

        if ($search = trim((string) ($filters['search'] ?? ''))) {
            $query->where(fn ($q) => $q->where('users.name', 'like', "%$search%")->orWhere('users.email', 'like', "%$search%")->orWhere('users.mobile', 'like', "%$search%"));
        }
        if (($plan = $filters['plan'] ?? null) !== null && $plan !== '') {
            $plan === 'none' ? $query->whereNull('s.id') : $query->where('s.bundle_id', (int) $plan);
        }
        match ($filters['status'] ?? null) {
            'active' => $query->whereNotNull('s.id')->whereRaw($this->activeSql(), [$today])->where('s.status', 'active'),
            'trial' => $query->whereNotNull('s.id')->whereRaw($this->activeSql(), [$today])->where('s.status', 'trial'),
            'expired' => $query->whereNotNull('s.id')->whereRaw('NOT ('.$this->activeSql().')', [$today]),
            'none' => $query->whereNull('s.id'),
            default => null,
        };
        $from = ($filters['from'] ?? null) ? Carbon::parse($filters['from'])->startOfDay() : null;
        $to = ($filters['to'] ?? null) ? Carbon::parse($filters['to'])->endOfDay() : null;
        if ($from || $to) {
            $paid = fn ($q) => $q->selectRaw('1')->from('wallet_transactions as t')->whereColumn('t.seller_id', 'users.id')
                ->where('t.category', 'subscription')->where('t.status', 'completed')
                ->when($from, fn ($q) => $q->where('t.created_at', '>=', $from))->when($to, fn ($q) => $q->where('t.created_at', '<=', $to));
            match ($filters['date_field'] ?? 'joined') {
                'expires' => $query->when($from, fn ($q) => $q->whereDate('s.end_date', '>=', $from->toDateString()))->when($to, fn ($q) => $q->whereDate('s.end_date', '<=', $to->toDateString())),
                'paid' => $query->whereExists($paid),
                default => $query->when($from, fn ($q) => $q->where('users.created_at', '>=', $from))->when($to, fn ($q) => $q->where('users.created_at', '<=', $to)),
            };
        }
        match ($filters['sort'] ?? 'newest') {
            'expires_latest' => $query->orderByRaw('s.end_date IS NULL')->orderByDesc('s.end_date'),
            'last_payment' => $query->orderByRaw('last_paid_at IS NULL')->orderByDesc('last_paid_at'),
            'oldest' => $query->orderBy('users.created_at')->orderBy('users.id'),
            'expiring' => $query->orderByRaw('s.end_date IS NULL')->orderBy('s.end_date'),
            'top_paying' => $query->orderByDesc('total_paid'),
            'name' => $query->orderBy('users.name'),
            default => $query->orderByDesc('users.created_at')->orderByDesc('users.id'),
        };

        return $query->paginate(20)->withQueryString();
    }

    /** Everything the platform knows about one seller, for the detail page. */
    public function detail(User $user): array
    {
        $accountIds = User::query()->where('id', $user->id)->orWhere('workspace_owner_id', $user->id)->pluck('id');
        $count = fn (string $table, string $column = 'user_id') => Schema::hasTable($table) ? DB::table($table)->whereIn($column, $accountIds)->count() : 0;
        $subscription = $user->subscription()->latest('id')->first();
        $payments = DB::table('wallet_transactions')->where('seller_id', $user->id)->orderByDesc('created_at')->orderByDesc('id')->limit(25)->get()
            ->map(function ($payment) {
                $meta = json_decode($payment->meta ?? '[]', true) ?: [];

                return (object) [
                    'number' => $payment->transaction_no, 'category' => $payment->category, 'status' => $payment->status,
                    'amount' => (float) $payment->amount, 'vat' => (float) $payment->vat, 'discount' => (float) $payment->discount,
                    'gateway' => $payment->payment_gateway, 'method' => $payment->payment_method,
                    'plan' => $meta['bundle_name'] ?? null, 'cycle' => $meta['cycle'] ?? null,
                    'remarks' => $payment->remarks, 'created_at' => Carbon::parse($payment->created_at),
                ];
            });
        $completed = DB::table('wallet_transactions')->where('seller_id', $user->id)->where('category', 'subscription')->where('status', 'completed');
        $posts = DB::table('posts')->whereIn('user_id', $accountIds)->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status');

        return [
            'subscriber' => $user,
            'subscription' => $subscription,
            'daysLeft' => $subscription?->end_date ? (int) now()->startOfDay()->diffInDays($subscription->end_date, false) : null,
            'isActive' => $subscription && $subscription->is_active && in_array($subscription->status, ['active', 'trial'], true)
                && (! $subscription->end_date || $subscription->end_date->gte(today())),
            'cycles' => $subscription ? $subscription->cycles()->with('bundle')->latest('id')->limit(12)->get() : collect(),
            'payments' => $payments,
            'billing' => [
                'total_paid' => (float) (clone $completed)->selectRaw('SUM(amount - COALESCE(vat, 0)) as total')->value('total'),
                'vat' => (float) (clone $completed)->sum('vat'),
                'payments' => (clone $completed)->count(),
                'failed' => DB::table('wallet_transactions')->where('seller_id', $user->id)->where('status', 'rejected')->count(),
                'last_payment_at' => ($last = (clone $completed)->max('created_at')) ? Carbon::parse($last) : null,
            ],
            'coupons' => Schema::hasTable('coupon_redemptions') ? DB::table('coupon_redemptions')->where('user_id', $user->id)->latest('id')->limit(10)->get() : collect(),
            'accounts' => DB::table('social_accounts')->whereIn('user_id', $accountIds)->orderBy('platform')
                ->get(['platform', 'name', 'username', 'avatar_url', 'is_token_valid', 'has_posting_permission', 'has_messaging_permission', 'has_ads_permission', 'created_at']),
            'workspaces' => Schema::hasTable('workspaces') ? DB::table('workspaces')->where('owner_id', $user->id)->orderBy('id')->get(['name', 'kind', 'industry', 'country', 'last_opened_at', 'created_at']) : collect(),
            'team' => Schema::hasTable('seller_team_members') ? DB::table('seller_team_members')->where('owner_id', $user->id)->orderBy('id')->get(['name', 'email', 'role', 'accepted_at', 'created_at']) : collect(),
            'business' => $user->businessProfile,
            'usage' => [
                'posts' => (int) $posts->sum(), 'published' => (int) ($posts['published'] ?? 0),
                'scheduled' => (int) ($posts['scheduled'] ?? 0), 'failed_posts' => (int) ($posts['failed'] ?? 0),
                'comments' => $count('post_comments'), 'media' => $count('media_assets'),
                'ad_campaigns' => $count('ad_campaigns'), 'ads' => $count('ads'),
                'email_campaigns' => $count('email_campaigns'), 'email_subscribers' => $count('email_subscribers'),
                'crm_contacts' => $count('crm_contacts', 'owner_id'),
            ],
            'tickets' => DB::table('tickets')->where('user_id', $user->id)->orderByDesc('updated_at')->limit(8)->get(['id', 'ticket_number', 'subject', 'status', 'priority', 'updated_at']),
            'devices' => DB::table('user_login_devices')->where('user_id', $user->id)->orderByDesc('last_seen_at')->limit(5)->get(['label', 'last_seen_at', 'created_at']),
        ];
    }

    /** JSON for the Vue profile page: detail() plus history charts, key events and health checks. */
    public function profile(User $user): array
    {
        $d = $this->detail($user);
        $subscription = $d['subscription'];
        $accountIds = User::query()->where('id', $user->id)->orWhere('workspace_owner_id', $user->id)->pluck('id');
        $iso = fn ($value) => $value ? Carbon::parse($value)->toIso8601String() : null;
        $start = now()->startOfMonth()->subMonths(11);
        $month = fn (string $field) => DB::connection()->getDriverName() === 'sqlite' ? "strftime('%Y-%m', $field)" : "DATE_FORMAT($field, '%Y-%m')";

        $postsByMonth = DB::table('posts')->whereIn('user_id', $accountIds)->where('created_at', '>=', $start)
            ->selectRaw($month('created_at')." as m, COUNT(*) as total, SUM(CASE WHEN status = 'published' THEN 1 ELSE 0 END) as published, SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) as failed")
            ->groupByRaw($month('created_at'))->get()->keyBy('m');
        $paidByMonth = DB::table('wallet_transactions')->where('seller_id', $user->id)->where('category', 'subscription')->where('status', 'completed')
            ->where('created_at', '>=', $start)->selectRaw($month('created_at').' as m, SUM(amount - COALESCE(vat, 0)) as total')
            ->groupByRaw($month('created_at'))->pluck('total', 'm');
        $months = [];
        for ($i = 0; $i < 12; $i++) {
            $key = $start->copy()->addMonths($i)->format('Y-m');
            $row = $postsByMonth->get($key);
            $months[] = ['month' => $key.'-01', 'posts' => (int) ($row->total ?? 0), 'published' => (int) ($row->published ?? 0),
                'failed' => (int) ($row->failed ?? 0), 'paid' => round((float) ($paidByMonth[$key] ?? 0), 2)];
        }

        $events = $this->events($user, $subscription, $d['cycles'], $d['payments'], $d['accounts'], $d['tickets']);

        // Health: simple, explainable checks rather than an opaque score.
        $state = $this->status($subscription);
        $lastSeen = $d['devices']->first()?->last_seen_at;
        $broken = $d['accounts']->where('is_token_valid', false)->count();
        $checks = [
            ['key' => 'plan', 'ok' => in_array($state, ['active', 'trial'], true), 'weight' => 30,
                'label' => match ($state) { 'active' => 'Paid plan is active', 'trial' => 'On the free trial', 'expired' => 'Plan has expired', default => 'Has never subscribed' }],
            ['key' => 'expiry', 'ok' => ! ($d['daysLeft'] !== null && $d['daysLeft'] >= 0 && $d['daysLeft'] <= 7), 'weight' => 10,
                'label' => $d['daysLeft'] !== null && $d['daysLeft'] >= 0 && $d['daysLeft'] <= 7 ? "Plan ends in {$d['daysLeft']} days" : 'No plan ending this week'],
            ['key' => 'accounts', 'ok' => $d['accounts']->count() > 0 && $broken === 0, 'weight' => 20,
                'label' => $d['accounts']->isEmpty() ? 'No social accounts connected' : ($broken ? "$broken account(s) need reconnecting" : 'All accounts connected')],
            ['key' => 'activity', 'ok' => $postsByMonth->sum('total') > 0, 'weight' => 20,
                'label' => $postsByMonth->sum('total') > 0 ? 'Posted in the last 12 months' : 'No posts in the last 12 months'],
            ['key' => 'failed_posts', 'ok' => $d['usage']['failed_posts'] === 0, 'weight' => 10,
                'label' => $d['usage']['failed_posts'] ? "{$d['usage']['failed_posts']} failed post(s)" : 'No failed posts'],
            ['key' => 'seen', 'ok' => $lastSeen && Carbon::parse($lastSeen)->gte(now()->subDays(14)), 'weight' => 10,
                'label' => $lastSeen ? 'Last seen '.Carbon::parse($lastSeen)->diffForHumans() : 'Never signed in on a tracked device'],
        ];

        return [
            'subscriber' => [
                'id' => $user->id, 'name' => $user->name, 'email' => $user->email, 'mobile' => $user->mobile,
                'verified' => (bool) $user->email_verified_at, 'is_active' => (bool) $user->is_active,
                'joined_at' => $iso($user->created_at), 'last_seen_at' => $iso($lastSeen),
                'language' => $user->ui_locale ?: $user->locale, 'timezone' => $user->timezone, 'marketing' => (bool) $user->marketing_opt_in_at,
                'member_days' => (int) $user->created_at?->diffInDays(now()),
            ],
            'status' => $state,
            'plan' => $subscription ? [
                'name' => $subscription->bundle?->name ?? $subscription->bundle_name, 'is_free' => (bool) $subscription->bundle?->is_free,
                'price' => $subscription->bundle ? (float) $subscription->bundle->price : null, 'cycle' => $subscription->billing_period_label,
                'start' => $subscription->start_date?->toDateString(), 'end' => $subscription->end_date?->toDateString(),
                'days_left' => $d['daysLeft'], 'auto_renew' => $subscription->renewsAutomatically(),
                'cancelled_at' => $iso($subscription->cancelled_at), 'renewal_failed_at' => $iso($subscription->renewal_failed_at),
            ] : null,
            'billing' => array_merge($d['billing'], ['last_payment_at' => $iso($d['billing']['last_payment_at'])]),
            'payments' => $d['payments']->map(fn ($p) => array_merge((array) $p, ['created_at' => $p->created_at->toIso8601String()]))->values(),
            'usage' => $d['usage'] + ['accounts' => $d['accounts']->count()],
            'accounts' => $d['accounts']->map(fn ($a) => [
                'platform' => $a->platform, 'name' => $a->name, 'username' => $a->username, 'avatar' => $a->avatar_url,
                'valid' => (bool) $a->is_token_valid, 'posting' => (bool) $a->has_posting_permission, 'inbox' => (bool) $a->has_messaging_permission,
                'ads' => (bool) $a->has_ads_permission, 'connected_at' => $iso($a->created_at),
            ])->values(),
            'workspaces' => $d['workspaces']->map(fn ($w) => ['name' => $w->name, 'kind' => $w->kind, 'industry' => $w->industry, 'country' => $w->country, 'last_opened_at' => $iso($w->last_opened_at), 'created_at' => $iso($w->created_at)])->values(),
            'team' => $d['team']->map(fn ($m) => ['name' => $m->name, 'email' => $m->email, 'role' => $m->role, 'joined' => (bool) $m->accepted_at, 'invited_at' => $iso($m->created_at)])->values(),
            'business' => $d['business'] ? ['name' => $d['business']->business_name, 'phone' => $d['business']->phone, 'address' => $d['business']->address] : null,
            'tickets' => $d['tickets']->map(fn ($t) => ['id' => $t->id, 'number' => $t->ticket_number, 'subject' => $t->subject, 'status' => $t->status, 'priority' => $t->priority, 'updated_at' => $iso($t->updated_at), 'url' => route('admin.tickets.show', $t->id)])->values(),
            'coupons' => collect($d['coupons'])->map(fn ($c) => ['code' => $c->code, 'discount' => (float) $c->discount, 'currency' => $c->currency ?? 'SAR', 'status' => $c->status, 'at' => $iso($c->created_at)])->values(),
            'devices' => $d['devices']->map(fn ($v) => ['label' => $v->label, 'last_seen_at' => $iso($v->last_seen_at), 'first_seen_at' => $iso($v->created_at)])->values(),
            'months' => $months,
            'events' => $events->take(30)->values(),
            'health' => ['score' => (int) collect($checks)->where('ok', true)->sum('weight'), 'checks' => $checks],
        ];
    }

    /**
     * Posts and completed subscription payments for one subscriber between two dates,
     * by day for ranges up to 62 days and by month for longer ones.
     */
    public function activity(User $user, Carbon $from, Carbon $to): array
    {
        $from = $from->copy()->startOfDay();
        $to = $to->copy()->endOfDay();
        $daily = $from->diffInDays($to) < 62;
        $sqlite = DB::connection()->getDriverName() === 'sqlite';
        $bucket = fn (string $field) => $daily
            ? ($sqlite ? "strftime('%Y-%m-%d', $field)" : "DATE_FORMAT($field, '%Y-%m-%d')")
            : ($sqlite ? "strftime('%Y-%m', $field)" : "DATE_FORMAT($field, '%Y-%m')");
        $accountIds = User::query()->where('id', $user->id)->orWhere('workspace_owner_id', $user->id)->pluck('id');

        $posts = DB::table('posts')->whereIn('user_id', $accountIds)->whereBetween('created_at', [$from, $to])
            ->selectRaw($bucket('created_at')." as b, COUNT(*) as total, SUM(CASE WHEN status = 'published' THEN 1 ELSE 0 END) as published, SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) as failed")
            ->groupByRaw($bucket('created_at'))->get()->keyBy('b');
        $paid = DB::table('wallet_transactions')->where('seller_id', $user->id)->where('category', 'subscription')->where('status', 'completed')
            ->whereBetween('created_at', [$from, $to])
            ->selectRaw($bucket('created_at').' as b, SUM(amount - COALESCE(vat, 0)) as total, COUNT(*) as payments')
            ->groupByRaw($bucket('created_at'))->get()->keyBy('b');

        $buckets = [];
        for ($cursor = $daily ? $from->copy() : $from->copy()->startOfMonth(); $cursor->lte($to); $daily ? $cursor->addDay() : $cursor->addMonth()) {
            $key = $cursor->format($daily ? 'Y-m-d' : 'Y-m');
            $row = $posts->get($key);
            $pay = $paid->get($key);
            $buckets[] = [
                'date' => $daily ? $key : $key.'-01',
                'posts' => (int) ($row->total ?? 0), 'published' => (int) ($row->published ?? 0), 'failed' => (int) ($row->failed ?? 0),
                'paid' => round((float) ($pay->total ?? 0), 2), 'payments' => (int) ($pay->payments ?? 0),
            ];
        }

        return ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'unit' => $daily ? 'day' : 'month', 'buckets' => $buckets];
    }

    /** Structured history events, newest first. The page builds the wording (English or Arabic) from these fields. */
    private function events(User $user, $subscription, $cycles, $payments, $accounts, $tickets)
    {
        $iso = fn ($value) => $value ? Carbon::parse($value)->toIso8601String() : null;
        $events = collect([['group' => 'account', 'type' => 'joined', 'at' => $iso($user->created_at)]]);
        foreach ($cycles as $cycle) {
            $events->push(['group' => 'plan', 'type' => 'plan_'.($cycle->type ?: 'change'), 'at' => $iso($cycle->created_at ?? $cycle->start_date),
                'plan' => $cycle->bundle?->name, 'status' => $cycle->status,
                'price' => $cycle->bundle && ! $cycle->bundle->is_free ? (float) $cycle->bundle->price : null, 'free' => (bool) $cycle->bundle?->is_free,
                'period_start' => $cycle->start_date?->toDateString(), 'period_end' => $cycle->end_date?->toDateString()]);
        }
        foreach ($payments as $payment) {
            $events->push(['group' => 'payment', 'type' => 'payment', 'at' => $payment->created_at->toIso8601String(),
                'status' => $payment->status, 'amount' => $payment->amount, 'vat' => $payment->vat, 'discount' => $payment->discount,
                'plan' => $payment->plan, 'cycle' => $payment->cycle, 'method' => $payment->method, 'gateway' => $payment->gateway,
                'reason' => $payment->remarks, 'reference' => $payment->number, 'category' => $payment->category]);
        }
        foreach ($accounts as $account) {
            $events->push(['group' => 'connection', 'type' => 'account', 'at' => $iso($account->created_at),
                'platform' => $account->platform, 'name' => $account->name ?: $account->username, 'valid' => (bool) $account->is_token_valid]);
        }
        foreach ($tickets as $ticket) {
            $events->push(['group' => 'support', 'type' => 'ticket', 'at' => $iso($ticket->updated_at), 'subject' => $ticket->subject,
                'reference' => $ticket->ticket_number, 'status' => $ticket->status, 'priority' => $ticket->priority, 'url' => route('admin.tickets.show', $ticket->id)]);
        }
        if ($subscription?->cancelled_at) {
            $events->push(['group' => 'plan', 'type' => 'cancelled', 'at' => $iso($subscription->cancelled_at), 'plan' => $subscription->bundle?->name]);
        }
        if ($subscription?->renewal_failed_at) {
            $events->push(['group' => 'plan', 'type' => 'renewal_failed', 'at' => $iso($subscription->renewal_failed_at), 'plan' => $subscription->bundle?->name]);
        }

        return $events->filter(fn ($e) => $e['at'])->sortByDesc('at')->values();
    }

    /** One page of a subscriber's full history, optionally of one kind (payment, plan, connection, support). */
    public function history(User $user, ?string $group, int $page, int $perPage = 10): array
    {
        $accountIds = User::query()->where('id', $user->id)->orWhere('workspace_owner_id', $user->id)->pluck('id');
        $subscription = $user->subscription()->latest('id')->first();
        $payments = DB::table('wallet_transactions')->where('seller_id', $user->id)->orderByDesc('created_at')->get()->map(function ($payment) {
            $meta = json_decode($payment->meta ?? '[]', true) ?: [];

            return (object) ['number' => $payment->transaction_no, 'category' => $payment->category, 'status' => $payment->status,
                'amount' => (float) $payment->amount, 'vat' => (float) $payment->vat, 'discount' => (float) $payment->discount,
                'gateway' => $payment->payment_gateway, 'method' => $payment->payment_method, 'plan' => $meta['bundle_name'] ?? null,
                'cycle' => $meta['cycle'] ?? null, 'remarks' => $payment->remarks, 'created_at' => Carbon::parse($payment->created_at)];
        });
        $cycles = $subscription ? $subscription->cycles()->with('bundle')->latest('id')->get() : collect();
        $accounts = DB::table('social_accounts')->whereIn('user_id', $accountIds)->get(['platform', 'name', 'username', 'is_token_valid', 'created_at']);
        $tickets = DB::table('tickets')->where('user_id', $user->id)->get(['id', 'ticket_number', 'subject', 'status', 'priority', 'updated_at']);

        $all = $this->events($user, $subscription, $cycles, $payments, $accounts, $tickets);
        $counts = ['all' => $all->count()] + $all->countBy('group')->all();
        $filtered = $group ? $all->where('group', $group)->values() : $all;
        $pages = max(1, (int) ceil($filtered->count() / $perPage));
        $page = min(max(1, $page), $pages);

        return [
            'items' => $filtered->slice(($page - 1) * $perPage, $perPage)->values(),
            'counts' => $counts,
            'pagination' => ['page' => $page, 'pages' => $pages, 'total' => $filtered->count(), 'from' => $filtered->isEmpty() ? 0 : ($page - 1) * $perPage + 1, 'to' => min($page * $perPage, $filtered->count())],
        ];
    }
}
