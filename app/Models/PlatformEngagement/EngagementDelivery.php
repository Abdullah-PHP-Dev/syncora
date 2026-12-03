<?php

namespace App\Models\PlatformEngagement;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * One email to one person in one run. "sent" means the mail server accepted it - not that
 * it was delivered or opened (the current provider reports neither).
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
        'dispatched_at', 'attempts', 'provider_message_id', 'error', 'sent_at', 'failed_at',
    ];

    protected $casts = ['scheduled_for' => 'datetime', 'dispatched_at' => 'datetime', 'sent_at' => 'datetime', 'failed_at' => 'datetime', 'attempts' => 'integer'];

    public function execution()
    {
        return $this->belongsTo(EngagementExecution::class, 'engagement_execution_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
