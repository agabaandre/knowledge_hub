<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * access_logs only had its primary key, so the metrics GROUP BY country,
     * the per-IP geolocation backfill, and any ip_address lookup scanned the
     * whole (1.5M-row) table. Both columns are hot paths now.
     */
    public function up(): void
    {
        if (! Schema::hasTable('access_logs')) {
            return;
        }

        $existing = array_map(fn ($i) => $i->Key_name, DB::select('SHOW INDEX FROM access_logs'));

        Schema::table('access_logs', function (Blueprint $table) use ($existing): void {
            if (! in_array('access_logs_ip_address_index', $existing, true)) {
                $table->index('ip_address');
            }
            if (! in_array('access_logs_country_index', $existing, true)) {
                $table->index('country');
            }
            if (! in_array('access_logs_created_at_index', $existing, true)) {
                $table->index('created_at');
            }
        });
    }

    public function down(): void
    {
        Schema::table('access_logs', function (Blueprint $table): void {
            $table->dropIndex('access_logs_ip_address_index');
            $table->dropIndex('access_logs_country_index');
            $table->dropIndex('access_logs_created_at_index');
        });
    }
};
