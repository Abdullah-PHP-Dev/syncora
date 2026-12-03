<?php

namespace App\Services\PlatformEngagement;

use App\Models\PlatformEngagement\EngagementDelivery;

/** At most N engagement emails per person per rolling day / week (0 = no limit). Transactional mail never counts. */
class FrequencyCap
{
    public function exceeded(int $userId, ?int $ignoreDeliveryId = null): ?string
    {
        $settings = EngagementSettings::all();
        $sent = fn ($since) => EngagementDelivery::where('user_id', $userId)->where('status', EngagementDelivery::SENT)
            ->where('sent_at', '>=', $since)->when($ignoreDeliveryId, fn ($q) => $q->where('id', '!=', $ignoreDeliveryId))->count();

        if ((int) $settings['cap_per_day'] > 0 && $sent(now()->subDay()) >= (int) $settings['cap_per_day']) {
            return 'frequency_cap_day';
        }
        if ((int) $settings['cap_per_week'] > 0 && $sent(now()->subWeek()) >= (int) $settings['cap_per_week']) {
            return 'frequency_cap_week';
        }

        return null;
    }
}
