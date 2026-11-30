<?php

namespace App\Services\Payments\Gateways;

use App\Services\CouponService;
use App\Services\Payments\PaymentCallbackUrl;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class TapGateway extends BaseGateway
{
    private function client(): PendingRequest
    {
        $key = config('services.payment.tap.secret_key');
        if (! $key) {
            throw new RuntimeException('Tap credentials are not configured.');
        }

        return Http::baseUrl(rtrim(config('services.payment.tap.base_url'), '/'))
            ->withToken($key)->acceptJson()->asJson()->connectTimeout(10)->timeout(30);
    }

    public function pay(array $data): array
    {
        if (! config('services.payment.tap.secret_key')) {
            return ['status' => 'failed', 'message' => __('Tap payments are not configured. Please choose another payment method.')];
        }
        $transaction = $data['transaction'];
        $returnUrl = PaymentCallbackUrl::forTransaction($transaction);
        $response = $this->client()->post('/charges', [
            'amount' => round((float) $data['amount'], 2),
            'currency' => $transaction->meta['currency'] ?? $data['bundle']->currency,
            'threeDSecure' => true,
            // Saved only when the seller chose "Renew automatically" at checkout (Tap needs a phone to save it).
            'save_card' => $saveCard = ! empty($transaction->meta['auto_renew']) && self::phone($data['user']->mobile ?? null) !== null,
            'description' => $data['bundle']->name.' / '.$data['cycle'],
            'reference' => ['transaction' => $transaction->transaction_no, 'order' => $transaction->transaction_no],
            'customer' => array_filter(['first_name' => $data['user']->name, 'email' => $data['user']->email, 'phone' => $saveCard ? self::phone($data['user']->mobile) : null]),
            'source' => ['id' => 'src_all'],
            'redirect' => ['url' => $returnUrl],
            'post' => ['url' => PaymentCallbackUrl::forTransaction($transaction, true)],
        ]);

        if (! $response->successful()) {
            // Server errors may follow a created charge; keep the transaction pending.
            if ($response->serverError() || $response->status() === 429) {
                $response->throw();
            }

            return ['status' => 'failed', 'message' => __('Payment gateway could not create checkout.')];
        }

        $charge = $response->json();
        if (! is_string($charge['id'] ?? null) || $charge['id'] === '') {
            throw new RuntimeException('Tap did not return a charge reference.');
        }
        $transaction->update(['gateway_reference' => $charge['id']]);

        return ['status' => 'pending', 'redirect_url' => $charge['transaction']['url'] ?? $returnUrl,
            'transaction_id' => $transaction->id, 'session_id' => $charge['id']];
    }

    public function status(array $data): string
    {
        $transaction = $data['transaction'];
        $reference = $transaction->gateway_reference;
        if (! is_string($reference) || $reference === '') {
            return 'pending';
        }
        $charge = $this->client()->get('/charges/'.rawurlencode($reference))->throw()->json();
        if (($charge['id'] ?? null) !== $reference ||
            ($charge['reference']['transaction'] ?? null) !== $transaction->transaction_no ||
            ($charge['currency'] ?? null) !== ($transaction->meta['currency'] ?? null) ||
            ! is_numeric($charge['amount'] ?? null) ||
            CouponService::minor($charge['amount']) !== CouponService::minor($transaction->amount)) {
            throw new RuntimeException('Tap charge does not match the stored payment.');
        }

        // Keep the saved card's references for automatic renewal (fulfil() moves them onto the subscription).
        if (($charge['status'] ?? null) === 'CAPTURED' && ! empty($transaction->meta['auto_renew'])) {
            $this->rememberSavedCard($transaction, $charge);
        }

        return match ($charge['status'] ?? null) {
            'CAPTURED' => 'paid',
            'ABANDONED', 'CANCELLED', 'FAILED', 'DECLINED', 'RESTRICTED', 'VOID', 'TIMEDOUT' => 'failed',
            default => 'pending',
        };
    }

    public function verify(array $data): bool
    {
        return isset($data['transaction']) && $this->status($data) === 'paid';
    }

    /**
     * Charge a saved card without the customer (automatic renewal), as Tap
     * documents recurring payments (developers.tap.company/docs/recurring-payments):
     * a one-time token from the saved card (POST /v2/tokens, saved_card.card_id +
     * customer_id, reference/create-a-token-from-saved-card), then a charge with
     * customer_initiated=false and the payment agreement from the first payment.
     * Needs Tap's "Save Card" feature on the merchant account.
     *
     * @param  array{transaction: \App\Models\WalletTransaction, amount: float, description: string, card: array}  $data
     * @return array{status: string, message?: string}
     */
    public function chargeSaved(array $data): array
    {
        if (! config('services.payment.tap.secret_key')) {
            return ['status' => 'failed', 'message' => __('Tap payments are not configured. Please choose another payment method.')];
        }
        $transaction = $data['transaction'];
        $card = $data['card'];
        $token = $this->client()->post('/tokens', ['saved_card' => ['card_id' => $card['card_id'], 'customer_id' => $card['customer_id']]]);
        if (! $token->successful() || ! is_string($token->json('id'))) {
            return ['status' => 'failed', 'message' => (string) ($token->json('errors.0.description') ?? __('The saved card could not be used.'))];
        }

        $response = $this->client()->post('/charges', [
            'amount' => round((float) $data['amount'], 2),
            'currency' => $transaction->meta['currency'] ?? 'SAR',
            'customer_initiated' => false,
            'save_card' => false,
            'payment_agreement' => ['id' => $card['agreement_id']],
            'description' => $data['description'],
            'reference' => ['transaction' => $transaction->transaction_no, 'order' => $transaction->transaction_no],
            'customer' => ['id' => $card['customer_id']],
            'source' => ['id' => $token->json('id')],
            'post' => ['url' => PaymentCallbackUrl::forTransaction($transaction, true)],
            'redirect' => ['url' => PaymentCallbackUrl::forTransaction($transaction)],
        ]);
        if (! $response->successful()) {
            // A server error may follow a created charge: leave it pending for the webhook / status check.
            if ($response->serverError() || $response->status() === 429) {
                return ['status' => 'pending'];
            }

            return ['status' => 'failed', 'message' => (string) ($response->json('errors.0.description') ?? __('Payment failed.'))];
        }
        $charge = $response->json();
        if (is_string($charge['id'] ?? null)) {
            $transaction->update(['gateway_reference' => $charge['id']]);
        }

        return match ($charge['status'] ?? null) {
            'CAPTURED' => ['status' => 'paid'],
            'ABANDONED', 'CANCELLED', 'FAILED', 'DECLINED', 'RESTRICTED', 'VOID', 'TIMEDOUT' => ['status' => 'failed', 'message' => (string) ($charge['response']['message'] ?? __('Payment failed.'))],
            default => ['status' => 'pending'],
        };
    }

    private function rememberSavedCard(\App\Models\WalletTransaction $transaction, array $charge): void
    {
        $card = array_filter([
            'gateway' => 'tap',
            'customer_id' => $charge['customer']['id'] ?? null,
            'card_id' => $charge['payment_agreement']['contract']['id'] ?? $charge['card']['id'] ?? null,
            'agreement_id' => $charge['payment_agreement']['id'] ?? null,
            'brand' => $charge['card']['brand'] ?? null,
            'last4' => $charge['card']['last_four'] ?? null,
        ]);
        if (isset($card['customer_id'], $card['card_id'], $card['agreement_id'])) {
            $meta = $transaction->meta;
            $meta['saved_card'] = $card;
            $transaction->forceFill(['meta' => $meta])->save();
        }
    }

    /** "+966 50 123 4567" -> Tap's {country_code: "966", number: "501234567"}; null when unusable. */
    public static function phone(?string $mobile): ?array
    {
        $digits = preg_replace('/\D/', '', (string) $mobile);
        if (strlen($digits) < 8) {
            return null;
        }
        foreach (['971', '966', '965', '974', '973', '968', '962', '961', '20', '44', '1'] as $code) {
            if (str_starts_with($digits, $code) && strlen($digits) - strlen($code) >= 7) {
                return ['country_code' => $code, 'number' => substr($digits, strlen($code))];
            }
        }
        // A local Saudi number (05XXXXXXXX).
        return str_starts_with($digits, '05') ? ['country_code' => '966', 'number' => substr($digits, 1)] : null;
    }
}
