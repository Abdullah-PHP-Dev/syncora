<?php

namespace App\Models\PlatformEngagement;

use Illuminate\Database\Eloquent\Model;

class EngagementTemplateContent extends Model
{
    protected $fillable = ['engagement_template_id', 'locale', 'content', 'draft', 'version', 'published_at', 'updated_by'];

    protected $casts = ['content' => 'array', 'draft' => 'array', 'version' => 'integer', 'published_at' => 'datetime'];

    public function template()
    {
        return $this->belongsTo(EngagementTemplate::class, 'engagement_template_id');
    }

    public function versions()
    {
        return $this->hasMany(EngagementTemplateVersion::class);
    }
}
