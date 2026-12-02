<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Platform admins: the people who run Ticketat itself and may see every organization in
 * the admin overview. Not an organization role (owner, manager, staff are per tenant):
 * this one is platform-wide, so it is a flag on the user. It is set only from the server
 * (php artisan admin:grant), never through the API.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_admin')->default(false)->after('password');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('is_admin');
        });
    }
};
