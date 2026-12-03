<?php

namespace App\Models\PlatformEngagement;

use Illuminate\Database\Eloquent\Model;

/** A subscription topic (Weekly Growth, Promotions…): each has its own consent and unsubscribe. */
class EngagementCategory extends Model
{
    public const OPT_IN = 'opt_in';

    public const OPT_OUT = 'opt_out';

    protected $fillable = ['key', 'name_en', 'name_ar', 'description_en', 'description_ar', 'consent_basis', 'is_active', 'sort_order'];

    protected $casts = ['is_active' => 'boolean', 'sort_order' => 'integer'];

    public function name(?string $locale = null): string
    {
        return ($locale ?? app()->getLocale()) === 'ar' ? $this->name_ar : $this->name_en;
    }

    public function description(?string $locale = null): ?string
    {
        return ($locale ?? app()->getLocale()) === 'ar' ? $this->description_ar : $this->description_en;
    }
}
