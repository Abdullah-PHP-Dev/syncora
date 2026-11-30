<?php

namespace App\Services\MessagingServices;

use App\Models\Messaging\MessageChannel;
use App\Models\SocialAccount;
use App\Models\User;
use App\Services\PackageAccessService;
use App\Services\SellerTeamService;
use Illuminate\Validation\ValidationException;

/**
 * "Inbox channels" plan capacity: how many conversation channels (a Facebook
 * Page's Messenger, an Instagram inbox, a WhatsApp number, Telegram...) the
 * organization can connect to the Unified inbox, counted across all its
 * workspaces like every other capacity. Basic promises "3 channels".
 *
 * Unset or -1 = unlimited, so plans keep working until an admin sets a number.
 * Channels connected before a downgrade are kept; only new ones are refused.
 * Enforced by MessageChannel::creating, so it covers every connect path.
 */
class InboxChannelLimits
{
    public const KEY = 'inbox_channels';

    public static function limit(User $account): int
    {
        $subscription = app(PackageAccessService::class)->subscription($account);
        $value = $subscription?->bundle?->entitlement_settings[self::KEY] ?? null;

        return is_numeric($value) ? (int) $value : -1;
    }

    public static function used(User $account): int
    {
        $accounts = app(SellerTeamService::class)->organizationAccounts($account);

        return MessageChannel::whereIn('social_account_id', SocialAccount::whereIn('user_id', $accounts)->select('id'))->count();
    }

    public static function ensureRoom(User $account): void
    {
        $limit = self::limit($account);
        if ($limit !== -1 && self::used($account) + 1 > $limit) {
            throw ValidationException::withMessages(['channel' => trans_choice('package_access.inbox_channels_reached', $limit, ['limit' => $limit])]);
        }
    }
}
