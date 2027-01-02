<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Recover confirmations missed during a webhook or browser-return outage.
\Illuminate\Support\Facades\Artisan::command('payments:reconcile-tamara', function () {
    $payment = app(\App\Services\Payments\TamaraPayment::class);
    \App\Models\TamaraOrder::whereNull('paid_at')->whereNotNull('gateway_order_id')
        ->where('environment', 'sandbox')
        ->whereIn('status', ['pending', 'new', 'approved', 'authorised', 'fully_captured'])
        ->where('created_at', '>=', now()->subDays(30))
        ->eachById(function ($order) use ($payment) {
            try {
                $payment->synchronize($order);
            } catch (\Throwable $e) {
                $this->warn('Confirmation pending for order '.$order->id);
            }
        }, 100);
})->purpose('Reconcile pending Tamara sandbox subscription payments');

\Illuminate\Support\Facades\Schedule::command('payments:reconcile-tamara')->everyFiveMinutes()->withoutOverlapping();

// CRM: time-based automation triggers (lead/deal idle). Event triggers run inline.
\Illuminate\Support\Facades\Artisan::command('crm:run-automations', function () {
    $this->info('Automation runs: '.app(\App\Services\Crm\AutomationEngine::class)->runIdle());
})->purpose('Run time-based CRM automations (idle leads and deals)');

\Illuminate\Support\Facades\Schedule::command('crm:run-automations')->hourlyAt(40)->withoutOverlapping();

// CRM: backfill lead ads missed by webhooks (Meta forms, TikTok Instant Forms).
\Illuminate\Support\Facades\Artisan::command('crm:sync-leads {--workspace=}', function () {
    $accounts = \App\Models\SocialAccount::whereIn('platform', ['facebook', 'tiktok'])
        ->when($this->option('workspace'), fn ($q, $w) => $q->where('user_id', $w))->get();
    foreach ($accounts as $account) {
        try {
            $result = $account->platform === 'facebook'
                ? (\App\Services\Crm\MetaLeads::granted($account) ? \App\Services\Crm\MetaLeads::sync($account) : null)
                : (($account->metadata['crm_lead_subscription_id'] ?? null) ? \App\Services\Crm\TikTokLeads::sync($account) : null);
            if ($result) {
                $this->line($account->platform.' '.$account->platform_account_id.': '.$result['created'].' new'.($result['error'] ? ' ('.$result['error'].')' : ''));
            }
        } catch (\Throwable $e) {
            $this->warn($account->platform.' '.$account->platform_account_id.': '.$e->getMessage());
        }
    }
})->purpose('Backfill Meta and TikTok lead ads into the CRM');

\Illuminate\Support\Facades\Schedule::command('crm:sync-leads')->everyThreeHours()->withoutOverlapping(60);

// CRM: refresh lead scores daily ("days without activity" changes even when nothing happens).
\Illuminate\Support\Facades\Artisan::command('crm:rescore', function () {
    $scorer = app(\App\Services\Crm\LeadScorer::class);
    $count = 0;
    \App\Models\Crm\Contact::withoutGlobalScopes()->whereNull('deleted_at')
        ->whereIn('id', \App\Models\Crm\Lead::withoutGlobalScopes()->whereNull('deleted_at')->whereNotIn('status', ['converted', 'unqualified'])->select('contact_id'))
        ->chunkById(500, function ($contacts) use ($scorer, &$count) {
            foreach ($contacts as $contact) {
                try {
                    $scorer->rescore($contact);
                    $count++;
                } catch (\Throwable $e) {
                    report($e);
                }
            }
        });
    $this->info("Rescored {$count} contacts");
})->purpose('Recalculate CRM lead scores for open leads');

\Illuminate\Support\Facades\Schedule::command('crm:rescore')->dailyAt('03:20')->withoutOverlapping(120);

// CRM: task reminders (remind_at) to the bell / email, once each.
\Illuminate\Support\Facades\Artisan::command('crm:reminders', function () {
    $this->info('Reminders sent: '.app(\App\Services\Crm\CrmNotifier::class)->sendReminders());
})->purpose('Send due CRM task reminders');

\Illuminate\Support\Facades\Schedule::command('crm:reminders')->everyFiveMinutes()->withoutOverlapping(10);

// Growth reports: what the free analyses cost and how well they run (docs/growth-intelligence.md).
\Illuminate\Support\Facades\Artisan::command('growth:costs {--days=30}', function () {
    $since = now()->subDays(max(1, (int) $this->option('days')));
    $runs = \App\Models\Growth\GrowthAnalysis::where('started_at', '>=', $since)->get(['id', 'user_id', 'status', 'started_at', 'finished_at']);
    $modules = \App\Models\Growth\GrowthModule::whereIn('growth_analysis_id', $runs->pluck('id'))->get(['growth_analysis_id', 'module', 'status', 'attempts', 'cache_hit', 'started_at', 'duration_ms']);
    $usage = \App\Models\Growth\GrowthUsage::where('created_at', '>=', $since)->get();
    $ai = $usage->where('kind', 'ai');
    $external = $usage->where('kind', 'external');
    $percent = fn ($part, $whole) => $whole ? round($part / $whole * 100, 1).'%' : '-';
    $usd = fn ($value) => '$'.number_format($value, 6);
    $finished = $runs->whereNotNull('finished_at');
    $waits = $modules->where('module', 'discovery')->whereNotNull('started_at')
        ->map(fn ($m) => $runs->firstWhere('id', $m->growth_analysis_id)->started_at->diffInSeconds($m->started_at));
    $crawl = $modules->whereIn('module', ['discovery', 'website', 'seo'])->whereIn('status', ['completed', 'partial']);
    $this->table(['Metric', 'Value'], [
        ['Analyses', $runs->count().' ('.$runs->countBy('status')->map(fn ($n, $s) => $s.' '.$n)->join(', ').')'],
        ['Average completion', $finished->isEmpty() ? '-' : round($finished->avg(fn ($r) => $r->started_at->diffInSeconds($r->finished_at)), 1).' s'],
        ['Average wait for the first step', $waits->isEmpty() ? '-' : round($waits->avg(), 1).' s'],
        ['Cache hit rate (website data)', $percent($crawl->where('cache_hit', true)->count(), $crawl->count())],
        ['AI requests', $ai->count().' ('.($runs->count() ? round($ai->count() / $runs->count(), 2) : 0).' per analysis)'],
        ['AI tokens in / out', $ai->sum('input_tokens').' / '.$ai->sum('output_tokens')],
        ['AI cost', $usd($ai->sum('cost_usd')).($ai->where('cost_estimated', true)->isNotEmpty() ? ' (includes worst-case estimates for timeouts)' : '')],
        ['AI cost per analysis', $runs->count() ? $usd($ai->sum('cost_usd') / $runs->count()) : '-'],
        ['AI cost per user', $runs->count() ? $usd($ai->sum('cost_usd') / $runs->unique('user_id')->count()) : '-'],
        ['AI spent on retries', $usd($ai->where('attempt', '>', 1)->sum('cost_usd'))],
        ['External API requests / cost', $external->count().' / '.$usd($external->sum('cost_usd'))],
        ['API failure rate', $percent($usage->where('success', false)->count(), $usage->count())],
    ]);
    $this->table(['Module', 'Runs', 'Failed', 'Average ms', 'Cost'], $modules->whereNotIn('status', ['pending', 'skipped'])->groupBy('module')->map(fn ($rows, $name) => [
        $name, $rows->count(), $rows->where('status', 'failed')->count(), (int) $rows->avg('duration_ms'), $usd($usage->where('module', $name)->sum('cost_usd')),
    ])->values()->all());
})->purpose('Show cost, speed and failures of the free growth analyses');
