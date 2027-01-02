<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Business Growth Intelligence: the analyses, their modules, and what every AI / external call cost. */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('growth_analyses')) {
            Schema::create('growth_analyses', function (Blueprint $table) {
                $table->id();
                // The workspace's account (every workspace is its own account) - reports are read by this id only.
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->string('mode', 30)->default('FREE_ONBOARDING');
                $table->string('submitted_url', 2048);
                $table->string('url', 2048)->nullable();      // normalized; null when the address is unusable
                $table->string('url_hash', 64)->nullable();
                $table->string('source', 20)->nullable();     // website | social
                $table->string('platform', 20)->nullable();
                $table->string('locale', 5)->default('en');
                $table->string('status', 20)->default('pending'); // pending | processing | completed | partial | failed
                $table->string('error', 40)->nullable();
                $table->json('score')->nullable();
                $table->timestamp('started_at')->nullable();
                $table->timestamp('finished_at')->nullable();
                $table->timestamps();
                $table->index(['user_id', 'id']);
                $table->index(['status', 'created_at']);
            });
        }
        if (! Schema::hasTable('growth_analysis_modules')) {
            Schema::create('growth_analysis_modules', function (Blueprint $table) {
                $table->id();
                $table->foreignId('growth_analysis_id')->constrained()->cascadeOnDelete();
                $table->string('module', 30);
                $table->string('status', 20)->default('pending'); // pending | processing | completed | partial | failed | skipped | waiting_authorization
                $table->string('reason', 40)->nullable();
                $table->unsignedTinyInteger('attempts')->default(0);
                $table->boolean('cache_hit')->default(false);
                $table->json('result')->nullable();
                $table->timestamp('started_at')->nullable();
                $table->timestamp('finished_at')->nullable();
                $table->unsignedInteger('duration_ms')->nullable();
                $table->timestamps();
                $table->unique(['growth_analysis_id', 'module']);
            });
        }
        if (! Schema::hasTable('growth_usage')) {
            Schema::create('growth_usage', function (Blueprint $table) {
                $table->id();
                // Kept after an account is deleted: spending stays countable.
                $table->foreignId('growth_analysis_id')->nullable()->constrained()->nullOnDelete();
                $table->string('module', 30);
                $table->string('kind', 10); // ai | external
                $table->string('provider', 30);
                $table->string('model', 60)->nullable();
                $table->unsignedTinyInteger('attempt')->default(1);
                $table->boolean('success')->default(true);
                $table->string('error', 40)->nullable();
                $table->unsignedInteger('input_tokens')->default(0);
                $table->unsignedInteger('output_tokens')->default(0);
                $table->decimal('cost_usd', 12, 6)->default(0);
                $table->boolean('cost_estimated')->default(false); // no usage came back (timeout): worst case booked
                $table->unsignedInteger('duration_ms')->nullable();
                $table->timestamp('created_at')->nullable();
                $table->index(['kind', 'created_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('growth_usage');
        Schema::dropIfExists('growth_analysis_modules');
        Schema::dropIfExists('growth_analyses');
    }
};
