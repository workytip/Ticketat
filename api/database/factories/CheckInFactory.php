<?php

namespace Database\Factories;

use App\Models\CheckIn;
use App\Models\Registration;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CheckIn>
 */
class CheckInFactory extends Factory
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
            'gate' => 'Main gate',
            'method' => 'scan',
            'created_at' => now(),
        ];
    }
}
