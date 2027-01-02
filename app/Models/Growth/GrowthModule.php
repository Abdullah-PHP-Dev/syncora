<?php

namespace App\Models\Growth;

use Illuminate\Database\Eloquent\Model;

class GrowthModule extends Model
{
    protected $table = 'growth_analysis_modules';

    protected $fillable = ['growth_analysis_id', 'module', 'status', 'reason', 'attempts', 'cache_hit', 'result', 'started_at', 'finished_at', 'duration_ms'];

    protected $casts = ['result' => 'array', 'cache_hit' => 'boolean', 'started_at' => 'datetime', 'finished_at' => 'datetime'];

    public function done(): bool
    {
        return ! in_array($this->status, ['pending', 'processing'], true);
    }
}
