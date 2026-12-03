<?php

namespace App\Models\PlatformEngagement;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/** One run of a campaign for one period (run_key), or one manual "Run now". */
class EngagementExecution extends Model
{
    public const OPEN = ['pending', 'resolving', 'sending'];

    protected $fillable = [
        'engagement_campaign_id', 'run_key', 'trigger', 'status', 'scheduled_for', 'recipients', 'queued', 'sent', 'failed', 'skipped',
        'error', 'started_by', 'started_at', 'finished_at',
    ];

    protected $casts = ['scheduled_for' => 'datetime', 'started_at' => 'datetime', 'finished_at' => 'datetime'];

    public function campaign()
    {
        return $this->belongsTo(EngagementCampaign::class, 'engagement_campaign_id');
    }

    public function deliveries()
    {
        return $this->hasMany(EngagementDelivery::class);
    }

    public function starter()
    {
        return $this->belongsTo(User::class, 'started_by');
    }

    /** Recount from the delivery rows (the source of truth). */
    public function refreshCounts(): void
    {
        $counts = EngagementDelivery::where('engagement_execution_id', $this->id)
            ->selectRaw('status, COUNT(*) as n')->groupBy('status')->pluck('n', 'status');
        $this->forceFill([
            'recipients' => (int) $counts->sum(),
            'queued' => (int) (($counts['queued'] ?? 0) + ($counts['sending'] ?? 0)),
            'sent' => (int) ($counts['sent'] ?? 0),
            'failed' => (int) ($counts['failed'] ?? 0),
            'skipped' => (int) ($counts['skipped'] ?? 0),
        ])->save();
    }
}
