<?php

namespace App\Services\Tokens;

use App\Models\SocialAccount;
use App\Models\SocialConnection;

/**
 * What a refresher needs to know about a consent without reaching into
 * models: platform, asset kind, consent step and the app that issued it.
 */
final class TokenContext
{
    public function __construct(
        public readonly string $platform,
        public readonly ?string $accountType,
        public readonly ?string $step,
        public readonly ?string $providerApp,
        public readonly array $metadata = [],
        public readonly ?string $tokenType = null,
        public readonly bool $hasAssetToken = false,
    ) {}

    public static function for(?SocialAccount $asset, ?SocialConnection $connection): self
    {
        return new self(
            platform: (string) ($asset?->platform ?? $connection?->platform),
            accountType: $asset?->account_type,
            step: $connection?->step,
            providerApp: $connection?->provider_app,
            metadata: (array) ($asset?->metadata ?? []),
            tokenType: $asset?->token_type,
            hasAssetToken: (bool) $asset?->asset_token,
        );
    }
}
