<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * External Contacts & Campaigns (2026-12-09): business contacts imported from Excel/CSV and
 * the outreach campaigns sent to them. Deliberately separate from users (registered
 * subscribers), crm_* (each workspace's own CRM) and email_* (customers' Email Marketing).
 * Platform-wide (not tenant data): only platform administrators reach it.
 *
 * Duplicate protection lives in the schema:
 * - external_contacts unique (email): one contact per normalized address;
 * - outreach_deliveries unique (campaign, contact): one email per contact per campaign;
 * - outreach_events unique (provider, provider_event_id): provider retries never double-count.
 *
 * outreach_suppressions outlives a deleted contact, so an unsubscribed address is never
 * re-imported or emailed again. Re-runnable: everything is created only when missing.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('external_contact_imports')) {
            Schema::create('external_contact_imports', function (Blueprint $table) {
                $table->id();
                $table->string('file_name', 255);
                $table->string('file_path', 255)->nullable();
                $table->string('file_type', 5); // xlsx | csv
                $table->unsignedBigInteger('file_size')->default(0);
                // analyzing previewed queued processing completed failed cancelled
                $table->string('status', 12)->default('analyzing');
                $table->json('headers')->nullable();
                $table->json('mapping')->nullable(); // field => column index
                $table->json('options')->nullable(); // list, legal basis, consent source/date, existing policy
                $table->unsignedInteger('total_rows')->default(0);
                $table->unsignedInteger('valid_rows')->default(0);
                $table->unsignedInteger('invalid_rows')->default(0);
                $table->unsignedInteger('duplicate_rows')->default(0);
                $table->unsignedInteger('existing_rows')->default(0);
                $table->unsignedInteger('suppressed_rows')->default(0);
                $table->unsignedInteger('registered_rows')->default(0);
                $table->unsignedInteger('imported_rows')->default(0);
                $table->unsignedInteger('updated_rows')->default(0);
                $table->unsignedInteger('skipped_rows')->default(0);
                $table->unsignedBigInteger('cursor')->default(0); // last staged row id processed (resume point)
                $table->unsignedBigInteger('external_contact_list_id')->nullable();
                $table->text('error')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('analyzed_at')->nullable();
                $table->timestamp('confirmed_at')->nullable();
                $table->timestamp('heartbeat_at')->nullable();
                $table->timestamp('finished_at')->nullable();
                $table->timestamps();
                $table->index(['status', 'heartbeat_at']);
            });
        }

        if (! Schema::hasTable('external_contact_import_rows')) {
            Schema::create('external_contact_import_rows', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('external_contact_import_id');
                $table->unsignedInteger('row_number');
                $table->string('email', 191)->nullable();
                $table->string('raw_email', 255)->nullable();
                $table->string('name', 191)->nullable();
                $table->string('website', 255)->nullable();
                $table->string('phone', 50)->nullable();
                $table->string('location', 191)->nullable();
                // valid invalid duplicate existing suppressed registered → imported updated skipped
                $table->string('status', 12);
                $table->string('error', 60)->nullable();
                $table->index(['external_contact_import_id', 'status', 'id'], 'eci_rows_import_status');
                $table->index(['external_contact_import_id', 'id'], 'eci_rows_import_id');
            });
        }

        if (! Schema::hasTable('external_contacts')) {
            Schema::create('external_contacts', function (Blueprint $table) {
                $table->id();
                $table->string('email', 191)->unique();
                $table->string('name', 191)->nullable();
                $table->string('website', 255)->nullable();
                $table->string('phone', 50)->nullable();
                $table->string('location', 191)->nullable();
                $table->string('status', 12)->default('active'); // active unsubscribed bounced complained
                // Compliance: why we may email this person, where the address came from, when consent was given.
                $table->string('legal_basis', 20)->default('unknown'); // consent | legitimate_interest | unknown
                $table->string('consent_source', 255)->nullable();
                $table->timestamp('consent_at')->nullable();
                $table->string('source', 10)->default('import'); // import | manual
                $table->unsignedBigInteger('external_contact_import_id')->nullable();
                $table->unsignedBigInteger('last_import_id')->nullable();
                $table->timestamp('excluded_at')->nullable(); // kept out of every campaign by an administrator
                $table->timestamp('unsubscribed_at')->nullable();
                $table->timestamp('last_emailed_at')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
                $table->index(['status', 'legal_basis', 'excluded_at'], 'external_contacts_eligibility');
                $table->index('created_at');
                $table->index('external_contact_import_id');
                $table->index('location');
            });
        }

        if (! Schema::hasTable('external_contact_lists')) {
            Schema::create('external_contact_lists', function (Blueprint $table) {
                $table->id();
                $table->string('name', 150);
                $table->string('description', 255)->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('external_contact_list_members')) {
            Schema::create('external_contact_list_members', function (Blueprint $table) {
                $table->unsignedBigInteger('external_contact_list_id');
                $table->unsignedBigInteger('external_contact_id');
                $table->timestamp('created_at')->nullable();
                $table->primary(['external_contact_list_id', 'external_contact_id'], 'eclm_primary');
                $table->index('external_contact_id', 'eclm_contact');
            });
        }

        if (! Schema::hasTable('outreach_suppressions')) {
            Schema::create('outreach_suppressions', function (Blueprint $table) {
                $table->string('email', 191)->primary();
                $table->string('reason', 20); // unsubscribed complaint bounce manual
                $table->string('source', 30)->nullable();
                $table->unsignedBigInteger('outreach_campaign_id')->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('outreach_campaigns')) {
            Schema::create('outreach_campaigns', function (Blueprint $table) {
                $table->id();
                $table->string('name', 150);
                $table->string('description', 500)->nullable();
                // draft scheduled processing sending completed paused cancelled failed
                $table->string('status', 12)->default('draft');
                $table->json('audience')->nullable(); // {lists: [ids], filters: {...}}
                $table->foreignId('engagement_template_id')->nullable()->constrained('engagement_templates')->nullOnDelete();
                $table->string('locale', 5)->default('en');
                $table->string('subject', 200)->nullable();   // overrides the template's subject when set
                $table->string('preheader', 200)->nullable(); // overrides the template's preview text when set
                $table->string('sender_name', 120)->nullable();
                $table->string('sender_email', 191)->nullable();
                $table->string('reply_to', 191)->nullable();
                $table->string('timezone', 64)->default('Asia/Riyadh');
                $table->timestamp('scheduled_at')->nullable();
                $table->timestamp('started_at')->nullable();
                $table->timestamp('completed_at')->nullable();
                $table->string('paused_from', 12)->nullable();
                $table->unsignedInteger('audience_total')->default(0);
                $table->unsignedInteger('audience_excluded')->default(0);
                $table->text('error')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
                $table->index(['status', 'scheduled_at']);
            });
        }

        if (! Schema::hasTable('outreach_deliveries')) {
            Schema::create('outreach_deliveries', function (Blueprint $table) {
                $table->id();
                $table->foreignId('outreach_campaign_id')->constrained('outreach_campaigns')->cascadeOnDelete();
                $table->unsignedBigInteger('external_contact_id')->nullable();
                $table->string('email', 191);
                $table->string('status', 12)->default('queued'); // queued sending sent failed skipped
                $table->string('reason', 40)->nullable();
                $table->timestamp('scheduled_for')->nullable();
                $table->timestamp('dispatched_at')->nullable();
                $table->unsignedTinyInteger('attempts')->default(0);
                $table->string('provider_message_id', 191)->nullable();
                $table->text('error')->nullable();
                $table->timestamp('sent_at')->nullable();
                $table->timestamp('failed_at')->nullable();
                foreach (['delivered_at', 'opened_at', 'clicked_at', 'bounced_at', 'complained_at', 'unsubscribed_at'] as $column) {
                    $table->timestamp($column)->nullable();
                }
                $table->timestamps();
                $table->unique(['outreach_campaign_id', 'external_contact_id'], 'outreach_deliveries_once');
                $table->index(['status', 'scheduled_for']);
                $table->index(['outreach_campaign_id', 'status']);
                $table->index(['external_contact_id', 'sent_at']);
                $table->index('sent_at');
            });
        }

        if (! Schema::hasTable('outreach_events')) {
            Schema::create('outreach_events', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('outreach_delivery_id')->nullable()->index();
                $table->unsignedBigInteger('outreach_campaign_id')->nullable();
                $table->string('provider', 20); // sendgrid | app
                $table->string('provider_event_id', 191)->nullable();
                $table->string('type', 20);
                $table->string('email', 191);
                $table->string('url', 500)->nullable();
                $table->string('reason', 255)->nullable();
                $table->boolean('machine')->default(false);
                $table->timestamp('occurred_at')->nullable();
                $table->timestamp('created_at')->useCurrent();
                $table->unique(['provider', 'provider_event_id'], 'outreach_events_once');
                $table->index(['outreach_campaign_id', 'type']);
            });
        }
    }

    public function down(): void
    {
        foreach (['outreach_events', 'outreach_deliveries', 'outreach_campaigns', 'outreach_suppressions', 'external_contact_list_members',
            'external_contact_lists', 'external_contacts', 'external_contact_import_rows', 'external_contact_imports'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
