<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('profiles', function (Blueprint $table) {
            // Last likes/revision accepted by ProfileWriter. Code that writes likes any other way
            // (the broken handler) leaves them behind, so stored != validated marks unproven data.
            // No backfill: values written before the fix cannot be proven.
            $table->unsignedBigInteger('validated_likes')->nullable()->after('likes');
            $table->unsignedBigInteger('validated_revision')->nullable()->after('validated_likes');
            $table->unique(['source', 'upstream_id']);
        });

        Schema::table('refresh_attempts', function (Blueprint $table) {
            $table->unsignedBigInteger('likes')->nullable()->after('http_status');
        });
    }

    public function down(): void
    {
        Schema::table('refresh_attempts', fn (Blueprint $table) => $table->dropColumn('likes'));
        Schema::table('profiles', function (Blueprint $table) {
            $table->dropUnique(['source', 'upstream_id']);
            $table->dropColumn(['validated_likes', 'validated_revision']);
        });
    }
};
