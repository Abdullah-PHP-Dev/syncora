<?php

namespace App\Models\Outreach;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/** A named group of external contacts (an import's list, or one built by the team). */
class ExternalContactList extends Model
{
    protected $fillable = ['name', 'description', 'created_by'];

    public function contacts()
    {
        return $this->belongsToMany(ExternalContact::class, 'external_contact_list_members', 'external_contact_list_id', 'external_contact_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
