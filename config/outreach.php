<?php

/*
|--------------------------------------------------------------------------
| External Contacts & Campaigns (Socialeaz → imported business contacts)
|--------------------------------------------------------------------------
| Business-development email to contacts imported from Excel/CSV. Fully
| separate from registered users (Platform Engagement), from transactional
| notifications and from customers' own Email Marketing: own tables
| (external_contacts, outreach_*), own mailer, own sender list, own webhook.
|
| Sending is OFF until OUTREACH_SENDING_ENABLED=true: campaigns can be built,
| previewed, tested and scheduled, but no campaign email leaves the server.
*/

return [
    // Master switch for campaign sends (test emails to one address are not affected).
    'sending_enabled' => (bool) env('OUTREACH_SENDING_ENABLED', false),

    // A dedicated mailer / sending subdomain, so outreach reputation never affects password
    // resets, receipts or subscriber engagement. Required before a campaign can launch
    // unless require_dedicated_mailer is false.
    'mailer' => env('OUTREACH_MAILER'),
    'require_dedicated_mailer' => (bool) env('OUTREACH_REQUIRE_DEDICATED_MAILER', true),

    'from' => [
        'address' => env('OUTREACH_FROM_ADDRESS'),
        'name' => env('OUTREACH_FROM_NAME', 'Socialeaz'),
    ],

    // The only sender addresses a campaign may use (comma-separated); the default from address is always allowed.
    'allowed_senders' => array_values(array_filter(array_map('trim', explode(',', (string) env('OUTREACH_ALLOWED_SENDERS', ''))))),

    // Legal bases that make a contact eligible for marketing campaigns. Default: recorded consent only
    // (Saudi PDPL / GDPR-safe default). Add legitimate_interest only after your legal review (B2B, GDPR Art. 6(1)(f)).
    'eligible_bases' => array_values(array_filter(array_map('trim', explode(',', (string) env('OUTREACH_ELIGIBLE_BASES', 'consent'))))),
    'legal_bases' => ['consent', 'legitimate_interest', 'unknown'],

    // How imports, audiences and sends are processed:
    //  - cron (default): by the outreach:run command the scheduler starts every minute. No queue
    //    worker needed; work starts within ~1 minute and each run works for at most run_seconds.
    //  - queue: by jobs on the queue below (needs a worker listening on it).
    'processing' => env('OUTREACH_PROCESSING', 'cron'),
    'run_seconds' => (int) env('OUTREACH_RUN_SECONDS', 50),
    // Cron mode: also run pending work right after an admin outreach page responds, so nothing
    // waits for the scheduler while someone is using the module (the scheduler stays the safety net).
    'auto_run' => (bool) env('OUTREACH_AUTO_RUN', true),

    'queue' => env('OUTREACH_QUEUE', 'outreach'),

    'limits' => [
        'send_rate_per_minute' => (int) env('OUTREACH_RATE_PER_MINUTE', 60),
        'daily_limit' => (int) env('OUTREACH_DAILY_LIMIT', 2000),
        'max_attempts' => 3,
        'stale_sending_minutes' => 60,
    ],

    'import' => [
        'disk' => env('OUTREACH_IMPORT_DISK', 'local'),
        'max_file_kb' => (int) env('OUTREACH_IMPORT_MAX_KB', 20480),
        'max_rows' => (int) env('OUTREACH_IMPORT_MAX_ROWS', 200000),
        'chunk' => 500,
        // A processing import whose worker stopped is resumed after this long.
        'stale_minutes' => 10,
        // Seconds one job processes before handing over to the next (chunked, resumable).
        'job_budget_seconds' => 50,
    ],

    'locales' => ['en', 'ar'],

    // Event Webhook of the outreach SendGrid stream (delivered, bounce, complaint, open, click).
    // Endpoint: POST /api/webhooks/outreach/sendgrid. Without it, inbox metrics show "not reported".
    'provider' => env('OUTREACH_PROVIDER'), // null | sendgrid
    'webhooks' => [
        'sendgrid_public_key' => env('OUTREACH_SENDGRID_WEBHOOK_PUBLIC_KEY'),
    ],

    // Template variables an outreach email may use. Anything about a registered user
    // (plan, workspace, business figures) is refused: an external contact has none.
    'template_variables' => [
        'name', 'email', 'website', 'phone', 'location',
        'current_month', 'previous_month', 'current_year', 'current_date',
        'application_name', 'support_email', 'login_url', 'plans_url', 'unsubscribe_url',
    ],
];
