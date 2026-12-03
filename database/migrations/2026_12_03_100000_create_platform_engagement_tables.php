<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Platform Engagement (2026-12-03): emails Socialeaz sends to its own subscribers on a
 * schedule (weekly growth, monthly kickoff, announcements). Its own engagement_* tables:
 * platform_email_templates belongs to transactional notifications and email_* to the
 * customers' Email Marketing.
 *
 * Duplicate protection lives in the schema:
 * - engagement_executions unique (campaign_id, run_key): one run per period, however
 *   many schedulers overlap or retry;
 * - engagement_deliveries unique (execution_id, user_id): one email per person per run.
 *
 * Re-runnable: every table and column is created only when missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('engagement_categories')) {
            Schema::create('engagement_categories', function (Blueprint $table) {
                $table->id();
                $table->string('key', 60)->unique();
                $table->string('name_en', 120);
                $table->string('name_ar', 120);
                $table->string('description_en', 255)->nullable();
                $table->string('description_ar', 255)->nullable();
                // opt_out: sent unless the person unsubscribed. opt_in: only to people who agreed.
                $table->string('consent_basis', 10)->default('opt_in');
                $table->boolean('is_active')->default(true);
                $table->unsignedSmallInteger('sort_order')->default(0);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('engagement_templates')) {
            Schema::create('engagement_templates', function (Blueprint $table) {
                $table->id();
                $table->string('name', 150);
                $table->string('description', 255)->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('engagement_template_contents')) {
            Schema::create('engagement_template_contents', function (Blueprint $table) {
                $table->id();
                $table->foreignId('engagement_template_id')->constrained('engagement_templates')->cascadeOnDelete();
                $table->string('locale', 5);
                $table->json('content')->nullable(); // published
                $table->json('draft')->nullable();
                $table->unsignedInteger('version')->default(0);
                $table->timestamp('published_at')->nullable();
                $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
                $table->unique(['engagement_template_id', 'locale'], 'engagement_template_contents_unique');
            });
        }

        if (! Schema::hasTable('engagement_template_versions')) {
            Schema::create('engagement_template_versions', function (Blueprint $table) {
                $table->id();
                // Explicit short name: the generated one is over MySQL's 64-character limit.
                $table->foreignId('engagement_template_content_id')->constrained('engagement_template_contents', 'id', 'eng_tpl_versions_content_fk')->cascadeOnDelete();
                $table->unsignedInteger('version');
                $table->string('action', 20);
                $table->json('content')->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamp('created_at')->useCurrent();
                $table->index(['engagement_template_content_id', 'version'], 'engagement_template_versions_lookup');
            });
        }

        if (! Schema::hasTable('engagement_campaigns')) {
            Schema::create('engagement_campaigns', function (Blueprint $table) {
                $table->id();
                $table->string('name', 150);
                $table->string('description', 500)->nullable();
                $table->foreignId('engagement_category_id')->constrained('engagement_categories');
                $table->foreignId('engagement_template_id')->nullable()->constrained('engagement_templates')->nullOnDelete();
                $table->string('status', 12)->default('draft'); // draft active paused completed archived
                $table->string('recipient_mode', 20)->default('owners'); // owners | owners_and_team
                $table->json('audience')->nullable();
                $table->json('schedule');
                $table->string('timezone', 64)->default('Asia/Riyadh');
                $table->string('send_mode', 20)->default('campaign_time'); // campaign_time | recipient_local
                $table->string('default_locale', 5)->default('en');
                $table->string('sender_name', 120)->nullable();
                $table->string('sender_email', 191)->nullable();
                $table->timestamp('starts_at')->nullable();
                $table->timestamp('ends_at')->nullable();
                $table->unsignedSmallInteger('catch_up_hours')->default(6);
                $table->boolean('ignore_caps')->default(false);
                $table->timestamp('next_run_at')->nullable();
                $table->timestamp('last_run_at')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
                $table->index(['status', 'next_run_at']);
            });
        }

        if (! Schema::hasTable('engagement_executions')) {
            Schema::create('engagement_executions', function (Blueprint $table) {
                $table->id();
                $table->foreignId('engagement_campaign_id')->constrained('engagement_campaigns')->cascadeOnDelete();
                $table->string('run_key', 120);
                $table->string('trigger', 10); // schedule | manual
                $table->string('status', 12)->default('pending'); // pending resolving sending completed failed missed
                $table->timestamp('scheduled_for')->nullable();
                $table->unsignedInteger('recipients')->default(0);
                $table->unsignedInteger('queued')->default(0);
                $table->unsignedInteger('sent')->default(0);
                $table->unsignedInteger('failed')->default(0);
                $table->unsignedInteger('skipped')->default(0);
                $table->text('error')->nullable();
                $table->foreignId('started_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('started_at')->nullable();
                $table->timestamp('finished_at')->nullable();
                $table->timestamps();
                $table->unique(['engagement_campaign_id', 'run_key'], 'engagement_executions_run_unique');
                $table->index(['status', 'created_at']);
            });
        }

        if (! Schema::hasTable('engagement_deliveries')) {
            Schema::create('engagement_deliveries', function (Blueprint $table) {
                $table->id();
                $table->foreignId('engagement_execution_id')->constrained('engagement_executions')->cascadeOnDelete();
                $table->unsignedBigInteger('engagement_campaign_id');
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('email', 191);
                $table->string('locale', 5)->nullable();
                $table->string('status', 12)->default('queued'); // queued sending sent failed skipped
                $table->string('reason', 40)->nullable();
                $table->timestamp('scheduled_for')->nullable();
                $table->timestamp('dispatched_at')->nullable();
                $table->unsignedTinyInteger('attempts')->default(0);
                $table->string('provider_message_id', 191)->nullable();
                $table->text('error')->nullable();
                $table->timestamp('sent_at')->nullable();
                $table->timestamp('failed_at')->nullable();
                $table->timestamps();
                $table->unique(['engagement_execution_id', 'user_id'], 'engagement_deliveries_once');
                $table->index(['status', 'scheduled_for']);
                $table->index(['user_id', 'status', 'sent_at']);
                $table->index(['engagement_execution_id', 'status']);
            });
        }

        if (! Schema::hasTable('engagement_preferences')) {
            Schema::create('engagement_preferences', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->foreignId('engagement_category_id')->constrained('engagement_categories')->cascadeOnDelete();
                $table->boolean('subscribed');
                // Where the choice was made: preference_centre, unsubscribe_link, one_click, settings, admin.
                $table->string('source', 30);
                $table->timestamp('changed_at');
                $table->timestamps();
                $table->unique(['user_id', 'engagement_category_id'], 'engagement_preferences_unique');
            });
        }

        if (Schema::hasTable('users') && ! Schema::hasColumn('users', 'last_active_at')) {
            Schema::table('users', fn (Blueprint $table) => $table->timestamp('last_active_at')->nullable());
        }
    }

    public function down(): void
    {
        foreach (['engagement_preferences', 'engagement_deliveries', 'engagement_executions', 'engagement_campaigns',
            'engagement_template_versions', 'engagement_template_contents', 'engagement_templates', 'engagement_categories'] as $table) {
            Schema::dropIfExists($table);
        }
        if (Schema::hasTable('users') && Schema::hasColumn('users', 'last_active_at')) {
            Schema::table('users', fn (Blueprint $table) => $table->dropColumn('last_active_at'));
        }
    }
};
