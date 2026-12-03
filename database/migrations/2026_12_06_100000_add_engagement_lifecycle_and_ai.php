<?php

use App\Services\PlatformEngagement\StarterContent;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Platform Engagement, Phase 4:
 *  - engagement_campaigns.trigger: a lifecycle trigger (inactivity stage, upgrade recommendation);
 *    each person gets a triggered campaign once per "episode" (engagement_deliveries.episode);
 *  - engagement_campaigns.ai_recommendation: the {{ recommendation }} text is written by AI from the
 *    recipient's verified figures (else the rule-based text);
 *  - engagement_ai_contents: generated texts, cached per person + inputs + language, with token
 *    usage and the estimated cost (also the monthly generation counter).
 * Re-runnable.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('engagement_campaigns')) {
            Schema::table('engagement_campaigns', function (Blueprint $table) {
                if (! Schema::hasColumn('engagement_campaigns', 'trigger')) {
                    $table->json('trigger')->nullable(); // {type: inactive, days, window} | {type: upgrade, after_days}
                }
                if (! Schema::hasColumn('engagement_campaigns', 'ai_recommendation')) {
                    $table->boolean('ai_recommendation')->default(false);
                }
            });
        }

        if (Schema::hasTable('engagement_deliveries')) {
            if (! Schema::hasColumn('engagement_deliveries', 'episode')) {
                Schema::table('engagement_deliveries', fn (Blueprint $table) => $table->string('episode', 64)->nullable());
            }
            if (! $this->hasIndex('engagement_deliveries', 'engagement_deliveries_episode')) {
                Schema::table('engagement_deliveries', fn (Blueprint $table) => $table->index(['engagement_campaign_id', 'user_id', 'episode'], 'engagement_deliveries_episode'));
            }
        }

        if (! Schema::hasTable('engagement_ai_contents')) {
            Schema::create('engagement_ai_contents', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('user_id');
                $table->unsignedBigInteger('engagement_campaign_id')->nullable();
                $table->char('input_hash', 64);
                $table->string('locale', 5);
                $table->text('content');
                $table->string('model', 60);
                $table->unsignedInteger('prompt_tokens')->default(0);
                $table->unsignedInteger('output_tokens')->default(0);
                $table->decimal('cost_usd', 10, 6)->nullable(); // null = token prices not set
                $table->timestamp('created_at')->useCurrent();
                $table->unique(['user_id', 'input_hash', 'locale'], 'engagement_ai_contents_once');
                $table->index('created_at');
            });
        }

        StarterContent::install();
    }

    public function down(): void
    {
        Schema::dropIfExists('engagement_ai_contents');
        if (Schema::hasTable('engagement_deliveries')) {
            if ($this->hasIndex('engagement_deliveries', 'engagement_deliveries_episode')) {
                Schema::table('engagement_deliveries', fn (Blueprint $table) => $table->dropIndex('engagement_deliveries_episode'));
            }
            if (Schema::hasColumn('engagement_deliveries', 'episode')) {
                Schema::table('engagement_deliveries', fn (Blueprint $table) => $table->dropColumn('episode'));
            }
        }
        if (Schema::hasTable('engagement_campaigns')) {
            foreach (['trigger', 'ai_recommendation'] as $column) {
                if (Schema::hasColumn('engagement_campaigns', $column)) {
                    Schema::table('engagement_campaigns', fn (Blueprint $table) => $table->dropColumn($column));
                }
            }
        }
        // The starter categories, templates and campaigns stay: an admin may have edited or sent them.
    }

    private function hasIndex(string $table, string $name): bool
    {
        return collect(Schema::getIndexes($table))->contains(fn ($index) => $index['name'] === $name);
    }
};
