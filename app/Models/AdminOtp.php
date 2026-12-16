<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A one-time code emailed to a team member to confirm one sensitive change. See AdminActionOtp. */
class AdminOtp extends Model
{
    protected $fillable = ['user_id', 'purpose', 'subject_id', 'fingerprint', 'code', 'code_hash', 'sent_to', 'attempts', 'expires_at', 'used_at', 'revoked_at', 'ip'];

    protected $hidden = ['code', 'code_hash'];

    protected $casts = ['expires_at' => 'datetime', 'used_at' => 'datetime', 'revoked_at' => 'datetime', 'attempts' => 'integer'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /** Neither used, revoked nor expired. */
    public function scopeOpen($query)
    {
        return $query->whereNull('used_at')->whereNull('revoked_at')->where('expires_at', '>', now());
    }
}
