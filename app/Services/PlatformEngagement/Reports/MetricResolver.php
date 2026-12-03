<?php

namespace App\Services\PlatformEngagement\Reports;

/**
 * One verified data source for business reports.
 *
 * Rules every resolver follows:
 *  - reads rows ONLY through $scope->accountIds (nothing else identifies the customer);
 *  - returns '' when the data doesn't exist or isn't known (never 0 for "unknown", never an estimate);
 *  - plain query-builder queries with explicit filters (no auth-dependent global scopes:
 *    reports are built in queue workers with no signed-in user).
 */
interface MetricResolver
{
    /**
     * @return array<string, array{source: string, availability: string, sample: string}> variable => definition
     */
    public function definitions(): array;

    /** Whether the tables it reads exist in this installation. */
    public function available(): bool;

    /** @return array<string, string> variable => value ('' when unknown) */
    public function resolve(ReportScope $scope, ReportPeriod $period): array;
}
