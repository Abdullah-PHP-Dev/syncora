<?php

namespace App\Console\Commands;

use App\Models\SocialConnection;
use App\Services\Connections\ConnectionService;
use App\Services\Tokens\OAuthTokenManager;
use App\Services\Tokens\TokenContext;
use App\Services\Tokens\TokenRefreshService;
use Illuminate\Console\Command;

/**
 * Controlled real-refresh validation (docs/token-lifecycle-audit.md, AR2).
 * Force-refreshes ONE connection that belongs to a workspace listed in
 * token_refresh.probe_workspaces (the internal test workspaces), then
 * re-validates it with the provider. Reports whether the tokens rotated
 * and the expiries before/after - never the tokens themselves.
 */
class ProbeConnectionToken extends Command
{
    protected $signature = 'connections:token-probe {connection : social_connections.id of a test connection}';

    protected $description = 'Force one real token refresh on a test-workspace connection and report the outcome';

    public function handle(OAuthTokenManager $tokens, TokenRefreshService $service, ConnectionService $connections): int
    {
        $connection = SocialConnection::find($this->argument('connection'));
        $allowed = (array) config('token_refresh.probe_workspaces', []);

        if (! $connection) {
            $this->error('Connection not found.');

            return self::FAILURE;
        }
        if (! in_array((int) $connection->user_id, $allowed, true)) {
            $this->error('Refused: workspace '.$connection->user_id.' is not in TOKEN_REFRESH_PROBE_WORKSPACES (test workspaces only).');

            return self::FAILURE;
        }

        $asset = $connection->assets()->whereNotNull('access_token')->orderByDesc('updated_at')->first();
        $refresher = $service->refresherFor(TokenContext::for($asset, $connection));
        $before = $this->snapshot($connection);

        $result = $tokens->forceRefresh($connection);
        $connection->refresh();
        $after = $this->snapshot($connection);
        $validated = $connections->validate($connection);

        $this->table(['field', 'before', 'after'], [
            ['provider', $refresher?->key() ?? 'none', ''],
            ['access token fingerprint', $before['access'], $after['access']],
            ['refresh token fingerprint', $before['refresh'], $after['refresh']],
            ['access expires_at (UTC)', $before['expires'], $after['expires']],
            ['refresh expires_at (UTC)', $before['refresh_expires'], $after['refresh_expires']],
            ['status', $before['status'], $after['status']],
        ]);
        $this->line('Refresh result: '.$result->status.($result->error ? ' - '.$result->error : ''));
        $this->line('Access token rotated: '.($before['access'] !== $after['access'] ? 'yes' : 'no'));
        $this->line('Refresh token rotated: '.($before['refresh'] !== $after['refresh'] ? 'yes' : 'no'));
        $this->line('Provider validation after refresh: '.$validated->status.($validated->last_error ? ' - '.$validated->last_error : ''));

        return $result->usable() && in_array($validated->status, SocialConnection::USABLE, true) ? self::SUCCESS : self::FAILURE;
    }

    /** Short one-way fingerprints so rotation is visible without exposing tokens. */
    private function snapshot(SocialConnection $connection): array
    {
        $asset = $connection->assets()->orderByDesc('updated_at')->first();
        $fp = fn ($v) => $v ? substr(hash('sha256', $v), 0, 8) : '-';

        return [
            'access' => $fp($asset?->access_token ?? $connection->access_token),
            'refresh' => $fp($asset?->refresh_token ?? $connection->refresh_token),
            'expires' => (string) ($asset?->expires_at ?? $connection->expires_at ?? '-'),
            'refresh_expires' => (string) ($asset?->refresh_expires_at ?? '-'),
            'status' => (string) $connection->status,
        ];
    }
}
