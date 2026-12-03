<?php

namespace App\Services\Payments;

use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\Payments\Gateways\CardGatewayManager;
use App\Services\Payments\Gateways\PaymobGateway;
use App\Services\SubscriptionCheckoutService;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class PaymentCallbackService
{
    public function synchronize(WalletTransaction $transaction): WalletTransaction
    {


        if ($transaction->fulfilled_at || $transaction->status === 'rejected') {
            return $transaction;
        }
        if ($transaction->status === 'completed') {
            app(SubscriptionCheckoutService::class)->fulfill($transaction);

            return $transaction->fresh();
        }
        if ($transaction->payment_method === 'card' && $transaction->payment_gateway === 'paymob') {
            return $this->applyPaymobResult($transaction, app(PaymobGateway::class)->inquire($transaction));
        }
        $data = ['transaction' => $transaction, 'gateway_reference' => $transaction->gateway_reference];
        $provider = match (true) {
            $transaction->payment_method === 'card' && in_array($transaction->payment_gateway, ['tap', 'clickpay'], true) => app(CardGatewayManager::class)->driver($transaction->payment_gateway),
            $transaction->payment_method === 'installment' && $transaction->payment_gateway === 'tamara' => app(TamaraPayment::class),
            default => throw new RuntimeException('This payment provider is not configured for confirmation.'),
        };
        $status = $provider->status($data);


        if ($status === 'paid') {
            app(SubscriptionCheckoutService::class)->complete($transaction);
        } elseif ($status === 'failed') {
            app(SubscriptionCheckoutService::class)->fail($transaction, __('Your payment was not completed. Please try again.'));
        }

        return $transaction->fresh();
    }

    public function processPaymobNotification(WalletTransaction $transaction, array $body, mixed $signature): WalletTransaction
    {
        $result = app(PaymobGateway::class)->webhook($transaction, $body, $signature);

        return $this->applyPaymobResult($transaction, $result);
    }

    private function applyPaymobResult(WalletTransaction $transaction, array $result): WalletTransaction
    {
        if ($result['status'] === 'pending') {
            return $transaction->fresh();
        }

        DB::transaction(function () use ($transaction, $result) {
            // Match the lock order in the shared checkout and fulfillment methods.
            User::whereKey($transaction->seller_id)->lockForUpdate()->firstOrFail();
            $locked = WalletTransaction::whereKey($transaction->id)->lockForUpdate()->firstOrFail();
            if ($locked->fulfilled_at || $locked->status !== 'pending') {
                return;
            }

            $checkout = app(SubscriptionCheckoutService::class);
            if ($result['status'] === 'paid') {
                $meta = $locked->meta;
                $meta['paymob_transaction_id'] = $result['transaction_id'];
                $locked->update(['meta' => $meta]);
                $checkout->complete($locked);
            } else {
                $checkout->fail($locked, __('Your payment was not completed. Please try again.'));
            }
        }, 3);

        return $transaction->fresh();
    }
}
