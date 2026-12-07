<?php

namespace App\Services\Tokens\Refreshers;

use App\Services\Tokens\RefreshResult;
use App\Services\Tokens\TokenRefresher;
use App\Services\Tokens\TokenSet;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;

/**
 * Shared response handling. The important distinction is who has to act:
 *
 *  - the provider rejected the grant (invalid_grant, expired / spent
 *    refresh token, OAuth error 190) -> REAUTH_REQUIRED: the customer signs
 *    in again;
 *  - the customer removed access -> REVOKED;
 *  - everything else (5xx, 429, timeouts, OUR app's client id / secret
 *    rejected) -> FAILED: retried later and never blamed on the customer.
 *    A wrong client secret must not flip every connection to "reconnect".
 */
abstract class AbstractRefresher implements TokenRefresher
{
    protected const TIMEOUT = 20;

    /** OAuth error codes that mean "this grant is dead". */
    private const DEAD_GRANT = ['invalid_grant', 'invalid_token', 'expired_token', 'token_expired', 'invalid_refresh_token'];

    /** OAuth error codes that mean our app's configuration is wrong. */
    private const APP_CONFIG = ['invalid_client', 'unauthorized_client', 'unsupported_grant_type', 'invalid_scope'];

    /** Run the token request; connection failures become FAILED. */
    protected function call(callable $request): Response|RefreshResult
    {
        try {
            return $request();
        } catch (ConnectionException $e) {
            return RefreshResult::failed('Provider unreachable');
        }
    }

    /** Standard OAuth 2.0 token response (RFC 6749 §5.1 / §5.2). */
    protected function fromOAuthResponse(Response $response, string $refreshExpiryField = 'refresh_token_expires_in'): RefreshResult
    {
        $body = $response->json() ?? [];

        if ($response->successful() && ! empty($body['access_token'])) {
            return RefreshResult::refreshed(new TokenSet(
                (string) $body['access_token'],
                ! empty($body['refresh_token']) ? (string) $body['refresh_token'] : null,
                $this->expiry($body['expires_in'] ?? null),
                $this->expiry($body[$refreshExpiryField] ?? null),
            ));
        }

        return $this->classifyOAuthError($response, $body);
    }

    protected function classifyOAuthError(Response $response, array $body): RefreshResult
    {
        $status = $response->status();
        $code = is_string($body['error'] ?? null) ? strtolower($body['error']) : null;
        $reason = $this->reason($code, $body['error_description'] ?? $body['message'] ?? null, $status);

        if ($status === 429 || $status >= 500) {
            return RefreshResult::failed($reason, $status);
        }

        if ($code !== null && in_array($code, self::APP_CONFIG, true)) {
            return RefreshResult::failed('App configuration rejected by provider: '.$reason, $status);
        }

        if ($code === 'access_denied') {
            return RefreshResult::revoked($reason, $status);
        }

        if (($code !== null && in_array($code, self::DEAD_GRANT, true)) || in_array($status, [400, 401], true)) {
            return RefreshResult::reauthRequired($reason, $status);
        }

        return RefreshResult::failed($reason, $status);
    }

    /** Meta-family errors (Graph, Instagram, Threads): {error: {code, error_subcode, message}}. */
    protected function classifyGraphError(Response $response): RefreshResult
    {
        $status = $response->status();
        $error = (array) ($response->json('error') ?? []);
        $code = (int) ($error['code'] ?? 0);
        $sub = (int) ($error['error_subcode'] ?? 0);
        $reason = $this->reason($code ? 'code '.$code.($sub ? '/'.$sub : '') : null, $error['message'] ?? null, $status);

        if ($status === 429 || $status >= 500 || in_array($code, [1, 2, 4, 17, 32, 341, 613], true)) {
            return RefreshResult::failed($reason, $status); // transient / rate limit
        }
        if ($code === 190) {
            // 458: app removed by the user; others: expired, password change, session invalidated.
            return $sub === 458 ? RefreshResult::revoked($reason, $status) : RefreshResult::reauthRequired($reason, $status);
        }
        if ($code === 10 || ($code >= 200 && $code < 300)) {
            return RefreshResult::revoked($reason, $status); // permission removed
        }

        return RefreshResult::failed($reason, $status);
    }

    /** Only what the provider returned: no expires_in -> unknown (null), never a default. */
    protected function expiry(mixed $seconds): ?Carbon
    {
        $seconds = is_numeric($seconds) ? (int) $seconds : 0;

        return $seconds > 0 ? now()->addSeconds($seconds) : null;
    }

    /** A short, log-safe reason: provider code + description, long token-like strings masked. */
    protected function reason(?string $code, mixed $description, int $status): string
    {
        $text = trim(($code ? $code.': ' : '').(is_string($description) ? $description : ''));
        $text = $text !== '' ? $text : 'HTTP '.$status;

        return self::sanitize($text);
    }

    public static function sanitize(string $text): string
    {
        $text = preg_replace('/[A-Za-z0-9_\-\.~\+\/=|]{32,}/', '[redacted]', $text) ?? '';

        return mb_substr($text, 0, 200);
    }
}
