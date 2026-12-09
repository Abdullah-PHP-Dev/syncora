<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Meta "Require App Secret": sign every Graph API call (see the class).
        \Illuminate\Support\Facades\Http::globalRequestMiddleware(new \App\Support\Http\MetaAppSecretProof());

        // Platform notifications: model observers and listeners (config/notifications.php).
        \App\Services\Notifications\NotificationHooks::register();

        // Administrator email templates: each action has its own counter (an unnamed throttle
        // shares one per user, so live previews while typing used up the test-send allowance).
        \Illuminate\Support\Facades\RateLimiter::for('platform-email-preview', fn ($request) => \Illuminate\Cache\RateLimiting\Limit::perMinute(120)->by('pe-preview:'.$request->user()?->id));
        \Illuminate\Support\Facades\RateLimiter::for('platform-email-test', fn ($request) => \Illuminate\Cache\RateLimiting\Limit::perMinute(10)->by('pe-test:'.$request->user()?->id));
        // Platform Engagement: the platform administrator only (never customer_support, sellers or workspace owners).
        \Illuminate\Support\Facades\Gate::define('manage-platform-engagement', fn ($user) => $user->hasRole('admin'));
        \Illuminate\Support\Facades\RateLimiter::for('engagement-test', fn ($request) => \Illuminate\Cache\RateLimiting\Limit::perMinute(10)->by('eng-test:'.$request->user()?->id));
        \Illuminate\Support\Facades\RateLimiter::for('engagement-public', fn ($request) => \Illuminate\Cache\RateLimiting\Limit::perMinute(30)->by('eng-public:'.$request->ip()));
        // External Contacts & Campaigns: granular abilities, all held by the platform administrator. To
        // delegate one, give a staff member the Spatie permission of the same name (e.g. "outreach.import").
        foreach (['outreach.view', 'outreach.import', 'outreach.manage', 'outreach.export', 'outreach.campaigns', 'outreach.analytics'] as $ability) {
            \Illuminate\Support\Facades\Gate::define($ability, fn ($user) => $user->hasRole('admin') || rescue(fn () => $user->hasPermissionTo($ability), false, false));
        }
        \Illuminate\Support\Facades\RateLimiter::for('outreach-test', fn ($request) => \Illuminate\Cache\RateLimiting\Limit::perMinute(10)->by('out-test:'.$request->user()?->id));
        \Illuminate\Support\Facades\RateLimiter::for('engagement-webhook', fn ($request) => \Illuminate\Cache\RateLimiting\Limit::perMinute(600)->by('eng-webhook:'.$request->ip()));

        // CRM: link new Inbox conversations from known handles (see the class).
        \App\Models\Messaging\Conversation::created(fn ($conversation) => app(\App\Services\Crm\LinkNewConversation::class)($conversation));
        // CRM: a message from a linked customer refreshes their last activity and lead score.
        \App\Models\Messaging\Message::created(function ($message) {
            try {
                $contactId = \Illuminate\Support\Facades\DB::table('conversations')->where('id', $message->conversation_id)->value('crm_contact_id');
                if ($contactId && ($contact = \App\Models\Crm\Contact::withoutGlobalScopes()->find($contactId))) {
                    $contact->forceFill(['last_activity_at' => now()])->saveQuietly();
                    app(\App\Services\Crm\LeadScorer::class)->rescore($contact);
                }
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('CRM rescore on message skipped.', ['error' => $e->getMessage()]);
            }
        });
    }
}
