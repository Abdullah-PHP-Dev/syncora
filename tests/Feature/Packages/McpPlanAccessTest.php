<?php

namespace Tests\Feature\Packages;

use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Connections\CreatesConnectionTables;
use Tests\TestCase;

/**
 * The Publishing API (MCP) is a plan module: Pro and above. No mocks - the
 * seller's real plan decides, at sign-in and on every MCP data endpoint.
 */
class McpPlanAccessTest extends TestCase
{
    use CreatesConnectionTables;

    private User $seller;

    private const ENDPOINTS = ['/api/mcp/v1/publishing-accounts', '/api/mcp/v1/media-gallery', '/api/mcp/v1/connection-summary', '/api/mcp/v1/social-accounts', '/api/mcp/v1/facebook/pages'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->createConnectionTables();
        $this->createSettingsTable();
        if (! Schema::hasTable('personal_access_tokens')) {
            (require database_path('migrations/2026_07_19_233414_create_personal_access_tokens_table.php'))->up();
        }
        foreach (['media_assets' => fn ($t) => [$t->unsignedBigInteger('user_id'), $t->string('url')->nullable(), $t->unsignedBigInteger('size')->default(0)]] as $table => $columns) {
            if (! Schema::hasTable($table)) {
                Schema::create($table, function ($t) use ($columns) {
                    $t->id();
                    $columns($t);
                    $t->softDeletes();
                    $t->timestamps();
                });
            }
        }
        $this->seller = User::create(['name' => 'Seller', 'email' => 'seller@example.com', 'password' => Hash::make('Password-123!'), 'is_active' => true]);
    }

    private function publishingApi(bool $on): void
    {
        $bundle = $this->seller->subscription()->first()->bundle;
        $bundle->update(['access_settings' => array_merge($bundle->access_settings, ['publishing_api' => $on ? ['mode' => 'included', 'tier' => 'standard'] : ['mode' => 'disabled', 'tier' => 'none']])]);
    }

    private function signIn()
    {
        return $this->postJson('/api/mcp/v1/auth/token', ['email' => 'seller@example.com', 'password' => 'Password-123!']);
    }

    public function test_plans_without_the_publishing_api_get_no_token_and_are_told_why(): void
    {
        $this->publishingApi(false);

        $this->signIn()->assertForbidden()->assertJsonPath('code', 'package_feature_denied')->assertJsonPath('feature', 'publishing_api')
            ->assertJsonStructure(['message', 'upgrade_url']);
        $this->assertSame(0, \Illuminate\Support\Facades\DB::table('personal_access_tokens')->count());
    }

    public function test_a_token_from_before_a_downgrade_reaches_no_mcp_data(): void
    {
        $this->publishingApi(true);
        $token = $this->signIn()->assertOk()->json('access_token');
        $this->publishingApi(false); // e.g. Pro -> Basic

        foreach (self::ENDPOINTS as $url) {
            $this->withToken($token)->getJson($url)->assertForbidden()->assertJsonPath('code', 'package_feature_denied');
        }
        $this->withToken($token)->postJson('/api/mcp/v1/posts', [])->assertForbidden();
        // Who am I / which plan stays readable, so a connector can explain.
        $this->withToken($token)->getJson('/api/mcp/v1/me')->assertOk();
    }

    public function test_pro_and_above_use_the_api(): void
    {
        $this->publishingApi(true);
        $token = $this->signIn()->assertOk()->json('access_token');

        $this->withToken($token)->getJson('/api/mcp/v1/connection-summary')->assertOk();
        $this->withToken($token)->getJson('/api/mcp/v1/social-accounts')->assertOk();
    }
}
