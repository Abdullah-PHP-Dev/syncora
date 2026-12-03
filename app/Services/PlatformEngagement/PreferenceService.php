<?php

namespace App\Services\PlatformEngagement;

use App\Models\PlatformEngagement\EngagementCategory;
use App\Models\PlatformEngagement\EngagementPreference;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\URL;

/**
 * Consent per category. Opt-out categories reach everyone who hasn't unsubscribed; opt-in
 * categories reach only people who agreed (a "yes" for that category, or the general
 * marketing consent from Notification settings, users.marketing_opt_in_at). An explicit "no"
 * always wins. Transactional notifications never look here.
 */
class PreferenceService
{
    public function allows(User $user, EngagementCategory $category, ?bool $choice = null, bool $choiceKnown = false): bool
    {
        if (! $choiceKnown) {
            $choice = EngagementPreference::where('user_id', $user->id)->where('engagement_category_id', $category->id)->value('subscribed');
        }
        if ($choice !== null) {
            return (bool) $choice;
        }

        return $category->consent_basis === EngagementCategory::OPT_OUT || $user->marketing_opt_in_at !== null;
    }

    /** @return string|null why this person may not receive the category ('unsubscribed' | 'no_consent') */
    public function blockReason(User $user, EngagementCategory $category, ?bool $choice, bool $choiceKnown = true): ?string
    {
        if ($this->allows($user, $category, $choice, $choiceKnown)) {
            return null;
        }
        $explicit = $choiceKnown ? $choice : EngagementPreference::where('user_id', $user->id)->where('engagement_category_id', $category->id)->value('subscribed');

        return $explicit === false ? 'unsubscribed' : 'no_consent';
    }

    /** @return Collection<int, bool|null> user id => explicit choice for this category */
    public function choices(array $userIds, EngagementCategory $category): Collection
    {
        return EngagementPreference::whereIn('user_id', $userIds)->where('engagement_category_id', $category->id)->pluck('subscribed', 'user_id')
            ->map(fn ($v) => (bool) $v);
    }

    public function set(User $user, EngagementCategory $category, bool $subscribed, string $source): void
    {
        EngagementPreference::updateOrCreate(
            ['user_id' => $user->id, 'engagement_category_id' => $category->id],
            ['subscribed' => $subscribed, 'source' => $source, 'changed_at' => now()],
        );
    }

    /** Signed, long-lived links (unsubscribing must work long after the email was sent). No login needed. */
    public static function unsubscribeUrl(User $user, EngagementCategory $category, ?int $deliveryId = null): string
    {
        // d = the email it came from, so the unsubscribe is counted for that campaign (signed with the rest).
        return URL::signedRoute('engagement.unsubscribe', array_filter(['user' => $user->id, 'category' => $category->key, 'd' => $deliveryId]));
    }

    public static function preferencesUrl(User $user): string
    {
        return URL::signedRoute('engagement.preferences', ['user' => $user->id]);
    }
}
