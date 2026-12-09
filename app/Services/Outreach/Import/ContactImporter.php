<?php

namespace App\Services\Outreach\Import;

use App\Jobs\Outreach\AnalyzeContactImport;
use App\Jobs\Outreach\ProcessContactImport;
use App\Models\Outreach\ExternalContactImport;
use App\Models\Outreach\ExternalContactList;
use App\Models\User;
use App\Services\Outreach\OutreachAudit;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Upload → analyze (stage every row, validate, flag duplicates) → preview → confirm → process
 * in chunks. Every step is safe to repeat:
 *  - analysis re-stages from scratch (a new mapping simply re-runs it);
 *  - processing claims the import, then walks the staged rows by id from a saved cursor and
 *    marks each row done, so a killed worker resumes where it stopped and a contact is never
 *    created twice (external_contacts.email is unique; inserts ignore duplicates).
 */
class ContactImporter
{
    private const STAGE_BATCH = 1000;

    public function __construct(private SpreadsheetReader $reader, private ContactNormalizer $normalizer, private OutreachAudit $audit) {}

    // ── 1. Upload ────────────────────────────────────────────────────────────

    public function upload(UploadedFile $file, User $by): ExternalContactImport
    {
        $type = strtolower($file->getClientOriginalExtension()) === 'xlsx' ? 'xlsx' : 'csv';
        $path = $file->storeAs('outreach-imports', Str::uuid().'.'.$type, config('outreach.import.disk'));
        $import = ExternalContactImport::create([
            'file_name' => mb_substr(basename($file->getClientOriginalName()), 0, 255), 'file_path' => $path, 'file_type' => $type,
            'file_size' => (int) $file->getSize(), 'status' => 'analyzing', 'created_by' => $by->id,
        ]);
        $this->audit->log($by, $import, 'import_uploaded', ['file' => $import->file_name, 'size' => $import->file_size]);
        if (self::queued()) {
            AnalyzeContactImport::dispatch($import->id)->onQueue(config('outreach.queue'));
        }

        return $import;
    }

    /** Re-run the analysis with columns the administrator mapped by hand. */
    public function remap(ExternalContactImport $import, array $mapping, User $by): void
    {
        abort_unless($import->status === 'previewed' || ($import->status === 'failed' && $import->headers), 422);
        $clean = [];
        foreach (ExternalContactImport::FIELDS as $field) {
            $index = $mapping[$field] ?? '';
            if ($index !== '' && $index !== null && ctype_digit((string) $index) && isset($import->headers[(int) $index])) {
                $clean[$field] = (int) $index;
            }
        }
        if (! isset($clean['email'])) {
            throw ValidationException::withMessages(['mapping' => __('outreach.imports.errors.missing_email_column')]);
        }
        if (count($clean) !== count(array_unique($clean))) {
            throw ValidationException::withMessages(['mapping' => __('outreach.imports.errors.column_twice')]);
        }
        // keep_mapping tells the analysis to use this mapping rather than detect one again.
        $import->forceFill(['mapping' => $clean, 'status' => 'analyzing', 'error' => null, 'heartbeat_at' => null,
            'options' => ['keep_mapping' => true]])->save();
        $this->audit->log($by, $import, 'import_remapped', ['mapping' => $clean]);
        if (self::queued()) {
            AnalyzeContactImport::dispatch($import->id, true)->onQueue(config('outreach.queue'));
        }
    }

    // ── 2. Analysis (job) ────────────────────────────────────────────────────

    public function analyze(int $importId, bool $keepMapping = false): void
    {
        // Claim: one analysis at a time per import (a stale claim is taken over).
        $claimed = ExternalContactImport::whereKey($importId)->where('status', 'analyzing')
            ->where(fn ($q) => $q->whereNull('heartbeat_at')->orWhere('heartbeat_at', '<', now()->subMinutes(30)))
            ->update(['heartbeat_at' => now(), 'updated_at' => now()]);
        $import = $claimed ? ExternalContactImport::find($importId) : null;
        if (! $import) {
            return;
        }
        $keepMapping = $keepMapping || ! empty($import->options['keep_mapping']);
        try {
            $this->stage($import, $keepMapping);
        } catch (\Throwable $e) {
            report($e);
            $key = $e instanceof \RuntimeException && in_array($e->getMessage(), ['unreadable', 'not_xlsx', 'missing_email_column', 'empty_file', 'too_many_rows'], true)
                ? $e->getMessage() : 'unreadable';
            $import->forceFill(['status' => 'failed', 'error' => $key, 'finished_at' => now()])->save();
        }
    }

    private function stage(ExternalContactImport $import, bool $keepMapping): void
    {
        $path = Storage::disk(config('outreach.import.disk'))->path($import->file_path);
        DB::table('external_contact_import_rows')->where('external_contact_import_id', $import->id)->delete();

        $rows = $this->reader->rows($path, $import->file_type);
        if (! $rows->valid()) {
            throw new \RuntimeException('empty_file');
        }
        $headers = array_map(fn ($h) => mb_substr(trim((string) $h), 0, 100), $rows->current());
        $mapping = $keepMapping && $import->mapping ? $import->mapping : $this->normalizer->mapHeaders($headers);
        $import->forceFill(['headers' => $headers, 'mapping' => $mapping])->save();
        if (! isset($mapping['email'])) {
            throw new \RuntimeException('missing_email_column');
        }
        $rows->next();

        $max = (int) config('outreach.import.max_rows');
        $seen = [];
        $batch = [];
        $total = 0;
        for (; $rows->valid(); $rows->next()) {
            if (++$total > $max) {
                throw new \RuntimeException('too_many_rows');
            }
            $row = $this->normalizer->row($rows->current(), $mapping);
            if ($row['status'] === 'valid') {
                // Duplicate within the file: the first occurrence wins.
                if (isset($seen[$row['email']])) {
                    $row['status'] = 'duplicate';
                    $row['error'] = 'duplicate_in_file';
                } else {
                    $seen[$row['email']] = true;
                }
            }
            $batch[] = $row + ['external_contact_import_id' => $import->id, 'row_number' => $rows->key()];
            if (count($batch) >= self::STAGE_BATCH) {
                $this->flagAndInsert($batch);
                $batch = [];
            }
        }
        if ($batch) {
            $this->flagAndInsert($batch);
        }
        unset($seen);
        if ($total === 0) {
            throw new \RuntimeException('empty_file');
        }

        $counts = DB::table('external_contact_import_rows')->where('external_contact_import_id', $import->id)
            ->selectRaw('status, COUNT(*) as n')->groupBy('status')->pluck('n', 'status');
        $import->forceFill([
            'status' => 'previewed', 'total_rows' => $total, 'analyzed_at' => now(), 'error' => null,
            'valid_rows' => (int) ($counts['valid'] ?? 0), 'invalid_rows' => (int) ($counts['invalid'] ?? 0),
            'duplicate_rows' => (int) ($counts['duplicate'] ?? 0), 'existing_rows' => (int) ($counts['existing'] ?? 0),
            'suppressed_rows' => (int) ($counts['suppressed'] ?? 0), 'registered_rows' => (int) ($counts['registered'] ?? 0),
            'imported_rows' => 0, 'updated_rows' => 0, 'skipped_rows' => 0, 'cursor' => 0, 'options' => null, 'heartbeat_at' => null,
        ])->save();
    }

    /** Marks rows whose address already exists (contact), is suppressed, or belongs to a registered user; then stores the batch. */
    private function flagAndInsert(array $batch): void
    {
        $emails = array_values(array_filter(array_map(fn ($r) => $r['status'] === 'valid' ? $r['email'] : null, $batch)));
        if ($emails) {
            $existing = array_flip(DB::table('external_contacts')->whereIn('email', $emails)->pluck('email')->all());
            $suppressed = array_flip(array_merge(
                DB::table('outreach_suppressions')->whereIn('email', $emails)->pluck('email')->all(),
                DB::table('email_suppressions')->whereIn('email', $emails)->pluck('email')->all(),
            ));
            $registered = array_flip(array_map('mb_strtolower', DB::table('users')->whereIn('email', $emails)->pluck('email')->all()));
            foreach ($batch as &$row) {
                if ($row['status'] !== 'valid') {
                    continue;
                }
                [$row['status'], $row['error']] = match (true) {
                    isset($suppressed[$row['email']]) => ['suppressed', 'suppressed'],
                    isset($registered[$row['email']]) => ['registered', 'registered_user'],
                    isset($existing[$row['email']]) => ['existing', null],
                    default => ['valid', null],
                };
            }
            unset($row);
        }
        DB::table('external_contact_import_rows')->insert($batch);
    }

    // ── 3. Confirmation ──────────────────────────────────────────────────────

    /** @param array{list_id?: ?int, new_list?: ?string, legal_basis: string, consent_source: string, consent_at?: ?string, existing: string} $options */
    public function confirm(ExternalContactImport $import, array $options, User $by): void
    {
        $listId = $options['list_id'] ?? null;
        if (! $listId && ! empty($options['new_list'])) {
            $listId = ExternalContactList::create(['name' => mb_substr($options['new_list'], 0, 150), 'created_by' => $by->id])->id;
        }
        // Compare-and-set: a double-click confirms once.
        $moved = ExternalContactImport::whereKey($import->id)->where('status', 'previewed')->update([
            'status' => 'queued', 'external_contact_list_id' => $listId, 'confirmed_at' => now(), 'heartbeat_at' => now(), 'updated_at' => now(),
            'options' => json_encode([
                'legal_basis' => $options['legal_basis'], 'consent_source' => $options['consent_source'],
                'consent_at' => $options['consent_at'] ?? null, 'existing' => $options['existing'], 'confirmed_by' => $by->id,
            ]),
        ]);
        abort_unless($moved, 422, __('outreach.imports.errors.not_previewed'));
        $this->audit->log($by, $import, 'import_confirmed', ['list' => $listId, 'legal_basis' => $options['legal_basis'], 'consent_source' => $options['consent_source']]);
        if (self::queued()) {
            ProcessContactImport::dispatch($import->id)->onQueue(config('outreach.queue'));
        }
    }

    public function cancel(ExternalContactImport $import, User $by): void
    {
        abort_unless(in_array($import->status, ['previewed', 'failed', 'analyzing'], true), 422);
        $import->forceFill(['status' => 'cancelled', 'finished_at' => now()])->save();
        DB::table('external_contact_import_rows')->where('external_contact_import_id', $import->id)->delete();
        $this->deleteFile($import);
        $this->audit->log($by, $import, 'import_cancelled');
    }

    // ── 4. Processing (job, chunked and resumable) ───────────────────────────

    /** @return bool true when more rows remain (the caller dispatches the next job / the next cron run continues) */
    public function process(int $importId, ?float $deadline = null): bool
    {
        // Claim: queued → processing, or take over a processing import whose worker went quiet.
        $claimed = ExternalContactImport::whereKey($importId)->where(fn ($q) => $q->where('status', 'queued')
            ->orWhere(fn ($q) => $q->where('status', 'processing')->where('heartbeat_at', '<', now()->subMinutes((int) config('outreach.import.stale_minutes')))))
            ->update(['status' => 'processing', 'heartbeat_at' => now(), 'updated_at' => now()]);
        if (! $claimed) {
            return false;
        }
        $import = ExternalContactImport::findOrFail($importId);
        $options = (array) $import->options;
        $deadline ??= microtime(true) + (int) config('outreach.import.job_budget_seconds');
        $chunk = (int) config('outreach.import.chunk');

        try {
            while (true) {
                $rows = DB::table('external_contact_import_rows')->where('external_contact_import_id', $import->id)
                    ->where('id', '>', $import->cursor)->whereIn('status', ['valid', 'existing'])->orderBy('id')->limit($chunk)->get();
                if ($rows->isEmpty()) {
                    $this->complete($import);

                    return false;
                }
                $this->processChunk($import, $rows, $options);
                if (microtime(true) > $deadline) {
                    // Hand over to a fresh job (keeps each job short; the claim is released for it).
                    $import->forceFill(['status' => 'queued', 'heartbeat_at' => now()])->save();

                    return true;
                }
            }
        } catch (\Throwable $e) {
            // Leave it resumable: the scheduler (or "Resume") continues from the cursor.
            $import->forceFill(['status' => 'queued', 'error' => mb_substr($e->getMessage(), 0, 500), 'heartbeat_at' => now()])->save();
            throw $e;
        }
    }

    private function processChunk(ExternalContactImport $import, $rows, array $options): void
    {
        DB::transaction(function () use ($import, $rows, $options) {
            $now = now();
            $base = [
                'status' => 'active', 'legal_basis' => $options['legal_basis'] ?? 'unknown', 'consent_source' => $options['consent_source'] ?? null,
                'consent_at' => $options['consent_at'] ?? null, 'source' => 'import', 'external_contact_import_id' => $import->id,
                'last_import_id' => $import->id, 'created_by' => $options['confirmed_by'] ?? $import->created_by, 'created_at' => $now, 'updated_at' => $now,
            ];
            $new = $rows->where('status', 'valid');
            $inserted = $new->isEmpty() ? 0 : DB::table('external_contacts')->insertOrIgnore($new->map(fn ($r) => $base + [
                'email' => $r->email, 'name' => $r->name, 'website' => $r->website, 'phone' => $r->phone, 'location' => $r->location,
            ])->values()->all());

            // Existing contacts: only empty fields are filled ("fill_empty"); consent and status never change on import.
            $updated = 0;
            $existing = $rows->where('status', 'existing');
            // A "valid" row that lost an insert race to another import is treated as existing too.
            $raced = $new->count() - $inserted;
            if (($options['existing'] ?? 'skip') === 'fill_empty') {
                $contacts = DB::table('external_contacts')->whereIn('email', $existing->pluck('email'))->get()->keyBy('email');
                foreach ($existing as $row) {
                    $contact = $contacts[$row->email] ?? null;
                    $fill = $contact ? array_filter(['name' => $row->name, 'website' => $row->website, 'phone' => $row->phone, 'location' => $row->location],
                        fn ($v, $k) => $v !== null && ($contact->{$k} === null || $contact->{$k} === ''), ARRAY_FILTER_USE_BOTH) : [];
                    if ($fill) {
                        DB::table('external_contacts')->where('id', $contact->id)->update($fill + ['last_import_id' => $import->id, 'updated_at' => $now]);
                        $updated++;
                    }
                }
            }

            if ($import->external_contact_list_id) {
                $ids = DB::table('external_contacts')->whereIn('email', $rows->pluck('email'))->pluck('id');
                DB::table('external_contact_list_members')->insertOrIgnore($ids->map(fn ($id) => [
                    'external_contact_list_id' => $import->external_contact_list_id, 'external_contact_id' => $id, 'created_at' => $now,
                ])->all());
            }

            DB::table('external_contact_import_rows')->whereIn('id', $new->pluck('id'))->update(['status' => 'imported']);
            DB::table('external_contact_import_rows')->whereIn('id', $existing->pluck('id'))->update(['status' => ($options['existing'] ?? 'skip') === 'fill_empty' ? 'updated' : 'skipped']);
            $skipped = $existing->count() - $updated + $raced;
            ExternalContactImport::whereKey($import->id)->update([
                'cursor' => $rows->max('id'), 'heartbeat_at' => $now, 'updated_at' => $now,
                'imported_rows' => DB::raw('imported_rows + '.(int) $inserted),
                'updated_rows' => DB::raw('updated_rows + '.(int) $updated),
                'skipped_rows' => DB::raw('skipped_rows + '.(int) $skipped),
            ]);
        });
        $import->refresh();
    }

    private function complete(ExternalContactImport $import): void
    {
        $import->forceFill(['status' => 'completed', 'finished_at' => now(), 'heartbeat_at' => now(), 'error' => null,
            'skipped_rows' => $import->skipped_rows + $import->preSkipped()])->save();
        $this->deleteFile($import); // the staged rows keep what the error report needs
        $this->audit->log(null, $import, 'import_completed', ['imported' => $import->imported_rows, 'updated' => $import->updated_rows, 'skipped' => $import->skipped_rows]);
    }

    public static function queued(): bool
    {
        return config('outreach.processing') === 'queue';
    }

    /**
     * Cron mode: analyze uploaded files, then import confirmed ones, until the deadline. Anything not
     * finished is continued by the next run (imports resume from their saved cursor).
     *
     * @return array{analyzed: int, processed: int}
     */
    public function runPending(float $deadline): array
    {
        $done = ['analyzed' => 0, 'processed' => 0];
        foreach (ExternalContactImport::where('status', 'analyzing')->orderBy('id')->limit(20)->pluck('id') as $id) {
            if (microtime(true) >= $deadline) {
                return $done;
            }
            $this->analyze($id);
            $done['analyzed']++;
        }
        foreach (ExternalContactImport::whereIn('status', ['queued', 'processing'])->orderBy('id')->limit(20)->pluck('id') as $id) {
            if (microtime(true) >= $deadline) {
                break;
            }
            // A "processing" import is only taken over once its claim is stale (process() checks).
            ExternalContactImport::whereKey($id)->where('status', 'queued')->update(['heartbeat_at' => null]);
            $this->process($id, $deadline);
            $done['processed']++;
        }

        return $done;
    }

    /** Queue mode: imports whose worker died (or that were handed over) are continued by the scheduler. */
    public function resumeStale(): int
    {
        if (! self::queued()) {
            return 0;
        }
        $ids = ExternalContactImport::whereIn('status', ['queued', 'processing'])
            ->where('heartbeat_at', '<', now()->subMinutes((int) config('outreach.import.stale_minutes')))->limit(20)->pluck('id');
        foreach ($ids as $id) {
            ProcessContactImport::dispatch($id)->onQueue(config('outreach.queue'));
        }

        return $ids->count();
    }

    private function deleteFile(ExternalContactImport $import): void
    {
        if ($import->file_path) {
            rescue(fn () => Storage::disk(config('outreach.import.disk'))->delete($import->file_path), null, false);
            $import->forceFill(['file_path' => null])->save();
        }
    }

    // ── Preview & report ─────────────────────────────────────────────────────

    public function sample(ExternalContactImport $import, ?string $status, int $limit = 50)
    {
        return DB::table('external_contact_import_rows')->where('external_contact_import_id', $import->id)
            ->when($status, fn ($q, $s) => $q->where('status', $s))->orderBy('id')->limit($limit)->get();
    }

    /** CSV of every row that was not imported, with the reason (streamed). */
    public function errorReport(ExternalContactImport $import)
    {
        $name = 'import-'.$import->id.'-report.csv';

        return response()->streamDownload(function () use ($import) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // Excel opens UTF-8 (Arabic) correctly with a BOM
            fputcsv($out, ['row', 'email', 'name', 'website', 'phone', 'location', 'status', 'reason'], ',', '"', '');
            DB::table('external_contact_import_rows')->where('external_contact_import_id', $import->id)
                ->whereIn('status', ['invalid', 'duplicate', 'suppressed', 'registered', 'skipped', 'existing'])
                ->orderBy('id')->chunk(2000, function ($rows) use ($out) {
                    foreach ($rows as $r) {
                        fputcsv($out, array_map([self::class, 'csvSafe'], [$r->row_number, $r->email ?? $r->raw_email, $r->name, $r->website, $r->phone, $r->location, $r->status,
                            $r->error ? __('outreach.imports.reasons.'.$r->error) : __('outreach.imports.reasons.'.$r->status)]), ',', '"', '');
                    }
                });
            fclose($out);
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** Neutralizes spreadsheet formula injection (=, +, -, @ at the start of a cell). */
    public static function csvSafe($value): string
    {
        $value = (string) $value;

        return $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) && ! preg_match('/^[+-]?[\d\s()-]+$/', $value) ? "'".$value : $value;
    }
}
