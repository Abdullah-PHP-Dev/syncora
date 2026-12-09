<?php

namespace App\Models\Outreach;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * A business contact imported from Excel/CSV (or added by hand). Never a user account and
 * never part of a workspace: it lives only in this platform-level outreach module.
 */
class ExternalContact extends Model
{
    public const STATUSES = ['active', 'unsubscribed', 'bounced', 'complained'];

    protected $fillable = ['email', 'name', 'website', 'phone', 'location', 'status', 'legal_basis', 'consent_source', 'consent_at', 'source',
        'external_contact_import_id', 'last_import_id', 'excluded_at', 'unsubscribed_at', 'last_emailed_at', 'created_by'];

    protected $casts = ['consent_at' => 'datetime', 'excluded_at' => 'datetime', 'unsubscribed_at' => 'datetime', 'last_emailed_at' => 'datetime'];

    public function lists()
    {
        return $this->belongsToMany(ExternalContactList::class, 'external_contact_list_members', 'external_contact_id', 'external_contact_list_id');
    }

    public function import()
    {
        return $this->belongsTo(ExternalContactImport::class, 'external_contact_import_id');
    }

    public function deliveries()
    {
        return $this->hasMany(OutreachDelivery::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Contacts a marketing campaign may email: active, on an eligible legal basis, not excluded,
     * not suppressed (outreach list or platform-wide bounce/complaint list) and not a registered
     * Socialeaz user (they are reached through Platform Engagement, under their own preferences).
     */
    public function scopeEligible(Builder $query): Builder
    {
        $table = $query->getModel()->getTable();

        return $query->where("$table.status", 'active')
            ->whereIn("$table.legal_basis", (array) config('outreach.eligible_bases', ['consent']))
            ->whereNull("$table.excluded_at")
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('outreach_suppressions')->whereColumn('outreach_suppressions.email', "$table.email"))
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('email_suppressions')->whereColumn('email_suppressions.email', "$table.email"))
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('users')->whereColumn('users.email', "$table.email"));
    }

    /** Why this one contact can't receive a campaign right now (null = eligible). */
    public function ineligibleReason(): ?string
    {
        return match (true) {
            $this->status !== 'active' => $this->status,
            $this->excluded_at !== null => 'excluded',
            ! in_array($this->legal_basis, (array) config('outreach.eligible_bases', ['consent']), true) => 'no_consent',
            OutreachSuppression::whereKey($this->email)->exists() => 'suppressed',
            DB::table('email_suppressions')->where('email', $this->email)->exists() => 'suppressed',
            User::where('email', $this->email)->exists() => 'registered_user',
            default => null,
        };
    }

    /** Personalization values ({{ name }}, {{ email }}…). Missing data is empty text. */
    public function variables(): array
    {
        return ['name' => (string) $this->name, 'email' => (string) $this->email, 'website' => (string) $this->website,
            'phone' => (string) $this->phone, 'location' => (string) $this->location];
    }
}
