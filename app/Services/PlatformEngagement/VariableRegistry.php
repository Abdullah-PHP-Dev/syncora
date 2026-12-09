<?php

namespace App\Services\PlatformEngagement;

use App\Models\PlatformEngagement\EngagementCampaign;
use App\Models\PlatformEngagement\EngagementCategory;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Notifications\Links;
use App\Services\PackageAccessService;
use App\Services\PlatformEmails\EmailBranding;
use App\Services\PlatformEngagement\Reports\BusinessReport;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Schema;

/**
 * Every {{ variable }} an engagement email may use: display name, description, example,
 * where its value comes from, when it is available and who may see it. Only data Socialeaz
 * really has is listed; the safe fallback is empty text. Business figures come from the
 * report resolvers (Reports\*), which read the recipient's own accounts only (themselves
 * and the workspaces they own) - a team member gets none, and no figure is ever estimated.
 */
class VariableRegistry
{
    /** name => source (the "general" group: about the person, their plan, dates and links) */
    public const GENERAL = [
        'user_name' => 'users.name',
        'first_name' => 'users.name (first word)',
        'user_email' => 'users.email',
        'workspace_name' => 'workspaces.name (first workspace the person owns)',
        'organization_name' => 'business_profiles.business_name',
        'subscription_plan' => 'subscriptions → bundles.name',
        'subscription_status' => 'subscriptions.status',
        'subscription_expiry' => 'subscriptions.end_date',
        'current_month' => 'run date (campaign timezone)',
        'previous_month' => 'run date (campaign timezone)',
        'current_year' => 'run date (campaign timezone)',
        'current_date' => 'run date (campaign timezone)',
        'report_period_label' => 'the campaign\'s report period',
        'recommendation' => 'rule-based from the recipient\'s own figures, or AI-written from them when the campaign enables it',
        'days_inactive' => 'users.last_active_at / last sign-in',
        'application_name' => 'Email branding',
        'support_email' => 'Email branding',
        'dashboard_url' => 'link',
        'login_url' => 'link',
        'plans_url' => 'link',
        'preferences_url' => 'signed link',
        'unsubscribe_url' => 'signed link',
    ];

    /**
     * Contact fields for External Contacts & Campaigns (imported business contacts). In a
     * registered-user campaign, name and email are the person's own; website, phone and
     * location are empty (blocks using them can be hidden with "show only if").
     */
    public const EXTERNAL = [
        'name' => 'external_contacts.name (registered users: users.name)',
        'email' => 'external_contacts.email (registered users: users.email)',
        'website' => 'external_contacts.website',
        'phone' => 'external_contacts.phone',
        'location' => 'external_contacts.location',
    ];

    public const SAMPLE = [
        'user_name' => 'Sara Ahmed', 'first_name' => 'Sara', 'user_email' => 'sara@example.com', 'workspace_name' => 'Acme Trading',
        'organization_name' => 'Acme Trading Co.', 'subscription_plan' => 'Pro', 'subscription_status' => 'Active', 'subscription_expiry' => '31 Dec 2026',
    ];

    /** Operators for "show this block only if…" conditions. */
    public const OPERATORS = ['filled', 'empty', 'gt', 'eq'];

    public function __construct(private PackageAccessService $access, private BusinessReport $report, private Recommendations $recommendations, private AudienceResolver $audience) {}

    public function names(): array
    {
        return array_merge(array_keys(self::GENERAL), array_keys(self::EXTERNAL), array_keys($this->report->definitions()));
    }

    /** For the editor's variable panel (same shape as the transactional editor); business figures are the "event" group. */
    public function describe(string $locale, ?CarbonImmutable $at = null): array
    {
        return array_map(fn ($row) => [
            'name' => $row['name'], 'token' => $row['token'], 'group' => $row['group'] === 'business' ? 'event' : 'general',
            'description' => $row['description'], 'example' => $row['example'],
        ], $this->registry($locale, $at));
    }

    /** The full registry for the admin reference table. */
    public function registry(string $locale, ?CarbonImmutable $at = null): array
    {
        $samples = $this->sample($locale, $at);
        $business = $this->report->definitions();
        $rows = [];
        foreach ($this->names() as $name) {
            $isBusiness = isset($business[$name]);
            $isExternal = isset(self::EXTERNAL[$name]);
            $rows[] = [
                'name' => $name, 'token' => '{{ '.$name.' }}', 'group' => $isBusiness ? 'business' : ($isExternal ? 'external' : 'general'),
                'label' => Lang::has('engagement.variables.'.$name) ? __('engagement.variables.'.$name) : $name,
                'description' => Lang::has('engagement.variable_help.'.$name) ? __('engagement.variable_help.'.$name) : (Lang::has('engagement.variables.'.$name) ? __('engagement.variables.'.$name) : $name),
                'example' => $samples[$name] ?? '',
                'source' => $isBusiness ? $business[$name]['source'] : ($isExternal ? self::EXTERNAL[$name] : self::GENERAL[$name]),
                'availability' => $isBusiness ? ($business[$name]['available'] ? $business[$name]['availability'] : 'unavailable') : ($isExternal && ! in_array($name, ['name', 'email'], true) ? 'external_contacts' : 'all'),
                'permission' => $isBusiness ? 'owner' : (in_array($name, ['preferences_url', 'unsubscribe_url'], true) ? 'recipient' : 'all'),
            ];
        }

        return $rows;
    }

    /** Sample values for previews and test emails: never a real customer's data. */
    public function sample(string $locale, ?CarbonImmutable $at = null): array
    {
        $at ??= CarbonImmutable::now(config('engagement.defaults.timezone'));

        $business = array_map(fn ($d) => $d['sample'], $this->report->definitions());

        return array_merge($this->general($locale, $at), self::SAMPLE, \App\Services\Outreach\OutreachRenderer::SAMPLE, $business, [
            'report_period_label' => $at->subMonthNoOverflow()->locale($locale)->translatedFormat('F Y'),
            'subscription_status' => __('engagement.plan_status.active', [], $locale),
            'subscription_expiry' => $at->addMonth()->locale($locale)->translatedFormat('j F Y'),
            'preferences_url' => url('/engagement/preferences/sample'), 'unsubscribe_url' => url('/engagement/unsubscribe/sample'),
            'recommendation' => $this->recommendations->text($business, $locale), 'days_inactive' => '15',
        ]);
    }

    /** The values for one recipient. Missing data is empty text (and conditional sections hide). */
    public function values(User $person, EngagementCampaign $campaign, string $locale, CarbonImmutable $occurrence): array
    {
        $subscription = $this->access->subscription($person);
        $bundle = $subscription?->bundle;
        $status = ! $subscription ? 'none' : ($this->access->active($subscription) ? ($subscription->status === 'trial' ? 'trial' : 'active') : 'expired');
        $name = trim((string) $person->name);

        $lastActive = $this->audience->lastActive($person);
        $values = array_merge($this->general($locale, $occurrence), [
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
            'days_inactive' => $lastActive ? (string) (int) $lastActive->diffInDays(now(), true) : '',
            // External-contact fields: a registered user has a name and email; the rest stay empty.
            'name' => $name, 'email' => (string) $person->email, 'website' => '', 'phone' => '', 'location' => '',
        ], $this->report->values($person, $campaign, $occurrence, $locale));
        // Rule-based; CampaignRunner swaps in the AI text for campaigns that enable it.
        $values['recommendation'] = $this->recommendations->text($values, $locale);

        return $values;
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
            'plans_url' => Links::localized('/subscription/plans', $locale),
        ];
    }
}
