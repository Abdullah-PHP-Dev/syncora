<?php

// Socialeaz AI Business Growth Intelligence - the free onboarding analysis (docs/growth-intelligence.md).
return [
    'enabled' => (bool) env('GROWTH_ENABLED', true),

    // Who may run the free analysis: accounts created within this many days, one finished website
    // analysis each, at most `max_runs` tries (a wrong address or an unreachable site can be corrected).
    'eligible_days' => (int) env('GROWTH_ELIGIBLE_DAYS', 30),
    'max_runs' => (int) env('GROWTH_MAX_RUNS', 3),

    'queue' => env('GROWTH_QUEUE', 'default'),
    // When no queue worker picks the work up, the progress page runs the next step itself after its
    // response has been sent (as Outreach does). Steps are claimed atomically, so nothing runs twice.
    'auto_run' => (bool) env('GROWTH_AUTO_RUN', true),
    'auto_run_after' => 6,      // seconds without progress
    'stale_after' => 85,        // seconds after which a step whose worker died is taken over
    'max_attempts' => 2,        // per module

    'modules' => [
        'pagespeed' => (bool) env('GROWTH_PAGESPEED_ENABLED', true), // runs only with a platform PageSpeed key
        'ai' => (bool) env('GROWTH_AI_ENABLED', true),
    ],

    'crawl' => [
        'internal_pages' => min(3, (int) env('GROWTH_INTERNAL_PAGES', 3)),
        'link_checks' => (int) env('GROWTH_LINK_CHECKS', 8),
        'connect_timeout' => 5,
        'timeout' => 10,
        'link_timeout' => 4,
        'max_seconds' => 40,       // per crawl stage; what was read by then is used
        'max_bytes' => 2_000_000,  // per page, after decompression
        'max_redirects' => 4,
        'user_agent' => 'SocialeazBot/1.0 (+https://socialeaz.com)',
    ],

    'cache_hours' => ['site' => 24, 'pagespeed' => 24, 'ai' => 24],
    'pagespeed' => ['timeout' => 60, 'daily_limit' => (int) env('GROWTH_PAGESPEED_DAILY_LIMIT', 1000)],

    'products' => 5,

    'ai' => [
        'model' => env('GROWTH_AI_MODEL', 'gemini-3.5-flash-lite'),
        // USD per million tokens of the model above (ai.google.dev/gemini-api/docs/pricing, checked 2027-01-02).
        // Change them together with the model: budgets and cost reports are calculated from them.
        'input_price' => (float) env('GROWTH_AI_INPUT_PRICE', 0.30),
        'output_price' => (float) env('GROWTH_AI_OUTPUT_PRICE', 2.50),
        'thinking_level' => env('GROWTH_AI_THINKING', 'minimal'), // empty: not sent
        'max_requests' => 2,            // normally 1; the 2nd only after a failed or unusable answer
        'max_output_tokens' => 2500,
        'max_profile_chars' => 7000,
        'timeout' => 30,
        'budget_usd' => (float) env('GROWTH_AI_BUDGET', 0.05),              // per analysis
        'daily_budget_usd' => (float) env('GROWTH_AI_DAILY_BUDGET', 5.00),  // all analyses together
    ],

    // Socialeaz features a recommendation may point to. Only real screens: an unknown route is dropped.
    'features' => [
        'scheduler' => 'admin.posts.composer',
        'ai_content' => 'admin.posts.composer',
        'multi_platform' => 'admin.connections.index',
        'inbox' => 'admin.chats.dashboard',
        'inbox_copilot' => 'admin.ai-copilot.settings.index',
        'crm' => 'admin.crm.leads.index',
        'deals' => 'admin.crm.deals.index',
        'email' => 'admin.email.dashboard',
        'whatsapp' => 'admin.connections.index',
        'seo' => 'admin.google.website-performance',
        'ads' => 'admin.ads.dashboard',
        'analytics' => 'admin.google.overview',
    ],
];
