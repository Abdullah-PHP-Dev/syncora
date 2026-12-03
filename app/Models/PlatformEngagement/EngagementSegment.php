<?php

namespace App\Models\PlatformEngagement;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/** A saved audience: whitelisted rules only (App\Services\PlatformEngagement\SegmentRules), never SQL. */
class EngagementSegment extends Model
{
    protected $fillable = ['name', 'description', 'rules', 'created_by', 'updated_by'];

    protected $casts = ['rules' => 'array'];

    public function editor()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
