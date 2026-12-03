<?php

namespace Tests\Feature\Payments;

use App\Models\Bundle;
use App\Models\SubscriptionCycle;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\Payments\Gateways\CardGatewayManager;
use App\Services\Payments\Gateways\ClickPayGateway;
use App\Services\Payments\Gateways\PaymobGateway;
use App\Services\Payments\Gateways\TapGateway;
use App\Services\Payments\PaymentCallbackUrl;
use App\Services\SubscriptionCheckoutService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Role;
use Tests\Feature\Coupons\Concerns\CreatesCouponPaymentTables;
use Tests\Feature\Support\Concerns\CreatesSupportModuleTables;
use Tests\TestCase;

class PaymobGatewayTest extends TestCase
{
    use CreatesCouponPaymentTables;
    use CreatesSupportModuleTables;

    private const BASE = 'https://ksa.paymob.com';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->createSupportModuleTables();
        Schema::table('users', fn (Blueprint $table) => $table->string('mobile')->nullable());
        Schema::create('admin_settings', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique();
            $table->text('value')->nullable();
            $table->timestamps();
        });
        foreach (['2026_08_17_233010_create_bundles_table', '2026_08_17_234708_create_subscriptions_table', '2026_08_18_000800_create_subscription_cycles_table'] as $migration) {
            (require database_path('migrations/'.$migration.'.php'))->up();
        }
        $this->createCouponPaymentTables();
        Role::findOrCreate('seller', 'web');
        set_adminSetting('current_payment_gateway', 'paymob');
        config([
            'services.payment.paymob.base_url' => self::BASE,
            'services.payment.paymob.mode' => 'test',
            'services.payment.paymob.test' => [
                'public_key' => 'sau_pk_test_example', 'secret_key' => 'sau_sk_test_example',
                'hmac_secret' => 'test-hmac-secret', 'integration_ids' => '6731, 6741',
            ],
        ]);
        Http::preventStrayRequests();
        Http::fake([
            self::BASE.'/v1/intention/' => Http::response(['intention_order_id' => 4778239, 'client_secret' => 'session+secret'], 201),
        ]);
    }

    public static function providers(): array
    {
        return [
            ['clickpay', ClickPayGateway::class],
            ['tap', TapGateway::class],
            ['paymob', PaymobGateway::class],
        ];
    }

    #[DataProvider('providers')]
    public function test_gateway_resolves_from_the_database(string $name, string $class): void
    {
        set_adminSetting('current_payment_gateway', $name);
        $this->assertDatabaseHas('admin_settings', ['key' => 'current_payment_gateway', 'value' => $name]);

        $manager = app(CardGatewayManager::class);
        $this->assertSame($name, $manager->selectedGateway());
        $this->assertInstanceOf($class, $manager->driver($manager->selectedGateway()));
    }

    public function test_checkout_creates_a_sar_intention_and_returns_unified_checkout(): void
    {
        $transaction = $this->checkout();

        $this->assertSame('paymob', $transaction->payment_gateway);
        $this->assertSame('4778239', $transaction->gateway_reference);
        $this->assertSame('pending', $transaction->status);
        $this->assertSame(self::BASE.'/unifiedcheckout/?publicKey=sau_pk_test_example&clientSecret=session%2Bsecret', $transaction->meta['redirect_url']);
        $this->assertSame('/callback/payment', parse_url(PaymentCallbackUrl::forTransaction($transaction), PHP_URL_PATH));
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request->url() === self::BASE.'/v1/intention/' &&
            $request->hasHeader('Authorization', 'Token sau_sk_test_example') &&
            $request['amount'] === 3430 && $request['currency'] === 'SAR' &&
            $request['items'][0]['amount'] === 3430 && $request['payment_methods'] === [6731, 6741] &&
            $request['special_reference'] === $transaction->meta['paymob_reference'] &&
            $request['notification_url'] === PaymentCallbackUrl::forTransaction($transaction, true) &&
            $request['redirection_url'] === PaymentCallbackUrl::forTransaction($transaction) &&
            $request['billing_data']['phone_number'] === '+966500000000');
    }

    public function test_checkout_uses_fallback_phone_without_changing_the_seller_profile(): void
    {
        $result = $this->startCheckout(null);

        $this->assertTrue($result['success']);
        $this->assertNull(User::sole()->mobile);
        Http::assertSent(fn (Request $request) => $request['billing_data']['phone_number'] === '00966598166133');
    }

    public function test_signed_sale_after_switching_defaults_fulfills_exactly_once(): void
    {
        $transaction = $this->checkout();
        set_adminSetting('current_payment_gateway', 'clickpay');
        config(['services.payment.paymob.mode' => 'live', 'services.payment.paymob.test.integration_ids' => '1111']);

        $this->notify($transaction, $this->payment($transaction))->assertOk()->assertJsonPath('status', 'paid');
        $this->notify($transaction, $this->payment($transaction))->assertOk()->assertJsonPath('status', 'paid');

        $this->assertSame('completed', $transaction->fresh()->status);
        $this->assertSame('2556706', $transaction->fresh()->meta['paymob_transaction_id']);
        $this->assertSame(1, SubscriptionCycle::count());
        Http::assertSentCount(1);
    }

    public function test_browser_status_and_pending_or_authorization_callbacks_cannot_complete_payment(): void
    {
        $transaction = $this->checkout();

        $this->get(PaymentCallbackUrl::forTransaction($transaction).'&success=true')
            ->assertRedirect(route('admin.subscription.select'))->assertSessionHas('payment_notice.type', 'warning');

        foreach ([['pending' => true], ['is_auth' => true], ['success' => false]] as $changes) {
            $this->notify($transaction, $this->payment($transaction, $changes))
                ->assertOk()->assertJsonPath('status', 'pending');
        }
        $this->assertSame('pending', $transaction->fresh()->status);
        $this->assertSame(0, SubscriptionCycle::count());
    }

    public function test_declined_attempt_can_be_followed_by_a_successful_attempt(): void
    {
        $transaction = $this->checkout();

        $this->notify($transaction, $this->payment($transaction, ['success' => false]))->assertOk();
        $this->notify($transaction, $this->payment($transaction, ['id' => 2556707]))->assertOk()->assertJsonPath('status', 'paid');
        $this->assertSame('2556707', $transaction->fresh()->meta['paymob_transaction_id']);
    }

    public function test_explicit_capture_can_complete_a_payment(): void
    {
        $transaction = $this->checkout();

        $this->notify($transaction, $this->payment($transaction, [
            'is_standalone_payment' => false, 'has_parent_transaction' => true, 'is_capture' => true,
        ]))->assertOk()->assertJsonPath('status', 'paid');
        $this->assertSame(1, SubscriptionCycle::count());
    }

    public function test_connection_failure_leaves_the_checkout_pending_without_retrying_the_intention(): void
    {
        config(['services.payment.paymob.base_url' => 'https://paymob.example']);
        $attempts = 0;
        $connectionFailure = Http::failedConnection();
        Http::fake(['https://paymob.example/v1/intention/' => function (Request $request) use (&$attempts, $connectionFailure) {
            $attempts++;

            return $connectionFailure($request);
        }]);

        $result = $this->startCheckout();

        $this->assertSame(1, $attempts);
        $this->assertTrue($result['pending']);
        $this->assertFalse($result['retryable']);
        $this->assertSame('pending', WalletTransaction::sole()->status);
        $this->assertNull(WalletTransaction::sole()->gateway_reference);
        $this->assertSame(0, SubscriptionCycle::count());
    }

    public function test_reconciliation_marks_a_declined_expired_checkout_failed(): void
    {
        $transaction = $this->checkout();
        config(['services.payment.paymob.test.api_key' => 'inquiry-key']);
        Http::fake([
            self::BASE.'/api/auth/tokens' => Http::response(['token' => 'inquiry-token']),
            self::BASE.'/api/ecommerce/orders/transaction_inquiry' => Http::response($this->payment($transaction, ['success' => false])),
        ]);
        set_adminSetting('current_payment_gateway', 'tap');
        $this->travel(61)->minutes();

        $this->get(PaymentCallbackUrl::forTransaction($transaction))
            ->assertRedirect(route('admin.subscription.select'))->assertSessionHas('payment_notice.type', 'error');
        $this->assertSame('rejected', $transaction->fresh()->status);
        $this->assertSame(0, SubscriptionCycle::count());
        Http::assertSent(fn (Request $request) => $request->url() === self::BASE.'/api/ecommerce/orders/transaction_inquiry' &&
            $request['order_id'] === '4778239' && $request['auth_token'] === 'inquiry-token');
    }

    public function test_invalid_hmac_and_signed_mismatches_are_rejected(): void
    {
        $transaction = $this->checkout();
        $payment = $this->payment($transaction);
        $this->notify($transaction, $payment, str_repeat('0', 128))->assertUnauthorized();
        $this->notify($transaction, $payment, $this->signature($payment), ['amount_cents' => 1])->assertUnauthorized();

        foreach ([
            ['amount_cents' => 3431],
            ['currency' => 'USD'],
            ['integration_id' => 1234],
            ['order' => ['id' => 1, 'merchant_order_id' => $transaction->meta['paymob_reference']]],
            ['order' => ['id' => 4778239, 'merchant_order_id' => 'different']],
        ] as $changes) {
            $this->notify($transaction, $this->payment($transaction, $changes))->assertUnprocessable();
        }

        $this->assertSame('pending', $transaction->fresh()->status);
        $this->assertSame(0, SubscriptionCycle::count());
    }

    private function checkout(): WalletTransaction
    {
        $result = $this->startCheckout();
        $this->assertTrue($result['success'] ?? false, json_encode($result));

        return WalletTransaction::findOrFail($result['transaction_id']);
    }

    private function startCheckout(?string $mobile = '+966500000000'): array
    {
        $user = User::factory()->create(['name' => 'Test Buyer', 'mobile' => $mobile]);
        $user->assignRole('seller');
        $bundle = Bundle::create(['name_en' => 'Pro', 'name_ar' => 'Pro', 'slug' => 'pro',
            'price' => 34.30, 'currency' => 'SAR', 'is_active' => true, 'is_free' => false]);

        return app(SubscriptionCheckoutService::class)->start($user, $bundle, 'monthly', 'card');
    }

    private function payment(WalletTransaction $transaction, array $changes = []): array
    {
        return array_replace([
            'amount_cents' => 3430, 'created_at' => '2020-03-25T18:39:44.719228', 'currency' => 'SAR',
            'error_occured' => false, 'has_parent_transaction' => false, 'id' => 2556706, 'integration_id' => 6741,
            'is_3d_secure' => true, 'is_auth' => false, 'is_capture' => false, 'is_refunded' => false,
            'is_standalone_payment' => true, 'is_voided' => false,
            'order' => ['id' => 4778239, 'merchant_order_id' => $transaction->meta['paymob_reference']],
            'owner' => 4705, 'pending' => false, 'source_data' => ['pan' => '2346', 'sub_type' => 'MasterCard', 'type' => 'card'],
            'success' => true,
        ], $changes);
    }

    private function signature(array $payment): string
    {
        $bool = static fn (bool $value) => $value ? 'true' : 'false';
        $message = sprintf('%d%s%s%s%s%d%d%s%s%s%s%s%s%d%d%s%s%s%s%s',
            $payment['amount_cents'], $payment['created_at'], $payment['currency'], $bool($payment['error_occured']),
            $bool($payment['has_parent_transaction']), $payment['id'], $payment['integration_id'], $bool($payment['is_3d_secure']),
            $bool($payment['is_auth']), $bool($payment['is_capture']), $bool($payment['is_refunded']),
            $bool($payment['is_standalone_payment']), $bool($payment['is_voided']), $payment['order']['id'], $payment['owner'],
            $bool($payment['pending']), $payment['source_data']['pan'], $payment['source_data']['sub_type'],
            $payment['source_data']['type'], $bool($payment['success']));

        return hash_hmac('sha512', $message, 'test-hmac-secret');
    }

    private function notify(WalletTransaction $transaction, array $payment, ?string $signature = null, array $tamper = [])
    {
        $url = PaymentCallbackUrl::forTransaction($transaction, true).'&hmac='.($signature ?? $this->signature($payment));

        return $this->postJson($url, ['type' => 'TRANSACTION', 'obj' => array_replace($payment, $tamper)]);
    }
}
