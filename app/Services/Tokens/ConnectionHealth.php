<?php

namespace App\Services\Tokens;

use App\Models\SocialConnection;
use Illuminate\Support\Carbon;

/**
 * The customer-facing connection state (safe for the browser: no tokens,
 * no raw provider errors). Derived from the stored status plus the refresh
 * bookkeeping - the stored status values are unchanged, so nothing that
 * reads them today behaves differently.
 */
class ConnectionHealth
{
    public const CONNECTED = 'connected';

    public const EXPIRING_SOON = 'expiring_soon';

    public const REFRESHING = 'refreshing';

    public const REFRESH_FAILED = 'refresh_failed';

    public const REAUTHORIZATION_REQUIRED = 'reauthorization_required';

    public const PERMISSION_REVOKED = 'permission_revoked';

    public const DISCONNECTED = 'disconnected';

    public function __construct(private OAuthTokenManager $tokens) {}

    public function state(SocialConnection $connection): string
    {
        return match (true) {
            $connection->status === SocialConnection::REVOKED && $connection->last_error === SocialConnection::DISCONNECTED_BY_USER => self::DISCONNECTED,
            $connection->status === SocialConnection::REVOKED => self::PERMISSION_REVOKED,
            in_array($connection->status, [SocialConnection::NEEDS_REAUTH, SocialConnection::EXPIRED], true) => self::REAUTHORIZATION_REQUIRED,
            $this->tokens->busy($connection) => self::REFRESHING,
            $connection->status === SocialConnection::ERROR || (int) $connection->refresh_failures > 0 => self::REFRESH_FAILED,
            $connection->status === SocialConnection::EXPIRING => self::EXPIRING_SOON,
            default => self::CONNECTED,
        };
    }

    /**
     * Facebook Login only: the user-token authorization behind ad accounts,
     * shown apart from the (non-expiring) Page connection.
     *
     * @return array{state: string, label: string, expires_at: ?string, expires_at_display: ?string, expires_in_days: ?int, note: string}|null
     */
    public function adsAuthorization(SocialConnection $connection): ?array
    {
        $status = $connection->adsAuthorizationStatus();

        if ($status === null || ! $connection->assets()->where('account_type', 'ad_account')->exists()) {
            return null;
        }

        $state = match ($status) {
            SocialConnection::ACTIVE => self::CONNECTED,
            SocialConnection::EXPIRING => self::EXPIRING_SOON,
            SocialConnection::REVOKED => self::PERMISSION_REVOKED,
            default => self::REAUTHORIZATION_REQUIRED,
        };
        $days = $connection->expires_at && ! $connection->ads_authorization_failed_at
            ? (int) floor(now()->diffInDays($connection->expires_at, false)) : null;

        return [
            'state' => $state,
            'label' => __('connections.health.'.$state),
            'expires_at' => $connection->expires_at?->toIso8601String(),
            'expires_at_display' => self::display($connection->expires_at),
            'expires_in_days' => $days,
            'note' => in_array($state, [self::CONNECTED, self::EXPIRING_SOON], true) && $days !== null && $days >= 0
                ? trans_choice('connections.health.ads_renews', max(1, $days), ['count' => max(1, $days)])
                : __('connections.health.ads_reauth'),
        ];
    }

    /** A date in the customer-facing timezone (Asia/Riyadh by default); storage stays UTC. */
    public static function display(?\DateTimeInterface $time): ?string
    {
        return $time ? Carbon::instance($time)->setTimezone(config('app.display_timezone', 'Asia/Riyadh'))->format('Y-m-d H:i') : null;
    }

    /** @return array{state: string, label: string, automatic_refresh: bool, renewal: string, last_refreshed_at: ?string, action_required: bool} */
    public function present(SocialConnection $connection): array
    {
        $state = $this->state($connection);
        $asset = $connection->relationLoaded('assets') ? $connection->assets->first() : null;

        $automatic = $this->tokens->automatic($asset, $connection);

        return [
            'state' => $state,
            'label' => __('connections.health.'.$state),
            'automatic_refresh' => $automatic,
            'renewal' => __('connections.health.'.($automatic ? 'automatic' : 'manual')),
            'last_refreshed_at' => $connection->last_refreshed_at?->toIso8601String(),
            'last_refreshed_at_display' => self::display($connection->last_refreshed_at),
            'ads_authorization' => $this->adsAuthorization($connection),
            'action_required' => in_array($state, [self::REAUTHORIZATION_REQUIRED, self::PERMISSION_REVOKED], true),
        ];
    }
}
