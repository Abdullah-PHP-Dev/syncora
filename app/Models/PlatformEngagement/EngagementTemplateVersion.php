<?php

namespace App\Models\PlatformEngagement;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class EngagementTemplateVersion extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['engagement_template_content_id', 'version', 'action', 'content', 'created_by'];

    protected $casts = ['content' => 'array', 'version' => 'integer'];

    public function author()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
