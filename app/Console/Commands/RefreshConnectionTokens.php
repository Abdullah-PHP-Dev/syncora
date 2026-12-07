<?php

namespace App\Console\Commands;

use App\Jobs\Connections\RefreshSocialAccountToken;
use App\Models\SocialAccount;
use App\Models\SocialConnection;
use App\Services\Tokens\OAuthTokenManager;
use App\Services\Tokens\TokenContext;
use App\Services\Tokens\TokenRefreshService;
use Illuminate\Console\Command;

/**
 * Renews tokens before they lapse (docs/token-lifecycle-audit.md). The
 * scheduler runs it every 30 minutes only when token_refresh.scheduled_enabled
 * is on. For each usable consent it asks the provider's policy whether a
 * refresh is due - no provider call, no lock - and queues
 * RefreshSocialAccountToken for the ones that are:
 *
 *  - Threads / Instagram Login: 20 days before the 60-day token lapses;
 *  - LinkedIn: 7 days before (only with a refresh token), Pinterest: 5 days;
 *  - X: 90-day keep-alive (refresh token ~6 months unused), Google: 90 days;
 *  - TikTok, Snapchat: never proactively - refreshed on demand before use.
 *
 * Rollout controls: providers / workspaces allowlists, max_per_run (most
 * urgent first) and dispatch spread. Connections waiting for the customer
 * (needs_reauth, revoked) and ones backing off after failures are skipped.
 * Assets not linked to a connection (pre-Hub rows) are covered too.
 */
class RefreshConnectionTokens extends Command
{
    protected $signature = 'connections:refresh-tokens
                            {--dry-run : List what is due without refreshing}
                            {--sync : Refresh inline instead of queueing jobs}
                            {--limit= : Override token_refresh.max_per_run}';

    protected $description = 'Refresh OAuth tokens that are due according to each provider policy';

    public function handle(TokenRefreshService $service, OAuthTokenManager $tokens): int
    {
        $providers = (array) config('token_refresh.providers', []);
        $workspaces = (array) config('token_refresh.workspaces', []);
        $due = [];

        $consider = function (string $type, $subject, ?SocialAccount $asset, ?SocialConnection $connection) use ($service, $providers, &$due) {
            $refresher = $service->refresherFor(TokenContext::for($asset, $connection));
            if (! $refresher || ($providers && ! in_array($refresher->key(), $providers, true))) {
                return;
            }
            if ($service->due($refresher, $asset, $connection, TokenRefreshService::MODE_PROACTIVE)) {
                // Urgency: the soonest known expiry first; unknown expiry (keep-alive) last.
                $expiry = $asset?->expires_at ?? $connection?->expires_at;
                $due[] = [$type, $subject, $refresher->key(), $expiry ? $expiry->getTimestamp() : PHP_INT_MAX];
            }
        };

        SocialConnection::whereIn('status', [...SocialConnection::USABLE, SocialConnection::ERROR])
            ->when($workspaces, fn ($q) => $q->whereIn('user_id', $workspaces))
            ->orderBy('id')
            ->chunkById(200, function ($connections) use ($consider) {
                foreach ($connections as $connection) {
                    $asset = $connection->assets()
                        ->where(fn ($q) => $q->whereNotNull('refresh_token')->orWhereNotNull('access_token'))
                        ->orderByDesc('updated_at')->orderByDesc('id')->first();
                    $consider('connection', $connection, $asset, $connection);
                }
            });

        SocialAccount::whereNull('social_connection_id')
            ->where(fn ($q) => $q->whereNotNull('refresh_token')->orWhereIn('platform', ['threads', 'instagram']))
            ->where('is_token_valid', true)
            ->when($workspaces, fn ($q) => $q->whereIn('user_id', $workspaces))
            ->orderBy('id')
            ->chunkById(200, function ($assets) use ($consider) {
                foreach ($assets as $asset) {
                    $consider('account', $asset, $asset, null);
                }
            });

        if (! $due) {
            $this->line('No tokens due for refresh.');

            return self::SUCCESS;
        }

        usort($due, fn ($a, $b) => $a[3] <=> $b[3]);
        $limit = max(0, (int) ($this->option('limit') ?? config('token_refresh.max_per_run', 25)));
        $total = count($due);
        $batch = array_slice($due, 0, $limit);
        $spread = max(0, (int) config('token_refresh.dispatch_spread_seconds', 300));
        $step = count($batch) > 1 ? intdiv($spread, count($batch) - 1) : 0;

        $rows = [];
        foreach ($batch as $i => [$type, $subject, $provider]) {
            $outcome = 'due';
            if ($this->option('sync') && ! $this->option('dry-run')) {
                $outcome = $tokens->refreshIfDue($subject)->status;
            } elseif (! $this->option('dry-run')) {
                $job = $type === 'connection' ? RefreshSocialAccountToken::forConnection($subject) : RefreshSocialAccountToken::forAccount($subject);
                dispatch($job->delay(now()->addSeconds($i * $step)));
                $outcome = 'queued';
            }
            $rows[] = [$type.' #'.$subject->id, $subject->user_id, $provider, $outcome];
        }

        $this->table(['subject', 'workspace', 'provider', 'outcome'], $rows);
        if ($total > count($batch)) {
            $this->line(sprintf('%d more due - left for the next run (max_per_run %d).', $total - count($batch), $limit));
        }

        return self::SUCCESS;
    }
}
