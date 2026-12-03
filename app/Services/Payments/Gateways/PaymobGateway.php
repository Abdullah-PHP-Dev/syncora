<?php

namespace App\Services\Payments\Gateways;

use App\Models\WalletTransaction;
use App\Services\CouponService;
use App\Services\Payments\PaymentCallbackUrl;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

class PaymobGateway extends BaseGateway
{
    private const EXPIRATION = 3600;

    private const HMAC_FIELDS = [
        'amount_cents', 'created_at', 'currency', 'error_occured', 'has_parent_transaction',
        'id', 'integration_id', 'is_3d_secure', 'is_auth', 'is_capture', 'is_refunded',
        'is_standalone_payment', 'is_voided', 'order.id', 'owner', 'pending',
        'source_data.pan', 'source_data.sub_type', 'source_data.type', 'success',
    ];

    public function pay(array $data): array
    {
        $transaction = $data['transaction'];
        $mode = config('services.payment.paymob.mode');
        $settings = $this->settings($mode);
        $keyMode = $mode === 'live' ? 'live' : 'test';
        $ids = array_map('trim', explode(',', (string) ($settings['integration_ids'] ?? '')));
        if (! preg_match('/^(?:sau_)?pk_?'.$keyMode.'[_a-zA-Z0-9-]+$/', $settings['public_key'] ?? '') ||
            ! preg_match('/^(?:sau_)?sk_?'.$keyMode.'[_a-zA-Z0-9-]+$/', $settings['secret_key'] ?? '') ||
            empty($settings['hmac_secret']) || array_filter($ids, fn ($id) => ! $this->isId($id))) {
            return ['status' => 'failed', 'message' => __('Paymob payments are not configured. Please choose another payment method.')];
        }

        $amount = CouponService::minor($transaction->amount);
        if (($transaction->meta['currency'] ?? null) !== 'SAR' || $amount <= 0) {
            return ['status' => 'failed', 'message' => __('Paymob requires a positive payment amount in SAR.')];
        }
        $user = $data['user'];
        $phone = trim((string) $user->mobile) ?: '00966598166133';

        $ids = array_values(array_unique(array_map('intval', $ids)));
        $browser = PaymentCallbackUrl::forTransaction($transaction);
        $notification = PaymentCallbackUrl::forTransaction($transaction, true);
        $reference = $transaction->transaction_no.'-'.Str::uuid();
        $transaction->update(['meta' => array_merge($transaction->meta, [
            'paymob_reference' => $reference,
            'paymob_mode' => $mode,
            'paymob_integration_ids' => $ids,
        ])]);
        [$firstName, $lastName] = array_pad(preg_split('/\s+/', trim($user->name), 2), 2, 'NA');
        $description = $data['bundle']->name.' / '.$data['cycle'];
        $response = $this->post('/v1/intention/', [
            'amount' => $amount,
            'currency' => 'SAR',
            'payment_methods' => $ids,
            'items' => [['name' => $description, 'amount' => $amount, 'quantity' => 1]],
            'billing_data' => [
                'first_name' => $firstName, 'last_name' => $lastName, 'email' => $user->email,
                'phone_number' => $phone, 'country' => 'SAU', 'city' => 'NA', 'state' => 'NA',
                'street' => 'NA', 'building' => 'NA', 'floor' => 'NA', 'apartment' => 'NA',
            ],
            'special_reference' => $reference,
            'expiration' => self::EXPIRATION,
            'notification_url' => $notification,
            'redirection_url' => $browser,
        ], $settings['secret_key']);

        if (in_array($response->status(), [400, 401, 403, 404, 422], true)) {
            return ['status' => 'failed', 'message' => __('Payment gateway could not create checkout.')];
        }

        $orderId = $response->json('intention_order_id');
        $clientSecret = $response->json('client_secret');
        if (! $response->successful() || ! $this->isId($orderId) || ! is_string($clientSecret) || $clientSecret === '') {
            throw new RuntimeException('Paymob did not return a usable checkout intention.');
        }
        $transaction->update([
            'gateway_reference' => (string) $orderId,
            'expires_at' => now()->addSeconds(self::EXPIRATION),
        ]);

        return [
            'status' => 'pending',
            'redirect_url' => $this->baseUrl().'/unifiedcheckout/?'.http_build_query([
                'publicKey' => $settings['public_key'], 'clientSecret' => $clientSecret,
            ], '', '&', PHP_QUERY_RFC3986),
            'transaction_id' => $transaction->id,
            'session_id' => (string) $orderId,
        ];
    }

    public function verify(array $data): bool
    {
        return isset($data['transaction']) && $this->status($data) === 'paid';
    }

    public function status(array $data): string
    {
        return $this->inquire($data['transaction'])['status'];
    }

    public function webhook(WalletTransaction $transaction, array $body, mixed $signature): array
    {
        $payment = $body['obj'] ?? null;
        $settings = $this->settings($transaction->meta['paymob_mode'] ?? null);
        $secret = $settings['hmac_secret'] ?? null;
        abort_unless(is_array($payment) && ($body['type'] ?? null) === 'TRANSACTION' &&
            $this->validHmac($payment, $signature, $secret), 401);

        return $this->matchPayment($transaction, $payment, true);
    }

    public function inquire(WalletTransaction $transaction): array
    {
        $apiKey = $this->settings($transaction->meta['paymob_mode'] ?? null)['api_key'] ?? null;
        if (! $apiKey || ! $transaction->gateway_reference) {
            return ['status' => 'pending'];
        }

        $auth = $this->post('/api/auth/tokens', ['api_key' => $apiKey]);
        $token = $auth->json('token');
        if (! $auth->successful() || ! is_string($token) || $token === '') {
            throw new RuntimeException('Paymob inquiry authentication failed.');
        }

        $response = $this->post('/api/ecommerce/orders/transaction_inquiry', [
            'auth_token' => $token, 'order_id' => $transaction->gateway_reference,
        ]);
        if ($response->status() === 404) {
            return ['status' => 'pending'];
        }
        $payment = $response->json();
        if (! $response->successful() || ! is_array($payment)) {
            throw new RuntimeException('Paymob transaction inquiry failed.');
        }

        return $this->matchPayment($transaction, $payment);
    }

    private function matchPayment(WalletTransaction $transaction, array $payment, bool $webhook = false): array
    {
        $orderId = data_get($payment, 'order.id');
        $integration = $payment['integration_id'] ?? null;
        abort_unless($transaction->gateway_reference, 503);
        abort_unless(
            $this->isId($orderId) && (string) $orderId === $transaction->gateway_reference &&
            is_string($transaction->meta['paymob_reference'] ?? null) &&
            data_get($payment, 'order.merchant_order_id') === $transaction->meta['paymob_reference'] &&
            ($payment['currency'] ?? null) === 'SAR' && ($transaction->meta['currency'] ?? null) === 'SAR' &&
            $this->isId($integration) && in_array((int) $integration, $transaction->meta['paymob_integration_ids'] ?? [], true) &&
            $this->isId($payment['id'] ?? null),
            422
        );

        // Refund and void notifications can have a different amount than the original payment.
        if (($payment['is_voided'] ?? null) === true || ($payment['is_refunded'] ?? null) === true ||
            (($payment['has_parent_transaction'] ?? null) === true && ($payment['is_capture'] ?? null) === false)) {
            return ['status' => 'pending'];
        }

        $amount = $payment['amount_cents'] ?? null;
        abort_unless($this->isId($amount) && (string) $amount === (string) CouponService::minor($transaction->amount), 422);

        $isSale = ($payment['is_standalone_payment'] ?? null) === true && ($payment['is_auth'] ?? null) === false;
        $isCapture = ($payment['is_capture'] ?? null) === true;
        if (($payment['pending'] ?? null) !== false || (! $isSale && ! $isCapture)) {
            return ['status' => 'pending'];
        }
        if (($payment['success'] ?? null) === true && ($payment['is_voided'] ?? null) === false &&
            ($payment['is_refunded'] ?? null) === false && ($payment['error_occured'] ?? false) === false) {
            return ['status' => 'paid', 'transaction_id' => (string) $payment['id']];
        }

        // An intention can have multiple attempts. Check the latest attempt after expiry
        // before releasing the checkout and its coupon reservation.
        return ['status' => ! $webhook && ($payment['success'] ?? null) === false &&
            $transaction->expires_at?->isPast() ? 'failed' : 'pending'];
    }

    private function validHmac(array $payment, mixed $signature, ?string $secret): bool
    {
        if (! $secret || ! is_string($signature) || ! preg_match('/\A[a-f0-9]{128}\z/', $signature)) {
            return false;
        }

        $message = '';
        foreach (self::HMAC_FIELDS as $field) {
            if (! Arr::has($payment, $field)) {
                return false;
            }
            $value = data_get($payment, $field);
            if (! is_scalar($value) && $value !== null) {
                return false;
            }
            $message .= match ($value) {
                true => 'true',
                false => 'false',
                null => '',
                default => (string) $value,
            };
        }

        return hash_equals(hash_hmac('sha512', $message, $secret), $signature);
    }

    private function settings(?string $mode): array
    {
        return in_array($mode, ['test', 'live'], true) ? config('services.payment.paymob.'.$mode, []) : [];
    }

    private function isId(mixed $value): bool
    {
        return (is_int($value) || is_string($value)) && preg_match('/\A[1-9][0-9]*\z/', (string) $value) === 1;
    }

    private function baseUrl(): string
    {
        return rtrim(config('services.payment.paymob.base_url'), '/');
    }

    private function post(string $path, array $payload, ?string $secret = null): Response
    {
        $client = Http::baseUrl($this->baseUrl())->acceptJson()->asJson()
            ->withoutRedirecting()->connectTimeout(10)->timeout(30);
        if ($secret !== null) {
            $client->withToken($secret, 'Token');
        }

        try {
            return $client->post($path, $payload);
        } catch (ConnectionException) {
            throw new RuntimeException('Paymob API connection timed out or was unavailable.');
        }
    }
}
