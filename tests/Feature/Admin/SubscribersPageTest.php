<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter;
use Mcamara\LaravelLocalization\Middleware\LocaleCookieRedirect;
use Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect;
use Spatie\Permission\Models\Role;
use Tests\Feature\Support\Concerns\CreatesSupportModuleTables;
use Tests\TestCase;

class SubscribersPageTest extends TestCase
{
    use CreatesSupportModuleTables;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->withoutMiddleware([LocaleSessionRedirect::class, LocaleCookieRedirect::class, LaravelLocalizationRedirectFilter::class]);
        $this->createSupportModuleTables();
        Schema::create('bundles', function (Blueprint $table) {
            $table->id(); $table->string('slug')->nullable(); $table->string('name_en')->nullable(); $table->string('name_ar')->nullable();
            $table->decimal('price', 8, 2)->default(0); $table->boolean('is_free')->default(false); $table->boolean('is_active')->default(true);
            $table->integer('sort_order')->default(0); $table->timestamps();
        });
        Schema::create('subscriptions', function (Blueprint $table) {
            $table->id(); $table->unsignedBigInteger('user_id'); $table->unsignedBigInteger('bundle_id')->nullable(); $table->string('bundle_name')->nullable();
            $table->integer('billing_period')->default(1); $table->string('status')->nullable(); $table->boolean('is_active')->default(true);
            $table->date('start_date')->nullable(); $table->date('end_date')->nullable(); $table->timestamps();
        });
        Schema::create('subscription_cycles', function (Blueprint $table) {
            $table->id(); $table->unsignedBigInteger('subscription_id'); $table->unsignedBigInteger('user_id'); $table->unsignedBigInteger('bundle_id')->nullable();
            $table->string('type'); $table->string('status'); $table->date('start_date')->nullable(); $table->date('end_date')->nullable(); $table->timestamps();
        });
        Schema::create('wallet_transactions', function (Blueprint $table) {
            $table->id(); $table->string('transaction_no')->nullable(); $table->unsignedBigInteger('seller_id'); $table->decimal('amount', 12, 2); $table->decimal('vat', 12, 2)->default(0);
            $table->decimal('discount', 12, 2)->default(0); $table->string('direction'); $table->string('category'); $table->string('status');
            $table->string('payment_gateway')->nullable(); $table->string('payment_method')->nullable(); $table->text('remarks')->nullable(); $table->json('meta')->nullable(); $table->timestamps();
        });
        Schema::create('social_accounts', function (Blueprint $table) {
            $table->id(); $table->unsignedBigInteger('user_id'); $table->string('platform'); $table->string('name')->nullable(); $table->string('username')->nullable();
            $table->string('avatar_url')->nullable(); $table->boolean('is_token_valid')->default(true); $table->boolean('has_posting_permission')->default(false);
            $table->boolean('has_messaging_permission')->default(false); $table->boolean('has_ads_permission')->default(false); $table->timestamps();
        });
        Schema::create('posts', function (Blueprint $table) {
            $table->id(); $table->unsignedBigInteger('user_id'); $table->string('status')->nullable(); $table->timestamps();
        });
        Schema::create('user_login_devices', function (Blueprint $table) {
            $table->id(); $table->unsignedBigInteger('user_id'); $table->string('label')->nullable(); $table->timestamp('last_seen_at')->nullable(); $table->timestamps();
        });
        if (! Schema::hasColumn('users', 'mobile')) {
            Schema::table('users', fn (Blueprint $table) => $table->string('mobile')->nullable());
        }
        foreach (['admin', 'seller', 'customer_support'] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }
        DB::table('bundles')->insert([['id' => 1, 'name_en' => 'Free Trial', 'is_free' => true, 'price' => 0], ['id' => 2, 'name_en' => 'Business', 'is_free' => false, 'price' => 399]]);
    }

    private function user(string $role, array $attributes = []): User
    {
        $user = User::factory()->create($attributes);
        $user->assignRole($role);

        return $user;
    }

    public function test_list_shows_sellers_with_plan_status_and_filters(): void
    {
        $paid = $this->user('seller', ['name' => 'Paid Seller']);
        $trial = $this->user('seller', ['name' => 'Trial Seller']);
        $this->user('seller', ['name' => 'Plain Seller']);
        $this->user('admin', ['name' => 'Team Admin']);
        DB::table('subscriptions')->insert([
            ['user_id' => $paid->id, 'bundle_id' => 2, 'status' => 'active', 'is_active' => true, 'end_date' => now()->addMonth()->toDateString(), 'billing_period' => 1],
            ['user_id' => $trial->id, 'bundle_id' => 1, 'status' => 'trial', 'is_active' => true, 'end_date' => now()->addDays(5)->toDateString(), 'billing_period' => 1],
        ]);
        DB::table('wallet_transactions')->insert(['seller_id' => $paid->id, 'amount' => 115, 'vat' => 15, 'direction' => 'debit', 'category' => 'subscription', 'status' => 'completed', 'created_at' => now()]);

        $names = fn (array $query = []) => collect($this->getJson(route('subscribers.data', $query))->assertOk()->json('items'))->pluck('name')->all();
        foreach (['admin', 'customer_support'] as $role) {
            $this->actingAs($this->user($role))->get(route('subscribers.index'))->assertOk()->assertSee('subscribers-app', false)->assertSee('/subscribers/__ID__', false);
            $data = $this->getJson(route('subscribers.data'))->assertOk()->json();
            $this->assertEqualsCanonicalizing(['Paid Seller', 'Trial Seller', 'Plain Seller'], array_column($data['items'], 'name'));
            $this->assertSame(['total' => 3, 'paid' => 1, 'trial' => 1, 'none' => 1], array_intersect_key($data['summary'], array_flip(['total', 'paid', 'trial', 'none'])));
            $paidRow = collect($data['items'])->firstWhere('name', 'Paid Seller');
            $this->assertEquals(['active', 'Business', 100], [$paidRow['status'], $paidRow['plan'], $paidRow['total_paid']]);
        }
        $this->actingAs($this->user('admin'));
        $this->assertSame(['Trial Seller'], $names(['status' => 'trial']));
        $this->assertSame(['Plain Seller'], $names(['status' => 'none']));
        $this->assertSame(['Paid Seller'], $names(['plan' => 2, 'sort' => 'top_paying']));
        $this->assertSame(['Trial Seller'], $names(['search' => 'Trial']));
        DB::table('users')->where('name', 'Plain Seller')->update(['created_at' => now()->subMonths(2)]);
        $this->assertEqualsCanonicalizing(['Paid Seller', 'Trial Seller'], $names(['date_field' => 'joined', 'from' => now()->subDays(7)->toDateString(), 'to' => now()->toDateString()]));
        $this->assertSame(['Trial Seller'], $names(['date_field' => 'expires', 'from' => now()->toDateString(), 'to' => now()->addDays(7)->toDateString()]));
        $this->assertSame(['Paid Seller'], $names(['date_field' => 'paid', 'from' => now()->toDateString()]));
        $this->assertSame('Paid Seller', $names(['sort' => 'last_payment'])[0]);
        $this->assertSame(['Paid Seller', 'Trial Seller', 'Plain Seller'], $names(['sort' => 'expires_latest']));
        $this->getJson(route('subscribers.data', ['from' => '2026-12-10', 'to' => '2026-12-01']))->assertUnprocessable();
        $this->actingAs($this->user('seller'))->getJson(route('subscribers.data'))->assertForbidden();
    }

    public function test_detail_page_summarises_the_subscriber(): void
    {
        $seller = $this->user('seller', ['name' => 'Detail Seller']);
        $subscription = DB::table('subscriptions')->insertGetId(['user_id' => $seller->id, 'bundle_id' => 2, 'status' => 'active', 'is_active' => true, 'start_date' => now()->subDays(10)->toDateString(), 'end_date' => now()->addDays(20)->toDateString(), 'billing_period' => 1]);
        DB::table('subscription_cycles')->insert(['subscription_id' => $subscription, 'user_id' => $seller->id, 'bundle_id' => 2, 'type' => 'purchase', 'status' => 'active', 'start_date' => now()->subDays(10)->toDateString(), 'end_date' => now()->addDays(20)->toDateString(), 'created_at' => now()->subDays(10)]);
        DB::table('wallet_transactions')->insert([
            ['transaction_no' => 'TXN-1', 'seller_id' => $seller->id, 'amount' => 459, 'vat' => 59.87, 'direction' => 'debit', 'category' => 'subscription', 'status' => 'completed', 'meta' => json_encode(['bundle_name' => 'Business', 'cycle' => 'monthly']), 'created_at' => now()],
            ['transaction_no' => 'TXN-2', 'seller_id' => $seller->id, 'amount' => 459, 'vat' => 59.87, 'direction' => 'debit', 'category' => 'subscription', 'status' => 'rejected', 'meta' => null, 'created_at' => now()->subDay()],
        ]);
        DB::table('social_accounts')->insert(['user_id' => $seller->id, 'platform' => 'instagram', 'name' => 'Shop IG', 'has_posting_permission' => true]);
        DB::table('posts')->insert([['user_id' => $seller->id, 'status' => 'published', 'created_at' => now()], ['user_id' => $seller->id, 'status' => 'scheduled', 'created_at' => now()]]);

        $admin = $this->user('admin');
        $this->actingAs($admin)->get(route('subscribers.show', $seller))->assertOk()->assertSee('subscriber-profile', false)->assertSee(route('subscribers.profile', $seller), false);
        $p = $this->actingAs($admin)->getJson(route('subscribers.profile', $seller))->assertOk()->json();
        $this->assertSame('active', $p['status']);
        $this->assertSame(['Business', 20], [$p['plan']['name'], $p['plan']['days_left']]);
        $this->assertEquals(399.13, $p['billing']['total_paid']);
        $this->assertSame([1, 1], [$p['billing']['payments'], $p['billing']['failed']]);
        $this->assertSame(['TXN-1', 'TXN-2'], array_column($p['payments'], 'number'));
        $this->assertSame('Shop IG', $p['accounts'][0]['name']);
        $this->assertSame([2, 1, 1], [$p['usage']['posts'], $p['usage']['published'], $p['usage']['scheduled']]);
        $this->assertCount(12, $p['months']);
        $this->assertSame(2, array_sum(array_column($p['months'], 'posts')));
        $this->assertContains('joined', array_column($p['events'], 'type'));
        $rejected = collect($p['events'])->firstWhere('status', 'rejected');
        $this->assertEquals(['payment', 'payment', 459, 'TXN-2'], [$rejected['group'], $rejected['type'], $rejected['amount'], $rejected['reference']]);
        $this->assertContains('plan_purchase', array_column($p['events'], 'type'));
        $this->assertGreaterThan(0, $p['health']['score']);
        $range = ['subscriber' => $seller, 'from' => now()->subDays(6)->toDateString(), 'to' => now()->toDateString()];
        $daily = $this->actingAs($admin)->getJson(route('subscribers.activity', $range))->assertOk()->json();
        $this->assertSame('day', $daily['unit']);
        $this->assertCount(7, $daily['buckets']);
        $this->assertEquals(399.13, array_sum(array_column($daily['buckets'], 'paid')));
        $this->assertSame([1, 2], [array_sum(array_column($daily['buckets'], 'payments')), array_sum(array_column($daily['buckets'], 'posts'))]);
        $monthly = $this->actingAs($admin)->getJson(route('subscribers.activity', ['subscriber' => $seller, 'from' => now()->subYears(2)->toDateString(), 'to' => now()->toDateString()]))->assertOk()->json();
        $this->assertSame('month', $monthly['unit']);
        $this->assertSame(2, array_sum(array_column($monthly['buckets'], 'posts')));
        $this->actingAs($admin)->getJson(route('subscribers.activity', ['subscriber' => $seller, 'from' => '2026-02-01', 'to' => '2026-01-01']))->assertUnprocessable();
        $this->actingAs($this->user('seller'))->getJson(route('subscribers.activity', $range))->assertForbidden();
        $history = $this->actingAs($admin)->getJson(route('subscribers.history', ['subscriber' => $seller, 'type' => 'payment']))->assertOk()->json();
        $this->assertSame([2, 1, 2], [$history['pagination']['total'], $history['pagination']['pages'], $history['counts']['payment']]);
        $this->assertSame(['payment', 'payment'], array_column($history['items'], 'group'));
        DB::table('wallet_transactions')->insert(array_map(fn ($i) => ['transaction_no' => 'TXN-X'.$i, 'seller_id' => $seller->id, 'amount' => 10, 'vat' => 1, 'direction' => 'debit', 'category' => 'subscription', 'status' => 'rejected', 'meta' => null, 'created_at' => now()->subDays(30 + $i)], range(1, 12)));
        $page2 = $this->actingAs($admin)->getJson(route('subscribers.history', ['subscriber' => $seller, 'page' => 2]))->assertOk()->json();
        $this->assertSame(2, $page2['pagination']['page']);
        $this->assertSame(11, $page2['pagination']['from']);
        $this->assertCount($page2['pagination']['total'] - 10, $page2['items']);
        $this->actingAs($admin)->getJson(route('subscribers.history', ['subscriber' => $seller, 'type' => 'nope']))->assertUnprocessable();
        $this->actingAs($admin)->getJson(route('subscribers.profile', $this->user('admin')))->assertNotFound();
        $this->actingAs($this->user('admin'))->get(route('subscribers.show', $this->user('admin')))->assertNotFound();
        $this->actingAs($this->user('seller'))->get(route('subscribers.show', $seller))->assertForbidden();
    }
}
