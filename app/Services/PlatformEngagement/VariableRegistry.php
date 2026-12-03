<?php

namespace App\Services\PlatformEngagement;

use App\Models\PlatformEngagement\EngagementCampaign;
use App\Models\PlatformEngagement\EngagementCategory;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Notifications\Links;
use App\Services\PackageAccessService;
use App\Services\PlatformEmails\EmailBranding;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Schema;

/**
 * Every {{ variable }} an engagement email may use: where its value comes from, an example,
 * and the safe fallback (empty text). Only data Socialeaz really has is listed. Business
 * figures are counted from the recipient's own accounts only (themselves and the workspaces
 * they own) - a team member gets none, and no figure is ever estimated.
 */
class VariableRegistry
{
    /** name => [group, source] (group "event" = business data shown in the editor's "Business data" list) */
    public const VARIABLES = [
        'user_name' => ['general', 'users.name'],
        'first_name' => ['general', 'users.name (first word)'],
        'user_email' => ['general', 'users.email'],
        'workspace_name' => ['general', 'workspaces.name (first workspace the person owns)'],
        'organization_name' => ['general', 'business_profiles.business_name'],
        'subscription_plan' => ['general', 'subscriptions → bundles.name'],
        'subscription_status' => ['general', 'subscriptions.status'],
        'subscription_expiry' => ['general', 'subscriptions.end_date'],
        'current_month' => ['general', 'run date (campaign timezone)'],
        'previous_month' => ['general', 'run date (campaign timezone)'],
        'current_year' => ['general', 'run date (campaign timezone)'],
        'current_date' => ['general', 'run date (campaign timezone)'],
        'application_name' => ['general', 'Email branding'],
        'support_email' => ['general', 'Email branding'],
        'dashboard_url' => ['general', 'link'],
        'login_url' => ['general', 'link'],
        'preferences_url' => ['general', 'signed link'],
        'unsubscribe_url' => ['general', 'signed link'],
        'posts_published_last_7_days' => ['event', 'posts (completed, published_at in the 7 days before the run)'],
        'posts_published_last_month' => ['event', 'posts (completed, published_at in the previous calendar month)'],
        'scheduled_posts_next_7_days' => ['event', 'posts (pending/scheduled for the 7 days after the run)'],
    ];

    public const SAMPLE = [
        'user_name' => 'Sara Ahmed', 'first_name' => 'Sara', 'user_email' => 'sara@example.com', 'workspace_name' => 'Acme Trading',
        'organization_name' => 'Acme Trading Co.', 'subscription_plan' => 'Pro', 'subscription_status' => 'Active', 'subscription_expiry' => '31 Dec 2026',
        'posts_published_last_7_days' => '6', 'posts_published_last_month' => '24', 'scheduled_posts_next_7_days' => '4',
    ];

    /** Operators for "show this block only if…" conditions. */
    public const OPERATORS = ['filled', 'empty', 'gt', 'eq'];

    public function __construct(private PackageAccessService $access) {}

    public function names(): array
    {
        return array_keys(self::VARIABLES);
    }

    /** For the editor's variable panel (same shape as the transactional editor). */
    public function describe(string $locale, ?CarbonImmutable $at = null): array
    {
        $samples = $this->sample($locale, $at);

        return array_map(fn ($name) => [
            'name' => $name, 'token' => '{{ '.$name.' }}', 'group' => self::VARIABLES[$name][0],
            'description' => Lang::has('engagement.variables.'.$name) ? __('engagement.variables.'.$name) : $name,
            'example' => $samples[$name] ?? '',
        ], $this->names());
    }

    /** Sample values for previews and test emails: never a real customer's data. */
    public function sample(string $locale, ?CarbonImmutable $at = null): array
    {
        $at ??= CarbonImmutable::now(config('engagement.defaults.timezone'));

        return array_merge($this->general($locale, $at), self::SAMPLE, [
            'subscription_status' => __('engagement.plan_status.active', [], $locale),
            'subscription_expiry' => $at->addMonth()->locale($locale)->translatedFormat('j F Y'),
            'preferences_url' => url('/engagement/preferences/sample'), 'unsubscribe_url' => url('/engagement/unsubscribe/sample'),
        ]);
    }

    /** The values for one recipient. Missing data is empty text (and conditional sections hide). */
    public function values(User $person, EngagementCampaign $campaign, string $locale, CarbonImmutable $occurrence): array
    {
        $subscription = $this->access->subscription($person);
        $bundle = $subscription?->bundle;
        $status = ! $subscription ? 'none' : ($this->access->active($subscription) ? ($subscription->status === 'trial' ? 'trial' : 'active') : 'expired');
        $name = trim((string) $person->name);

        return array_merge($this->general($locale, $occurrence), [
            'user_name' => $name,
            'first_name' => (string) (preg_split('/\s+/u', $name)[0] ?? ''),
            'user_email' => (string) $person->email,
            'workspace_name' => (string) (rescue(fn () => Workspace::where('owner_id', $person->id)->orderBy('id')->value('name'), null, false) ?? ''),
            'organization_name' => (string) (Schema::hasTable('business_profiles') ? DB::table('business_profiles')->where('user_id', $person->id)->value('business_name') : ''),
            'subscription_plan' => $bundle ? (string) ($locale === 'ar' ? ($bundle->name_ar ?: $bundle->name_en) : ($bundle->name_en ?: $bundle->name_ar)) : (string) ($subscription?->bundle_name ?? ''),
            'subscription_status' => __('engagement.plan_status.'.$status, [], $locale),
            'subscription_expiry' => $subscription?->end_date ? CarbonImmutable::instance($subscription->end_date)->locale($locale)->translatedFormat('j F Y') : '',
            'preferences_url' => PreferenceService::preferencesUrl($person),
            'unsubscribe_url' => $campaign->category ? PreferenceService::unsubscribeUrl($person, $campaign->category) : '',
        ], $this->business($person, $occurrence));
    }

    private function general(string $locale, CarbonImmutable $at): array
    {
        $brand = EmailBranding::get();
        $local = $at->locale($locale);

        return [
            'current_month' => $local->translatedFormat('F'),
            'previous_month' => $local->subMonthNoOverflow()->translatedFormat('F'),
            'current_year' => $at->format('Y'),
            'current_date' => $local->translatedFormat('j F Y'),
            'application_name' => (string) $brand['app_name'],
            'support_email' => (string) $brand['support_email'],
            'dashboard_url' => Links::localized('/dashboard', $locale),
            'login_url' => Links::localized('/login', $locale),
        ];
    }

    /** Counts from the person's own accounts only; empty when the data isn't available. */
    private function business(User $person, CarbonImmutable $at): array
    {
        $empty = ['posts_published_last_7_days' => '', 'posts_published_last_month' => '', 'scheduled_posts_next_7_days' => ''];
        if (! Schema::hasTable('posts') || ! $person->hasRole('seller') || $person->isWorkspaceAccount()) {
            return $empty;
        }
        $accounts = User::where('workspace_owner_id', $person->id)->pluck('id')->push($person->id)->all();
        $posts = fn () => DB::table('posts')->whereIn('user_id', $accounts);
        $values = $empty;
        if (Schema::hasColumn('posts', 'published_at')) {
            $live = fn ($from, $to) => (string) $posts()->whereIn('status', ['completed', 'published'])->whereBetween('published_at', [ScheduleCalculator::db($from), ScheduleCalculator::db($to)])->count();
            $values['posts_published_last_7_days'] = $live($at->subDays(7), $at);
            $lastMonth = $at->subMonthNoOverflow();
            $values['posts_published_last_month'] = $live($lastMonth->startOfMonth(), $lastMonth->endOfMonth());
        }
        if (Schema::hasColumn('posts', 'schedule_at')) {
            $values['scheduled_posts_next_7_days'] = (string) $posts()->whereIn('status', ['pending', 'scheduled'])->where('schedule_mode', 1)
                ->whereBetween('schedule_at', [ScheduleCalculator::db($at), ScheduleCalculator::db($at->addDays(7))])->count();
        }

        return $values;
    }
}
