<?php

namespace App\Models\Outreach;

use Illuminate\Database\Eloquent\Model;

/**
 * Addresses outreach never emails again (unsubscribed, complaint, hard bounce, manual). Keyed by
 * email so it survives deleting the contact and blocks the address from being re-imported.
 */
class OutreachSuppression extends Model
{
    protected $primaryKey = 'email';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['email', 'reason', 'source', 'outreach_campaign_id', 'created_by'];

    public static function add(string $email, string $reason, ?string $source = null, ?int $campaignId = null, ?int $by = null): void
    {
        $email = mb_strtolower(trim($email));
        // An existing complaint/unsubscribe is never downgraded; the first reason is kept.
        static::query()->insertOrIgnore([['email' => $email, 'reason' => $reason, 'source' => $source, 'outreach_campaign_id' => $campaignId,
            'created_by' => $by, 'created_at' => now(), 'updated_at' => now()]]);
    }
}
