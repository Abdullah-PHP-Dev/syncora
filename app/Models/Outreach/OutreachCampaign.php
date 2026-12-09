<?php

namespace App\Models\Outreach;

use App\Models\PlatformEngagement\EngagementTemplate;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class OutreachCampaign extends Model
{
    public const STATUSES = ['draft', 'scheduled', 'processing', 'sending', 'completed', 'paused', 'cancelled', 'failed'];

    /** Statuses whose settings may still be edited. */
    public const EDITABLE = ['draft', 'scheduled', 'paused'];

    protected $fillable = ['name', 'description', 'status', 'audience', 'engagement_template_id', 'locale', 'subject', 'preheader',
        'sender_name', 'sender_email', 'reply_to', 'timezone', 'scheduled_at', 'created_by', 'updated_by'];

    protected $casts = ['audience' => 'array', 'scheduled_at' => 'datetime', 'started_at' => 'datetime', 'completed_at' => 'datetime'];

    public function template()
    {
        return $this->belongsTo(EngagementTemplate::class, 'engagement_template_id');
    }

    public function deliveries()
    {
        return $this->hasMany(OutreachDelivery::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function isEditable(): bool
    {
        return in_array($this->status, self::EDITABLE, true);
    }
}
