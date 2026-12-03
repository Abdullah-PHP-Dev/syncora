<?php

namespace App\Services\PlatformEngagement\Reports;

use App\Services\PlatformEngagement\ScheduleCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Posts published and scheduled, and the engagement figures synced from the platforms
 * (posts.likes/comments/shares/saves/views/reach). Engagement is empty - not 0 - when the
 * platforms haven't reported any figure for the period's posts.
 */
class PublishingMetrics implements MetricResolver
{
    public const PUBLISHED = ['completed', 'published'];

    public const SCHEDULED = ['pending', 'scheduled'];

    private ?array $columns = null;

    public function definitions(): array
    {
        $posts = 'posts';

        return [
            'posts_published' => ['source' => "$posts (completed, published_at in the report period)", 'availability' => 'all', 'sample' => '24'],
            'scheduled_posts' => ['source' => "$posts (pending, scheduled after the run)", 'availability' => 'all', 'sample' => '9'],
            'total_engagements' => ['source' => "$posts likes + comments + shares + saves of the period's posts (as synced from the platforms)", 'availability' => 'synced', 'sample' => '1,284'],
            'total_views' => ['source' => "$posts.views of the period's posts (as synced)", 'availability' => 'synced', 'sample' => '18,420'],
            'total_reach' => ['source' => "$posts.reach of the period's posts (as synced)", 'availability' => 'synced', 'sample' => '9,870'],
            // Fixed windows, kept from Phase 1 (used by Weekly Growth / Monthly Kickoff).
            'posts_published_last_7_days' => ['source' => "$posts (completed, published_at in the 7 days before the run)", 'availability' => 'all', 'sample' => '6'],
            'posts_published_last_month' => ['source' => "$posts (completed, published_at in the previous calendar month)", 'availability' => 'all', 'sample' => '24'],
            'scheduled_posts_next_7_days' => ['source' => "$posts (pending, scheduled for the 7 days after the run)", 'availability' => 'all', 'sample' => '4'],
        ];
    }

    /** The synced figure columns this installation has (fixed whitelist - never user input in SQL). */
    private function metricColumns(): array
    {
        return $this->columns ??= array_values(array_intersect(['likes', 'comments', 'shares', 'saves', 'views', 'reach'], Schema::getColumnListing('posts')));
    }

    public function available(): bool
    {
        return Schema::hasTable('posts') && Schema::hasColumn('posts', 'published_at');
    }

    public function resolve(ReportScope $scope, ReportPeriod $period): array
    {
        $at = $period->occurrence;
        $posts = fn () => DB::table('posts')->whereIn('user_id', $scope->accountIds);
        $published = fn (CarbonImmutable $from, CarbonImmutable $to) => $posts()->whereIn('status', self::PUBLISHED)
            ->whereBetween('published_at', [ScheduleCalculator::db($from), ScheduleCalculator::db($to)]);

        // One aggregate query for the period: count + every synced figure (SUM is NULL when no post has a figure).
        $metrics = $this->metricColumns();
        $row = $published($period->from, $period->to)->selectRaw(implode(', ', array_merge(['COUNT(*) as n'], array_map(fn ($c) => "SUM($c) as $c", $metrics))))->first();
        $figure = fn (string $c) => in_array($c, $metrics, true) ? $row->{$c} : null;
        $engagement = array_filter([$figure('likes'), $figure('comments'), $figure('shares'), $figure('saves')], fn ($v) => $v !== null);
        $scheduled = fn (?CarbonImmutable $until) => $posts()->whereIn('status', self::SCHEDULED)->where('schedule_mode', 1)
            ->where('schedule_at', '>=', ScheduleCalculator::db($at))
            ->when($until, fn ($q) => $q->where('schedule_at', '<=', ScheduleCalculator::db($until)))->count();
        $lastMonth = $at->subMonthNoOverflow();

        return [
            'posts_published' => (string) (int) $row->n,
            'scheduled_posts' => (string) $scheduled(null),
            'total_engagements' => (int) $row->n > 0 && $engagement ? Format::number(array_sum($engagement)) : '',
            'total_views' => (int) $row->n > 0 && $figure('views') !== null ? Format::number($figure('views')) : '',
            'total_reach' => (int) $row->n > 0 && $figure('reach') !== null ? Format::number($figure('reach')) : '',
            'posts_published_last_7_days' => (string) $published($at->subDays(7), $at)->count(),
            'posts_published_last_month' => (string) $published($lastMonth->startOfMonth(), $lastMonth->endOfMonth())->count(),
            'scheduled_posts_next_7_days' => (string) $scheduled($at->addDays(7)),
        ];
    }
}
