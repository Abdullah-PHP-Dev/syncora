<?php

namespace Tests\Feature\Growth;

use App\Models\Bundle;
use App\Models\Growth\GrowthAnalysis;
use App\Models\User;
use App\Services\Growth\GrowthAnalyzer;
use App\Services\Onboarding\WelcomeExperience;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** Registration, the welcome modal, the report page and who may read it. */
class GrowthOnboardingTest extends TestCase
{
    use GrowthFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->growthSetUp();
        foreach (['2026_08_17_233010_create_bundles_table', '2026_08_17_234708_create_subscriptions_table', '2026_08_18_000800_create_subscription_cycles_table', '2026_11_26_100000_create_email_verification_codes_table'] as $migration) {
            (require database_path('migrations/'.$migration.'.php'))->up();
        }
        if (! Schema::hasTable('social_accounts')) {
            Schema::create('social_accounts', function ($table) {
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
        }
        if (! Schema::hasTable('social_connections')) {
            Schema::create('social_connections', function ($table) {
                $table->id();
                $table->string('status')->nullable();
            });
        }
        Mail::fake();
        Bundle::create(['slug' => 'free', 'name_en' => 'Free', 'name_ar' => 'Free', 'is_free' => true, 'is_active' => true, 'meta' => ['trial_days' => 15]]);
    }

    private function register(array $extra = []): User
    {
        $email = 'sara'.random_int(1, 1e9).'@example.com';
        $this->post(route('register'), $extra + ['name' => 'Sara', 'email' => $email, 'mobile' => '+966551234567', 'password' => 'Password-123!', 'password_confirmation' => 'Password-123!'])
            ->assertRedirect(route('verification.notice'));

        return User::where('email', $email)->firstOrFail();
    }

    private function startUrl(User $user): string
    {
        return app(WelcomeExperience::class)->pending($user)['urls']['start'];
    }

    public function test_registration_keeps_the_address_without_fetching_anything(): void
    {
        Http::fake();
        $user = $this->register(['business_url' => ' Acme.shop ']);
        $analysis = GrowthAnalysis::sole();
        $this->assertSame([$user->id, 'Acme.shop', 'https://acme.shop/', 'pending'], [$analysis->user_id, $analysis->submitted_url, $analysis->url, $analysis->status]);
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'acme.shop'));
        $user->markEmailAsVerified();
        $this->assertSame(route('admin.growth.show'), $this->startUrl($user->fresh()));
        $this->assertSame("Track \u{2068}Acme\u{2069} AI Report", app(WelcomeExperience::class)->pending($user->fresh())['labels']['start']);
        app()->setLocale('ar');
        $this->assertSame("تابع تقرير \u{2068}Acme\u{2069} بالذكاء الاصطناعي", app(WelcomeExperience::class)->pending($user->fresh())['labels']['start']);
    }

    public function test_registration_without_an_address_continues_as_before(): void
    {
        $user = $this->register();
        $this->assertSame(0, GrowthAnalysis::count());
        $user->markEmailAsVerified();
        $this->assertSame(route('admin.connections.index'), $this->startUrl($user->fresh()));
        $this->assertSame('Visit Socialeaz', app(WelcomeExperience::class)->pending($user->fresh())['labels']['start']);
    }

    public function test_a_bad_address_or_a_storage_problem_never_stops_a_registration(): void
    {
        foreach (['http://127.0.0.1/admin', 'nonsense', ['a' => 'b'], str_repeat('x', 5000)] as $bad) {
            $user = $this->register(['business_url' => $bad]);
            $this->assertNull(GrowthAnalysis::where('user_id', $user->id)->value('url'));
            $this->assertSame(route('admin.connections.index'), $this->startUrl(tap($user)->markEmailAsVerified()->fresh()));
            $this->post(route('logout'));
        }
        foreach (['growth_usage', 'growth_analysis_modules', 'growth_analyses'] as $table) {
            Schema::drop($table);
        }
        $user = $this->register(['business_url' => 'acme.shop']);
        $this->assertSame(route('admin.connections.index'), $this->startUrl(tap($user)->markEmailAsVerified()->fresh()));
    }

    public function test_the_page_starts_follows_and_reopens_the_report(): void
    {
        $this->fakeSite();
        config(['queue.default' => 'sync']);
        $this->actingAs($this->user);
        $this->get(route('admin.growth.show'))->assertOk()->assertSee('growth-report');
        $this->postJson(route('admin.growth.start'), ['url' => 'nonsense'])->assertStatus(422);
        $this->postJson(route('admin.growth.start'), ['url' => 'acme.shop'])->assertOk()->assertJsonPath('state.phase', 'running')->assertJsonPath('state.stages.0.status', 'pending');
        app(GrowthAnalyzer::class)->step(GrowthAnalysis::latest('id')->value('id'));
        // A refresh in the middle shows exactly what is finished.
        $this->getJson(route('admin.growth.status'))->assertJsonPath('state.stages.0.status', 'completed')->assertJsonPath('state.stages.1.status', 'pending')
            ->assertJsonPath('state.data.business.name', 'Acme Bakery')->assertJsonPath('state.data.seo', null);
        $this->finish(GrowthAnalysis::latest('id')->first());
        $sent = Http::recorded()->count();
        $response = $this->getJson(route('admin.growth.status'))->assertJsonPath('state.phase', 'report')->assertJsonPath('state.canStart', false);
        foreach (['cost_usd', '_tokens', 'gemini', 'attempts', 'evidence'] as $internal) {
            $this->assertStringNotContainsStringIgnoringCase($internal, $response->getContent());
        }
        $this->postJson(route('admin.growth.start'), ['url' => 'other.shop'])->assertStatus(409);
        $this->travel(60)->days();
        $this->get(route('admin.growth.show'))->assertOk();
        $this->assertSame($sent, Http::recorded()->count(), 'opening a report never analyses again');
    }

    public function test_reports_belong_to_one_account(): void
    {
        $this->getJson(route('admin.growth.status'))->assertUnauthorized();
        $this->fakeSite();
        $this->analyse();
        $this->actingAs($this->seller())->getJson(route('admin.growth.status'))->assertJsonPath('state.phase', 'new')->assertJsonPath('state.data', null);
        $staff = User::factory()->create();
        $staff->assignRole('admin');
        $this->actingAs($staff)->getJson(route('admin.growth.status'))->assertForbidden();
    }

    public function test_older_accounts_and_client_workspaces_cannot_start_one(): void
    {
        $old = $this->seller(['created_at' => now()->subYear()]);
        $this->actingAs($old)->get(route('admin.growth.show'))->assertRedirect(route('admin.connections.index'));
        $this->actingAs($old)->postJson(route('admin.growth.start'), ['url' => 'acme.shop'])->assertStatus(409);
        $client = $this->seller();
        $client->forceFill(['workspace_owner_id' => $this->user->id])->save();
        $this->assertFalse(app(GrowthAnalyzer::class)->canStart($client->fresh()));
    }

    public function test_switching_the_feature_off_restores_the_old_flow(): void
    {
        config(['growth.enabled' => false]);
        $user = $this->register(['business_url' => 'acme.shop']);
        $this->assertSame(0, GrowthAnalysis::count());
        $this->actingAs($user)->get(route('admin.growth.show'))->assertRedirect(route('admin.connections.index'));
    }
}
