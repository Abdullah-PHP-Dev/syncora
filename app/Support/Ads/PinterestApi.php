<?php

namespace App\Support\Ads;

use App\Models\SocialAccount;
use App\Models\SocialConnection;
use App\Support\AdAccountSelection;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Pinterest API v5 client for one SocialAccount row: a posting account
 * (Pinterest profile, boards and Pins) or an ad account (Ads API).
 *
 * Tokens: Pinterest access tokens live 30 days; refresh tokens are
 * "continuous" (60 days, renewed and rotated on every refresh). Apps made
 * before 2025-09-25 must send continuous_refresh=true or the refresh is
 * refused, so it is always sent. The refresh runs under a lock, re-reads
 * the row first, and saves the rotated refresh token to every row that
 * shared the old one. Expiry times are only ever taken from Pinterest's
 * response, never guessed. Tokens never leave the server.
 */
class PinterestApi
{
    public const DEFAULT_BASE = 'https://api.pinterest.com/v5/';

    public const TOKEN_URL = 'https://api.pinterest.com/v5/oauth/token';

    public function __construct(public SocialAccount $account, private readonly string $base = self::DEFAULT_BASE)
    {
    }

    /** The seller's selected Pinterest ad account, when it is connected with ads access. */
    public static function forUser(int $userId): ?self
    {
        $account = AdAccountSelection::resolve($userId, 'pinterest');

        if (! $account || (! $account->access_token && ! $account->refresh_token) || ! $account->platform_account_id
            || ! AdAccountSelection::options($userId, 'pinterest')->contains('id', $account->id)) {
            return null;
        }

        return new self($account, self::base('ads'));
    }

    /** A client for any Pinterest row (posting accounts use this). */
    public static function forAccount(SocialAccount $account): self
    {
        return new self($account, self::base($account->has_ads_permission && ! $account->has_posting_permission ? 'ads' : 'posts'));
    }

    /**
     * Admin setting for the Pinterest app. One Pinterest app serves organic
     * and ads, so ads.pinterest.* falls back to posts.pinterest.*.
     */
    public static function setting(string $key, string $app = 'ads'): ?string
    {
        $value = $app === 'ads' ? adminSetting('ads.pinterest.' . $key) : null;

        return ($value ?: adminSetting('posts.pinterest.' . $key)) ?: null;
    }

    private static function base(string $app): string
    {
        return rtrim((string) (self::setting('base_url', $app) ?: self::DEFAULT_BASE), '/') . '/';
    }

    public static function tokenUrl(string $app = 'ads'): string
    {
        return self::setting('token_url', $app) ?: self::TOKEN_URL;
    }

    public function adAccountId(): string
    {
        return (string) $this->account->platform_account_id;
    }

    public function get(string $path, array $query = []): array
    {
        return $this->send('GET', $path, ['query' => $query], true);
    }

    public function post(string $path, array $body, array $query = []): array
    {
        return $this->send('POST', $path, ['json' => $body, 'query' => $query], false);
    }

    public function patch(string $path, array $body): array
    {
        return $this->send('PATCH', $path, ['json' => $body], false);
    }

    public function delete(string $path): array
    {
        return $this->send('DELETE', $path, [], true);
    }

    /**
     * Every page of a bookmark-paginated collection, up to $maxPages pages.
     *
     * @return array<int, array>
     */
    public function all(string $path, array $query = [], int $maxPages = 10): array
    {
        $items = [];
        $bookmark = null;
        $page = 0;

        do {
            $body = $this->get($path, array_filter($query + ['page_size' => 100, 'bookmark' => $bookmark], fn ($v) => $v !== null));
            foreach ($body['items'] ?? [] as $item) {
                if (is_array($item)) {
                    $items[] = $item;
                }
            }
            $bookmark = $body['bookmark'] ?? null;
        } while ($bookmark && ++$page < $maxPages);

        return $items;
    }

    /**
     * Batch create/update endpoints answer {items: [{data, exceptions}]}:
     * the first item's data, or its exception as a readable error.
     */
    public static function firstItem(array $body, string $object): array
    {
        $item = $body['items'][0] ?? null;
        $exception = $item['exceptions'][0] ?? $item['exceptions'] ?? null;
        if (is_array($exception) && ($exception['message'] ?? null)) {
            throw new PinterestApiException((string) $exception['message'], 422, isset($exception['code']) ? (string) $exception['code'] : null);
        }
        $data = $item['data'] ?? null;
        if (! is_array($data) || empty($data['id'])) {
            throw new PinterestApiException(__('pinterest_builder.server.no_id', ['object' => $object]), 422);
        }

        return $data;
    }

    // ------------------------------------------------------------------
    // Transport
    // ------------------------------------------------------------------

    private function send(string $method, string $path, array $options, bool $idempotent): array
    {
        $url = $this->base . ltrim($path, '/');
        if (! empty($options['query']) && $method !== 'GET') {
            $url .= '?' . http_build_query($this->query($options['query']));
        }
        $refreshed = false;

        for ($attempt = 1; ; $attempt++) {
            try {
                $http = Http::withToken($this->token())->acceptJson()->timeout(60);

                $response = match ($method) {
                    'GET' => $http->get($url, $this->query($options['query'] ?? [])),
                    'DELETE' => $http->delete($url),
                    default => $http->asJson()->send($method, $url, ['json' => $options['json'] ?? []]),
                };

                return $this->parse($response);
            } catch (PinterestApiException $e) {
                // An access token can be revoked before its expiry: one
                // forced refresh, then the same request again.
                if ($e->status === 401 && ! $refreshed && $this->account->refresh_token) {
                    $refreshed = true;
                    $this->refresh(true);

                    continue;
                }
                $retry = $e->isRateLimited() || ($idempotent && $e->status >= 500);
                if (! $retry || $attempt >= 2) {
                    if ($e->isAuthError()) {
                        throw new PinterestApiException(__('pinterest_builder.server.reconnect', ['reason' => $e->getMessage()]), $e->status, $e->errorCode);
                    }
                    throw $e;
                }
                usleep(1_500_000);
            } catch (ConnectionException) {
                if (! $idempotent || $attempt >= 2) {
                    throw new PinterestApiException(__('pinterest_builder.server.network'));
                }
            }
        }
    }

    /** Arrays are sent comma-separated (Pinterest's "explode: false" query style). */
    private function query(array $query): array
    {
        return array_map(fn ($v) => is_array($v) ? implode(',', $v) : (is_bool($v) ? ($v ? 'true' : 'false') : $v), $query);
    }

    private function parse(Response $response): array
    {
        $body = $response->json();
        $body = is_array($body) ? $body : [];

        if ($response->successful()) {
            return $body;
        }

        $message = (string) ($body['message'] ?? $body['error_description'] ?? '');
        if ($message === '') {
            $message = __('pinterest_builder.server.http_error', ['status' => $response->status()]);
        }
        if ($response->status() === 429) {
            throw new PinterestApiException(__('pinterest_builder.server.rate_limited'), 429, isset($body['code']) ? (string) $body['code'] : null);
        }

        throw new PinterestApiException($message, $response->status(), isset($body['code']) ? (string) $body['code'] : null);
    }

    // ------------------------------------------------------------------
    // Tokens
    // ------------------------------------------------------------------

    /** A usable access token, refreshed first when it is close to expiry. */
    public function accessToken(): string
    {
        return $this->token();
    }

    private function token(): string
    {
        $expires = $this->account->expires_at ? Carbon::parse($this->account->expires_at) : null;

        // Refresh a day early; a token with no known expiry is used as-is
        // (a 401 then forces one refresh).
        if ($this->account->refresh_token && (! $this->account->access_token || ($expires && $expires->lte(now()->addDay())))) {
            $this->refresh(false);
        }

        return (string) $this->account->access_token;
    }

    /**
     * Refresh the OAuth token (continuous refresh). Under a lock, re-reading
     * the row first, so two requests don't both spend the same refresh
     * token. The rotated tokens go to every Pinterest row of this user that
     * shared the old refresh token, and to their Connection Hub rows.
     */
    public function refresh(bool $force): void
    {
        $old = (string) $this->account->refresh_token;
        if ($old === '') {
            throw new PinterestApiException(__('pinterest_builder.server.reconnect', ['reason' => 'no refresh token']), 401);
        }
        $lock = Cache::lock('pinterest-token:' . $this->account->user_id . ':' . sha1($old), 30);

        try {
            $lock->block(20);
        } catch (\Throwable) {
            throw new PinterestApiException(__('pinterest_builder.server.token_busy'));
        }

        try {
            $fresh = $this->account->fresh();
            if ($fresh && $fresh->access_token && $fresh->access_token !== $this->account->access_token) {
                $this->account = $fresh;

                return;
            }
            if (! $force && $fresh && $fresh->expires_at && Carbon::parse($fresh->expires_at)->gt(now()->addDay())) {
                $this->account = $fresh;

                return;
            }

            $app = $this->account->has_ads_permission && ! $this->account->has_posting_permission ? 'ads' : 'posts';
            $response = Http::asForm()->acceptJson()->timeout(30)
                ->withBasicAuth((string) self::setting('client_id', $app), (string) self::setting('client_secret', $app))
                ->post(self::tokenUrl($app), [
                    'grant_type' => 'refresh_token',
                    'refresh_token' => $old,
                    'continuous_refresh' => 'true',
                ]);
            $data = $response->json() ?: [];

            if (! $response->successful() || empty($data['access_token'])) {
                $this->markInvalid($old);
                throw new PinterestApiException(__('pinterest_builder.server.reconnect', ['reason' => $data['message'] ?? $data['error_description'] ?? 'refresh failed']), 401);
            }

            $tokens = self::tokenAttributes($data, $old);
            $accountAttributes = array_intersect_key($tokens, array_flip(['access_token', 'refresh_token', 'expires_at'])) + ['is_token_valid' => true];

            // Tokens are encrypted at rest, so the shared ones are matched in PHP.
            $shared = SocialAccount::where('user_id', $this->account->user_id)->where('platform', 'pinterest')->get()
                ->filter(fn ($a) => $a->id === $this->account->id || (string) $a->refresh_token === $old);
            $shared->each(fn ($a) => $a->forceFill($accountAttributes)->save());
            $this->account->forceFill($accountAttributes);

            $connectionIds = $shared->pluck('social_connection_id')->filter()->unique();
            if ($connectionIds->isNotEmpty()) {
                SocialConnection::whereIn('id', $connectionIds)->get()
                    ->each(fn ($c) => $c->forceFill(array_filter($tokens, fn ($v) => $v !== null) + ['last_refreshed_at' => now(), 'status' => 'active', 'last_error' => null])->save());
            }
        } finally {
            $lock->release();
        }
    }

    /**
     * Token fields from a Pinterest /oauth/token response. Expiries are only
     * set when Pinterest returned them.
     *
     * @return array{access_token: string, refresh_token: ?string, expires_at: ?Carbon, refresh_expires_at: ?Carbon}
     */
    public static function tokenAttributes(array $data, ?string $previousRefresh = null): array
    {
        $refreshExpires = null;
        if (! empty($data['refresh_token_expires_at']) && is_numeric($data['refresh_token_expires_at'])) {
            $refreshExpires = Carbon::createFromTimestamp((int) $data['refresh_token_expires_at']);
        } elseif (! empty($data['refresh_token_expires_in']) && is_numeric($data['refresh_token_expires_in'])) {
            $refreshExpires = now()->addSeconds((int) $data['refresh_token_expires_in']);
        }

        return [
            'access_token' => (string) $data['access_token'],
            'refresh_token' => ($data['refresh_token'] ?? null) ?: $previousRefresh,
            'expires_at' => ! empty($data['expires_in']) && is_numeric($data['expires_in']) ? now()->addSeconds((int) $data['expires_in']) : null,
            'refresh_expires_at' => $refreshExpires,
        ];
    }

    private function markInvalid(string $old): void
    {
        SocialAccount::where('user_id', $this->account->user_id)->where('platform', 'pinterest')->get()
            ->filter(fn ($a) => $a->id === $this->account->id || (string) $a->refresh_token === $old)
            ->each(fn ($a) => $a->forceFill(['is_token_valid' => false])->save());
    }
}
