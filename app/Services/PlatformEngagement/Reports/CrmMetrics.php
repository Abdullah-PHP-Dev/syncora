<?php

namespace App\Services\PlatformEngagement\Reports;

use App\Services\PlatformEngagement\ScheduleCalculator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * CRM figures for the recipient's own workspaces (crm_*.workspace_id is the account's users.id).
 * Deleted leads and deals are left out. Queried directly - the CRM models' workspace scope
 * depends on the signed-in user, and reports are built in queue workers.
 */
class CrmMetrics implements MetricResolver
{
    public function definitions(): array
    {
        return [
            'leads_generated' => ['source' => 'crm_leads (created in the report period)', 'availability' => 'crm', 'sample' => '38'],
            'deals_created' => ['source' => 'crm_deals (created in the report period)', 'availability' => 'crm', 'sample' => '12'],
            'deals_won' => ['source' => 'crm_deals (status won, won_at in the report period)', 'availability' => 'crm', 'sample' => '5'],
            'deals_won_value' => ['source' => 'crm_deals.value + currency of the deals won', 'availability' => 'crm', 'sample' => '42,500 SAR'],
            'open_deals' => ['source' => 'crm_deals (status open, at run time)', 'availability' => 'crm', 'sample' => '17'],
            'crm_activities_completed' => ['source' => 'crm_activities (completed in the report period)', 'availability' => 'crm', 'sample' => '64'],
            'crm_tasks_due' => ['source' => 'crm_activities (not completed, due in the 7 days after the run)', 'availability' => 'crm', 'sample' => '8'],
            'crm_updates' => ['source' => 'leads + deals created + activities completed in the period (for conditions)', 'availability' => 'crm', 'sample' => '114'],
        ];
    }

    public function available(): bool
    {
        return Schema::hasTable('crm_leads') && Schema::hasTable('crm_deals') && Schema::hasTable('crm_activities');
    }

    public function resolve(ReportScope $scope, ReportPeriod $period): array
    {
        $range = [ScheduleCalculator::db($period->from), ScheduleCalculator::db($period->to)];
        $at = ScheduleCalculator::db($period->occurrence);
        $table = fn (string $name) => DB::table($name)->whereIn('workspace_id', $scope->accountIds)
            ->when($name !== 'crm_activities', fn ($q) => $q->whereNull('deleted_at'));

        $leads = $table('crm_leads')->whereBetween('created_at', $range)->count();
        $deals = $table('crm_deals')->selectRaw(
            'SUM(CASE WHEN created_at BETWEEN ? AND ? THEN 1 ELSE 0 END) as created, SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as open_now',
            [$range[0], $range[1], 'open'],
        )->first();
        $won = $table('crm_deals')->where('status', 'won')->whereBetween('won_at', $range)
            ->selectRaw('currency, COUNT(*) as n, SUM(value) as total')->groupBy('currency')->get();
        $activities = $table('crm_activities')->selectRaw(
            'SUM(CASE WHEN completed_at BETWEEN ? AND ? THEN 1 ELSE 0 END) as done, SUM(CASE WHEN completed_at IS NULL AND due_at BETWEEN ? AND ? THEN 1 ELSE 0 END) as due',
            [$range[0], $range[1], $at, $at->addDays(7)],
        )->first();
        $created = (int) ($deals->created ?? 0);
        $done = (int) ($activities->done ?? 0);

        return [
            'leads_generated' => (string) $leads,
            'deals_created' => (string) $created,
            'deals_won' => (string) (int) $won->sum('n'),
            // Shown per currency; never converted or added across currencies.
            'deals_won_value' => $won->filter(fn ($r) => (float) $r->total > 0)
                ->map(fn ($r) => Format::number($r->total).($r->currency ? ' '.mb_strtoupper($r->currency) : ''))->implode(' + '),
            'open_deals' => (string) (int) ($deals->open_now ?? 0),
            'crm_activities_completed' => (string) $done,
            'crm_tasks_due' => (string) (int) ($activities->due ?? 0),
            'crm_updates' => (string) ($leads + $created + $done),
        ];
    }
}
