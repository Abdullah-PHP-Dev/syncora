<?php

namespace App\Services\Tokens;

use App\Models\SocialAccount;
use App\Models\SocialConnection;
use Illuminate\Http\Client\Response;

/**
 * The one entry point modules use for token lifecycle
 * (docs/token-lifecycle-audit.md). Services call ensureFresh() before an
 * API call instead of refreshing on their own, so every refresh is locked,
 * saved atomically and recorded on the connection.
 *
 *   $result = app(OAuthTokenManager::class)->ensureFresh($account);
 *   if (! $result->usable()) { ...reconnect message... }
 *   $token = $account->access_token; // reloaded by ensureFresh
 */
class OAuthTokenManager
{
    public function __construct(private TokenRefreshService $service) {}

    /**
     * Refresh when the access token expires within $margin seconds. The
     * account model is reloaded, so $account->access_token is current after.
     */
    public function ensureFresh(SocialAccount $account, ?int $margin = null): RefreshResult
    {
        $result = $this->service->run($account, TokenRefreshService::MODE_DEMAND, $margin);
        $this->reload($account, $result);

        return $result;
    }

    /**
     * Refresh now, regardless of expiry - after a provider rejected the
     * token mid-flight. Pass the rejected token: if another worker already
     * replaced it, that newer token is returned instead of refreshing again.
     */
    public function forceRefresh(SocialAccount|SocialConnection $subject, ?string $rejectedToken = null): RefreshResult
    {
        $result = $this->service->run($subject, TokenRefreshService::MODE_FORCE, null, $rejectedToken);
        $this->reload($subject, $result);

        return $result;
    }

    /** Scheduler: refresh only when the provider policy says it is time. */
    public function refreshIfDue(SocialAccount|SocialConnection $subject): RefreshResult
    {
        return $this->service->run($subject, TokenRefreshService::MODE_PROACTIVE);
    }

    /**
     * Run an API call with a fresh token; when the provider answers 401
     * (expired / invalidated token), refresh once and retry the call once.
     *
     * @param  callable(string $accessToken): Response  $call
     */
    public function withFreshToken(SocialAccount $account, callable $call, ?int $margin = null): Response|RefreshResult
    {
        $result = $this->ensureFresh($account, $margin);
        if (! $result->usable()) {
            return $result;
        }

        $token = (string) $account->access_token;
        $response = $call($token);

        if ($response instanceof Response && $response->status() === 401) {
            $retry = $this->forceRefresh($account, $token);
            if (in_array($retry->status, [RefreshResult::REFRESHED, RefreshResult::NOT_NEEDED], true)
                && $account->access_token && $account->access_token !== $token) {
                return $call((string) $account->access_token);
            }
        }

        return $response;
    }

    public function refresherFor(?SocialAccount $account, ?SocialConnection $connection = null): ?TokenRefresher
    {
        $connection ??= $account?->social_connection_id ? $account->connection : null;

        return $this->service->refresherFor(TokenContext::for($account, $connection));
    }

    /** Does this platform renew its tokens without the customer? */
    public function automatic(?SocialAccount $account, ?SocialConnection $connection = null): bool
    {
        $refresher = $this->refresherFor($account, $connection);

        if (! $refresher || ! $refresher->policy()->automatic()) {
            return false;
        }

        // Refresh-token platforms need one stored (LinkedIn without programmatic refresh, X OAuth 1.0a).
        return $refresher->policy()->mode === RefreshPolicy::MODE_ACCESS_TOKEN
            || (bool) ($account?->refresh_token ?: $connection?->refresh_token);
    }

    public function busy(SocialConnection $connection): bool
    {
        return $this->service->busy($connection);
    }

    private function reload(SocialAccount|SocialConnection $subject, RefreshResult $result): void
    {
        if ($result->status === RefreshResult::REFRESHED || $result->status === RefreshResult::NOT_NEEDED) {
            $subject->refresh();
        }
    }
}
