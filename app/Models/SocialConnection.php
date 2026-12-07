<?php

namespace App\Models;

use App\Casts\TolerantEncrypted;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One consent a user gave a platform (docs/connection-hub-design.md §2).
 * Its assets - Pages, Instagram accounts, ad accounts, WhatsApp numbers -
 * are the social_accounts rows pointing at it.
 */
class SocialConnection extends Model
{
    public const ACTIVE = 'active';
    public const EXPIRING = 'expiring';
    public const EXPIRED = 'expired';
    public const NEEDS_REAUTH = 'needs_reauth';
    public const REVOKED = 'revoked';
    public const ERROR = 'error';

    public const CAPABILITIES = ['posting', 'messaging', 'ads', 'insights', 'engagement', 'leads'];

    /**
     * last_error of a connection the user disconnected themselves: revoked,
     * but nothing to warn about.
     */
    public const DISCONNECTED_BY_USER = 'Disconnected from the Connection Hub.';

    /** Statuses that put a warning in the Hub and the notification bell. */
    public const ATTENTION = [self::EXPIRING, self::EXPIRED, self::NEEDS_REAUTH, self::REVOKED, self::ERROR];

    /** Statuses whose tokens still work (expiring = still valid, just soon). */
    public const USABLE = [self::ACTIVE, self::EXPIRING];

    /** Days before expiry a connection shows as "expiring" in the Hub. */
    public const EXPIRING_WITHIN_DAYS = 7;

    protected $fillable = [
        'user_id', 'workspace_id', 'platform', 'step', 'provider_account_id', 'provider_account_label', 'provider_app',
        'access_token', 'refresh_token', 'token_secret', 'expires_at', 'refresh_expires_at',
        'granted_scopes', 'capabilities', 'status', 'last_checked_at', 'last_refreshed_at',
        'last_refresh_attempt_at', 'refresh_failures', 'refresh_error', 'ads_authorization_failed_at', 'last_error', 'revoked_at',
    ];

    protected $casts = [
        'access_token' => TolerantEncrypted::class,
        'refresh_token' => TolerantEncrypted::class,
        'token_secret' => TolerantEncrypted::class,
        'expires_at' => 'datetime',
        'refresh_expires_at' => 'datetime',
        'granted_scopes' => 'array',
        'capabilities' => 'array',
        'last_checked_at' => 'datetime',
        'last_refreshed_at' => 'datetime',
        'last_refresh_attempt_at' => 'datetime',
        'refresh_failures' => 'integer',
        'ads_authorization_failed_at' => 'datetime',
        'revoked_at' => 'datetime',
    ];

    protected $hidden = ['access_token', 'refresh_token', 'token_secret'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function assets(): HasMany
    {
        return $this->hasMany(SocialAccount::class);
    }

    public function needsAttention(): bool
    {
        return in_array($this->status, self::ATTENTION, true) && $this->last_error !== self::DISCONNECTED_BY_USER;
    }

    public function scopeAttentionNeeded($query)
    {
        return $query->whereIn('status', self::ATTENTION)
            ->where(fn ($q) => $q->whereNull('last_error')->orWhere('last_error', '!=', self::DISCONNECTED_BY_USER));
    }

    public function isUsable(): bool
    {
        return in_array($this->status, self::USABLE, true);
    }

    public function hasCapability(string $capability): bool
    {
        return in_array($capability, $this->capabilities ?? [], true);
    }

    /**
     * Status from the tokens alone (no provider call): what the hourly
     * expiry pass, the backfill and the recorder use. Revocation is only
     * learned from the provider, by the validation pass.
     *
     * With a refresh token, the access token's own expiry doesn't matter
     * (Google's lasts an hour and is renewed on use) - the refresh token
     * governs: always fine, or judged by its own expiry where the platform
     * has one (TikTok, LinkedIn). Without one, the access token governs.
     */
    public static function statusFor(?string $accessToken, ?Carbon $expiresAt, bool $refreshable, ?Carbon $refreshExpiresAt = null): string
    {
        if ($refreshable) {
            return self::byExpiry($refreshExpiresAt);
        }

        if ($accessToken === null || $accessToken === '') {
            return self::NEEDS_REAUTH;
        }

        return self::byExpiry($expiresAt); // e.g. Meta: an expired token needs a fresh login
    }

    /**
     * This connection's status from its own tokens (see statusFor()).
     *
     * Facebook Login is two authorizations in one consent: Pages and
     * Instagram act with Page tokens (no timer when issued from a long-lived
     * user token), ad accounts with the user token (about 60 days, which
     * Meta can't extend server-side). The connection's status follows the
     * Page tokens; the user token is tracked by adsAuthorizationStatus().
     * A consent with only ad accounts follows the user token as before.
     */
    public function timeStatus(): string
    {
        if ($this->separatesAdsAuthorization() && $this->exists && $this->pageAssets()->exists()) {
            $earliest = $this->pageAssets()->whereNotNull('expires_at')->min('expires_at');

            return self::byExpiry($earliest ? Carbon::parse($earliest) : null);
        }

        return self::statusFor($this->access_token, $this->expires_at, (bool) $this->refresh_token, $this->refresh_expires_at);
    }

    /** Facebook Login (meta.login): Page tokens and the ads user token are judged separately. */
    public function separatesAdsAuthorization(): bool
    {
        return $this->platform === 'meta' && $this->step === 'meta.login';
    }

    /** Assets that act with their own Page token (everything but ad accounts). */
    public function pageAssets(): HasMany
    {
        return $this->assets()->where(fn ($q) => $q->whereNull('account_type')->orWhere('account_type', '!=', 'ad_account'));
    }

    /**
     * Facebook Login only: can ad accounts still use the user token?
     * Null for every other consent. Never refreshable server-side: lapses
     * need the customer to sign in again.
     */
    public function adsAuthorizationStatus(): ?string
    {
        if (! $this->separatesAdsAuthorization()) {
            return null;
        }
        if ($this->status === self::REVOKED) {
            return self::REVOKED;
        }
        if ($this->ads_authorization_failed_at || ! $this->access_token) {
            return self::NEEDS_REAUTH;
        }

        return self::byExpiry($this->expires_at);
    }

    public function adsAuthorizationUsable(): bool
    {
        $status = $this->adsAuthorizationStatus();

        return $status === null || in_array($status, self::USABLE, true);
    }

    private static function byExpiry(?Carbon $expiresAt): string
    {
        if ($expiresAt === null) {
            return self::ACTIVE; // never expires (X OAuth 1.0a) or unknown
        }

        if ($expiresAt->isPast()) {
            return self::NEEDS_REAUTH;
        }

        return $expiresAt->lte(now()->addDays(self::EXPIRING_WITHIN_DAYS)) ? self::EXPIRING : self::ACTIVE;
    }

    /**
     * Capabilities a set of granted scopes unlocks, given a driver's
     * capability map (capability => any-of scopes).
     *
     * @param  array<string, string[]>  $map
     * @return string[]
     */
    /** The scope map for a step: its own (connections.step_capabilities), else its platform's. */
    public static function capabilityMap(string $platform, ?string $step): ?array
    {
        // Step keys contain dots ("tiktok.comments"), so no dot-notation lookup.
        return ($step ? (config('connections.step_capabilities')[$step] ?? null) : null) ?? config("connections.capabilities.{$platform}");
    }

    public static function capabilitiesFrom(?array $grantedScopes, array $map): array
    {
        $granted = $grantedScopes ?? [];

        return array_values(array_filter(
            self::CAPABILITIES,
            fn ($capability) => (bool) array_intersect($map[$capability] ?? [], $granted)
        ));
    }
}
