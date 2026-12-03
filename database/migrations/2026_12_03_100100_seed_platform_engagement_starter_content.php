<?php

use App\Services\PlatformEngagement\EngagementTemplates;
use App\Services\PlatformEngagement\StarterContent;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Starter categories, the Weekly Growth and Monthly Kickoff templates (EN + AR, published) and their
 * campaigns as DRAFTS (nothing is sent until an admin activates them). Re-runnable: existing rows are kept.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('engagement_categories') || ! Schema::hasTable('engagement_campaigns')) {
            return;
        }
        $now = now();

        foreach (StarterContent::categories() as $category) {
            if (! DB::table('engagement_categories')->where('key', $category['key'])->exists()) {
                DB::table('engagement_categories')->insert($category + ['created_at' => $now, 'updated_at' => $now]);
            }
        }

        $templates = app(EngagementTemplates::class);
        foreach (StarterContent::templates() as $starter) {
            if (DB::table('engagement_templates')->where('name', $starter['name'])->exists()) {
                continue;
            }
            $templateId = DB::table('engagement_templates')->insertGetId(['name' => $starter['name'], 'description' => $starter['description'], 'created_at' => $now, 'updated_at' => $now]);
            foreach ($starter['content'] as $locale => $content) {
                $content = $templates->validate($content); // same checks as the editor
                $contentId = DB::table('engagement_template_contents')->insertGetId([
                    'engagement_template_id' => $templateId, 'locale' => $locale, 'content' => json_encode($content, JSON_UNESCAPED_UNICODE),
                    'version' => 1, 'published_at' => $now, 'created_at' => $now, 'updated_at' => $now,
                ]);
                DB::table('engagement_template_versions')->insert(['engagement_template_content_id' => $contentId, 'version' => 1, 'action' => 'published', 'content' => json_encode($content, JSON_UNESCAPED_UNICODE), 'created_at' => $now]);
            }

            if (! DB::table('engagement_campaigns')->where('name', $starter['campaign'])->exists()) {
                DB::table('engagement_campaigns')->insert([
                    'name' => $starter['campaign'], 'description' => $starter['description'],
                    'engagement_category_id' => DB::table('engagement_categories')->where('key', $starter['category'])->value('id'),
                    'engagement_template_id' => $templateId, 'status' => 'draft', 'recipient_mode' => 'owners',
                    'audience' => json_encode(['plan' => 'all']), 'schedule' => json_encode($starter['schedule']),
                    'timezone' => config('engagement.defaults.timezone', 'Asia/Riyadh'), 'send_mode' => 'campaign_time', 'default_locale' => 'en',
                    'catch_up_hours' => (int) config('engagement.defaults.catch_up_hours', 6), 'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        // Starter content may have been edited by admins: never removed automatically.
    }
};
