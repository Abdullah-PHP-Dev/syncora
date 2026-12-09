<?php

namespace App\Models\Outreach;

use Illuminate\Database\Eloquent\Model;

/**
 * One campaign email to one contact. "sent" = accepted by the mail server; delivered/opened/
 * clicked/bounced/complained _at come only from verified provider events (first occurrence).
 */
class OutreachDelivery extends Model
{
    public const QUEUED = 'queued';

    public const SENDING = 'sending';

    public const SENT = 'sent';

    public const FAILED = 'failed';

    public const SKIPPED = 'skipped';

    protected $fillable = ['outreach_campaign_id', 'external_contact_id', 'email', 'status', 'reason', 'scheduled_for', 'dispatched_at', 'attempts',
        'provider_message_id', 'error', 'sent_at', 'failed_at', 'delivered_at', 'opened_at', 'clicked_at', 'bounced_at', 'complained_at', 'unsubscribed_at'];

    protected $casts = ['scheduled_for' => 'datetime', 'dispatched_at' => 'datetime', 'sent_at' => 'datetime', 'failed_at' => 'datetime', 'attempts' => 'integer',
        'delivered_at' => 'datetime', 'opened_at' => 'datetime', 'clicked_at' => 'datetime', 'bounced_at' => 'datetime', 'complained_at' => 'datetime', 'unsubscribed_at' => 'datetime'];

    public function campaign()
    {
        return $this->belongsTo(OutreachCampaign::class, 'outreach_campaign_id');
    }

    public function contact()
    {
        return $this->belongsTo(ExternalContact::class, 'external_contact_id');
    }
}
