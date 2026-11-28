<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Registrations created from an invitation, and guests of an invitee.
     * Guests may have no email (their badges go to the host).
     */
    public function up(): void
    {
        Schema::table('registrations', function (Blueprint $table) {
            $table->foreignId('invitation_id')->nullable()->after('user_id')->constrained()->nullOnDelete();
            $table->foreignId('host_registration_id')->nullable()->after('invitation_id')->constrained('registrations')->cascadeOnDelete();
            $table->string('email')->nullable()->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('registrations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('host_registration_id');
            $table->dropConstrainedForeignId('invitation_id');
            $table->string('email')->nullable(false)->change();
        });
    }
};
