<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One attendee's registration for an event (one person = one registration = one badge).
     */
    public function up(): void
    {
        Schema::create('registrations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('event_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ticket_type_id')->constrained()->restrictOnDelete();
            // Set only when the attendee was signed in; accounts are optional
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            // Public code shown to the attendee and on the badge: TK-7Q2M9XKA
            $table->string('reference', 20)->unique();
            // Guest management token, encrypted with APP_KEY (not hashed: every email needs the link)
            $table->text('access_token');

            $table->string('name');
            $table->string('email');
            $table->string('phone', 30)->nullable();
            $table->string('company')->nullable();
            $table->string('job_title')->nullable();

            $table->string('status');
            // awaiting_payment only: the spot is released after this time
            $table->dateTime('expires_at')->nullable();
            $table->dateTime('confirmed_at')->nullable();
            $table->dateTime('decided_at')->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('rejection_reason', 500)->nullable();
            $table->dateTime('cancelled_at')->nullable();
            $table->timestamps();

            // Capacity count per ticket type, duplicate check per event + email
            $table->index(['ticket_type_id', 'status']);
            $table->index(['event_id', 'email']);
            $table->index(['status', 'expires_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('registrations');
    }
};
