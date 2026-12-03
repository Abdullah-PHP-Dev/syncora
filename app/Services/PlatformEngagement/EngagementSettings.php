<?php

namespace App\Services\PlatformEngagement;

use App\Support\Settings;

/** Runtime settings the administrator controls (admin_settings), falling back to config/engagement.php. */
class EngagementSettings
{
    public const KEY = 'platform_engagement_settings';

    public const FIELDS = ['send_rate_per_minute', 'batch_size', 'cap_per_day', 'cap_per_week', 'fallback_locale', 'timezone', 'catch_up_hours',
        'ai_enabled', 'ai_monthly_limit', 'ai_input_price', 'ai_output_price'];

    public static function all(): array
    {
        $saved = Settings::get(self::KEY, []);

        return array_merge(config('engagement.defaults'), is_array($saved) ? array_intersect_key($saved, array_flip(self::FIELDS)) : []);
    }

    public static function get(string $key)
    {
        return self::all()[$key] ?? null;
    }

    public static function save(array $values): void
    {
        Settings::set(self::KEY, array_intersect_key($values, array_flip(self::FIELDS)));
    }
}
