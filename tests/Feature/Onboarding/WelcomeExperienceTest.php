<?php

namespace Tests\Feature\Onboarding;

use App\Models\Bundle;
use App\Models\Coupon;
use App\Models\User;
use App\Services\CouponService;
use App\Services\Onboarding\WelcomeExperience;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter;
use Mcamara\LaravelLocalization\Middleware\LocaleCookieRedirect;
use Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect;
use Spatie\Permission\Models\Role;
use Tests\Feature\Coupons\Concerns\CreatesCouponPaymentTables;
use Tests\Feature\Support\Concerns\CreatesSupportModuleTables;
use Tests\TestCase;

/** The one-time welcome modal: when it appears, and which coupons it may announce. */
class WelcomeExperienceTest extends TestCase
{
    use CreatesCouponPaymentTables;
    use CreatesSupportModuleTables;

    private User $user;

    private Bundle $basic;

    private Bundle $pro;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->withoutMiddleware([LocaleSessionRedirect::class, LocaleCookieRedirect::class, LaravelLocalizationRedirectFilter::class]);
        $this->createSupportModuleTables();
        if (! Schema::hasColumn('users', 'mobile')) {
            Schema::table('users', fn (Blueprint $table) => $table->string('mobile')->nullable());
        }
        foreach (['2026_08_17_233010_create_bundles_table', '2026_08_17_234708_create_subscriptions_table', '2026_08_18_000800_create_subscription_cycles_table', '2026_11_26_100000_create_email_verification_codes_table'] as $migration) {
            (require database_path('migrations/'.$migration.'.php'))->up();
        }
        $this->createCouponPaymentTables();
        if (! Schema::hasTable('social_accounts')) {
            Schema::create('social_accounts', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('user_id');
                $table->string('platform')->nullable();
                $table->text('access_token')->nullable();
                $table->boolean('is_token_valid')->default(true);
                $table->boolean('has_posting_permission')->default(false);
                $table->boolean('has_messaging_permission')->default(false);
                $table->json('enabled_capabilities')->nullable();
                $table->unsignedBigInteger('social_connection_id')->nullable();
                $table->timestamps();
            });
            Schema::create('social_connections', function (Blueprint $table) {
                $table->id();
                $table->string('status')->nullable();
            });
        }
        foreach (['admin', 'seller', 'customer_support'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        Mail::fake();
        $this->user = $this->seller();
        $this->basic = $this->bundle('Basic', 79, 790, 1);
        $this->pro = $this->bundle('Pro', 199, 1990, 2);
    }

    private function seller(): User
    {
        $user = User::factory()->create();
        $user->assignRole('seller');

        return $user;
    }

    private function bundle(string $name, float $price, float $yearly, int $order): Bundle
    {
        return Bundle::create(['name_en' => $name, 'name_ar' => $name, 'slug' => strtolower($name), 'price' => $price, 'currency' => 'SAR', 'is_active' => true, 'is_free' => false, 'sort_order' => $order, 'meta' => ['yearly_price' => $yearly]]);
    }

    private function coupon(string $code, float $value, array $attributes = []): Coupon
    {
        $counters = Arr::only($attributes, ['claimed_count', 'claimed_discount']);
        $coupon = Coupon::create(array_replace(['code' => $code, 'name' => $code, 'type' => 'percentage', 'value' => $value, 'currency' => 'SAR', 'minimum_amount' => 0, 'per_user_limit' => 1, 'cycles' => ['monthly', 'yearly'], 'is_active' => true, 'allow_yearly_discount' => true], Arr::except($attributes, array_keys($counters))));
        $coupon->forceFill($counters)->save();

        return $coupon;
    }

    private function codes(?User $user = null): array
    {
        return array_map(fn ($offer) => $offer['coupon']->code, app(CouponService::class)->bestOffers($user ?? $this->user));
    }

    private function welcome(?User $user = null): ?array
    {
        $user ??= $this->user;
        app(WelcomeExperience::class)->arm($user);

        return app(WelcomeExperience::class)->pending($user);
    }

    private function modalHtml(): string
    {
        return view('layouts.partials.welcome-modal')->render();
    }

    public function test_registration_arms_the_welcome_and_it_waits_for_email_verification(): void
    {
        config(['notifications.verification_since' => now()->subDay()->toDateString()]);
        Bundle::create(['slug' => 'free', 'name_en' => 'Free', 'name_ar' => 'Free', 'is_free' => true, 'is_active' => true, 'meta' => ['trial_days' => 15]]);
        $this->post(route('register'), ['name' => 'Sara', 'email' => 'sara@example.com', 'mobile' => '+966551234567', 'password' => 'Password-123!', 'password_confirmation' => 'Password-123!'])
            ->assertRedirect(route('verification.notice'));
        $user = User::where('email', 'sara@example.com')->firstOrFail();

        $this->assertStringNotContainsString('welcome-modal', $this->modalHtml());
        $user->markEmailAsVerified();
        $this->actingAs($user->fresh());
        $this->assertStringContainsString('id="welcome-modal"', $this->modalHtml());
        // A page the browser dropped does not use the welcome up; being seen does.
        $this->assertStringContainsString('id="welcome-modal"', $this->modalHtml());
        $this->post(route('welcome.seen'))->assertNoContent();
        $this->assertStringNotContainsString('welcome-modal', $this->modalHtml());
    }

    public function test_a_failed_registration_never_arms_it(): void
    {
        $this->post(route('register'), ['name' => 'Sara', 'email' => 'sara@example.com', 'mobile' => 'bad', 'password' => 'Password-123!', 'password_confirmation' => 'Password-123!'])->assertSessionHasErrors('mobile');
        $this->assertGuest();
        $this->assertNull(Cache::get('welcome-modal:'.($this->user->id + 1)));
    }

    public function test_existing_users_and_guests_never_see_it(): void
    {
        $this->assertSame('', trim($this->modalHtml()));
        $this->actingAs($this->user);
        $this->assertSame('', trim($this->modalHtml()));
    }

    public function test_the_preview_link_only_works_on_a_local_machine(): void
    {
        $this->actingAs($this->user);
        request()->query->set('welcome', 'preview');
        $this->assertSame('', trim($this->modalHtml()));
        $this->app['env'] = 'local';
        $this->assertStringContainsString('id="welcome-modal"', $this->modalHtml());
        $this->app['env'] = 'testing';
    }

    public function test_it_is_welcoming_without_any_coupon(): void
    {
        $welcome = $this->welcome();
        $this->assertSame([], $welcome['offers']);
        $this->assertSame($this->user->name, $welcome['name']);
        $this->assertSame(route('admin.subscription.select'), $welcome['urls']['plans']);
        foreach ($welcome['images'] as $image) {
            $this->assertFileExists(public_path(parse_url($image, PHP_URL_PATH)));
        }
        $this->assertSame(route('admin.connections.index'), $welcome['urls']['start']);
        $this->assertSame('Socialeaz!', $welcome['labels']['title_accent']);
    }

    public function test_unusable_coupons_are_never_announced(): void
    {
        foreach ([
            ['is_active' => false], ['starts_at' => now()->addDay()], ['ends_at' => now()->subSecond()],
            ['usage_limit' => 5, 'claimed_count' => 5], ['discount_budget' => 10, 'claimed_discount' => 10],
            ['currency' => 'USD'], ['bundle_ids' => [999]], ['minimum_amount' => 99999], ['seller_ids' => [$this->user->id + 50]],
        ] as $i => $restriction) {
            $coupon = $this->coupon('BLOCKED'.$i, 90, $restriction);
            $this->assertSame([], $this->codes(), json_encode($restriction));
            $coupon->forceDelete();
        }
        $this->coupon('ARCHIVED', 90)->delete();
        $this->assertSame([], $this->codes());
    }

    public function test_the_best_coupon_wins_for_each_billing_cycle(): void
    {
        $this->coupon('SMALL', 10);
        $this->coupon('MONTH30', 30, ['cycles' => ['monthly']]);
        $this->coupon('YEAR50', 50, ['cycles' => ['yearly']]);
        $this->coupon('OLD90', 90, ['ends_at' => now()->subDay()]);
        $this->coupon('FIXED5', 5, ['type' => 'fixed']);
        $this->assertSame(['monthly' => 'MONTH30', 'yearly' => 'YEAR50'], $this->codes());

        $offers = $this->welcome()['offers'];
        $this->assertSame(['30%', '50%'], array_column($offers, 'value'));
        $this->assertSame(['Monthly plan', 'Annual plan'], array_column($offers, 'cycle'));
    }

    public function test_one_coupon_for_both_cycles_is_one_card_with_its_real_limits(): void
    {
        $this->coupon('PRO20', 20, ['bundle_ids' => [$this->pro->id], 'maximum_discount' => 100, 'ends_at' => now()->addWeek()]);
        $offers = $this->welcome()['offers'];
        $this->assertCount(1, $offers);
        $this->assertSame('Monthly and annual plans', $offers[0]['cycle']);
        $this->assertSame('Up to 100 SAR', $offers[0]['notes'][0]);
        $this->assertSame('For Pro', $offers[0]['notes'][1]);
        $this->assertCount(3, $offers[0]['notes']);
    }

    public function test_a_coupon_for_chosen_sellers_is_only_shown_to_them(): void
    {
        $this->coupon('PRIVATE', 40, ['seller_ids' => [$this->user->id]]);
        $this->assertSame(['monthly' => 'PRIVATE', 'yearly' => 'PRIVATE'], $this->codes());
        $this->assertSame([], $this->codes($this->seller()));
    }

    public function test_arabic_follows_the_current_language(): void
    {
        $this->coupon('FIXED20', 20, ['type' => 'fixed', 'cycles' => ['monthly']]);
        app()->setLocale('ar');
        $welcome = $this->welcome();
        $this->assertSame('سوشيال إيز!', $welcome['labels']['title_accent']);
        $this->assertSame('20 ريال', $welcome['offers'][0]['value']);
        $this->assertSame(array_keys(Arr::dot(require lang_path('en/welcome.php'))), array_keys(Arr::dot(require lang_path('ar/welcome.php'))));
    }

    public function test_a_coupon_failure_does_not_cost_the_welcome(): void
    {
        $this->mock(CouponService::class)->shouldReceive('bestOffers')->andThrow(new \RuntimeException('down'));
        $this->assertSame([], $this->welcome()['offers']);
    }
}
