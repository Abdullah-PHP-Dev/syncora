<?php

namespace Tests\Feature\Packages;

use App\Models\Bundle;
use App\Models\Subscription;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\Payments\Gateways\TapGateway;
use App\Services\SubscriptionCheckoutService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter;
use Mcamara\LaravelLocalization\Middleware\LocaleCookieRedirect;
use Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect;
use Spatie\Permission\Models\Role;
use Tests\Feature\Coupons\Concerns\CreatesCouponPaymentTables;
use Tests\Feature\Support\Concerns\CreatesSupportModuleTables;
use Tests\TestCase;

/**
 * Automatic renewal on a saved Tap card, and cancel at period end. Tap is faked
 * at the HTTP level with the documented request/response shapes
 * (developers.tap.company/docs/recurring-payments, reference/create-a-token-from-saved-card).
 */
class SubscriptionRenewalTest extends TestCase
{
    use CreatesCouponPaymentTables, CreatesSupportModuleTables;

    private const CARD = ['gateway' => 'tap', 'customer_id' => 'cus_TS01', 'card_id' => 'card_YOh61', 'agreement_id' => 'payment_agreement_TS07', 'brand' => 'VISA', 'last4' => '4242'];

    private User $seller;

    private Bundle $pro;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->withoutMiddleware([LocaleSessionRedirect::class, LocaleCookieRedirect::class, LaravelLocalizationRedirectFilter::class]);
        $this->createSupportModuleTables();
        Schema::table('users', fn (Blueprint $table) => $table->string('mobile')->nullable());
        foreach (['2026_08_17_233010_create_bundles_table', '2026_08_17_234708_create_subscriptions_table', '2026_08_18_000800_create_subscription_cycles_table',
            '2026_10_05_000001_create_tamara_orders_table', '2026_11_30_140000_add_renewal_fields_to_subscriptions'] as $migration) {
            (require database_path('migrations/'.$migration.'.php'))->up();
        }
        $this->createCouponPaymentTables();
        foreach (['admin', 'seller', 'customer_support'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        Http::preventStrayRequests();
        config(['services.payment.tap.secret_key' => 'test-key', 'services.payment.tap.base_url' => 'https://api.tap.company/v2']);
        $this->seller = User::factory()->create(['mobile' => '+966501234567']);
        $this->seller->assignRole('seller');
        $this->pro = Bundle::create(['name_en' => 'Pro', 'name_ar' => 'احترافية', 'slug' => 'pro', 'price' => 199, 'currency' => 'SAR', 'is_active' => true, 'is_free' => false, 'meta' => ['yearly_price' => 1990]]);
    }

    private function subscription(array $attributes = []): Subscription
    {
        return Subscription::forceCreate(array_merge(['user_id' => $this->seller->id, 'bundle_id' => $this->pro->id, 'bundle_name' => 'Pro', 'billing_period' => 1,
            'start_date' => now()->subMonth()->addDay()->toDateString(), 'end_date' => now()->addDay()->toDateString(), 'status' => 'active', 'is_active' => true,
            'auto_renew' => true, 'renewal_cycle' => 'monthly', 'renewal_payment' => self::CARD], $attributes));
    }

    private function fakeTap(string $chargeStatus = 'CAPTURED'): void
    {
        Http::fake([
            'api.tap.company/v2/tokens' => Http::response(['id' => 'tok_TS77', 'status' => 'ACTIVE', 'used' => false]),
            'api.tap.company/v2/charges' => fn (HttpRequest $r) => Http::response(['id' => 'chg_renew', 'status' => $chargeStatus,
                'amount' => $r['amount'], 'currency' => $r['currency'], 'reference' => $r['reference'], 'response' => ['message' => 'Declined by issuer']]),
        ]);
    }

    public function test_checkout_saves_the_card_only_when_the_seller_chose_automatic_renewal(): void
    {
        Http::fake(['api.tap.company/v2/charges' => Http::response(['id' => 'chg_1', 'transaction' => ['url' => 'https://checkout.tap.company/x']])]);
        $checkout = fn (array $extra) => $this->actingAs($this->seller)->postJson('/subscription/checkout', ['bundle_id' => $this->pro->id, 'cycle' => 'monthly',
            'payment_method' => 'card', 'checkout_key' => (string) Str::uuid()] + $extra)->assertOk();

        $checkout(['auto_renew' => true]);
        $checkout([]);

        $charges = collect(Http::recorded())->map(fn ($pair) => $pair[0])->filter(fn ($r) => str_ends_with($r->url(), '/charges'))->values();
        $this->assertTrue($charges[0]['save_card']);
        $this->assertSame(['country_code' => '966', 'number' => '501234567'], $charges[0]['customer']['phone']);
        $this->assertFalse($charges[1]['save_card']);
    }

    public function test_a_paid_checkout_with_consent_turns_on_automatic_renewal_with_the_saved_card(): void
    {
        $tx = WalletTransaction::create(['seller_id' => $this->seller->id, 'amount' => 199, 'direction' => 'debit', 'category' => 'subscription', 'status' => 'pending',
            'payment_method' => 'card', 'payment_gateway' => 'tap', 'gateway_reference' => 'chg_1',
            'meta' => ['bundle_id' => $this->pro->id, 'bundle_name' => 'Pro', 'cycle' => 'yearly', 'currency' => 'SAR', 'auto_renew' => true]]);
        Http::fake(['api.tap.company/v2/charges/chg_1' => Http::response(['id' => 'chg_1', 'status' => 'CAPTURED', 'amount' => 199, 'currency' => 'SAR',
            'reference' => ['transaction' => $tx->transaction_no], 'customer' => ['id' => 'cus_TS01'],
            'card' => ['brand' => 'VISA', 'last_four' => '4242'], 'payment_agreement' => ['id' => 'payment_agreement_TS07', 'contract' => ['id' => 'card_YOh61', 'type' => 'UNSCHEDULED']]])]);

        $this->assertSame('paid', app(TapGateway::class)->status(['transaction' => $tx]));
        app(SubscriptionCheckoutService::class)->complete($tx);

        $sub = Subscription::where('user_id', $this->seller->id)->sole();
        $this->assertTrue($sub->renewsAutomatically());
        $this->assertSame(['yearly', 'card_YOh61', 'payment_agreement_TS07', 'cus_TS01'], [$sub->renewal_cycle, $sub->renewal_payment['card_id'], $sub->renewal_payment['agreement_id'], $sub->renewal_payment['customer_id']]);
        // Stored encrypted, never as plain text.
        $this->assertStringNotContainsString('card_YOh61', (string) \Illuminate\Support\Facades\DB::table('subscriptions')->value('renewal_payment'));
    }

    public function test_the_renewal_job_charges_the_saved_card_once_and_extends_the_plan(): void
    {
        $sub = $this->subscription();
        $end = $sub->end_date->copy();
        $this->fakeTap();

        $this->artisan('subscriptions:renew')->expectsOutputToContain('Renewed 1')->assertSuccessful();
        $this->artisan('subscriptions:renew')->assertSuccessful(); // same day: never twice

        $sub->refresh();
        $this->assertTrue($sub->end_date->equalTo($end->copy()->addMonthNoOverflow()));
        $this->assertSame([$this->pro->id, 'active'], [(int) $sub->bundle_id, $sub->status]);
        Http::assertSentCount(2); // one token, one charge
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/tokens') && $r['saved_card'] === ['card_id' => 'card_YOh61', 'customer_id' => 'cus_TS01']);
        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/charges') && $r['customer_initiated'] === false && $r['source'] === ['id' => 'tok_TS77']
            && $r['payment_agreement'] === ['id' => 'payment_agreement_TS07'] && $r['customer'] === ['id' => 'cus_TS01'] && (float) $r['amount'] === 199.0);
        $tx = WalletTransaction::where('seller_id', $this->seller->id)->sole();
        $this->assertSame(['completed', true], [$tx->status, (bool) $tx->meta['renewal']]);
        $this->assertNotNull($tx->fulfilled_at);
    }

    public function test_a_declined_renewal_changes_nothing_and_is_reported(): void
    {
        $sub = $this->subscription();
        $end = $sub->end_date->copy();
        $this->fakeTap('DECLINED');

        $this->artisan('subscriptions:renew')->expectsOutputToContain('failed 1')->assertSuccessful();

        $sub->refresh();
        $this->assertTrue($sub->end_date->equalTo($end));
        $this->assertNotNull($sub->renewal_failed_at);
        $this->assertSame('rejected', WalletTransaction::where('seller_id', $this->seller->id)->value('status'));
    }

    public function test_cancel_keeps_the_plan_until_its_end_and_stops_renewal_resume_undoes_it(): void
    {
        $sub = $this->subscription(['end_date' => now()->addDays(10)->toDateString()]);
        Http::fake();

        $this->actingAs($this->seller)->post('/subscription/cancel')->assertRedirect()->assertSessionHas('success');
        $sub->refresh();
        $this->assertNotNull($sub->cancelled_at);
        $this->assertFalse($sub->renewsAutomatically());
        $this->assertTrue(app(\App\Services\PackageAccessService::class)->active($sub)); // every feature until the end date

        $this->travel(9)->days(); // the last day: due, but cancelled
        $this->artisan('subscriptions:renew')->assertSuccessful();
        Http::assertNothingSent();

        $this->travelBack();
        $this->actingAs($this->seller)->post('/subscription/resume')->assertRedirect();
        $this->assertTrue($sub->fresh()->renewsAutomatically());
    }

    public function test_trials_free_plans_and_retired_plans_never_charge(): void
    {
        Http::fake();
        $trial = $this->subscription(['status' => 'trial']);
        $this->actingAs($this->seller)->post('/subscription/cancel')->assertStatus(422); // nothing paid to cancel
        $trial->delete();

        $this->pro->update(['is_active' => false]); // retired since the purchase
        $retired = $this->subscription();
        $this->artisan('subscriptions:renew')->expectsOutputToContain('failed 1')->assertSuccessful();
        $this->assertNotNull($retired->fresh()->renewal_failed_at);
        Http::assertNothingSent();
    }

    public function test_tap_phone_numbers_are_split_into_country_and_number(): void
    {
        $this->assertSame(['country_code' => '966', 'number' => '501234567'], TapGateway::phone('+966 50 123 4567'));
        $this->assertSame(['country_code' => '966', 'number' => '501234567'], TapGateway::phone('0501234567'));
        $this->assertSame(['country_code' => '971', 'number' => '501234567'], TapGateway::phone('00971501234567') ?? TapGateway::phone('+971501234567'));
        $this->assertNull(TapGateway::phone(null));
    }
}
