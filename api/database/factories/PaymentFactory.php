<?php

namespace Database\Factories;

use App\Enums\PaymentStatus;
use App\Models\Payment;
use App\Models\Registration;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Payment>
 */
class PaymentFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'registration_id' => Registration::factory(),
            'event_id' => fn (array $a) => Registration::withoutGlobalScopes()->find($a['registration_id'])->event_id,
            'organization_id' => fn (array $a) => Registration::withoutGlobalScopes()->find($a['registration_id'])->organization_id,
            'gateway' => 'fake',
            'gateway_reference' => 'fake_'.Str::random(24),
            'amount' => 100000,
            'refunded_amount' => 0,
            'currency' => 'EGP',
            'status' => PaymentStatus::Pending,
            'checkout_expires_at' => now()->addMinutes(30),
        ];
    }
}
