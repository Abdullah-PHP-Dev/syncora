<?php

use App\Services\PlatformEngagement\StarterContent;
use Illuminate\Database\Migrations\Migration;

/**
 * Starter categories, templates (EN + AR, published) and their campaigns as DRAFTS (nothing is
 * sent until an admin activates them). Re-runnable: existing rows are kept.
 */
return new class extends Migration
{
    public function up(): void
    {
        StarterContent::install();
    }

    public function down(): void
    {
        // Starter content may have been edited by admins: never removed automatically.
    }
};
