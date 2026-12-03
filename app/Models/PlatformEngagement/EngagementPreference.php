<?php

namespace App\Models\PlatformEngagement;

use Illuminate\Database\Eloquent\Model;

/** A person's choice for one category, with where and when it was made (the consent record). */
class EngagementPreference extends Model
{
    protected $fillable = ['user_id', 'engagement_category_id', 'subscribed', 'source', 'changed_at'];

    protected $casts = ['subscribed' => 'boolean', 'changed_at' => 'datetime'];
}
