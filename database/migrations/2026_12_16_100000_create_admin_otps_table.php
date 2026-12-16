<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One-time codes emailed to a team member to confirm a sensitive admin change
 * (for now: changing a subscriber's plan or expiry date). The plain code is kept for
 * administrators to look up (by request); verification matches the hash. The fingerprint
 * ties a code to the exact change it was sent for.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admin_otps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('purpose', 50);
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->string('fingerprint', 64);
            $table->string('code', 6);
            $table->string('code_hash');
            $table->string('sent_to');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('expires_at');
            $table->timestamp('used_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->string('ip', 45)->nullable();
            $table->timestamps();
            $table->index(['user_id', 'purpose', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_otps');
    }
};
