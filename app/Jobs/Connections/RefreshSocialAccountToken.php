<?php

namespace App\Jobs\Connections;

use App\Models\SocialAccount;
use App\Models\SocialConnection;
use App\Services\Tokens\OAuthTokenManager;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Refreshes one consent's tokens when its provider policy says it's time
 * (dispatched by connections:refresh-tokens). Carries ids only - never a
 * token - so the queue payload holds no credentials.
 *
 * Transient failures (outage, rate limit) are recorded on the connection
 * (refresh_failures) and retried by the next scheduled runs with
 * exponential backoff (15 min, 30 min, 1 h ... capped at 24 h - see
 * config/token_refresh.php). A rejected grant is final: the connection is
 * marked for reauthorization and the customer is notified once.
 */
class RefreshSocialAccountToken implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Retries only cover a worker crash; provider failures back off via the scheduler. */
    public int $tries = 2;

    public int $uniqueFor = 900;

    public function __construct(public readonly string $type, public readonly int $id) {}

    public static function forConnection(SocialConnection $connection): self
    {
        return new self('connection', $connection->id);
    }

    public static function forAccount(SocialAccount $account): self
    {
        return new self('account', $account->id);
    }

    public function uniqueId(): string
    {
        return $this->type.':'.$this->id;
    }

    public int $backoff = 120;

    public function handle(OAuthTokenManager $tokens): void
    {
        $subject = $this->type === 'connection' ? SocialConnection::find($this->id) : SocialAccount::find($this->id);

        if (! $subject) {
            return; // deleted since dispatch
        }

        $tokens->refreshIfDue($subject);
    }
}
