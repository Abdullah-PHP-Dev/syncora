<?php

namespace App\Models\PlatformEngagement;

use Illuminate\Database\Eloquent\Model;

/**
 * Something the mail provider (verified webhook) or the app reported about one delivery.
 * One row per provider event id, so webhook retries are never counted twice.
 * Opens are approximate: privacy features (e.g. Apple Mail) open emails automatically -
 * those are flagged "machine" and not counted as opens.
 */
class EngagementEvent extends Model
{
    public const UPDATED_AT = null;

    public const TYPES = ['accepted', 'delivered', 'deferred', 'bounced', 'blocked', 'dropped', 'complained', 'opened', 'clicked', 'unsubscribed'];

    protected $fillable = ['engagement_delivery_id', 'engagement_campaign_id', 'provider', 'provider_event_id', 'type', 'email', 'url', 'reason', 'machine', 'occurred_at'];

    protected $casts = ['machine' => 'boolean', 'occurred_at' => 'datetime'];

    public function delivery()
    {
        return $this->belongsTo(EngagementDelivery::class, 'engagement_delivery_id');
    }
}
