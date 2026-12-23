<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The last valid state of each profile, plus what happened on the
        // last attempt. Success and failure timestamps are kept apart so a
        // failed refresh never looks like a successful one.
        Schema::create('profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained();
            $table->string('username')->unique();
            $table->string('source');
            $table->string('upstream_id')->nullable();
            $table->string('name')->nullable();
            $table->unsignedBigInteger('likes')->nullable();
            $table->unsignedBigInteger('revision')->nullable();
            $table->json('data')->nullable();
            $table->timestamp('last_attempt_at')->nullable();
            $table->timestamp('last_success_at')->nullable();
            $table->timestamp('last_failure_at')->nullable();
            $table->string('last_failure_code')->nullable();
            $table->string('last_failure_message')->nullable();
            $table->timestamp('next_refresh_at')->nullable()->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('profiles');
    }
};
