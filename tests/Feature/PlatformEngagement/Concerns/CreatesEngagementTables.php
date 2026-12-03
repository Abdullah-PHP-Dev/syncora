<?php

namespace Tests\Feature\PlatformEngagement\Concerns;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;
use Tests\Feature\Concerns\CreatesAdminSettingsTable;
use Tests\Feature\Notifications\Concerns\CreatesNotificationTables;

/**
 * The notification test world (Rawda the owner + her team) plus the Platform Engagement tables,
 * its starter content (all migrations), a super-admin, Mail::fake, and the clock on
 * Thursday 3 December 2026, 10:00 Riyadh. With $reportSources: the report data tables too
 * (posts figures, social_accounts, CRM), with only the columns the resolvers read.
 */
trait CreatesEngagementTables
{
    use CreatesAdminSettingsTable, CreatesNotificationTables;

    protected User $superAdmin;

    protected function createEngagementTables(bool $reportSources = false): void
    {
        $this->createNotificationTables();
        $this->createAdminSettingsTable();
        if ($reportSources) {
            $this->createReportSourceTables();
        }
        foreach (['2026_12_03_100000_create_platform_engagement_tables', '2026_12_03_100100_seed_platform_engagement_starter_content', '2026_12_04_100000_add_business_reports_to_platform_engagement', '2026_12_05_100000_add_engagement_analytics_and_segments', '2026_12_06_100000_add_engagement_lifecycle_and_ai'] as $migration) {
            (require database_path('migrations/'.$migration.'.php'))->up();
        }
        Mail::fake();
        $this->superAdmin = User::factory()->create(['name' => 'Platform Admin', 'email' => 'root@example.com']);
        $this->superAdmin->assignRole(Role::findOrCreate('admin', 'web'));
        Role::findOrCreate('customer_support', 'web');
        $this->travelTo(CarbonImmutable::parse('2026-12-03 10:00', 'Asia/Riyadh'));
    }

    private function createReportSourceTables(): void
    {
        Schema::table('posts', function ($t) {
            foreach (['likes', 'comments', 'shares', 'saves', 'views', 'reach'] as $column) {
                $t->unsignedBigInteger($column)->nullable();
            }
        });
        Schema::create('social_accounts', function ($t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->string('platform')->nullable();
            $t->boolean('is_token_valid')->default(true);
            $t->timestamps();
        });
        Schema::create('crm_leads', function ($t) {
            $t->id();
            $t->unsignedBigInteger('workspace_id');
            $t->string('status')->default('new');
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('crm_deals', function ($t) {
            $t->id();
            $t->unsignedBigInteger('workspace_id');
            $t->string('status')->default('open');
            $t->decimal('value', 14, 2)->nullable();
            $t->string('currency', 3)->nullable();
            $t->timestamp('won_at')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('crm_activities', function ($t) {
            $t->id();
            $t->unsignedBigInteger('workspace_id');
            $t->string('type')->default('task');
            $t->timestamp('due_at')->nullable();
            $t->timestamp('completed_at')->nullable();
            $t->timestamps();
        });
    }
}
