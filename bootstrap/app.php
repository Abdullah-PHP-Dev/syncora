<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\App;

return tap(
    Application::configure(basePath: dirname(__DIR__))
        ->withRouting(
            web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
            commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
            health: '/up',
        )
        ->withMiddleware(function (Middleware $middleware) {

            // Opt-in (TRUSTED_PROXIES in .env, e.g. 127.0.0.1 for a local ngrok tunnel): use the
            // proxy's X-Forwarded-Host/Proto so links and signed URLs match the public address.
            if ($trusted = env('TRUSTED_PROXIES')) {
                $middleware->trustProxies(at: $trusted === '*' ? '*' : array_map('trim', explode(',', $trusted)));
            }

            // Must run before the web group's cookie and session middleware.
            $middleware->prependToGroup('web', \App\Http\Middleware\PreservePaymentReturnSession::class);

            $middleware->redirectUsersTo(fn ($request) => app(\App\Services\DashboardService::class)->url($request->user()));

            // App\Http\Middleware\SetLocale used to run here, appended to
            // the global 'web' middleware group. Deliberately deleted in
            // the "Translation" commit (702d893) - it manually replicated
            // exactly what mcamara/laravel-localization's own middleware
            // stack already does (LaravelLocalizationRoutes/
            // LocaleSessionRedirect/LocaleCookieRedirect/
            // LaravelLocalizationRedirectFilter/LaravelLocalizationViewPath,
            // all applied in routes/web.php's outer route group). Since
            // that group's own middleware array includes the literal
            // string 'web', appending SetLocale here would run it first,
            // deciding the locale from the request segment/session before
            // the package's own middleware got a chance to - two
            // independent implementations of the same decision, racing
            // each other on every request. Left removed.
	        $middleware->alias([
		                           'active.user' => \App\Http\Middleware\EnsureActiveUser::class,
                               'seller' => \App\Http\Middleware\EnsureSeller::class,
                               'role' => \Spatie\Permission\Middleware\RoleMiddleware::class,
                               'subscription' => \App\Http\Middleware\EnsureActiveSubscription::class,
                               'package.feature' => \App\Http\Middleware\EnsurePackageFeature::class,
                               'mcp.plan' => \App\Http\Middleware\EnsurePublishingApi::class,
                               'connected' => \App\Http\Middleware\EnsureConnectedAccount::class,
                               'crm.workspace' => \App\Http\Middleware\EnsureCrmWorkspace::class,
	                           ]);

            // RFC 8058 one-click unsubscribe requests are POSTed directly
            // by the recipient's mail provider (Gmail/Yahoo/Outlook's own
            // servers), never by a page this app rendered - there's no
            // CSRF token to send, so this route is exempted the same way
            // any true webhook endpoint would need to be.
            // Return-to-origin for every OAuth connect flow (see the class).
            // Global (before routing): /en/ and /en/pricing/ 301 to the slashless URL.
            $middleware->prepend(\App\Http\Middleware\RemoveTrailingSlash::class);
            // Global (before routing): /index.php/en/pricing 301s to /en/pricing.
            $middleware->prepend(\App\Http\Middleware\RemoveIndexPhp::class);
            $middleware->appendToGroup('web', \App\Http\Middleware\ReturnToOrigin::class);
            $middleware->appendToGroup('web', \App\Http\Middleware\SecurityHeaders::class);
            // Current platform/module for cross-module links (App\Support\WorkContext).
            $middleware->appendToGroup('web', \App\Http\Middleware\RememberWorkContext::class);
            $middleware->appendToGroup('web', \App\Http\Middleware\RememberUiLocale::class);
            // New sign-ups confirm their email before using the app (before the workspace swap: checks the real person).
            $middleware->appendToGroup('web', \App\Http\Middleware\EnsureEmailIsVerified::class);
            $middleware->appendToGroup('web', \App\Http\Middleware\UseSellerWorkspace::class);
            $middleware->appendToGroup('web', \App\Http\Middleware\TrackLastActive::class);

            $middleware->validateCsrfTokens(except: [
                'callback/payment',
                'email/unsubscribe/*',
                // RFC 8058 one-click unsubscribe (mail providers POST without a CSRF token; the URL is signed).
                'n/unsubscribe',
                // Platform Engagement one-click unsubscribe (signed URL, RFC 8058).
                'engagement/unsubscribe/*',
                // External outreach one-click unsubscribe (signed URL, RFC 8058).
                'outreach/unsubscribe/*',
            ]);
        })
        ->withSchedule(function (Schedule $schedule) {
            // X has no realistically obtainable real-time DM webhook (see
            // PollXDirectMessages) - every-minute polling is the closest
            // approximation of "real time" available on standard API tiers.
            // $schedule->command('messaging:poll-x-dms')->everyMinute()->withoutOverlapping();

            // X Chat messages that arrived before the account's X Chat PIN
            // was set (or while the xchat-worker was down) - see
            // DecryptPendingXChatMessages.
            $schedule->command('messaging:x-chat-decrypt-pending')->everyFiveMinutes()->withoutOverlapping();

            // Fires any Email Marketing campaign whose scheduled send time
            // has arrived - see SendScheduledEmailCampaigns.
            $schedule->command('email-marketing:send-scheduled')->everyMinute()->withoutOverlapping();

            // Backstop for a FAQ that failed to embed at save time (Gemini
            // outage) or was published without a content change - see
            // ReembedFaqs's own docblock. Hourly since this is a backstop,
            // not the primary embed path.
            $schedule->command('ai-copilot:reembed-faqs')->hourly()->withoutOverlapping();

            // Connection Hub: token expiry + provider revocation checks feed
            // the Hub's warnings and the notification bell - see
            // CheckConnectionStatus.
            $schedule->command('connections:check-status')->hourly()->withoutOverlapping();
            // Token lifecycle: renew tokens before they lapse (provider
            // policies in app/Services/Tokens/Refreshers) - see
            // RefreshConnectionTokens. Queues one job per due consent.
            // Gated: off until TOKEN_REFRESH_SCHEDULED=true (rollout approval).
            $schedule->command('connections:refresh-tokens')->everyThirtyMinutes()->withoutOverlapping(20)->onOneServer()
                ->when(fn () => (bool) config('token_refresh.scheduled_enabled'));

            // Platform notifications (config/notifications.php): time-based events, digests in each
            // person's local slot, and retention. All emits are deduplicated, so overlaps are harmless.
            $schedule->command('notifications:send-due')->everyMinute()->withoutOverlapping(10)->onOneServer();
            $schedule->command('notifications:scan')->everyTenMinutes()->withoutOverlapping(30)->onOneServer();
            $schedule->command('notifications:digests')->hourlyAt(2)->withoutOverlapping(30)->onOneServer();
            // Platform Engagement campaigns (config/engagement.php): starts due runs once per period,
            // sends at the configured rate. Duplicates are stopped by unique keys, so overlaps are harmless.
            $schedule->command('engagement:run')->everyMinute()->withoutOverlapping(10)->onOneServer();
            // External Contacts & Campaigns: resumes stalled imports, starts scheduled campaigns and
            // sends at the configured rate. Sends nothing while OUTREACH_SENDING_ENABLED is false.
            // In the default "cron" mode this command does all the work itself (no queue worker needed);
            // in the background so a long import never delays the other scheduled commands.
            $schedule->command('outreach:run')->everyMinute()->withoutOverlapping(30)->onOneServer()->runInBackground();
            // Queue workers started by the scheduler (no daemon needed): each minute a worker drains the
            // queue and exits; a long job keeps running and the next start is skipped until it finishes
            // (lock longer than the 15-minute job timeout). New code is picked up automatically.
            foreach (['engagement'] as $module) {
                if (config($module.'.scheduled_worker')) {
                    $schedule->command('queue:work --queue='.config($module.'.queue').' --stop-when-empty --max-time=55 --tries=1 --timeout=900')
                        ->name($module.'-queue-worker')->everyMinute()->withoutOverlapping(20)->onOneServer()->runInBackground();
                }
            }
            $schedule->command('notifications:prune')->dailyAt('03:40')->withoutOverlapping(60)->onOneServer();

            // Google Suite: warm GA4 / Search Console reports per workspace
            // sync preference - see SyncGoogleSuites.
            $schedule->command('google-suite:sync')->hourlyAt(20)->withoutOverlapping();

            // Publishes posts whose time has come (immediate and scheduled).
            // PublishPosts claims each post before sending, so a second
            // runner (e.g. a server cron calling it directly) can't double-post.
            $schedule->command('social:publish-posts')->everyMinute()->withoutOverlapping(10);

            // Scheduled ad performance reports (Facebook campaigns page).
            $schedule->command('ads:send-reports')->everyFifteenMinutes()->withoutOverlapping();

            // Facebook sends no webhook for shares to people's own
            // timelines - re-read recent posts' counts (SyncPostEngagement).
            $schedule->command('posts:sync-engagement')->everyThirtyMinutes()->withoutOverlapping();
            // Automatic renewals: hourly, one attempt per subscription per day (SubscriptionRenewalService).
            $schedule->command('subscriptions:renew')->hourly()->withoutOverlapping();

            // TikTok has no comment webhook for posted videos - pull
            // comments through the "TikTok comments" connection.
            $schedule->command('tiktok:sync-comments')->hourly()->withoutOverlapping();
        })
        ->withExceptions(function (Exceptions $exceptions) {
            // OAuth callbacks (…/callback): a plan-limit ValidationException or
            // a "module not in your plan" 403 thrown while saving the new
            // accounts must not use Laravel's default redirect()->back() - on a
            // callback "back" is the Referer, i.e. facebook.com / google.com,
            // which dumped users on the provider's site. Send them to an app
            // page with the reason instead.
            $oauthLanding = function (\Illuminate\Http\Request $request, string $message) {
                if ($request->expectsJson() || $request->route()?->getName() === 'payment.callback' || ! str_ends_with((string) $request->route()?->getName(), '.callback')) {
                    return null;
                }
                $name = (string) $request->route()->getName();
                $target = match (true) {
                    str_contains($name, '.ads.') => 'admin.ads.dashboard',
                    str_contains($name, '.messaging.') => 'admin.chats.dashboard',
                    \Illuminate\Support\Facades\Route::has('admin.connections.index') => 'admin.connections.index',
                    default => 'admin.posts.create',
                };

                return redirect()->route($target)->with('error', $message);
            };
            $exceptions->render(fn (\Illuminate\Validation\ValidationException $e, \Illuminate\Http\Request $request) => $oauthLanding($request, collect($e->errors())->flatten()->first() ?: $e->getMessage()));
            $exceptions->render(function (\Symfony\Component\HttpKernel\Exception\HttpException $e, \Illuminate\Http\Request $request) use ($oauthLanding) {
                return $e->getStatusCode() === 403 ? $oauthLanding($request, $e->getMessage() ?: __('This action is not included in your plan.')) : null;
            });
        })
        ->create(),
    function ($app) {
        /**
         * ✅ FORCE LANGUAGE DIRECTORY REGISTRATION
         * Fixes __('file.key') returning raw key issue
         */
        $app->useLangPath(base_path('lang'));
    }
);
