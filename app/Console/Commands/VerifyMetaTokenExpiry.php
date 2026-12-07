<?php

namespace App\Console\Commands;

use App\Models\SocialAccount;
use App\Services\Tokens\MetaTokenInspector;
use Illuminate\Console\Command;

/**
 * One-off correction for Facebook Page / Instagram-via-Page rows saved before
 * D1 (docs/token-lifecycle-audit.md): they carry the user token's ~60-day
 * date although Page tokens from a long-lived sign-in do not expire. Asks
 * Meta (debug_token) for each token's real expiry. Dry run unless --apply;
 * with --apply only rows Meta reports as valid are changed - invalid tokens
 * are reported and left to connections:check-status.
 */
class VerifyMetaTokenExpiry extends Command
{
    protected $signature = 'connections:verify-meta-tokens
                            {--apply : Write the verified expiry (default is a dry run)}
                            {--workspace= : Only this users.id}
                            {--limit=200 : Maximum rows to check}';

    protected $description = 'Verify stored Facebook Page token expiries against Meta debug_token';

    public function handle(MetaTokenInspector $inspector): int
    {
        $rows = [];
        $changed = 0;

        SocialAccount::query()
            ->where(fn ($q) => $q->where(['platform' => 'facebook', 'account_type' => 'page'])
                ->orWhere(['platform' => 'instagram', 'account_type' => 'business_account']))
            ->whereNotNull('access_token')
            ->whereNotNull('expires_at') // only rows that may carry an inherited date
            ->when($this->option('workspace'), fn ($q, $w) => $q->where('user_id', (int) $w))
            ->orderBy('id')->limit((int) $this->option('limit'))
            ->get()
            ->each(function (SocialAccount $asset) use ($inspector, &$rows, &$changed) {
                if ($asset->access_token === null) {
                    $rows[] = [$asset->id, $asset->user_id, $asset->platform, (string) $asset->expires_at, 'undecryptable', 'skipped'];

                    return;
                }
                $info = $inspector->inspect($asset->access_token);
                if (! $info) {
                    $rows[] = [$asset->id, $asset->user_id, $asset->platform, (string) $asset->expires_at, 'no answer', 'kept'];

                    return;
                }
                if (! $info['valid']) {
                    $rows[] = [$asset->id, $asset->user_id, $asset->platform, (string) $asset->expires_at, 'invalid', 'kept (check-status handles)'];

                    return;
                }
                $verified = $info['never_expires'] ? null : $info['expires_at'];
                $same = $verified ? $asset->expires_at?->eq($verified) : false;
                $action = $same ? 'unchanged' : ($this->option('apply') ? 'updated' : 'would update');
                if (! $same && $this->option('apply')) {
                    $asset->forceFill(['expires_at' => $verified])->save();
                    $changed++;
                }
                $rows[] = [$asset->id, $asset->user_id, $asset->platform, (string) $asset->expires_at, $verified ? (string) $verified : 'never', $action];
            });

        if (! $rows) {
            $this->line('No Page rows with a stored expiry.');

            return self::SUCCESS;
        }
        $this->table(['asset', 'workspace', 'platform', 'stored expires_at', 'Meta says', 'action'], $rows);
        $this->line($this->option('apply') ? "Updated {$changed} rows." : 'Dry run - re-run with --apply to write.');

        return self::SUCCESS;
    }
}
