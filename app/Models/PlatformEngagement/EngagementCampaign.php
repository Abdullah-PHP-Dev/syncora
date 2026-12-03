<?php

namespace App\Models\PlatformEngagement;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * Draft → Active ⇄ Paused → Completed / Archived. Only Active campaigns run.
 * schedule (ScheduleCalculator): {type: weekly|monthly|once|interval, days, day, time, at, every}
 * audience (AudienceResolver): {plan: all|free|paid|trial|plans, bundle_ids, active_within_days, inactive_for_days}
 * report_period (Reports\ReportPeriod): auto|previous_7_days|previous_month|previous_30_days
 * skip_without_data: figures (variable names) - the email is skipped when all of them are empty or 0
 * trigger (LifecycleTriggers): {type: inactive, days, window} | {type: upgrade, after_days} - once per person per episode
 * ai_recommendation: {{ recommendation }} is AI-written from the recipient's own figures (AiRecommendations)
 */
class EngagementCampaign extends Model
{
    public const STATUSES = ['draft', 'active', 'paused', 'completed', 'archived'];

    public const RECIPIENT_MODES = ['owners', 'owners_and_team'];

    public const SEND_MODES = ['campaign_time', 'recipient_local'];

    protected $fillable = [
        'name', 'description', 'engagement_category_id', 'engagement_template_id', 'status', 'recipient_mode', 'audience', 'schedule',
        'timezone', 'send_mode', 'default_locale', 'sender_name', 'sender_email', 'starts_at', 'ends_at', 'catch_up_hours', 'ignore_caps',
        'report_period', 'skip_without_data', 'trigger', 'ai_recommendation', 'next_run_at', 'last_run_at', 'created_by', 'updated_by',
    ];

    protected $casts = [
        'audience' => 'array', 'schedule' => 'array', 'starts_at' => 'datetime', 'ends_at' => 'datetime',
        'next_run_at' => 'datetime', 'last_run_at' => 'datetime', 'catch_up_hours' => 'integer', 'ignore_caps' => 'boolean',
        'skip_without_data' => 'array', 'trigger' => 'array', 'ai_recommendation' => 'boolean',
    ];

    public function category()
    {
        return $this->belongsTo(EngagementCategory::class, 'engagement_category_id');
    }

    public function template()
    {
        return $this->belongsTo(EngagementTemplate::class, 'engagement_template_id');
    }

    public function executions()
    {
        return $this->hasMany(EngagementExecution::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function isEditable(): bool
    {
        return in_array($this->status, ['draft', 'active', 'paused'], true);
    }
}
