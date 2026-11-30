<?php

namespace Tests\Feature\Packages;

use App\Models\Bundle;
use App\Models\Subscription;
use App\Models\User;
use App\Services\PackageAccessService;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Mcamara\LaravelLocalization\Middleware\LaravelLocalizationRedirectFilter;
use Mcamara\LaravelLocalization\Middleware\LocaleCookieRedirect;
use Mcamara\LaravelLocalization\Middleware\LocaleSessionRedirect;
use Tests\TestCase;

/**
 * Every plan in the local database against every module route, through the
 * real middleware stack. Opt-in - it runs on the developer's MySQL database:
 *
 *   LIVE_PLAN_MATRIX=1 php artisan test tests/Feature/Packages/LivePlanMatrixTest.php
 *
 * Everything happens inside one transaction that is always rolled back, and
 * outbound HTTP, mail, queues, notifications and storage are faked: nothing
 * persists and nothing is sent. Set LIVE_PLAN_MATRIX_REPORT=/path.json to keep
 * the full matrix.
 *
 * A request is "denied" only when the package middleware answers 403 with
 * code package_feature_denied (or subscription_required); any other status
 * means the plan let it through (validation errors and the like are expected:
 * requests carry no data).
 */
class LivePlanMatrixTest extends TestCase
{
    private const PER_MODULE = 3;

    /** LIVE_PLAN_MATRIX_ALL=1 tries every parameterless route of every module, not a sample. */
    private function perModule(): int
    {
        return env('LIVE_PLAN_MATRIX_ALL') ? PHP_INT_MAX : self::PER_MODULE;
    }

    private array $rows = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (! env('LIVE_PLAN_MATRIX')) {
            $this->markTestSkipped('Opt-in: LIVE_PLAN_MATRIX=1 runs against the local MySQL database.');
        }

        config([
            'database.connections.mysql.database' => env('LIVE_DB_DATABASE', 'syncora'),
            'database.default' => 'mysql',
        ]);
        DB::purge('mysql');
        DB::connection('mysql')->beginTransaction();

        Http::preventStrayRequests();
        Mail::fake();
        Queue::fake();
        Notification::fake();
        Bus::fake();
        foreach (['local', 'public', 'r2', 's3'] as $disk) {
            Storage::fake($disk);
        }
        $this->withoutMiddleware([LocaleSessionRedirect::class, LocaleCookieRedirect::class, LaravelLocalizationRedirectFilter::class]);
    }

    protected function tearDown(): void
    {
        if (env('LIVE_PLAN_MATRIX')) {
            while (DB::connection('mysql')->transactionLevel() > 0) {
                DB::connection('mysql')->rollBack();
            }
        }
        parent::tearDown();
    }

    public function test_every_plan_gets_exactly_its_modules(): void
    {
        $routes = $this->moduleRoutes();
        $plans = Bundle::orderBy('id')->get();
        $this->assertNotEmpty($plans, 'No plans in the local database.');
        $mismatches = [];

        foreach ($plans as $plan) {
            $seller = $this->seller($plan, active: true);
            foreach ($routes as $module => $byMethod) {
                foreach ($byMethod as $kind => $list) {
                    foreach ($list as $route) {
                        [$denied, $status, $code] = $this->hit($seller, $route);
                        // A route behind several modules (an AI or export action inside one) needs them all.
                        $expected = collect(app(PackageAccessService::class)->modulesForRoute($route->getName()))
                            ->every(fn ($m) => $this->expected($plan, $m, $kind === 'write'));
                        $this->rows[] = compact('module', 'kind', 'status', 'code') + ['plan' => $plan->name_en, 'route' => $route->getName(), 'expected' => $expected ? 'allow' : 'deny', 'actual' => $denied ? 'deny' : 'allow'];
                        if ($expected === $denied) {
                            $mismatches[] = "{$plan->name_en} {$module} {$kind} {$route->getName()}: expected ".($expected ? 'allow' : 'deny')." got {$status} {$code}";
                        }
                    }
                }
            }
        }

        $this->report();
        $this->assertSame([], $mismatches, implode("\n", $mismatches));
    }

    public function test_expired_subscriptions_reach_no_module(): void
    {
        $leaks = [];
        foreach (Bundle::orderBy('id')->get() as $plan) {
            $seller = $this->seller($plan, active: false);
            foreach ($this->moduleRoutes() as $module => $byMethod) {
                foreach (array_merge(array_slice($byMethod['read'], 0, 1), array_slice($byMethod['write'], 0, 1)) as $route) {
                    [$denied, $status, $code] = $this->hit($seller, $route);
                    if (! ($status === 403 && $code === 'subscription_required')) {
                        $leaks[] = "{$plan->name_en} (expired) {$module} {$route->getName()}: {$status} {$code}";
                    }
                }
            }
        }

        $this->assertSame([], $leaks, implode("\n", $leaks));
    }

    /**
     * Each plan's own numbers, at the boundary: usage is filled to one below the
     * limit, then one more must succeed and the next must be refused - through
     * the real services and model hooks. Unlimited (-1) needs no boundary.
     */
    public function test_every_plan_limit_holds_at_its_exact_boundary(): void
    {
        $usage = app(\App\Services\PackageUsageService::class);
        $failures = [];
        $this->quotaRows = [];

        foreach (Bundle::where('is_active', true)->orderBy('id')->get() as $plan) {
            $settings = $plan->entitlement_settings ?? [];
            $checks = [
                // key => [module that must also be allowed, fill to n, add one]
                'ai_credits' => [null, fn ($u, $n) => $this->prefillUsage($u, 'ai_credits', $n), fn ($u) => $usage->reserve($u, 'ai_credits')],
                'hashtag_generation' => [null, fn ($u, $n) => $this->prefillUsage($u, 'hashtag_generation', $n), fn ($u) => $usage->reserve($u, 'hashtag_generation')],
                'scheduled_published_posts' => [null, fn ($u, $n) => $this->prefillUsage($u, 'scheduled_published_posts', $n), fn ($u) => $usage->reserve($u, 'scheduled_published_posts')],
                'publishing_accounts' => ['publishing', fn ($u, $n) => $this->prefillAccounts($u, 'has_posting_permission', $n), fn ($u) => \App\Models\SocialAccount::create(['user_id' => $u->id, 'platform' => 'facebook', 'platform_account_id' => uniqid(), 'name' => 'Page', 'has_posting_permission' => true])],
                'advertising_accounts' => ['advertising', fn ($u, $n) => $this->prefillAccounts($u, 'has_ads_permission', $n), fn ($u) => \App\Models\SocialAccount::create(['user_id' => $u->id, 'platform' => 'facebook', 'platform_account_id' => uniqid(), 'name' => 'Ads', 'has_ads_permission' => true])],
                'content_categories' => ['publishing', fn ($u, $n) => $this->prefillRows('post_categories', $u, $n, ['user_id' => $u->id, 'name' => 'Prefill']), fn ($u) => \App\Models\PostCategory::create(['user_id' => $u->id, 'name' => 'Launches'])],
                'crm_contacts' => [null, fn ($u, $n) => $this->prefillRows('crm_contacts', $u, $n, ['workspace_id' => $u->id, 'first_name' => 'Prefill']), fn ($u) => \App\Models\Crm\Contact::create(['workspace_id' => $u->id, 'first_name' => 'New'])],
                'inbox_channels' => ['inbox', fn ($u, $n) => $this->prefillChannels($u, $n), fn ($u) => \App\Models\Messaging\MessageChannel::create(['platform' => 'telegram', 'external_id' => uniqid(),
                    'social_account_id' => \App\Models\SocialAccount::create(['user_id' => $u->id, 'platform' => 'telegram', 'platform_account_id' => uniqid(), 'name' => 'Bot', 'has_messaging_permission' => true])->id])],
                // The organization's own workspace and the owner's own seat are part of the limit.
                'workspaces' => [null, fn ($u, $n) => array_map(fn ($i) => app(\App\Services\WorkspaceService::class)->create($u, ['name' => 'Brand '.$i, 'kind' => 'client']), ($n - 1 >= 1 ? range(1, $n - 1) : [])), fn ($u) => app(\App\Services\WorkspaceService::class)->create($u, ['name' => 'Brand '.uniqid(), 'kind' => 'client'])],
                'team_members' => ['team_management', fn ($u, $n) => array_map(fn ($i) => app(\App\Services\SellerTeamService::class)->invite($u, "mate{$i}-".uniqid().'@example.invalid', ['crm' => 'read']), ($n - 1 >= 1 ? range(1, $n - 1) : [])), fn ($u) => app(\App\Services\SellerTeamService::class)->invite($u, 'mate-'.uniqid().'@example.invalid', ['crm' => 'read'])],
            ];

            foreach ($checks as $key => [$module, $fill, $add]) {
                $limit = (int) ($settings[$key] ?? ($key === 'workspaces' ? 1 : 0));
                if (in_array($key, ['workspaces', 'crm_contacts', 'inbox_channels'], true) && ! is_numeric($settings[$key] ?? null)) {
                    $limit = $key === 'workspaces' ? 1 : -1; // their services' documented defaults
                }
                $moduleOk = $module === null || app(PackageAccessService::class)->allows($this->seller($plan, active: true), $module, true);
                $seller = $this->seller($plan, active: true);
                $result = ['plan' => $plan->name_en, 'limit' => $key, 'configured' => $limit, 'module' => $module, 'module_allowed' => $moduleOk];

                if ($limit === -1) {
                    $result += ['at_limit' => 'unlimited', 'over_limit' => 'unlimited'];
                    $this->quotaRows[] = $result;
                    continue;
                }
                $baseline = in_array($key, ['workspaces', 'team_members'], true) ? 1 : 0;
                if ($limit - $baseline > 0) {
                    $fill($seller, $key === 'workspaces' || $key === 'team_members' ? $limit - 1 : $limit - 1);
                }
                $last = $this->attempt(fn () => $add($seller));
                $over = $this->attempt(fn () => $add($seller));
                $result += ['at_limit' => $last, 'over_limit' => $over];
                $this->quotaRows[] = $result;

                $expectLast = $moduleOk && $limit - $baseline > 0 ? 'allowed' : 'blocked';
                if ($last !== $expectLast || $over !== 'blocked') {
                    $failures[] = "{$plan->name_en} {$key} (limit {$limit}, module ".($moduleOk ? 'on' : 'off')."): last={$last} (expected {$expectLast}), over={$over}";
                }
            }
        }

        if ($path = env('LIVE_PLAN_MATRIX_REPORT')) {
            file_put_contents(preg_replace('/\.json$/', '', $path).'-quotas.json', json_encode($this->quotaRows, JSON_PRETTY_PRINT));
        }
        $this->assertSame([], $failures, implode("\n", $failures));
    }

    /**
     * The subscriber journey for publishing on every plan that includes it:
     * connect a Page, create a category, create a post in the composer, and a
     * quick post - through the real routes. Nothing is published (the post
     * stays pending; the transaction is rolled back).
     */
    public function test_every_plan_with_publishing_can_actually_create_a_post(): void
    {
        $failures = [];
        foreach (Bundle::where('is_active', true)->orderBy('id')->get() as $plan) {
            $seller = $this->seller($plan, active: true);
            if (! app(PackageAccessService::class)->allows($seller, 'publishing', true)) {
                continue;
            }
            $this->actingAs($seller);
            $page = $this->attempt(fn () => \App\Models\SocialAccount::create(['user_id' => $seller->id, 'platform' => 'facebook', 'platform_account_id' => uniqid(), 'name' => 'Page',
                'access_token' => 't', 'is_token_valid' => true, 'has_posting_permission' => true]));
            $account = \App\Models\SocialAccount::where('user_id', $seller->id)->first();

            \Illuminate\Support\Facades\Cache::flush();
            $category = $this->json('POST', '/categories', ['name' => 'Launches', 'description' => 'Launches']);
            $this->assertStillIsolated('a journey request');
            $categoryId = $category->json('data.id');
            \Illuminate\Support\Facades\Cache::flush();
            $composer = $categoryId && $account ? $this->json('POST', '/posts', ['content' => 'Hello', 'category_id' => $categoryId, 'platforms' => ['facebook'],
                'facebook' => ['pages' => [$account->id]], 'schedule_mode' => 0])->getStatusCode() : null;
            $this->assertStillIsolated('the composer post');
            // Quick post on a fresh seller of the same plan: a plan's post allowance
            // (Free Trial: 1) is already used by the composer post above.
            $fresh = $this->seller($plan, active: true);
            \App\Models\SocialAccount::create(['user_id' => $fresh->id, 'platform' => 'facebook', 'platform_account_id' => uniqid(), 'name' => 'Page',
                'access_token' => 't', 'is_token_valid' => true, 'has_posting_permission' => true]);
            $this->actingAs($fresh);
            \Illuminate\Support\Facades\Cache::flush();
            $quick = $this->json('POST', '/posts/quick', ['content' => 'Hello', 'platforms' => ['facebook']]);
            $this->assertStillIsolated('a journey request');

            $steps = ['connect page' => $page, 'create category' => $category->getStatusCode().' '.($category->json('message') ?? ''),
                'composer post' => $composer, 'quick post' => $quick->getStatusCode().' '.collect($quick->json('errors') ?? [])->pluck('message')->first().($quick->json('message') ?? '')];
            $this->quotaRows[] = ['plan' => $plan->name_en, 'journey' => $steps];
            if ($page !== 'allowed' || ! $categoryId || $composer !== 200 || $quick->getStatusCode() !== 200) {
                $failures[] = "{$plan->name_en}: ".json_encode($steps, JSON_UNESCAPED_SLASHES);
            }
            while (DB::connection('mysql')->transactionLevel() > 1) {
                DB::connection('mysql')->rollBack();
            }
        }

        $this->assertSame([], $failures, implode("\n", $failures));
    }

    /**
     * One subscriber's lifecycle on the real plans: sign-up (free trial), trial
     * expiry, paying for Pro, renewing, a blocked downgrade, a failed payment and
     * an upgrade to Business yearly - through the real sign-up route and the
     * checkout fulfilment the payment gateways call. No gateway is contacted.
     */
    public function test_a_subscriber_lifecycle_moves_access_with_the_plan(): void
    {
        $plans = Bundle::whereIn('slug', ['free_trial', 'pro', 'starter', 'empire'])->get()->keyBy('slug');
        $this->assertCount(4, $plans, 'Expected the Free Trial, Basic, Pro and Business plans.');
        $routes = collect($this->moduleRoutes())->map(fn ($byMethod) => $byMethod['read'][0] ?? null)->filter();
        $can = function (User $user) use ($routes) {
            return $routes->map(fn ($route) => ! $this->hit($user, $route)[0])->all();
        };
        $expect = fn (Bundle $plan) => $routes->map(fn ($route, $module) => $this->expected($plan, $module, false))->all();
        $checkout = app(\App\Services\SubscriptionCheckoutService::class);
        $pay = fn (User $user, string $slug, string $cycle) => \App\Models\WalletTransaction::create(['seller_id' => $user->id, 'amount' => $plans[$slug]->price,
            'direction' => 'debit', 'category' => 'subscription', 'status' => 'completed',
            'meta' => ['bundle_id' => $plans[$slug]->id, 'bundle_name' => $plans[$slug]->name_en, 'cycle' => $cycle]]);

        // 1. Sign up: a seller on the free trial, for the trial days the plan sets.
        \Illuminate\Support\Facades\Cache::flush();
        $this->post('/register', ['name' => 'Lifecycle Seller', 'email' => 'plan-matrix-life-'.uniqid().'@example.invalid', 'mobile' => '+966500000000',
            'password' => 'Str0ng-Passw0rd!', 'password_confirmation' => 'Str0ng-Passw0rd!'])->assertRedirect();
        $this->assertStillIsolated('sign-up');
        $seller = User::where('email', 'like', 'plan-matrix-life-%')->latest('id')->firstOrFail();
        $sub = Subscription::where('user_id', $seller->id)->sole();
        $this->assertSame(['trial', $plans['free_trial']->id], [$sub->status, (int) $sub->bundle_id]);
        $this->assertSame((int) data_get($plans['free_trial']->meta, 'trial_days'), (int) round($sub->start_date->diffInDays($sub->end_date)));
        $this->assertSame($expect($plans['free_trial']), $can($seller), 'trial access');

        // 2. The trial ends: no module.
        $this->travelTo($sub->end_date->copy()->addDays(2));
        $this->assertSame(array_fill_keys($routes->keys()->all(), false), $can($seller), 'expired trial');

        // 3. Pays for Pro (monthly): Pro's modules, from today, for a month.
        $checkout->fulfill($pay($seller, 'pro', 'monthly'));
        $this->assertStillIsolated('fulfil Pro');
        $sub->refresh();
        $this->assertSame(['active', $plans['pro']->id, 1], [$sub->status, (int) $sub->bundle_id, (int) $sub->billing_period]);
        $this->assertTrue($sub->start_date->isToday());
        $this->assertSame($expect($plans['pro']), $can($seller->fresh()), 'Pro access');

        // 4. Renews before the month ends: the term continues from its end date.
        $end = $sub->end_date->copy();
        $checkout->fulfill($pay($seller, 'pro', 'monthly'));
        $this->assertTrue($sub->fresh()->end_date->equalTo($end->copy()->addMonthNoOverflow()));

        // 5. A downgrade to Basic while Pro runs is refused, even when it was paid.
        try {
            $checkout->fulfill($pay($seller, 'starter', 'monthly'));
            $this->fail('A downgrade was applied while Pro was active.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertSame($plans['pro']->id, (int) $sub->fresh()->bundle_id);
        }
        $this->assertStillIsolated('blocked downgrade');

        // 6. A failed payment changes nothing.
        $failed = \App\Models\WalletTransaction::create(['seller_id' => $seller->id, 'amount' => 499, 'direction' => 'debit', 'category' => 'subscription', 'status' => 'pending',
            'meta' => ['bundle_id' => $plans['empire']->id, 'bundle_name' => 'Business', 'cycle' => 'monthly']]);
        $checkout->fail($failed, 'Card declined');
        $this->assertSame(['rejected', $plans['pro']->id], [$failed->fresh()->status, (int) $sub->fresh()->bundle_id]);

        // 7. Upgrades to Business yearly: Business modules at once, a 12-month term, allowances still monthly.
        $checkout->fulfill($pay($seller, 'empire', 'yearly'));
        $sub->refresh();
        $this->assertSame([$plans['empire']->id, 12], [(int) $sub->bundle_id, (int) $sub->billing_period]);
        $this->assertTrue($sub->end_date->equalTo($sub->start_date->copy()->addMonthsNoOverflow(12)));
        $this->assertSame($expect($plans['empire']), $can($seller->fresh()), 'Business access');
        $this->assertSame(now()->toDateString(), app(\App\Services\PackageUsageService::class)->periodStart($sub, 'monthly'));
        $this->travelBack();
    }

    private array $quotaRows = [];

    /**
     * Stop at once if the application committed the test's transaction (an
     * unbalanced DB::commit() did, in PostController::store before 2026-11-30):
     * nothing after this point would be rolled back.
     */
    private function assertStillIsolated(string $after): void
    {
        if (DB::connection('mysql')->transactionLevel() < 1) {
            throw new \RuntimeException("The application committed the test transaction after {$after}: rows written so far are now in the local database. Stopping.");
        }
    }

    private function attempt(callable $operation): string
    {
        try {
            return $this->tryOperation($operation);
        } finally {
            $this->assertStillIsolated('a limit check');
        }
    }

    private function tryOperation(callable $operation): string
    {
        try {
            DB::connection('mysql')->transaction(fn () => $operation());

            return 'allowed';
        } catch (\Illuminate\Validation\ValidationException $e) {
            return 'blocked';
        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
            return $e->getStatusCode() === 403 ? 'blocked' : 'error '.$e->getStatusCode();
        } catch (\Throwable $e) {
            return 'error '.class_basename($e).': '.\Illuminate\Support\Str::limit($e->getMessage(), 120);
        }
    }

    private function prefillUsage(User $seller, string $key, int $amount): void
    {
        if ($amount < 1) {
            return;
        }
        $subscription = app(PackageAccessService::class)->subscription($seller);
        $usage = app(\App\Services\PackageUsageService::class);
        DB::table('package_usage')->insert(['user_id' => $seller->id, 'feature_key' => $key, 'event_key' => 'prefill-'.uniqid(), 'amount' => $amount,
            'period_start' => $usage->periodStart($subscription, data_get($subscription->bundle?->meta, 'allowance_period', 'monthly')), 'created_at' => now(), 'updated_at' => now()]);
    }

    private function prefillChannels(User $seller, int $count): void
    {
        foreach ($count >= 1 ? range(1, $count) : [] as $i) {
            $id = DB::table('social_accounts')->insertGetId(['user_id' => $seller->id, 'platform' => 'telegram', 'platform_account_id' => 'prefill-'.uniqid(), 'name' => 'Prefill', 'has_messaging_permission' => true, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('message_channels')->insert(['social_account_id' => $id, 'platform' => 'telegram', 'external_id' => 'prefill-'.uniqid(), 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    private function prefillAccounts(User $seller, string $flag, int $count): void
    {
        $this->prefillRows('social_accounts', $seller, $count, ['user_id' => $seller->id, 'platform' => 'facebook', 'name' => 'Prefill', $flag => true], 'platform_account_id');
    }

    private function prefillRows(string $table, User $seller, int $count, array $row, ?string $unique = null): void
    {
        foreach (array_chunk($count >= 1 ? range(1, $count) : [], 2000) as $chunk) {
            DB::table($table)->insert(array_map(fn ($i) => $row + ($unique ? [$unique => 'prefill-'.$i.'-'.uniqid()] : []) + ['created_at' => now(), 'updated_at' => now()], $chunk));
        }
    }

    /** What the plan's settings promise, the same rule PackageAccessService applies. */
    private function expected(Bundle $plan, string $module, bool $write): bool
    {
        $definition = config("package_access.modules.$module");
        if ($definition['numeric'] ?? false) {
            $capacity = $plan->entitlement_settings[$definition['source']] ?? 0;
            if (! is_numeric($capacity) || ((int) $capacity !== -1 && (int) $capacity <= 0)) {
                return false;
            }
        }
        $mode = $plan->access_settings[$module]['mode'] ?? 'disabled';

        return $mode === 'included' || ($mode === 'preview' && ! $write);
    }

    /** @return array{0: bool, 1: int, 2: ?string} [denied by the package, status, code] */
    private function hit(User $seller, RoutingRoute $route): array
    {
        $method = in_array('GET', $route->methods(), true) ? 'GET' : $route->methods()[0];
        // Route throttles run before the package check; this test's own hits must not trip them.
        \Illuminate\Support\Facades\Cache::flush();
        try {
            $response = $this->actingAs($seller)->json($method, '/'.ltrim($route->uri(), '/'));
            $status = $response->getStatusCode();
            $code = $status === 403 ? (json_decode((string) $response->getContent(), true)['code'] ?? null) : null;
        } catch (\Throwable $e) {
            // Raised inside a controller: the request got past every gate.
            return [false, 500, class_basename($e)];
        } finally {
            // A failing request can leave nested savepoints behind; keep the outer transaction only.
            while (DB::connection('mysql')->transactionLevel() > 1) {
                DB::connection('mysql')->rollBack();
            }
            $this->assertStillIsolated($route->getName());
        }

        return [$status === 403 && in_array($code, ['package_feature_denied', 'subscription_required'], true), $status, $code];
    }

    private function seller(Bundle $plan, bool $active): User
    {
        $seller = User::forceCreate([
            'name' => 'Plan matrix '.$plan->id, 'email' => 'plan-matrix-'.$plan->id.'-'.($active ? 'a' : 'x').'-'.uniqid().'@example.invalid',
            'password' => bcrypt(str()->random(20)), 'email_verified_at' => now(), 'is_active' => true,
        ]);
        $seller->assignRole('seller');
        Subscription::forceCreate([
            'user_id' => $seller->id, 'bundle_id' => $plan->id, 'bundle_name' => $plan->name_en, 'billing_period' => 1,
            'start_date' => now()->subDays($active ? 1 : 60)->toDateString(),
            'end_date' => ($active ? now()->addDays(29) : now()->subDays(30))->toDateString(),
            'status' => 'active', 'is_active' => true,
        ]);

        return $seller->fresh();
    }

    /**
     * Module-gated routes without URL parameters, split into
     * reads and writes (the package middleware's own definition of a write).
     *
     * @return array<string, array{read: RoutingRoute[], write: RoutingRoute[]}>
     */
    private function moduleRoutes(): array
    {
        $access = app(PackageAccessService::class);
        $out = [];
        $all = collect(Route::getRoutes()->getRoutes())->sortBy(fn ($r) => $r->getName());
        foreach ($all as $route) {
            $name = (string) $route->getName();
            $middleware = array_filter($route->gatherMiddleware(), 'is_string');
            if (! in_array('package.feature', $middleware, true) || str_contains($route->uri(), '{')) {
                continue;
            }
            $modules = $access->modulesForRoute($name);
            if ($modules === []) {
                continue;
            }
            $write = ! in_array('GET', $route->methods(), true) || \Illuminate\Support\Str::is(config('package_access.write_get_routes'), $name);
            // Filed under its most specific module (the first match: AI, export, import before the host module).
            $bucket = &$out[$modules[0]][$write ? 'write' : 'read'];
            if (count($bucket ?? []) < $this->perModule()) {
                $bucket[] = $route;
            }
            unset($bucket);
        }
        foreach ($out as &$byMethod) {
            $byMethod += ['read' => [], 'write' => []];
        }

        return $out;
    }

    private function report(): void
    {
        if ($path = env('LIVE_PLAN_MATRIX_REPORT')) {
            file_put_contents($path, json_encode($this->rows, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        }
    }
}
