<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One checkout attempt. A registration may have several (a failed card, then a retry).
     */
    public function up(): void
    {
        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('event_id')->constrained()->cascadeOnDelete();
            // The registration that pays (an invitee pays for their guests too, see payment_items)
            $table->foreignId('registration_id')->constrained()->cascadeOnDelete();
            $table->string('gateway', 20);
            // Gateway checkout id (Stripe Checkout Session id)
            $table->string('gateway_reference')->nullable();
            // Gateway charge id, needed for refunds (Stripe PaymentIntent id)
            $table->string('gateway_payment_id')->nullable();
            $table->text('checkout_url')->nullable();
            // Minor units of the event currency
            $table->unsignedBigInteger('amount');
            $table->unsignedBigInteger('refunded_amount')->default(0);
            $table->char('currency', 3);
            $table->string('status');
            $table->dateTime('checkout_expires_at')->nullable();
            $table->dateTime('paid_at')->nullable();
            $table->string('failure_reason')->nullable();
            $table->timestamps();

            $table->unique(['gateway', 'gateway_reference']);
            $table->index(['registration_id', 'status']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('payments');
    }
};
