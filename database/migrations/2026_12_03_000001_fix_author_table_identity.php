<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Legacy imports left author.id as plain INT (no PRIMARY KEY, no
     * AUTO_INCREMENT) on some country hubs. Every insert then lands as id 0,
     * AuthorsRepository::ensureAuthorForUser() throws, and public
     * registration responds 500 (Dec 2026, Tunisia).
     */
    public function up(): void
    {
        if (! Schema::hasTable('author') || DB::getDriverName() !== 'mysql') {
            return;
        }

        // MySQL 8 serves information_schema column names in uppercase; alias them.
        $column = DB::selectOne(
            "SELECT EXTRA AS extra, COLUMN_KEY AS column_key FROM information_schema.columns
             WHERE table_schema = DATABASE() AND table_name = 'author' AND column_name = 'id'"
        );
        if (! $column || str_contains(strtolower((string) $column->extra), 'auto_increment')) {
            return; // already healthy
        }

        // Rows with id=0 are debris from failed inserts and can never be
        // referenced (lookups require id > 0); they would break the PK add.
        DB::table('author')->where('id', 0)->delete();

        if (strtoupper((string) $column->column_key) !== 'PRI') {
            DB::statement('ALTER TABLE `author` ADD PRIMARY KEY (`id`)');
        }
        DB::statement('ALTER TABLE `author` MODIFY `id` INT NOT NULL AUTO_INCREMENT');
    }

    public function down(): void
    {
        // Leaving a working identity column in place is always safe.
    }
};
