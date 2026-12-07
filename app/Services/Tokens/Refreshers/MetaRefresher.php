<?php

namespace App\Services\Tokens\Refreshers;

use App\Services\Connections\Drivers\MetaDriver;
use App\Services\Tokens\RefreshPolicy;
use App\Services\Tokens\RefreshResult;
use App\Services\Tokens\TokenContext;
use App\Services\Tokens\TokenSet;

/**
 * Facebook Pages, Instagram through a Page, Facebook ad accounts, WhatsApp.
 *
 * Meta has no refresh token and no server-side way to extend a long-lived
 * user token: once it lapses (about 60 days) the customer signs in again.
 * Page tokens derived from a long-lived user token have no timer at all and
 * are only invalidated by a password change, a lost Page role or removing
 * the app - which the daily validation detects (error 190).
 *
 * So nothing is refreshed here. The old code called fb_exchange_token with
 * the Page token whenever the (borrowed) 60-day date passed, which is not a
 * documented use and failed posts that would have worked.
 */
class MetaRefresher extends AbstractRefresher
{
    public function key(): string
    {
        return 'meta';
    }

    public function supports(TokenContext $context): bool
    {
        if (in_array($context->platform, ['facebook', 'whatsapp'], true)) {
            return true;
        }

        return $context->platform === 'instagram'
            && $context->step !== MetaDriver::INSTAGRAM_LOGIN
            && ($context->metadata['settings']['auth_type'] ?? null) !== 'instagram_login';
    }

    public function policy(): RefreshPolicy
    {
        return RefreshPolicy::none();
    }

    public function refresh(TokenSet $current, TokenContext $context): RefreshResult
    {
        $pageToken = $context->tokenType === 'page' || $context->hasAssetToken;

        return RefreshResult::unsupported($pageToken
            ? 'Page tokens do not expire on a timer.'
            : 'Meta user tokens cannot be extended server-side; the customer signs in again when it lapses.', $current);
    }
}
