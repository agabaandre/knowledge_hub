<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class AddVerificationSentAtToUsers extends Migration
{
    public function up()
    {
        if (! Schema::hasColumn('users', 'verification_sent_at')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dateTime('verification_sent_at')->nullable()->after('verification_token');
            });
        }
    }

    public function down()
    {
        if (Schema::hasColumn('users', 'verification_sent_at')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('verification_sent_at');
            });
        }
    }
}
