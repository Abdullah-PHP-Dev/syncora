<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Automatic renewal and "cancel at period end" (2026-11-30).
 *
 * - auto_renew: the seller agreed (card checkout, "Renew automatically") to be
 *   charged each period on the saved card. Off for everyone until they do.
 * - renewal_payment: Tap's references for that card (customer, card and
 *   payment-agreement ids - never card numbers), encrypted at rest.
 * - renewal_cycle: monthly / yearly, the period a renewal buys.
 * - cancelled_at: the seller cancelled; the plan runs to end_date, then ends.
 * - renewal_attempted_at / renewal_failed_at: the renewal job's last attempt and
 *   failure, so it never charges twice a day and the seller can be told.
 * Existing subscriptions keep running exactly as before (manual renewal).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('subscriptions')) {
            return;
        }
        Schema::table('subscriptions', function (Blueprint $table) {
            if (! Schema::hasColumn('subscriptions', 'auto_renew')) {
                $table->boolean('auto_renew')->default(false)->after('is_active');
            }
            if (! Schema::hasColumn('subscriptions', 'renewal_cycle')) {
                $table->string('renewal_cycle', 10)->nullable()->after('auto_renew');
            }
            if (! Schema::hasColumn('subscriptions', 'renewal_payment')) {
                $table->text('renewal_payment')->nullable()->after('renewal_cycle');
            }
            if (! Schema::hasColumn('subscriptions', 'cancelled_at')) {
                $table->timestamp('cancelled_at')->nullable()->after('renewal_payment');
            }
            if (! Schema::hasColumn('subscriptions', 'renewal_attempted_at')) {
                $table->timestamp('renewal_attempted_at')->nullable()->after('cancelled_at');
            }
            if (! Schema::hasColumn('subscriptions', 'renewal_failed_at')) {
                $table->timestamp('renewal_failed_at')->nullable()->after('renewal_attempted_at');
            }
        });
    }

    public function down(): void
    {
        Schema::table('subscriptions', function (Blueprint $table) {
            foreach (['auto_renew', 'renewal_cycle', 'renewal_payment', 'cancelled_at', 'renewal_attempted_at', 'renewal_failed_at'] as $column) {
                if (Schema::hasColumn('subscriptions', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
