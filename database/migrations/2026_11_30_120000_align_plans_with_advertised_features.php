<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Plan QA (2026-11-30), approved by the product owner: every plan must
 * deliver what its own text promises. Rules, not slugs - each change applies
 * only while a plan is still in the contradictory state, so a deliberate
 * admin choice made since is never overwritten, and re-running is a no-op.
 *
 * 1. A plan that includes publishing needs at least one content category:
 *    the composer and quick post both require one (Free Trial had 0, so no
 *    trial seller could create any post).
 * 2. Comments disabled while the plan's comments text says "Included" -> included.
 * 3. Media Gallery disabled while the plan allocates storage -> included.
 * 4. Email marketing "add-on" while the plan's email text says "Included" -> included
 *    (add-ons cannot be bought, so "add-on" meant "never").
 * 5. "Inbox channels" becomes an enforced capacity (InboxChannelLimits): it
 *    joins the admin catalog, and plans without a number get the one their
 *    inbox text promises ("3 channels" -> 3, "All channels" -> unlimited).
 *
 * Every changed plan is recorded in package_changes (actor: system) and its
 * version bumped, so an admin editor open on the old version can't silently
 * overwrite it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('bundles') || ! Schema::hasColumn('bundles', 'access_settings')) {
            return;
        }

        $this->addInboxChannelsToCatalog();

        foreach (DB::table('bundles')->orderBy('id')->get() as $bundle) {
            $access = json_decode((string) $bundle->access_settings, true) ?: [];
            $limits = json_decode((string) $bundle->entitlement_settings, true) ?: [];
            $before = ['access_settings' => $access, 'entitlement_settings' => $limits];
            $mode = fn (string $module) => $access[$module]['mode'] ?? 'disabled';
            $include = function (string $module) use (&$access) {
                $access[$module] = ['mode' => 'included', 'tier' => $access[$module]['tier'] ?? 'standard'];
                if ($access[$module]['tier'] === 'none') {
                    $access[$module]['tier'] = 'standard';
                }
            };

            if ($mode('publishing') === 'included' && is_numeric($limits['content_categories'] ?? null) && (int) $limits['content_categories'] === 0) {
                $limits['content_categories'] = 1;
            }
            if ($mode('comments') === 'disabled' && $this->promisesIncluded($limits['comments_replies'] ?? null)) {
                $include('comments');
            }
            if ($mode('media') === 'disabled' && is_numeric($limits['media_storage_gb'] ?? null) && (float) $limits['media_storage_gb'] > 0) {
                $include('media');
            }
            if ($mode('email_marketing') === 'addon_required' && $this->promisesIncluded($limits['email_marketing_access'] ?? null)) {
                $include('email_marketing');
            }
            if (! is_numeric($limits['inbox_channels'] ?? null) && ($channels = $this->channelsFromText($limits['messaging_inbox_access'] ?? null)) !== null) {
                $limits['inbox_channels'] = $channels;
            }

            $after = ['access_settings' => $access, 'entitlement_settings' => $limits];
            if ($after === $before) {
                continue;
            }
            DB::table('bundles')->where('id', $bundle->id)->update([
                'access_settings' => json_encode($access), 'entitlement_settings' => json_encode($limits),
                'version' => (int) $bundle->version + 1, 'updated_at' => now(),
            ]);
            if (Schema::hasTable('package_changes')) {
                DB::table('package_changes')->insert([
                    'entity_type' => 'bundle', 'entity_id' => $bundle->id, 'actor_id' => null,
                    'before' => json_encode($before + ['reason' => 'Plan QA 2026-11-30: align with advertised features']),
                    'after' => json_encode($after), 'created_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        // Plan data: package_changes holds every before/after to restore by hand.
    }

    /** "Included, with sentiment", "Included, with segments" - not "No", "Add-on", "Not available". */
    private function promisesIncluded(mixed $text): bool
    {
        return is_string($text) && str_starts_with(strtolower(trim($text)), 'included');
    }

    /** "3 channels" -> 3, "All channels, incl. WhatsApp" -> -1, anything else -> null (left unset). */
    private function channelsFromText(mixed $text): ?int
    {
        if (! is_string($text) || trim($text) === '') {
            return null;
        }
        if (preg_match('/^\s*(\d+)\s+channels?\b/i', $text, $m)) {
            return (int) $m[1];
        }

        return preg_match('/^\s*(all|full)\b/i', $text) ? -1 : null;
    }

    private function addInboxChannelsToCatalog(): void
    {
        if (! Schema::hasTable('package_features') || DB::table('package_features')->where('key', 'inbox_channels')->exists()) {
            return;
        }
        DB::table('package_features')->insert([
            'key' => 'inbox_channels', 'name_en' => 'Inbox channels', 'name_ar' => 'قنوات صندوق الوارد',
            'description' => 'Conversation channels connected to the Unified inbox (Messenger, Instagram, WhatsApp, Telegram...), across all workspaces. -1 = unlimited. Existing channels are kept on downgrade.',
            'type' => 'capacity', 'is_active' => true, 'version' => 1,
            'sort_order' => (int) DB::table('package_features')->max('sort_order') + 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
};
