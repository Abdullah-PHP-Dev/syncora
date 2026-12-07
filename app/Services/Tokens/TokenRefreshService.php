<?php

namespace App\Services\Tokens;

use App\Models\SocialAccount;
use App\Models\SocialConnection;
use App\Services\Tokens\Refreshers\AbstractRefresher;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Runs one refresh safely (docs/token-lifecycle-audit.md):
 *
 *  - one refresh per consent at a time (cache lock on the connection, or the
 *    asset when it has none), so rotating refresh tokens (X, TikTok,
 *    Pinterest, Snapchat) are never spent twice;
 *  - re-reads the tokens after taking the lock: when another worker
 *    refreshed meanwhile, its token is used instead of refreshing again;
 *  - saves the new tokens in one transaction to the asset, every sibling
 *    asset holding the same token, and the connection;
 *  - only a rejected grant changes the connection's status (and so notifies
 *    the customer); outages and our own config errors are retried quietly.
 *
 * Tokens and raw provider bodies are never logged.
 */
class TokenRefreshService
{
    public const MODE_DEMAND = 'demand';

    public const MODE_PROACTIVE = 'proactive';

    public const MODE_FORCE = 'force';

    /** @var TokenRefresher[]|null */
    private ?array $refreshers = null;

    public function refresherFor(TokenContext $context): ?TokenRefresher
    {
        $this->refreshers ??= array_map(fn ($class) => app($class), config('token_refresh.refreshers', []));

        foreach ($this->refreshers as $refresher) {
            if ($refresher->supports($context)) {
                return $refresher;
            }
        }

        return null;
    }

    /**
     * @param  string|null  $failedToken  (force) the access token a provider just rejected:
     *                                    if the stored one differs, it was already replaced
     */
    public function run(SocialAccount|SocialConnection $subject, string $mode, ?int $margin = null, ?string $failedToken = null): RefreshResult
    {
        [$connection, $asset] = $this->unit($subject);
        $context = TokenContext::for($asset, $connection);
        $refresher = $this->refresherFor($context);

        if (! $refresher) {
            return RefreshResult::unsupported('No refresher for this platform.', $this->current($asset, $connection));
        }

        if ($mode !== self::MODE_FORCE && ! $this->due($refresher, $asset, $connection, $mode, $margin)) {
            return RefreshResult::notNeeded($this->current($asset, $connection));
        }

        $key = $this->lockKey($asset, $connection);

        try {
            return Cache::lock($key, (int) config('token_refresh.lock_seconds', 60))
                ->block((int) config('token_refresh.lock_wait', 25), function () use ($refresher, $asset, $connection, $mode, $margin, $failedToken, $key) {
                    // Whatever we read before the lock may be stale.
                    $asset?->refresh();
                    $connection?->refresh();
                    $current = $this->current($asset, $connection);

                    if ($mode === self::MODE_FORCE && $failedToken !== null && $current->accessToken && ! hash_equals($failedToken, $current->accessToken)) {
                        return RefreshResult::notNeeded($current); // someone already replaced the rejected token
                    }
                    if ($mode !== self::MODE_FORCE && ! $this->due($refresher, $asset, $connection, $mode, $margin)) {
                        return RefreshResult::notNeeded($current); // refreshed by another worker while we waited
                    }

                    Cache::put($key.':busy', true, 60);

                    try {
                        $result = $refresher->refresh($current, TokenContext::for($asset, $connection));
                    } catch (\Throwable $e) {
                        report($e);
                        $result = RefreshResult::failed('Refresh error: '.AbstractRefresher::sanitize(class_basename($e).' '.$e->getMessage()));
                    } finally {
                        Cache::forget($key.':busy');
                    }

                    return $this->persist($result, $current, $refresher, $asset, $connection, $mode);
                });
        } catch (LockTimeoutException $e) {
            $asset?->refresh();
            $connection?->refresh();

            return $this->due($refresher, $asset, $connection, self::MODE_DEMAND, $margin)
                ? RefreshResult::failed('Another refresh of this connection is still running.')
                : RefreshResult::notNeeded($this->current($asset, $connection));
        }
    }

    /** Is a refresh in flight for this connection right now? (Hub "Refreshing" state) */
    public function busy(SocialConnection $connection): bool
    {
        return (bool) Cache::get('oauth-token:c'.$connection->id.':busy');
    }

    /** Should this consent be refreshed now? No provider call, no lock. */
    public function due(TokenRefresher $refresher, ?SocialAccount $asset, ?SocialConnection $connection, string $mode, ?int $margin = null): bool
    {
        $policy = $refresher->policy();
        $tokens = $this->current($asset, $connection);

        if ($mode === self::MODE_DEMAND) {
            if (! $policy->automatic()) {
                return false;
            }
            if (! $tokens->accessToken) {
                return (bool) $tokens->refreshToken;
            }
            $margin ??= (int) config('token_refresh.demand_margin', 300);

            return $tokens->expiresAt !== null && $tokens->expiresAt->lte(now()->addSeconds($margin));
        }

        // Proactive (scheduler)
        if (! $policy->automatic() || ($connection && in_array($connection->status, [SocialConnection::REVOKED, SocialConnection::NEEDS_REAUTH], true))) {
            return false;
        }
        if ($connection && $this->backingOff($connection)) {
            return false;
        }

        if ($policy->mode === RefreshPolicy::MODE_ACCESS_TOKEN) {
            if (! $tokens->accessToken || ! $tokens->expiresAt || $tokens->expiresAt->isPast()) {
                return false; // nothing valid to renew - the expiry check flags it
            }
            $issued = $connection?->last_refreshed_at
                ?? ($policy->assumedLifetime ? $tokens->expiresAt->copy()->subSeconds($policy->assumedLifetime) : null);
            if ($issued && $issued->gt(now()->subSeconds($policy->minTokenAge))) {
                return false; // provider refuses tokens younger than this
            }

            return $policy->refreshWithin !== null && $tokens->expiresAt->lte(now()->addSeconds($policy->refreshWithin));
        }

        if (! $tokens->refreshToken) {
            return false;
        }
        if ($policy->refreshWithin !== null && $tokens->expiresAt && $tokens->expiresAt->lte(now()->addSeconds($policy->refreshWithin))) {
            return true;
        }
        if ($policy->keepAliveAfter !== null) {
            $last = $connection?->last_refreshed_at ?? $connection?->created_at ?? $asset?->created_at;

            return $last === null || $last->lte(now()->subSeconds($policy->keepAliveAfter));
        }

        return false;
    }

    private function backingOff(SocialConnection $connection): bool
    {
        $failures = (int) $connection->refresh_failures;
        if ($failures === 0 || ! $connection->last_refresh_attempt_at) {
            return false;
        }
        $minutes = min(
            (int) config('token_refresh.backoff_base_minutes', 15) * (2 ** min($failures - 1, 10)),
            (int) config('token_refresh.backoff_max_minutes', 1440),
        );

        return $connection->last_refresh_attempt_at->gt(now()->subMinutes($minutes));
    }

    /**
     * The refresh unit: the consent (connection) and the asset whose token
     * is the live one. Assets hold the live token for most platforms;
     * connection-only consents (Google Suite) have no asset.
     *
     * @return array{0: ?SocialConnection, 1: ?SocialAccount}
     */
    private function unit(SocialAccount|SocialConnection $subject): array
    {
        if ($subject instanceof SocialAccount) {
            $connection = $subject->social_connection_id ? SocialConnection::find($subject->social_connection_id) : null;

            return [$connection, $subject];
        }

        $asset = $subject->assets()
            ->where(fn ($q) => $q->whereNotNull('refresh_token')->orWhereNotNull('access_token'))
            ->orderByDesc('updated_at')->orderByDesc('id')
            ->first();

        return [$subject, $asset];
    }

    private function current(?SocialAccount $asset, ?SocialConnection $connection): TokenSet
    {
        $useAsset = $asset && ($asset->access_token || $asset->refresh_token);

        return new TokenSet(
            $useAsset ? ($asset->access_token ?: $connection?->access_token) : $connection?->access_token,
            ($useAsset ? $asset->refresh_token : null) ?: $connection?->refresh_token,
            $useAsset && $asset->access_token ? $asset->expires_at : $connection?->expires_at,
            ($useAsset ? $asset->refresh_expires_at : null) ?? $connection?->refresh_expires_at,
        );
    }

    private function lockKey(?SocialAccount $asset, ?SocialConnection $connection): string
    {
        return $connection ? 'oauth-token:c'.$connection->id : 'oauth-token:a'.$asset?->id;
    }

    private function persist(RefreshResult $result, TokenSet $old, TokenRefresher $refresher, ?SocialAccount $asset, ?SocialConnection $connection, string $mode): RefreshResult
    {
        $log = [
            'provider' => $refresher->key(), 'mode' => $mode, 'outcome' => $result->status,
            'connection_id' => $connection?->id, 'account_id' => $asset?->id, 'error' => $result->error,
        ];

        switch ($result->status) {
            case RefreshResult::REFRESHED:
                $new = $old->merge($result->tokens);
                $this->saveTokens($new, $old, (bool) $result->tokens->refreshToken, $asset, $connection);
                Log::info('OAuth token refreshed.', $log);

                return RefreshResult::refreshed($new);

            case RefreshResult::REAUTH_REQUIRED:
            case RefreshResult::REVOKED:
                $this->markBroken($result, $asset, $connection);
                Log::warning('OAuth token refresh rejected - customer must reconnect.', $log);

                return $result;

            case RefreshResult::FAILED:
                if ($connection) {
                    $connection->forceFill([
                        'last_refresh_attempt_at' => now(),
                        'refresh_failures' => (int) $connection->refresh_failures + 1,
                        'refresh_error' => $result->error,
                    ])->save();
                }
                Log::warning('OAuth token refresh failed - will retry.', $log);

                return $result;

            default:
                return $result;
        }
    }

    private function saveTokens(TokenSet $new, TokenSet $old, bool $refreshIssued, ?SocialAccount $asset, ?SocialConnection $connection): void
    {
        DB::transaction(function () use ($new, $old, $refreshIssued, $asset, $connection) {
            foreach ($this->holders($old, $asset, $connection) as $holder) {
                // expires_at always written: a new token's unknown expiry must not keep the old date.
                $attributes = [
                    'access_token' => $new->accessToken,
                    'expires_at' => $new->expiresAt,
                    'is_token_valid' => true,
                ];
                // Only rows that carry the refresh token get the rotated one.
                if ($holder->refresh_token || ($refreshIssued && $asset && $holder->is($asset))) {
                    $attributes['refresh_token'] = $new->refreshToken;
                    $attributes['refresh_expires_at'] = $new->refreshExpiresAt;
                }
                $holder->forceFill($attributes)->save();
            }

            if ($connection) {
                $connection->forceFill([
                    'access_token' => $new->accessToken,
                    'refresh_token' => $connection->refresh_token || $refreshIssued ? $new->refreshToken : null,
                    'expires_at' => $new->expiresAt,
                    'refresh_expires_at' => $new->refreshExpiresAt,
                    'last_refreshed_at' => now(),
                    'last_refresh_attempt_at' => now(),
                    'refresh_failures' => 0,
                    'refresh_error' => null,
                ]);

                // A working grant clears an earlier failure; a revocation stays.
                if ($connection->status !== SocialConnection::REVOKED) {
                    $connection->status = $connection->timeStatus();
                    if (in_array($connection->getOriginal('status'), [SocialConnection::NEEDS_REAUTH, SocialConnection::EXPIRED, SocialConnection::ERROR], true)) {
                        $connection->last_error = null;
                    }
                }
                $connection->save();
            }
        });
    }

    /**
     * The asset plus every sibling of the same consent that holds the same
     * token (Snapchat ad accounts, LinkedIn organizations, Google channel +
     * Ads customers). Without a connection: same workspace, platform and
     * refresh token. Matched in PHP: tokens are encrypted at rest.
     *
     * @return Collection<int, SocialAccount>
     */
    private function holders(TokenSet $old, ?SocialAccount $asset, ?SocialConnection $connection): Collection
    {
        $holders = collect($asset ? [$asset] : []);

        if ($connection) {
            $candidates = SocialAccount::where('social_connection_id', $connection->id);
        } elseif ($asset && $old->refreshToken) {
            // Pre-Hub rows: same workspace and platform, same refresh token (never another workspace).
            $candidates = SocialAccount::where(['user_id' => $asset->user_id, 'platform' => $asset->platform])->whereNull('social_connection_id');
        } else {
            return $holders;
        }

        $siblings = $candidates
            ->when($asset, fn ($q) => $q->whereKeyNot($asset->id))
            ->get()
            ->filter(fn (SocialAccount $a) => ($old->refreshToken && $a->refresh_token && hash_equals($old->refreshToken, (string) $a->refresh_token))
                || ($connection && $old->accessToken && $a->access_token && ! $a->asset_token && hash_equals($old->accessToken, (string) $a->access_token)));

        return $holders->concat($siblings)->values();
    }

    private function markBroken(RefreshResult $result, ?SocialAccount $asset, ?SocialConnection $connection): void
    {
        DB::transaction(function () use ($result, $asset, $connection) {
            if ($connection) {
                $revoked = $result->status === RefreshResult::REVOKED;
                $connection->forceFill([
                    'status' => $revoked ? SocialConnection::REVOKED : SocialConnection::NEEDS_REAUTH,
                    'revoked_at' => $revoked ? now() : $connection->revoked_at,
                    'last_error' => mb_substr('Token refresh rejected: '.$result->error, 0, 250),
                    'refresh_error' => $result->error,
                    'refresh_failures' => (int) $connection->refresh_failures + 1,
                    'last_refresh_attempt_at' => now(),
                    'last_checked_at' => now(),
                ])->save();

                DB::table('social_accounts')->where('social_connection_id', $connection->id)->update(['is_token_valid' => false]);
            } elseif ($asset) {
                $asset->forceFill(['is_token_valid' => false])->save();
            }
        });
    }
}
