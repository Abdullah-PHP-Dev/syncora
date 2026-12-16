<?php

namespace App\Services\Dashboard;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Admin dashboard figures for paid subscriptions and new free users.
 *
 * Paid: completed subscription payments (wallet_transactions), dated by the payment.
 * Amounts exclude VAT (amount - vat). Free: a seller's free-trial cycle start.
 */
class SubscriptionPerformance
{
    /** Revenue streams on the chart; each is a billing cycle chosen at checkout. */
    public const STREAMS = ['monthly', 'yearly'];

    public function paidQuery(): Builder
    {
        return DB::table('wallet_transactions as t')
            ->where('t.category', 'subscription')
            ->where('t.status', 'completed')
            ->where('t.direction', 'debit')
            ->where('t.amount', '>', 0);
    }

    public function freeQuery(): Builder
    {
        return DB::table('subscription_cycles as c')->where('c.type', 'trial');
    }

    public function activityCounts(): array
    {
        return [
            'subscriptions' => $this->paidQuery()->count(),
            'free' => $this->freeQuery()->distinct()->count('c.user_id'),
        ];
    }

    /** The month summary with a like-for-like comparison against the same dates last year. */
    public function snapshot(Carbon $now, int $month): array
    {
        $year = $now->year;
        $rows = $this->grouped($now->copy()->subYear()->startOfYear(), $now);
        $currentEnd = $month === $now->month ? $now->copy() : Carbon::create($year, $month, 1)->endOfMonth();
        $previousEnd = Carbon::create($year - 1, $month, 1);
        $previousEnd->day(min($currentEnd->day, $previousEnd->daysInMonth))->setTime($currentEnd->hour, $currentEnd->minute, $currentEnd->second);

        $current = $this->totals($rows, Carbon::create($year, $month, 1)->startOfDay(), $currentEnd);
        $previous = $this->totals($rows, Carbon::create($year - 1, $month, 1)->startOfDay(), $previousEnd);
        $ytd = $this->totals($rows, $now->copy()->startOfYear(), $now);

        $monthly = [];
        for ($m = 1; $m <= 12; $m++) {
            $start = Carbon::create($year, $m, 1)->startOfDay();
            $monthly[] = $m > $now->month ? null : $this->totals($rows, $start, $start->copy()->endOfMonth());
        }

        return [
            'year' => $year, 'month' => $month, 'current_month' => $now->month, 'today' => $now->toDateString(),
            'is_mtd' => $month === $now->month,
            'period_end' => $currentEnd->toDateString(), 'previous_period_end' => $previousEnd->toDateString(),
            'current' => $current, 'previous' => $previous, 'ytd' => $ytd, 'monthly' => $monthly,
            'comparison' => collect($current)->mapWithKeys(fn ($value, $key) => [$key => $this->comparison($value, $previous[$key])])->all(),
        ];
    }

    /** Chart buckets for a year (by month), month or week (by day) or a day (by hour). */
    public function chart(Carbon $now, string $view, Carbon $anchor): array
    {
        $anchor = $anchor->copy()->startOfDay();
        [$start, $end] = match ($view) {
            'yearly' => [$now->copy()->startOfYear(), $now->copy()->endOfYear()],
            'monthly' => [$anchor->copy()->startOfMonth(), $anchor->copy()->endOfMonth()],
            'weekly' => [$anchor->copy()->startOfWeek(Carbon::SUNDAY), $anchor->copy()->startOfWeek(Carbon::SUNDAY)->addDays(6)->endOfDay()],
            default => [$anchor->copy(), $anchor->copy()->endOfDay()],
        };
        $hourly = $view === 'daily';
        $currentEnd = $end->lessThan($now) ? $end->copy() : $now->copy();
        $rows = $this->grouped($start, $currentEnd, $hourly);
        $count = match ($view) { 'yearly' => 12, 'monthly' => $start->daysInMonth, 'weekly' => 7, default => 24 };

        $buckets = [];
        for ($i = 0; $i < $count; $i++) {
            $bucket = $start->copy();
            if ($view === 'yearly') {
                $bucket->addMonths($i); $bucketEnd = $bucket->copy()->endOfMonth();
            } elseif ($hourly) {
                $bucket->addHours($i); $bucketEnd = $bucket->copy()->endOfHour();
            } else {
                $bucket->addDays($i); $bucketEnd = $bucket->copy()->endOfDay();
            }
            $buckets[] = ['date' => $bucket->toDateTimeString(), 'current' => $bucket->greaterThan($now) ? null : $this->totals($rows, $bucket, $bucketEnd, $hourly)];
        }

        return [
            'view' => $view, 'anchor' => $anchor->toDateString(), 'year' => $now->year,
            'start' => $start->toDateString(), 'end' => $end->toDateString(), 'is_partial' => $end->greaterThan($now),
            'buckets' => $buckets, 'current' => $this->totals($rows, $start, $currentEnd, $hourly),
        ];
    }

    /** Paid and free activity on one day. */
    public function daily(Carbon $date): array
    {
        $from = $date->copy()->startOfDay();
        $to = $date->copy()->endOfDay();
        $cycle = $this->cycleExpression();
        $paid = $this->paidQuery()->whereBetween('t.created_at', [$from, $to])
            ->selectRaw("COUNT(*) as total,
                SUM(CASE WHEN $cycle = 'yearly' THEN 0 ELSE 1 END) as monthly,
                SUM(CASE WHEN $cycle = 'yearly' THEN 1 ELSE 0 END) as yearly,
                SUM(t.amount - COALESCE(t.vat, 0)) as amount_total,
                SUM(CASE WHEN $cycle = 'yearly' THEN 0 ELSE t.amount - COALESCE(t.vat, 0) END) as amount_monthly,
                SUM(CASE WHEN $cycle = 'yearly' THEN t.amount - COALESCE(t.vat, 0) ELSE 0 END) as amount_yearly,
                MAX(t.created_at) as last_at")->first();

        return [
            'date' => $date->toDateString(),
            'paid' => (int) $paid->total, 'monthly' => (int) $paid->monthly, 'yearly' => (int) $paid->yearly,
            'free' => $this->freeQuery()->whereBetween('c.created_at', [$from, $to])->distinct()->count('c.user_id'),
            'last_subscription_at' => $paid->last_at ? Carbon::parse($paid->last_at)->toIso8601String() : null,
            'amounts' => [
                'total' => round((float) $paid->amount_total, 2),
                'monthly' => round((float) $paid->amount_monthly, 2),
                'yearly' => round((float) $paid->amount_yearly, 2),
            ],
        ];
    }

    /** Current subscriptions per plan: active (in term) and expired. */
    public function plans(string $locale): array
    {
        $today = now()->toDateString();
        $rows = DB::table('subscriptions as s')->leftJoin('bundles as b', 'b.id', '=', 's.bundle_id')
            ->selectRaw('s.bundle_id, MAX(b.name_en) as name_en, MAX(b.name_ar) as name_ar, MAX(s.bundle_name) as bundle_name, MAX(b.is_free) as is_free, MAX(b.sort_order) as sort_order,
                SUM(CASE WHEN s.is_active = 1 AND s.status IN (\'active\', \'trial\') AND (s.end_date IS NULL OR s.end_date >= ?) THEN 1 ELSE 0 END) as active,
                SUM(CASE WHEN s.is_active = 1 AND s.status IN (\'active\', \'trial\') AND (s.end_date IS NULL OR s.end_date >= ?) THEN 0 ELSE 1 END) as expired', [$today, $today])
            ->groupBy('s.bundle_id')->get();

        return $rows->sortBy([['is_free', 'asc'], ['sort_order', 'asc']])->values()->map(fn ($row) => [
            'id' => (int) $row->bundle_id,
            'name' => ($locale === 'ar' ? $row->name_ar : $row->name_en) ?: ($row->bundle_name ?: '#'.$row->bundle_id),
            'is_free' => (bool) $row->is_free,
            'active' => (int) $row->active,
            'expired' => (int) $row->expired,
        ])->all();
    }

    /**
     * Registered seller accounts per plan (each seller's latest subscription), with
     * sellers that have no subscription as their own row. Workspace accounts are
     * billed to their owner and team members are not customers, so both are left out.
     */
    public function usersByPlan(Carbon $now, string $locale): array
    {
        $roleIds = fn (array $names) => DB::table('roles')->whereIn('name', $names)->pluck('id');
        $seller = $roleIds(['seller']);
        $team = $roleIds(['admin', 'customer_support']);
        $hasRole = fn ($ids) => fn ($q) => $q->selectRaw('1')->from('model_has_roles as r')->whereColumn('r.model_id', 'u.id')
            ->where('r.model_type', \App\Models\User::class)->whereIn('r.role_id', $ids);
        $latest = DB::table('subscriptions')->selectRaw('user_id, MAX(id) as id')->groupBy('user_id');
        $today = $now->toDateString();
        $monthStart = $now->copy()->startOfMonth();
        $active = "s.is_active = 1 AND s.status IN ('active', 'trial') AND (s.end_date IS NULL OR s.end_date >= ?)";

        $rows = DB::table('users as u')->whereNull('u.workspace_owner_id')
            ->whereExists($hasRole($seller))->whereNotExists($hasRole($team))
            ->leftJoinSub($latest, 'latest', 'latest.user_id', '=', 'u.id')
            ->leftJoin('subscriptions as s', 's.id', '=', 'latest.id')
            ->selectRaw("COALESCE(s.bundle_id, 0) as bundle_id, COUNT(*) as users,
                SUM(CASE WHEN s.id IS NOT NULL AND $active THEN 1 ELSE 0 END) as active,
                SUM(CASE WHEN s.id IS NOT NULL AND NOT ($active) THEN 1 ELSE 0 END) as expired,
                SUM(CASE WHEN u.created_at >= ? THEN 1 ELSE 0 END) as new_this_month", [$today, $today, $monthStart])
            ->groupByRaw('COALESCE(s.bundle_id, 0)')->get()->keyBy('bundle_id');

        $plans = DB::table('bundles')->orderByDesc('is_free')->orderBy('sort_order')->orderBy('id')->get()
            ->map(fn ($bundle) => [
                'id' => (int) $bundle->id,
                'name' => ($locale === 'ar' ? $bundle->name_ar : $bundle->name_en) ?: '#'.$bundle->id,
                'is_free' => (bool) $bundle->is_free, 'is_active' => (bool) $bundle->is_active, 'price' => (float) $bundle->price,
            ]);
        if ($rows->has(0)) {
            $plans->push(['id' => 0, 'name' => $locale === 'ar' ? 'بدون باقة' : 'No plan', 'is_free' => false, 'is_active' => true, 'price' => null]);
        }

        return $plans->map(function ($plan) use ($rows) {
            $row = $rows->get($plan['id']);

            return $plan + [
                'users' => (int) ($row->users ?? 0), 'active' => (int) ($row->active ?? 0),
                'expired' => (int) ($row->expired ?? 0), 'new_this_month' => (int) ($row->new_this_month ?? 0),
            ];
        })->filter(fn ($plan) => $plan['is_active'] || $plan['users'] > 0)->values()->all();
    }

    /** The latest paid subscriptions and free sign-ups, newest first. */
    public function recent(int $limit = 8): array
    {
        $cycle = $this->cycleExpression();
        $paid = $this->paidQuery()->leftJoin('users as u', 'u.id', '=', 't.seller_id')
            ->selectRaw("'paid' as type, t.id as id, u.name, u.email, t.created_at, (t.amount - COALESCE(t.vat, 0)) as amount, $cycle as cycle, t.subject_id as bundle_id")
            ->orderByDesc('t.created_at')->limit($limit)->get();
        $free = $this->freeQuery()->leftJoin('users as u', 'u.id', '=', 'c.user_id')
            ->selectRaw("'free' as type, c.id as id, u.name, u.email, c.created_at, 0 as amount, NULL as cycle, c.bundle_id")
            ->orderByDesc('c.created_at')->limit($limit)->get();
        $bundles = DB::table('bundles')->get(['id', 'name_en', 'name_ar'])->keyBy('id');
        $locale = app()->getLocale();

        return $paid->concat($free)->sortByDesc('created_at')->take($limit)->values()->map(fn ($row) => [
            'key' => $row->type.'-'.$row->id, 'type' => $row->type, 'name' => $row->name, 'email' => $row->email,
            'plan' => optional($bundles->get($row->bundle_id))->{$locale === 'ar' ? 'name_ar' : 'name_en'},
            'cycle' => $row->cycle, 'amount' => round((float) $row->amount, 2),
            'created_at' => Carbon::parse($row->created_at)->toIso8601String(),
        ])->all();
    }

    private function cycleExpression(): string
    {
        return DB::connection()->getDriverName() === 'sqlite'
            ? "json_extract(t.meta, '$.cycle')"
            : "JSON_UNQUOTE(JSON_EXTRACT(t.meta, '$.cycle'))";
    }

    private function bucketExpression(string $field, bool $hourly): string
    {
        if (! $hourly) {
            return "DATE($field)";
        }

        return DB::connection()->getDriverName() === 'sqlite'
            ? "strftime('%Y-%m-%d %H:00:00', $field)" : "DATE_FORMAT($field, '%Y-%m-%d %H:00:00')";
    }

    /** Per-day (or per-hour) paid revenue, VAT and counts, and free sign-ups. */
    private function grouped(Carbon $start, Carbon $end, bool $hourly = false): array
    {
        $day = $this->bucketExpression('t.created_at', $hourly);
        $cycle = $this->cycleExpression();
        $paid = $this->paidQuery()->whereBetween('t.created_at', [$start, $end])
            ->selectRaw("$day as day,
                SUM(CASE WHEN $cycle = 'yearly' THEN 0 ELSE t.amount - COALESCE(t.vat, 0) END) as monthly,
                SUM(CASE WHEN $cycle = 'yearly' THEN t.amount - COALESCE(t.vat, 0) ELSE 0 END) as yearly,
                SUM(COALESCE(t.vat, 0)) as vat,
                SUM(CASE WHEN $cycle = 'yearly' THEN 0 ELSE 1 END) as monthly_count,
                SUM(CASE WHEN $cycle = 'yearly' THEN 1 ELSE 0 END) as yearly_count")
            ->groupByRaw($day)->get();

        $freeDay = str_replace('t.created_at', 'c.created_at', $this->bucketExpression('t.created_at', $hourly));
        $free = $this->freeQuery()->whereBetween('c.created_at', [$start, $end])
            ->selectRaw("$freeDay as day, COUNT(DISTINCT c.user_id) as free")->groupByRaw($freeDay)->get();

        return ['paid' => $paid, 'free' => $free];
    }

    private function totals(array $rows, Carbon $start, Carbon $end, bool $hourly = false): array
    {
        $first = $hourly ? $start->format('Y-m-d H:00:00') : $start->toDateString();
        $last = $hourly ? $end->format('Y-m-d H:00:00') : $end->toDateString();
        $totals = ['monthly' => 0.0, 'yearly' => 0.0, 'vat' => 0.0, 'monthly_count' => 0, 'yearly_count' => 0, 'free' => 0];
        foreach ($rows['paid'] as $row) {
            if ($row->day < $first || $row->day > $last) continue;
            foreach (['monthly', 'yearly', 'vat'] as $key) $totals[$key] += (float) $row->$key;
            foreach (['monthly_count', 'yearly_count'] as $key) $totals[$key] += (int) $row->$key;
        }
        foreach ($rows['free'] as $row) {
            if ($row->day < $first || $row->day > $last) continue;
            $totals['free'] += (int) $row->free;
        }
        $totals['revenue'] = $totals['monthly'] + $totals['yearly'];
        $totals['paid'] = $totals['monthly_count'] + $totals['yearly_count'];

        return array_map(fn ($value) => is_float($value) ? round($value, 2) : $value, $totals);
    }

    private function comparison(float|int $current, float|int $previous): array
    {
        return [
            'difference' => round($current - $previous, 2),
            'percent' => $previous == 0 ? null : round(($current - $previous) / abs($previous) * 100, 1),
        ];
    }
}
