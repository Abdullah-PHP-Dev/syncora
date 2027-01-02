<?php

namespace App\Models\Growth;

use Illuminate\Database\Eloquent\Model;

/** One paid or metered call (AI or another provider) made for an analysis. */
class GrowthUsage extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'growth_usage';

    protected $fillable = ['growth_analysis_id', 'module', 'kind', 'provider', 'model', 'attempt', 'success', 'error', 'input_tokens', 'output_tokens', 'cost_usd', 'cost_estimated', 'duration_ms'];

    protected $casts = ['success' => 'boolean', 'cost_estimated' => 'boolean', 'cost_usd' => 'float'];
}
