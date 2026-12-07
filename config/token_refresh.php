<?php

use App\Services\Tokens\Refreshers\GoogleRefresher;
use App\Services\Tokens\Refreshers\InstagramLoginRefresher;
use App\Services\Tokens\Refreshers\LinkedInRefresher;
use App\Services\Tokens\Refreshers\MetaRefresher;
use App\Services\Tokens\Refreshers\PinterestRefresher;
use App\Services\Tokens\Refreshers\SnapchatRefresher;
use App\Services\Tokens\Refreshers\ThreadsRefresher;
use App\Services\Tokens\Refreshers\TikTokBusinessRefresher;
use App\Services\Tokens\Refreshers\TikTokLoginKitRefresher;
use App\Services\Tokens\Refreshers\XRefresher;

/*
 * OAuth token lifecycle (docs/token-lifecycle-audit.md).
 * Order matters: the first refresher that supports a token handles it.
 */
return [
    'refreshers' => [
        InstagramLoginRefresher::class,
        MetaRefresher::class,
        ThreadsRefresher::class,
        TikTokLoginKitRefresher::class,
        TikTokBusinessRefresher::class,
        LinkedInRefresher::class,
        PinterestRefresher::class,
        SnapchatRefresher::class,
        XRefresher::class,
        GoogleRefresher::class,
    ],

    // One refresh per consent at a time: lock lifetime and how long a caller
    // waits for another worker's refresh to finish before giving up.
    'lock_seconds' => (int) env('TOKEN_REFRESH_LOCK_SECONDS', 60),
    'lock_wait' => (int) env('TOKEN_REFRESH_LOCK_WAIT', 25),

    // On-demand refresh: renew when the access token expires within this many seconds.
    'demand_margin' => 300,

    // Scheduled refresh backoff after consecutive transient failures:
    // wait base * 2^(failures-1) minutes, capped.
    'backoff_base_minutes' => 15,
    'backoff_max_minutes' => 24 * 60,

    /*
     * Production rollout controls (docs/token-lifecycle-audit.md, AR2).
     * On-demand refresh (before an API call / after a 401) is always on;
     * these only govern the scheduled connections:refresh-tokens run.
     */
    // The scheduler runs the command only when this is true. Off until the
    // deployment report is approved; manual runs are unaffected.
    'scheduled_enabled' => (bool) env('TOKEN_REFRESH_SCHEDULED', false),

    // At most this many consents refreshed per run, most urgent first.
    'max_per_run' => (int) env('TOKEN_REFRESH_MAX_PER_RUN', 25),

    // Comma-separated allowlists; empty = all. Providers are refresher keys
    // (x, tiktok.login_kit, snapchat, threads ...); workspaces are users.id values.
    'providers' => array_values(array_filter(array_map('trim', explode(',', (string) env('TOKEN_REFRESH_PROVIDERS', ''))))),
    'workspaces' => array_values(array_filter(array_map('intval', explode(',', (string) env('TOKEN_REFRESH_WORKSPACES', ''))))),

    // Queued jobs are spread over this many seconds instead of firing at once.
    'dispatch_spread_seconds' => (int) env('TOKEN_REFRESH_SPREAD_SECONDS', 300),

    // Workspaces whose connections connections:token-probe may force-refresh
    // (controlled test connections only). Empty = probe disabled.
    'probe_workspaces' => array_values(array_filter(array_map('intval', explode(',', (string) env('TOKEN_REFRESH_PROBE_WORKSPACES', ''))))),
];
