<?php

namespace App\Models\PlatformEngagement;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * One email to one person in one run. "sent" means the mail server accepted it - not that it
 * was delivered. delivered/opened/clicked/bounced/complained _at come only from verified
 * provider events (first occurrence); unsubscribed_at also from the email's unsubscribe link.
 */
class EngagementDelivery extends Model
{
    public const QUEUED = 'queued';

    public const SENDING = 'sending';

    public const SENT = 'sent';

    public const FAILED = 'failed';

    public const SKIPPED = 'skipped';

    protected $fillable = [
        'engagement_execution_id', 'engagement_campaign_id', 'user_id', 'email', 'locale', 'status', 'reason', 'scheduled_for',
        'dispatched_at', 'attempts', 'provider_message_id', 'error', 'sent_at', 'failed_at', 'episode',
        'delivered_at', 'opened_at', 'clicked_at', 'bounced_at', 'complained_at', 'unsubscribed_at',
    ];

    protected $casts = ['scheduled_for' => 'datetime', 'dispatched_at' => 'datetime', 'sent_at' => 'datetime', 'failed_at' => 'datetime', 'attempts' => 'integer',
        'delivered_at' => 'datetime', 'opened_at' => 'datetime', 'clicked_at' => 'datetime', 'bounced_at' => 'datetime', 'complained_at' => 'datetime', 'unsubscribed_at' => 'datetime'];

    public function execution()
    {
        return $this->belongsTo(EngagementExecution::class, 'engagement_execution_id');
    }

    public function events()
    {
        return $this->hasMany(EngagementEvent::class, 'engagement_delivery_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
