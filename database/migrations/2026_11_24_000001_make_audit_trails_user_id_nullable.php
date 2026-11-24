<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Auth events (failed logins, rejected social tokens, blocked registrations)
     * have no authenticated user, so the audit trail must accept a null user_id.
     */
    public function up(): void
    {
        if (! Schema::hasTable('audit_trails') || ! Schema::hasColumn('audit_trails', 'user_id')) {
            return;
        }

        Schema::table('audit_trails', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        // Rows with null user_id would violate NOT NULL; leave the column nullable.
    }
};
