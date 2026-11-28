<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * An invitation to an event, answered through a secret link.
     */
    public function up(): void
    {
        Schema::create('invitations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('event_id')->constrained()->cascadeOnDelete();
            // Ticket type of the invitee, and of their guests (may differ: Graduate / Guest)
            $table->foreignId('ticket_type_id')->constrained()->restrictOnDelete();
            $table->foreignId('guest_ticket_type_id')->nullable()->constrained('ticket_types')->restrictOnDelete();
            $table->unsignedTinyInteger('guest_allowance')->default(0);
            $table->string('email');
            $table->string('name')->nullable();
            // SHA-256 of the link token: looked up by hash, the plain token only lives in the email
            $table->char('token_hash', 64)->unique();
            $table->string('status');
            $table->dateTime('expires_at');
            $table->dateTime('sent_at')->nullable();
            $table->dateTime('responded_at')->nullable();
            $table->foreignId('invited_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['event_id', 'email']);
            $table->index(['event_id', 'status']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('invitations');
    }
};
