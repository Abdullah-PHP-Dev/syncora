<?php

namespace App\Models;

use App\Casts\TolerantEncrypted;
use App\Models\Admin\AdCampaign;
use App\Models\Messaging\Conversation;
use App\Models\Messaging\MessageChannel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class SocialAccount extends Model
{
    use \App\Models\Concerns\ChecksPackageLimits;

    /**
     * followers_count/subscribers_count/likes_count/views_count/
     * impressions_count/following_count/media_count are NOT real columns
     * on this table (see social_account_post_details) - they're kept in
     * $fillable and given accessor/mutator pairs below purely so every
     * existing SocialAccount::updateOrCreate([...]) / $account->update([...])
     * call across the connect flows and stat-sync services keeps working
     * unchanged, while the actual storage is properly split by capability.
     */
    protected array $pendingPostDetails = [];
    protected array $pendingAdDetails = [];

    protected $fillable = [
        'user_id',
        'workspace_id',
        'social_connection_id',
        'platform',
        'platform_account_id',
        'name',
        'username',
        'avatar_url',
        'followers_count',
        'subscribers_count',
        'likes_count',
        'views_count',
        'impressions_count',
        'following_count',
        'media_count',
        'category',
        'account_type',
        'metadata',
        'access_token',
        'refresh_token',
        // Page / Instagram token of this asset, and the Meta user token that
        // issued it (consumed by the social_connections backfill) -
        // docs/connection-hub-design.md §1c.
        'asset_token',
        'user_token',
        'token_type',
        'scopes',
        'expires_at',
        'refresh_expires_at',
        'is_token_valid',
        'has_posting_permission',
        'has_messaging_permission',
        'has_ads_permission',
        'enabled_capabilities',
    ];

    protected $casts = [
        // Transitional: reads plaintext and encrypted values, always writes
        // encrypted. Switch to 'encrypted' once connections:encrypt-tokens
        // --dry-run reports no plaintext (docs/connection-hub-design.md §1a).
        'access_token' => TolerantEncrypted::class,
        'refresh_token' => TolerantEncrypted::class,
        'asset_token' => TolerantEncrypted::class,
        'user_token' => TolerantEncrypted::class,
        'scopes' => 'array',
        'metadata' => 'array',
        'expires_at' => 'datetime',
        'refresh_expires_at' => 'datetime',
        'is_token_valid' => 'boolean',
        'has_posting_permission' => 'boolean',
        'has_messaging_permission' => 'boolean',
        'has_ads_permission' => 'boolean',
        'enabled_capabilities' => 'array',
    ];

    protected $hidden = [
        'access_token',
        'refresh_token',
        'asset_token',
        'user_token',
    ];

    /** @var \Illuminate\Contracts\Cache\Lock|null held from creating/updating until the row is committed */
    protected $ownershipLock = null;

    /**
     * One Page / account, one tenant (AccountOwnership): every write path that
     * creates or moves an account goes through here, so OAuth callbacks, API
     * requests and syncs can't give another workspace or organization's Page a
     * second owner. Import loops skip such accounts earlier (AccountOwnership::allows).
     */
    protected function guardOwnership(): void
    {
        $externalId = (string) ($this->platform_account_id ?? '');
        if ($externalId === '' || ! $this->platform || ! $this->user_id) {
            return;
        }
        // Serialize concurrent callbacks for the same account across tenants.
        $lock = \Illuminate\Support\Facades\Cache::lock(\App\Support\Connections\AccountOwnership::lockKey($this->platform, $externalId), 15);
        $label = $this->name ?: ($this->username ? '@'.$this->username : $externalId);
        try {
            $lock->block((int) config('connections.ownership_lock_wait', 5));
        } catch (\Illuminate\Contracts\Cache\LockTimeoutException) {
            // Another workspace is connecting this exact account right now.
            throw new \App\Exceptions\SocialAccountConnectedElsewhere($label);
        }
        if (\App\Support\Connections\AccountOwnership::heldElsewhere($this->platform, $externalId, (int) $this->user_id)) {
            $lock->release();
            throw new \App\Exceptions\SocialAccountConnectedElsewhere($label);
        }
        $this->ownershipLock = $lock;
    }

    /** Release once the new owner is committed, so the next callback sees it. */
    protected function releaseOwnershipLock(): void
    {
        if (! $this->ownershipLock) {
            return;
        }
        $lock = $this->ownershipLock;
        $this->ownershipLock = null;
        rescue(fn () => $this->getConnection()->afterCommit(fn () => $lock->release()), fn () => $lock->release(), false);
    }

    protected static function booted(): void
    {
        static::creating(fn (self $account) => $account->guardOwnership());
        static::updating(function (self $account) {
            if ($account->isDirty(['user_id', 'platform', 'platform_account_id'])) {
                $account->guardOwnership();
            }
        });
        static::created(fn (self $account) => $account->releaseOwnershipLock());
        static::updated(fn (self $account) => $account->releaseOwnershipLock());

        // fill()/save() can't write straight to social_account_post_details
        // or social_account_ad_details (they're a separate table, and on a
        // brand-new SocialAccount there's no id to key them by yet until
        // the insert completes) - the accessor/mutator pairs below buffer
        // those values here instead, and this flushes the buffer into the
        // right child table right after the parent row has an id.
        static::saved(function (self $account) {
            if (!empty($account->pendingPostDetails)) {
                $account->postDetails()->updateOrCreate([], $account->pendingPostDetails);
                $account->pendingPostDetails = [];
            }

            if (!empty($account->pendingAdDetails)) {
                $account->adDetails()->updateOrCreate([], $account->pendingAdDetails);
                $account->pendingAdDetails = [];
            }
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function postDetails(): HasOne
    {
        return $this->hasOne(SocialAccountPostDetails::class);
    }

    public function adDetails(): HasOne
    {
        return $this->hasOne(SocialAccountAdDetails::class);
    }

    /**
     * Explicit write path for ads-side detail columns (currency, business
     * id, account status, spend) - there's no single existing key set in
     * use for these the way there is for the posting stats below, so
     * connect flows call this directly instead of relying on magic
     * mutators. Safe to call before or after the parent row is saved.
     */
    public function syncAdDetails(array $data): void
    {
        if ($this->exists) {
            $this->adDetails()->updateOrCreate([], $data);
        } else {
            $this->pendingAdDetails = array_merge($this->pendingAdDetails, $data);
        }
    }

    public function posts(): HasMany
    {
        return $this->hasMany(Post::class);
    }

    public function scheduledPosts(): HasMany
    {
        return $this->posts()->where('status', 'scheduled');
    }

    public function publishedPosts(): HasMany
    {
        return $this->posts()->where('status', 'published');
    }

    public function postMedia(): HasMany
    {
        return $this->hasMany(PostMedia::class);
    }

    public function postComments(): HasMany
    {
        return $this->hasMany(PostComment::class);
    }

    public function adCampaigns(): HasMany
    {
        return $this->hasMany(AdCampaign::class);
    }

    public function conversations(): HasMany
    {
        return $this->hasMany(Conversation::class);
    }

    public function messageChannel(): HasOne
    {
        return $this->hasOne(MessageChannel::class);
    }

    public function getFollowersCountAttribute()
    {
        return $this->postDetails?->followers_count;
    }

    public function setFollowersCountAttribute($value): void
    {
        $this->pendingPostDetails['followers_count'] = $value;
    }

    public function getSubscribersCountAttribute()
    {
        return $this->postDetails?->subscribers_count;
    }

    public function setSubscribersCountAttribute($value): void
    {
        $this->pendingPostDetails['subscribers_count'] = $value;
    }

    public function getLikesCountAttribute()
    {
        return $this->postDetails?->likes_count;
    }

    public function setLikesCountAttribute($value): void
    {
        $this->pendingPostDetails['likes_count'] = $value;
    }

    public function getViewsCountAttribute()
    {
        return $this->postDetails?->views_count;
    }

    public function setViewsCountAttribute($value): void
    {
        $this->pendingPostDetails['views_count'] = $value;
    }

    public function getImpressionsCountAttribute()
    {
        return $this->postDetails?->impressions_count;
    }

    public function setImpressionsCountAttribute($value): void
    {
        $this->pendingPostDetails['impressions_count'] = $value;
    }

    public function getFollowingCountAttribute()
    {
        return $this->postDetails?->following_count;
    }

    public function setFollowingCountAttribute($value): void
    {
        $this->pendingPostDetails['following_count'] = $value;
    }

    public function getMediaCountAttribute()
    {
        return $this->postDetails?->media_count;
    }

    public function setMediaCountAttribute($value): void
    {
        $this->pendingPostDetails['media_count'] = $value;
    }

    /** The consent this asset came from (docs/connection-hub-design.md §2). */
    public function connection(): BelongsTo
    {
        return $this->belongsTo(SocialConnection::class, 'social_connection_id');
    }

    public function scopeActive($query)
    {
        return $query->where('is_token_valid', true);
    }

    public function scopePlatform($query, string $platform)
    {
        return $query->where('platform', $platform);
    }

    public function scopeWithPostingPermission($query)
    {
        return $query->usableFor('posting');
    }

    public function scopeWithMessagingPermission($query)
    {
        return $query->usableFor('messaging');
    }

    public function scopeWithAdsPermission($query)
    {
        return $query->usableFor('ads');
    }

    /**
     * The user's choice in the Connection Hub's asset picker
     * (enabled_capabilities): null = everything the connection allows, a
     * list = only those. docs/connection-hub-design.md §10.
     */
    public function scopeEnabledFor($query, string $capability)
    {
        return $query->where(fn ($q) => $q->whereNull('enabled_capabilities')
            ->orWhereJsonContains('enabled_capabilities', $capability));
    }

    /** Has the permission AND the user hasn't switched it off in the Hub. */
    public function scopeUsableFor($query, string $capability)
    {
        return $query->where("has_{$capability}_permission", true)->enabledFor($capability);
    }

    /**
     * A social account the seller can actually work with in Posts, Inbox or
     * Comments: token still valid (disconnect / revoke / needs-reauth clear
     * is_token_valid), its Hub consent still usable (not expired / error),
     * and usable for posting or messaging - an ad-only account doesn't
     * count. Assets with no consent row (connected before the Hub, or
     * manually like a Telegram bot) are judged on the token alone.
     */
    public function scopeEligible($query)
    {
        return $query->active()
            ->whereNotNull('access_token')
            ->where(fn ($q) => $q->usableFor('posting')->orWhere(fn ($q) => $q->usableFor('messaging')))
            ->where(fn ($q) => $q->whereNull('social_connection_id')
                ->orWhereHas('connection', fn ($c) => $c->whereIn('status', SocialConnection::USABLE)));
    }

    public function isEnabledFor(string $capability): bool
    {
        return $this->enabled_capabilities === null || in_array($capability, $this->enabled_capabilities, true);
    }

    public function hasValidToken(): bool
    {
        return (bool) $this->access_token
            && $this->is_token_valid
            && ($this->expires_at === null || $this->expires_at->isFuture());
    }

    public function isTokenExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    public function getPlatformDisplayNameAttribute(): string
    {
        $platforms = [
            'facebook' => 'Facebook',
            'instagram' => 'Instagram',
            'x' => 'X (Twitter)',
            'linkedin' => 'LinkedIn',
            'tiktok' => 'TikTok',
            'snapchat' => 'Snapchat',
            'youtube' => 'YouTube',
            'google' => 'Google',
            'pinterest' => 'Pinterest',
            'threads' => 'Threads',
            'whatsapp' => 'WhatsApp',
        ];

        return $platforms[$this->platform] ?? ucfirst($this->platform);
    }

    public static function getUserAccountsGroupedByPlatform(int $userId): array
    {
        return static::where('user_id', $userId)
            ->active()
            ->get()
            ->groupBy('platform')
            ->toArray();
    }

    /**
     * Best-effort real public profile/page URL, built from data this
     * connection actually stored - never a fabricated link. Used by the
     * Email Marketing template editor's Social Icons block so a seller
     * can pick one of their own connected pages instead of typing a URL
     * by hand.
     *
     * Facebook is the one exception that needs platform_account_id
     * rather than username: this table also holds Facebook AD ACCOUNT
     * rows (platform_account_id like "act_123..."), which have no public
     * profile at all - those return null here rather than a broken link,
     * since facebook.com/act_123 doesn't resolve to anything.
     */
    public function publicProfileUrl(): ?string
    {
        if ($this->platform === 'facebook') {
            return str_starts_with((string) $this->platform_account_id, 'act_')
                ? null
                : ($this->platform_account_id ? 'https://facebook.com/' . $this->platform_account_id : null);
        }

        if (empty($this->username)) {
            return null;
        }

        return match ($this->platform) {
            'instagram' => 'https://instagram.com/' . $this->username,
            'x'         => 'https://x.com/' . $this->username,
            'linkedin'  => 'https://linkedin.com/company/' . $this->username,
            'tiktok'    => 'https://tiktok.com/@' . $this->username,
            'pinterest' => 'https://pinterest.com/' . $this->username,
            default     => null,
        };
    }
}
