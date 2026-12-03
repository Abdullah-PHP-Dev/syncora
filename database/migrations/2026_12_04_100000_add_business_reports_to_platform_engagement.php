<?php

use App\Services\PlatformEngagement\StarterContent;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Platform Engagement, Phase 2 - personalized business reports:
 *  - the period a campaign's figures cover, and "skip the email when these figures are all empty";
 *  - an index for counting a customer's published posts in a period;
 *  - the Monthly Business Performance Summary (category, EN + AR template, DRAFT campaign).
 * Re-runnable.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('engagement_campaigns')) {
            Schema::table('engagement_campaigns', function (Blueprint $table) {
                if (! Schema::hasColumn('engagement_campaigns', 'report_period')) {
                    $table->string('report_period', 20)->default('auto')->after('ignore_caps');
                }
                if (! Schema::hasColumn('engagement_campaigns', 'skip_without_data')) {
                    $table->json('skip_without_data')->nullable()->after('report_period');
                }
            });
        }

        if (Schema::hasTable('posts') && Schema::hasColumn('posts', 'published_at') && ! $this->hasIndex('posts', 'posts_user_status_published_index')) {
            Schema::table('posts', fn (Blueprint $table) => $table->index(['user_id', 'status', 'published_at'], 'posts_user_status_published_index'));
        }

        StarterContent::install();
    }

    public function down(): void
    {
        if (Schema::hasTable('posts') && $this->hasIndex('posts', 'posts_user_status_published_index')) {
            Schema::table('posts', fn (Blueprint $table) => $table->dropIndex('posts_user_status_published_index'));
        }
        if (Schema::hasTable('engagement_campaigns')) {
            foreach (['skip_without_data', 'report_period'] as $column) {
                if (Schema::hasColumn('engagement_campaigns', $column)) {
                    Schema::table('engagement_campaigns', fn (Blueprint $table) => $table->dropColumn($column));
                }
            }
        }
        // The starter category, template and campaign stay: an admin may have edited or sent them.
    }

    private function hasIndex(string $table, string $name): bool
    {
        return collect(Schema::getIndexes($table))->contains(fn ($index) => $index['name'] === $name);
    }
};
