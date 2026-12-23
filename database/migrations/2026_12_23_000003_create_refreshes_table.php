<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per refresh request, however many attempts it takes.
        Schema::create('refreshes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('account_id')->constrained();
            $table->foreignId('profile_id')->constrained();
            $table->string('status')->default('pending')->index();
            // Equals profile_id while pending and null once finished. The
            // unique index is what stops two pending refreshes per profile.
            $table->unsignedBigInteger('active_key')->nullable()->unique();
            $table->unsignedInteger('upstream_attempts')->default(0);
            $table->unsignedInteger('rate_limited_count')->default(0);
            $table->unsignedInteger('transient_count')->default(0);
            $table->unsignedInteger('invalid_count')->default(0);
            $table->timestamp('queued_at');
            $table->timestamp('finished_at')->nullable();
            $table->timestamp('expires_at')->index();
            $table->string('failure_code')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('refreshes');
    }
};
