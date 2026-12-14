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

    /** Still moving on its own: the campaign page keeps itself up to date while this is true. */
    public static function isLive(self $campaign): bool
    {
        return in_array($campaign->status, ['scheduled', 'processing', 'sending'], true);
    }

    /** Changes whenever the campaign's status or any recipient's status changes. */
    public static function fingerprint(self $campaign): string
    {
        $counts = OutreachDelivery::where('outreach_campaign_id', $campaign->id)->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');

        return $campaign->status.'|'.$counts->sortKeys()->map(fn ($n, $k) => $k.':'.$n)->implode(',');
    }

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
