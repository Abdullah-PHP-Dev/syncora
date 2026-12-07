<?php

namespace App\Console\Commands;

use App\Jobs\Connections\RefreshSocialAccountToken;
use App\Models\SocialAccount;
use App\Models\SocialConnection;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Read-only pre-/post-deployment safety report for the token lifecycle
 * (docs/token-lifecycle-audit.md, AR2/AR3). Never prints a token and never
 * writes. Exit code 1 when a blocking problem is found (undecryptable
 * credentials, cross-workspace links, diverging refresh tokens).
 */
class TokenHealthReport extends Command
{
    protected $signature = 'connections:token-health';

    protected $description = 'Report token lifecycle rollout flags, queue state and credential integrity (read-only)';

    public function handle(): int
    {
        $blocking = 0;

        $this->info('Rollout flags');
        $this->table(['setting', 'value'], [
            ['scheduled_enabled', config('token_refresh.scheduled_enabled') ? 'ON' : 'off'],
            ['max_per_run', (string) config('token_refresh.max_per_run')],
            ['providers', implode(',', (array) config('token_refresh.providers')) ?: 'all'],
            ['workspaces', implode(',', (array) config('token_refresh.workspaces')) ?: 'all'],
            ['probe_workspaces', implode(',', (array) config('token_refresh.probe_workspaces')) ?: 'none (probe disabled)'],
            ['queue connection', (string) config('queue.default')],
            ['cache store (locks)', (string) config('cache.default')],
        ]);

        $this->info('Queue');
        $class = str_replace('\\', '\\\\', RefreshSocialAccountToken::class);
        $this->table(['check', 'count'], [
            ['pending refresh jobs', Schema::hasTable('jobs') ? (string) DB::table('jobs')->where('payload', 'like', '%'.$class.'%')->count() : 'n/a (no jobs table)'],
            ['failed refresh jobs', Schema::hasTable('failed_jobs') ? (string) DB::table('failed_jobs')->where('payload', 'like', '%'.$class.'%')->count() : 'n/a'],
            ['last refresh attempt', (string) (SocialConnection::max('last_refresh_attempt_at') ?? 'never')],
            ['connections backing off', (string) SocialConnection::where('refresh_failures', '>', 0)->count()],
        ]);

        $this->info('Connections by status');
        $this->table(['status', 'count'], SocialConnection::select('status', DB::raw('count(*) as n'))->groupBy('status')->orderBy('status')
            ->get()->map(fn ($r) => [$r->status, $r->n])->all());

        // AR3: every stored credential must still decrypt with this APP_KEY.
        $this->info('Credential decryption (APP_KEY check)');
        $rows = [];
        foreach ([SocialAccount::class => ['access_token', 'refresh_token'], SocialConnection::class => ['access_token', 'refresh_token']] as $model => $columns) {
            $model::query()->select(['id', 'platform', ...$columns])->chunkById(500, function ($records) use ($columns, &$rows) {
                foreach ($records as $record) {
                    foreach ($columns as $column) {
                        $raw = $record->getRawOriginal($column);
                        if ($raw === null || $raw === '') {
                            continue;
                        }
                        $key = class_basename($record).'.'.$column.' / '.$record->platform;
                        $rows[$key] ??= [$key, 0, 0];
                        $rows[$key][1]++;
                        if ($record->{$column} === null) {
                            $rows[$key][2]++;
                        }
                    }
                }
            });
        }
        ksort($rows);
        $undecryptable = array_sum(array_column($rows, 2));
        $this->table(['credential', 'stored', 'undecryptable'], array_values($rows));
        if ($undecryptable) {
            $blocking++;
            $this->error("{$undecryptable} stored credentials do not decrypt with the current APP_KEY - do not deploy; restore the original key.");
        }

        // AR3: assets must belong to the same workspace as their consent.
        $crossTenant = DB::table('social_accounts as a')->join('social_connections as c', 'c.id', '=', 'a.social_connection_id')
            ->whereColumn('a.user_id', '!=', 'c.user_id')->count();
        $this->line("Assets linked to another workspace's connection: {$crossTenant}");
        $blocking += $crossTenant ? 1 : 0;

        // AR3: assets of one consent must share one refresh token (rotation consistency).
        $diverging = 0;
        SocialAccount::whereNotNull('social_connection_id')->whereNotNull('refresh_token')
            ->select(['id', 'social_connection_id', 'refresh_token'])->get()
            ->groupBy('social_connection_id')
            ->each(function ($assets) use (&$diverging) {
                if ($assets->pluck('refresh_token')->filter()->unique()->count() > 1) {
                    $diverging++;
                }
            });
        $this->line("Connections whose assets hold different refresh tokens: {$diverging}");
        $blocking += $diverging ? 1 : 0;

        if ($blocking) {
            $this->error('Blocking problems found - see above.');

            return self::FAILURE;
        }
        $this->info('No blocking problems.');

        return self::SUCCESS;
    }
}
