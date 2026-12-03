<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Platform Engagement, Phase 3:
 *  - engagement_events: what the mail provider (verified webhook) and the app (unsubscribe link)
 *    report per delivery - one row per provider event, so retries never double-count;
 *  - first-time timestamps on each delivery (delivered, opened, clicked, bounced, complained,
 *    unsubscribed) for fast campaign analytics;
 *  - engagement_segments: saved audiences built from a whitelist of fields and operators.
 * Re-runnable.
 */
return new class extends Migration
{
    private const DELIVERY_COLUMNS = ['delivered_at', 'opened_at', 'clicked_at', 'bounced_at', 'complained_at', 'unsubscribed_at'];

    public function up(): void
    {
        if (! Schema::hasTable('engagement_events')) {
            Schema::create('engagement_events', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('engagement_delivery_id')->nullable()->index();
                $table->unsignedBigInteger('engagement_campaign_id')->nullable();
                $table->string('provider', 20); // sendgrid | app
                $table->string('provider_event_id', 191)->nullable();
                // accepted delivered deferred bounced blocked dropped complained opened clicked unsubscribed
                $table->string('type', 20);
                $table->string('email', 191);
                $table->string('url', 500)->nullable();
                $table->string('reason', 255)->nullable();
                $table->boolean('machine')->default(false); // automated open (e.g. Apple Mail Privacy Protection)
                $table->timestamp('occurred_at')->nullable();
                $table->timestamp('created_at')->useCurrent();
                $table->unique(['provider', 'provider_event_id'], 'engagement_events_once');
                $table->index(['engagement_campaign_id', 'type']);
            });
        }

        if (Schema::hasTable('engagement_deliveries')) {
            Schema::table('engagement_deliveries', function (Blueprint $table) {
                foreach (self::DELIVERY_COLUMNS as $column) {
                    if (! Schema::hasColumn('engagement_deliveries', $column)) {
                        $table->timestamp($column)->nullable();
                    }
                }
            });
            if (! collect(Schema::getIndexes('engagement_deliveries'))->contains(fn ($i) => $i['name'] === 'engagement_deliveries_campaign_sent')) {
                Schema::table('engagement_deliveries', fn (Blueprint $table) => $table->index(['engagement_campaign_id', 'sent_at'], 'engagement_deliveries_campaign_sent'));
            }
        }

        if (! Schema::hasTable('engagement_segments')) {
            Schema::create('engagement_segments', function (Blueprint $table) {
                $table->id();
                $table->string('name', 150);
                $table->string('description', 255)->nullable();
                $table->json('rules'); // {match: all|any, conditions: [{field, op, value}]} - see SegmentRules
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('engagement_segments');
        Schema::dropIfExists('engagement_events');
        if (Schema::hasTable('engagement_deliveries')) {
            if (collect(Schema::getIndexes('engagement_deliveries'))->contains(fn ($i) => $i['name'] === 'engagement_deliveries_campaign_sent')) {
                Schema::table('engagement_deliveries', fn (Blueprint $table) => $table->dropIndex('engagement_deliveries_campaign_sent'));
            }
            foreach (self::DELIVERY_COLUMNS as $column) {
                if (Schema::hasColumn('engagement_deliveries', $column)) {
                    Schema::table('engagement_deliveries', fn (Blueprint $table) => $table->dropColumn($column));
                }
            }
        }
    }
};
