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
}
