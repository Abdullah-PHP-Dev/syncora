<?php

namespace App\Services\PlatformEngagement\Analytics;

/**
 * SendGrid Event Webhook for the Platform Engagement stream (separate from customers'
 * Email Marketing subaccounts, which have their own webhook URL and keys).
 *
 * - Signature: ECDSA over timestamp + raw body, verified with the platform stream's public
 *   key (ENGAGEMENT_SENDGRID_WEBHOOK_PUBLIC_KEY). Unsigned or wrongly signed requests are rejected.
 * - Each engagement email carries its delivery id as a custom argument (X-SMTPAPI unique_args
 *   "eng_delivery"), which SendGrid returns on every event. Events without it are ignored.
 */
class SendGridEvents
{
    public function verify(?string $timestamp, ?string $signature, string $rawBody, ?string $publicKey): bool
    {
        if (! $timestamp || ! $signature || ! $publicKey) {
            return false;
        }
        $decoded = base64_decode($signature, true);
        $key = openssl_pkey_get_public("-----BEGIN PUBLIC KEY-----\n".chunk_split(trim($publicKey), 64, "\n")."-----END PUBLIC KEY-----\n");
        if ($decoded === false || $key === false) {
            return false;
        }

        return openssl_verify($timestamp.$rawBody, $decoded, $key, OPENSSL_ALGO_SHA256) === 1;
    }

    /**
     * One webhook event → a normalized event, or null when it isn't an engagement email's event
     * (no eng_delivery) or isn't a type we track.
     *
     * @return array{provider: string, provider_event_id: string, delivery_id: int, type: string, email: string, url: ?string, reason: ?string, machine: bool, occurred_at: int}|null
     */
    public function normalize(mixed $event): ?array
    {
        if (! is_array($event) || empty($event['sg_event_id']) || ! isset($event['eng_delivery']) || ! ctype_digit((string) $event['eng_delivery'])) {
            return null;
        }
        $reason = mb_substr(trim((string) ($event['reason'] ?? $event['response'] ?? '')), 0, 255) ?: null;
        $type = match ($event['event'] ?? null) {
            'processed' => 'accepted',
            'delivered' => 'delivered',
            'deferred' => 'deferred',
            'bounce' => ($event['type'] ?? 'bounce') === 'blocked' ? 'blocked' : 'bounced',
            'dropped' => 'dropped',
            'spamreport' => 'complained',
            'open' => 'opened',
            'click' => 'clicked',
            'unsubscribe', 'group_unsubscribe' => 'unsubscribed',
            default => null,
        };
        if (! $type) {
            return null;
        }

        return [
            'provider' => 'sendgrid', 'provider_event_id' => mb_substr((string) $event['sg_event_id'], 0, 191), 'delivery_id' => (int) $event['eng_delivery'],
            'type' => $type, 'email' => mb_strtolower(trim((string) ($event['email'] ?? ''))),
            'url' => $type === 'clicked' ? (mb_substr((string) ($event['url'] ?? ''), 0, 500) ?: null) : null,
            'reason' => $reason, 'machine' => filter_var($event['sg_machine_open'] ?? false, FILTER_VALIDATE_BOOL),
            'occurred_at' => is_numeric($event['timestamp'] ?? null) ? (int) $event['timestamp'] : time(),
        ];
    }

    /** Headers that tag one engagement email for the provider (only when the stream is SendGrid). */
    public static function headers(int $deliveryId): array
    {
        return ['X-SMTPAPI' => json_encode(['unique_args' => ['eng_delivery' => (string) $deliveryId], 'category' => ['socialeaz-engagement']])];
    }
}
