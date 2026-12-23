<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per HTTP call to the upstream.
        Schema::create('refresh_attempts', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('refresh_id')->constrained('refreshes');
            $table->uuid('job_uuid')->nullable();
            $table->unsignedInteger('delivery')->default(1);
            $table->string('outcome');
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->unsignedBigInteger('revision')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->unsignedInteger('retry_delay')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['refresh_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('refresh_attempts');
    }
};
