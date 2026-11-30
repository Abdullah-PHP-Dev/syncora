<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The Publishing API (MCP) becomes the plan module "publishing_api" - Pro and
 * above, as Pro's plan text sells it (decided by the product owner 2026-11-30).
 *
 * Rule, not slugs: a plan gets it when its own text promises it ("Publishing
 * API", "MCP") or when it says "Everything in <plan>" of a plan that has it
 * (Business: "Everything in Pro, plus"). Every other plan has it disabled.
 * Only plans without a setting yet are touched, so an admin's later choice is
 * never overwritten; changes are recorded in package_changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('bundles') || ! Schema::hasColumn('bundles', 'access_settings')) {
            return;
        }
        $bundles = DB::table('bundles')->orderBy('sort_order')->orderBy('id')->get()->keyBy('id');
        $text = fn ($b) => strtolower(implode(' ', array_merge(
            (array) data_get(json_decode((string) $b->meta, true), 'display_features_en', []),
            [(string) data_get(json_decode((string) $b->meta, true), 'description_en', '')]
        )));

        $includes = [];
        foreach ($bundles as $id => $b) {
            $includes[$id] = str_contains($text($b), 'publishing api') || preg_match('/\bmcp\b/', $text($b)) === 1;
        }
        // "Everything in Pro, plus" inherits, however long the chain.
        do {
            $changed = false;
            foreach ($bundles as $id => $b) {
                if ($includes[$id] || ! preg_match('/everything in ([\p{L}\p{N} ]+?)[,:.]/u', $text($b), $m)) {
                    continue;
                }
                $parent = $bundles->first(fn ($p) => strtolower(trim((string) $p->name_en)) === trim($m[1]));
                if ($parent && $includes[$parent->id]) {
                    $includes[$id] = $changed = true;
                }
            }
        } while ($changed);

        foreach ($bundles as $id => $b) {
            $access = json_decode((string) $b->access_settings, true) ?: [];
            if (isset($access['publishing_api'])) {
                continue;
            }
            $before = $access;
            $access['publishing_api'] = $includes[$id] ? ['mode' => 'included', 'tier' => 'standard'] : ['mode' => 'disabled', 'tier' => 'none'];
            DB::table('bundles')->where('id', $id)->update(['access_settings' => json_encode($access), 'version' => (int) $b->version + 1, 'updated_at' => now()]);
            if (Schema::hasTable('package_changes')) {
                DB::table('package_changes')->insert([
                    'entity_type' => 'bundle', 'entity_id' => $id, 'actor_id' => null,
                    'before' => json_encode(['access_settings' => $before, 'reason' => 'Publishing API (MCP) for Pro and above (2026-11-30)']),
                    'after' => json_encode(['access_settings' => $access]), 'created_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        // Plan data: package_changes keeps every before/after.
    }
};
