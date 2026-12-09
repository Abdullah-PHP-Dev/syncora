<?php

namespace App\Models\Outreach;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/** One uploaded Excel/CSV file: its analysis, the administrator's confirmation and the result. */
class ExternalContactImport extends Model
{
    public const STATUSES = ['analyzing', 'previewed', 'queued', 'processing', 'completed', 'failed', 'cancelled'];

    public const FIELDS = ['email', 'name', 'website', 'phone', 'location'];

    protected $fillable = ['file_name', 'file_path', 'file_type', 'file_size', 'status', 'headers', 'mapping', 'options', 'created_by'];

    protected $casts = ['headers' => 'array', 'mapping' => 'array', 'options' => 'array', 'analyzed_at' => 'datetime', 'confirmed_at' => 'datetime',
        'heartbeat_at' => 'datetime', 'finished_at' => 'datetime'];

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function list()
    {
        return $this->belongsTo(ExternalContactList::class, 'external_contact_list_id');
    }

    public function isRunning(): bool
    {
        return in_array($this->status, ['analyzing', 'queued', 'processing'], true);
    }

    /** Share of the confirmed rows already processed (for the progress bar). */
    public function progress(): int
    {
        if ($this->status === 'completed') {
            return 100;
        }
        $todo = $this->valid_rows + $this->existing_rows;
        $done = $this->imported_rows + $this->updated_rows + $this->skipped_rows; // pre-skipped rows are added only at completion

        return $todo > 0 ? (int) min(99, floor($done * 100 / $todo)) : 0;
    }

    /** Rows skipped at analysis (never processed): invalid, duplicate, suppressed, registered. */
    public function preSkipped(): int
    {
        return $this->invalid_rows + $this->duplicate_rows + $this->suppressed_rows + $this->registered_rows;
    }
}
