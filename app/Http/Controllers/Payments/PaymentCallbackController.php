<?php

namespace App\Http\Controllers\Payments;

use App\Http\Controllers\Controller;
use App\Models\WalletTransaction;
use App\Services\Payments\PaymentCallbackService;
use App\Services\Payments\PaymentCallbackUrl;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class PaymentCallbackController extends Controller
{
    public function __invoke(Request $request, PaymentCallbackService $payments)
    {
        // Use our URL's correlation values, never the provider's POST body.
        $id = $request->query('transaction');

        $token = $request->query('token');
        if (! is_scalar($id) || ! ctype_digit((string) $id) || ! is_string($token) || strlen($token) !== 64) {
            return response()->view('payments.result', ['status' => 'invalid', 'refreshUrl' => null], 400)
                ->withHeaders($this->headers());
        }
        $transaction = WalletTransaction::find($id);

        abort_unless($transaction && is_string($transaction->meta['callback_token'] ?? null) &&
            hash_equals($transaction->meta['callback_token'], $token), 403);
        abort_unless($transaction->category === 'subscription', 422);
        $notification = $request->query('notification') === '1';
        $paymobNotification = $notification && $transaction->payment_gateway === 'paymob';
        try {
            if ($paymobNotification) {
                abort_unless($request->isMethod('post'), 405);
                // Laravel's input middleware can mutate whitespace and empty strings in signed data.
                $body = json_decode($request->getContent(), true);
                abort_unless(is_array($body), 400);
                $transaction = $payments->processPaymobNotification($transaction, $body, $request->query('hmac'));
            } else {
                $transaction = $payments->synchronize($transaction);
            }
        } catch (Throwable $exception) {
            if ($paymobNotification && $exception instanceof HttpExceptionInterface) {
                $code = $exception->getStatusCode();

                return response()->json(['status' => $code === 503 ? 'pending' : 'invalid'], $code, $this->headers());
            }
            report($exception);
            if ($paymobNotification) {
                return response()->json(['status' => 'pending'], 503, $this->headers());
            }
            // Timeouts and mismatches do not prove payment failure.
            $transaction->refresh();
        }
        $status = $transaction->fulfilled_at ? 'paid' : ($transaction->status === 'rejected' ? 'failed' : 'pending');
        if ($notification) {
            // Retry early notifications and temporarily unavailable confirmations.
            return response()->json(['status' => $status], $status === 'pending' && ! $paymobNotification ? 503 : 200, $this->headers());
        }
        $notice = match ($status) {
            'paid' => ['type' => 'success', 'title' => __('subscriptions.payment_success_title'),
                'message' => __('subscriptions.payment_success')],
            'failed' => ['type' => 'error', 'title' => __('subscriptions.payment_failed_title'),
                'message' => __('subscriptions.payment_failed')],
            default => ['type' => 'warning', 'title' => __('subscriptions.payment_pending_title'),
                'message' => __('subscriptions.payment_pending'),
                'retry' => PaymentCallbackUrl::forTransaction($transaction),
                'retry_label' => __('subscriptions.check_payment')],
        };

        $redirect = redirect()->route('admin.subscription.select', [], $request->isMethod('post') ? 303 : 302)
            ->with('payment_notice', $notice)->withHeaders($this->headers());
        if ($status === 'paid') {
            // GA4 dedupes purchase on transaction_id, so a revisited return link is not double-counted.
            $redirect->with('ga_events', [['purchase', [
                'transaction_id' => (string) ($transaction->transaction_no ?: $transaction->id),
                'value' => round((float) $transaction->amount, 2),
                'currency' => strtoupper((string) ($transaction->meta['currency'] ?? 'SAR')),
                'tax' => round((float) ($transaction->vat ?? 0), 2),
                'payment_type' => (string) $transaction->payment_gateway,
                'items' => [['item_id' => 'subscription', 'item_name' => 'Subscription', 'item_category' => 'subscription']],
            ]]]);
        }

        return $redirect;
    }

    private function headers(): array
    {
        return ['Cache-Control' => 'no-store', 'Referrer-Policy' => 'no-referrer', 'X-Robots-Tag' => 'noindex, nofollow'];
    }
}
