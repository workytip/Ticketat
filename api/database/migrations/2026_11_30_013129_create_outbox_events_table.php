<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Transactional outbox (ADR 0006): integration events are written here in the same
 * transaction as the change they describe, then published to the event bus by
 * `php artisan outbox:relay`. The auto-increment id is the publishing order.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('outbox_events', function (Blueprint $table) {
            $table->id();
            $table->uuid('event_id')->unique();
            $table->string('type', 100);
            $table->unsignedSmallInteger('version');
            $table->json('payload');
            $table->timestamp('occurred_at', 6);
            $table->timestamp('published_at', 6)->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->text('last_error')->nullable();

            // The relay reads the oldest unpublished events
            $table->index(['published_at', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('outbox_events');
    }
};
