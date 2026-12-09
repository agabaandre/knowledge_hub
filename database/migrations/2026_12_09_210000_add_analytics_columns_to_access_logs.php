<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Real-traffic analytics: flag bots instead of counting them, key each
     * visit to its session (one row per session; repeat hits update activity),
     * and record last activity so time-on-site can be measured.
     */
    public function up(): void
    {
        if (! Schema::hasTable('access_logs')) {
            return;
        }

        Schema::table('access_logs', function (Blueprint $table): void {
            if (! Schema::hasColumn('access_logs', 'user_agent')) {
                $table->string('user_agent', 500)->nullable();
            }
            if (! Schema::hasColumn('access_logs', 'is_bot')) {
                $table->boolean('is_bot')->default(false)->index();
            }
            if (! Schema::hasColumn('access_logs', 'session_key')) {
                $table->string('session_key', 40)->nullable()->index();
            }
            if (! Schema::hasColumn('access_logs', 'last_activity_at')) {
                $table->dateTime('last_activity_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('access_logs', function (Blueprint $table): void {
            foreach (['user_agent', 'is_bot', 'session_key', 'last_activity_at'] as $column) {
                if (Schema::hasColumn('access_logs', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
