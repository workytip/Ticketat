<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Sections a ticket type may sit in (seated events only): a Student ticket cannot sit in VIP.
     */
    public function up(): void
    {
        Schema::create('section_ticket_type', function (Blueprint $table) {
            $table->foreignId('ticket_type_id')->constrained()->cascadeOnDelete();
            $table->foreignId('section_id')->constrained()->cascadeOnDelete();

            $table->primary(['ticket_type_id', 'section_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('section_ticket_type');
    }
};
