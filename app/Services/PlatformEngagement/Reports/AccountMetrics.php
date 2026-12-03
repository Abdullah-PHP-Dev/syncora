<?php

namespace App\Services\PlatformEngagement\Reports;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Connected social accounts that are still working (token valid). */
class AccountMetrics implements MetricResolver
{
    public function definitions(): array
    {
        return [
            'connected_accounts' => ['source' => 'social_accounts (is_token_valid)', 'availability' => 'all', 'sample' => '5'],
        ];
    }

    public function available(): bool
    {
        return Schema::hasTable('social_accounts');
    }

    public function resolve(ReportScope $scope, ReportPeriod $period): array
    {
        return [
            'connected_accounts' => (string) DB::table('social_accounts')->whereIn('user_id', $scope->accountIds)->where('is_token_valid', true)->count(),
        ];
    }
}
