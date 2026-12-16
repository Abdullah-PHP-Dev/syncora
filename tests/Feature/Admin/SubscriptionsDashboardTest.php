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

class SubscriptionsDashboardTest extends TestCase
{
    use CreatesSupportModuleTables;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->withoutMiddleware([LocaleSessionRedirect::class, LocaleCookieRedirect::class, LaravelLocalizationRedirectFilter::class]);
        $this->createSupportModuleTables();
        Schema::create('bundles', function (Blueprint $table) {
            $table->id(); $table->string('name_en')->nullable(); $table->string('name_ar')->nullable();
            $table->boolean('is_free')->default(false); $table->boolean('is_active')->default(true); $table->decimal('price', 8, 2)->default(0); $table->integer('sort_order')->default(0); $table->timestamps();
        });
        Schema::create('subscriptions', function (Blueprint $table) {
            $table->id(); $table->unsignedBigInteger('user_id'); $table->unsignedBigInteger('bundle_id')->nullable(); $table->string('bundle_name')->nullable();
            $table->string('status')->nullable(); $table->boolean('is_active')->default(true); $table->date('start_date')->nullable(); $table->date('end_date')->nullable(); $table->timestamps();
        });
        Schema::create('subscription_cycles', function (Blueprint $table) {
            $table->id(); $table->unsignedBigInteger('subscription_id'); $table->unsignedBigInteger('user_id'); $table->unsignedBigInteger('bundle_id')->nullable();
            $table->string('type'); $table->string('status'); $table->date('start_date')->nullable(); $table->date('end_date')->nullable(); $table->timestamps();
        });
        Schema::create('wallet_transactions', function (Blueprint $table) {
            $table->id(); $table->unsignedBigInteger('seller_id'); $table->decimal('amount', 12, 2); $table->decimal('vat', 12, 2)->default(0);
            $table->string('direction'); $table->string('category'); $table->string('status'); $table->unsignedBigInteger('subject_id')->nullable();
            $table->string('subject_type')->nullable(); $table->json('meta')->nullable(); $table->timestamps();
        });
        DB::table('bundles')->insert(['id' => 1, 'name_en' => 'Basic', 'name_ar' => 'أساسي']);
        foreach (['admin', 'seller', 'customer_support'] as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }
    }

    private function user(string $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role);

        return $user;
    }

    private function payment(User $seller, float $amount, float $vat, string $cycle, string $status, $at): void
    {
        DB::table('wallet_transactions')->insert([
            'seller_id' => $seller->id, 'amount' => $amount, 'vat' => $vat, 'direction' => 'debit',
            'category' => 'subscription', 'status' => $status, 'subject_id' => 1, 'subject_type' => 'App\\Models\\Bundle',
            'meta' => json_encode(['cycle' => $cycle, 'bundle_id' => 1]), 'created_at' => $at, 'updated_at' => $at,
        ]);
    }

    public function test_admin_sees_subscription_figures(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 16)->setTime(12, 0));
        $admin = $this->user('admin');
        $seller = $this->user('seller');
        $this->payment($seller, 115, 15, 'monthly', 'completed', now()->subHour());
        $this->payment($seller, 1150, 150, 'yearly', 'completed', now()->subDays(2));
        $this->payment($seller, 999, 99, 'monthly', 'rejected', now()->subHour());
        $this->user('seller');
        DB::table('subscriptions')->insert(['user_id' => $seller->id, 'bundle_id' => 1, 'status' => 'active', 'is_active' => true, 'end_date' => now()->addMonth()->toDateString()]);
        DB::table('subscription_cycles')->insert(['subscription_id' => 1, 'user_id' => $seller->id, 'bundle_id' => 1, 'type' => 'trial', 'status' => 'active', 'created_at' => now()->subHours(2), 'updated_at' => now()]);

        $this->actingAs($admin)->get(route('dashboard'))->assertOk()->assertSee('admin-subscriptions-dashboard', false);

        $data = $this->actingAs($admin)->getJson(route('admin.dashboard.data'))->assertOk()->json();
        $this->assertEquals(['monthly' => 100, 'yearly' => 1000, 'revenue' => 1100, 'vat' => 165, 'paid' => 2, 'free' => 1],
            array_intersect_key($data['finance']['current'], array_flip(['monthly', 'yearly', 'revenue', 'vat', 'paid', 'free'])));
        $this->assertSame(['subscriptions' => 2, 'free' => 1], $data['activity_counts']);
        $plans = collect($data['users_by_plan'])->keyBy('id');
        $this->assertSame([1, 1, 0, 1], [$plans[1]['users'], $plans[1]['active'], $plans[1]['expired'], $plans[1]['new_this_month']]);
        $this->assertSame(1, $plans[0]['users']); // a seller without a subscription
        $this->assertSame(2, $plans->sum('users')); // the admin is not counted

        $daily = $this->actingAs($admin)->getJson(route('admin.dashboard.subscribers'))->assertOk()->json();
        $this->assertSame([1, 1, 0, 1], [$daily['paid'], $daily['monthly'], $daily['yearly'], $daily['free']]);
        $this->assertEquals(100, $daily['amounts']['total']);

        foreach (['yearly' => 12, 'monthly' => 31, 'weekly' => 7, 'daily' => 24] as $view => $count) {
            $chart = $this->actingAs($admin)->getJson(route('admin.dashboard.chart', ['view' => $view]))->assertOk()->json();
            $this->assertCount($count, $chart['buckets']);
        }
    }

    public function test_non_admins_cannot_read_the_feeds(): void
    {
        foreach (['seller', 'customer_support'] as $role) {
            $this->actingAs($this->user($role))->getJson(route('admin.dashboard.data'))->assertForbidden();
        }
    }
}
