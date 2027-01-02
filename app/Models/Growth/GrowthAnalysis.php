<?php

namespace App\Models\Growth;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** One Business Growth Intelligence analysis of a workspace account's website or profile. */
class GrowthAnalysis extends Model
{
    public const FREE_ONBOARDING = 'FREE_ONBOARDING';

    protected $fillable = ['user_id', 'mode', 'submitted_url', 'url', 'url_hash', 'source', 'platform', 'locale', 'status', 'error', 'score', 'started_at', 'finished_at'];

    protected $casts = ['score' => 'array', 'started_at' => 'datetime', 'finished_at' => 'datetime'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function modules(): HasMany
    {
        return $this->hasMany(GrowthModule::class)->orderBy('id');
    }

    public function usage(): HasMany
    {
        return $this->hasMany(GrowthUsage::class);
    }

    public function hasReport(): bool
    {
        return in_array($this->status, ['completed', 'partial'], true);
    }

    /** A module's stored result, or [] when it has none. */
    public function result(string $module): array
    {
        return $this->modules->firstWhere('module', $module)?->result ?? [];
    }
}
