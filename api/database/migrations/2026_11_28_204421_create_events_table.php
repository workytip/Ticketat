<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            // restrict: a venue with events cannot be deleted
            $table->foreignId('venue_id')->constrained()->restrictOnDelete();
            $table->string('title');
            // Globally unique: used in public URLs (/events/{slug})
            $table->string('slug')->unique();
            $table->text('description')->nullable();
            $table->string('access_mode');
            $table->string('seating_mode');
            $table->char('currency', 3);
            // Stored in UTC; `timezone` is the event's local zone for display
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->string('timezone');
            $table->string('status');
            $table->dateTime('published_at')->nullable();
            $table->timestamps();

            $table->index(['organization_id', 'starts_at']);
            $table->index(['status', 'access_mode', 'starts_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('events');
    }
};
