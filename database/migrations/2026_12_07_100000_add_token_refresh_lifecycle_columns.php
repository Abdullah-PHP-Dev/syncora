<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Token lifecycle bookkeeping (docs/token-lifecycle-audit.md).
 *
 * social_connections already stores access/refresh tokens, expires_at,
 * refresh_expires_at, granted_scopes, last_refreshed_at, status and
 * last_error. Added: when a refresh was last tried, how many tries in a row
 * failed (backoff) and why the last one failed.
 *
 * ads_authorization_failed_at: Meta rejected the Facebook user token
 * (ad accounts) while the Page tokens still work - Pages stay connected.
 *
 * social_accounts gets refresh_expires_at: for most platforms the asset row
 * holds the live token, and TikTok, LinkedIn and Pinterest return the
 * refresh token's own lifetime.
 *
 * Additive and nullable only; existing rows keep working untouched.
 * Re-runnable (columns are checked first).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('social_connections', function (Blueprint $table) {
            if (! Schema::hasColumn('social_connections', 'last_refresh_attempt_at')) {
                $table->timestamp('last_refresh_attempt_at')->nullable()->after('last_refreshed_at');
            }
            if (! Schema::hasColumn('social_connections', 'refresh_failures')) {
                $table->unsignedSmallInteger('refresh_failures')->default(0)->after('last_refresh_attempt_at');
            }
            if (! Schema::hasColumn('social_connections', 'refresh_error')) {
                $table->string('refresh_error', 255)->nullable()->after('refresh_failures');
            }
            // Meta Facebook Login: Meta rejected the user token (which only
            // ad accounts use) while the Page tokens still work.
            if (! Schema::hasColumn('social_connections', 'ads_authorization_failed_at')) {
                $table->timestamp('ads_authorization_failed_at')->nullable()->after('refresh_error');
            }
        });

        Schema::table('social_accounts', function (Blueprint $table) {
            if (! Schema::hasColumn('social_accounts', 'refresh_expires_at')) {
                $table->timestamp('refresh_expires_at')->nullable()->after('expires_at');
            }
        });
    }

    public function down(): void
    {
        Schema::table('social_connections', function (Blueprint $table) {
            foreach (['last_refresh_attempt_at', 'refresh_failures', 'refresh_error', 'ads_authorization_failed_at'] as $column) {
                if (Schema::hasColumn('social_connections', $column)) {
                    $table->dropColumn($column);
                }
            }
        });

        Schema::table('social_accounts', function (Blueprint $table) {
            if (Schema::hasColumn('social_accounts', 'refresh_expires_at')) {
                $table->dropColumn('refresh_expires_at');
            }
        });
    }
};
