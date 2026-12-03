<?php

namespace App\Models\PlatformEngagement;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/** An email design with one content row per language (engagement_template_contents). */
class EngagementTemplate extends Model
{
    protected $fillable = ['name', 'description', 'created_by', 'updated_by'];

    public function contents()
    {
        return $this->hasMany(EngagementTemplateContent::class);
    }

    public function editor()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function content(string $locale): ?EngagementTemplateContent
    {
        return $this->contents->firstWhere('locale', $locale);
    }
}
