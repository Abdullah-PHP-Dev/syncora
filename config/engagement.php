<?php

/*
|--------------------------------------------------------------------------
| Platform Engagement (Socialeaz → its own subscribers)
|--------------------------------------------------------------------------
| Recurring and scheduled emails the platform administrator sends to
| subscribers: weekly growth emails, monthly kickoffs, announcements.
| Separate from transactional notifications (config/notifications.php) and
| from customers' own Email Marketing (email_* tables, SendGrid subaccounts).
|
| Values here are defaults; the admin Settings page overrides the runtime
| ones (send rate, caps, fallback language) in admin_settings.
*/

return [
    // Use a separate mailer / sending subdomain for engagement mail so newsletter reputation
    // never affects password resets or post alerts. Empty = the application's default mailer.
    'mailer' => env('ENGAGEMENT_MAILER'),

    'from' => [
        'address' => env('ENGAGEMENT_FROM_ADDRESS'),
        'name' => env('ENGAGEMENT_FROM_NAME'),
    ],

    // Sender addresses a campaign may use (comma-separated). A campaign can only pick from
    // these, so nobody can send as an arbitrary domain. Empty = only the default sender.
    'allowed_senders' => array_values(array_filter(array_map('trim', explode(',', (string) env('ENGAGEMENT_ALLOWED_SENDERS', ''))))),

    // Hosts images and links may point to (comma-separated). Empty = any HTTPS host.
    'allowed_url_hosts' => array_values(array_filter(array_map('trim', explode(',', (string) env('ENGAGEMENT_ALLOWED_URL_HOSTS', ''))))),

    'queue' => env('ENGAGEMENT_QUEUE', 'engagement'),

    // Process the engagement queue from the scheduler (a short worker each minute) instead of a
    // daemon worker. Off by default: turning it on starts sending any engagement emails waiting.
    'scheduled_worker' => (bool) env('ENGAGEMENT_SCHEDULED_WORKER', false),

    'defaults' => [
        'timezone' => 'Asia/Riyadh',
        'locale' => 'en',
        'fallback_locale' => 'en',
        'send_rate_per_minute' => 120,
        'batch_size' => 500,
        'cap_per_day' => 1,
        'cap_per_week' => 3,
        'catch_up_hours' => 6,
        // AI recommendations (Phase 4): off until the administrator enables them in Settings.
        'ai_enabled' => false,
        'ai_monthly_limit' => 1000,   // generations per calendar month; then the rule-based text is used
        'ai_input_price' => 0,        // USD per million prompt tokens (for cost estimates; 0 = not set)
        'ai_output_price' => 0,       // USD per million output tokens
    ],

    'locales' => ['en', 'ar'],

    // Accounts created before email verification existed are treated as verified
    // (the same cut-over the notification system uses).
    'verification_since' => env('NOTIFICATIONS_VERIFICATION_SINCE', '2026-11-23'),

    // A failed send is retried this many times (then recorded as failed).
    'max_attempts' => 3,

    // A send that started but never finished (worker killed) is closed as "interrupted"
    // after this long and never retried, so nobody can get the same email twice.
    'stale_sending_minutes' => 60,

    // last_active_at is written at most this often per person.
    'activity_interval_minutes' => 15,

    // Business report figures are computed once per person and period, then reused for this
    // long (retries, the dry run). 0 = always recompute.
    'report_cache_minutes' => (int) env('ENGAGEMENT_REPORT_CACHE_MINUTES', 60),

    // Delivery analytics (Phase 3). Set when ENGAGEMENT_MAILER sends through a SendGrid stream
    // (e.g. an SMTP mailer on smtp.sendgrid.net with a platform-only API key): each email is then
    // tagged with its delivery id and the signed Event Webhook below records delivered / bounce /
    // complaint / open / click. Without a provider, analytics show "not reported" - never estimates.
    'provider' => env('ENGAGEMENT_PROVIDER'), // null | sendgrid
    'webhooks' => [
        // Event Webhook → Signed Event Webhook "verification key" of the platform's SendGrid stream.
        // Endpoint: POST /api/webhooks/engagement/sendgrid
        'sendgrid_public_key' => env('ENGAGEMENT_SENDGRID_WEBHOOK_PUBLIC_KEY'),
    ],

    // AI recommendations (Phase 4): the platform's existing Gemini key (admin setting gemini_api_key),
    // the same model the CRM assistant uses. Token estimates are only for the dry-run cost estimate.
    'ai' => [
        'model' => env('ENGAGEMENT_AI_MODEL', 'gemini-3.6-flash'),
        'timeout' => 15,
        'estimated_prompt_tokens' => 450,
        'estimated_output_tokens' => 120,
    ],
];
