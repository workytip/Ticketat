<?php

use App\Enums\SeatingMode;
use App\Models\Event;
use App\Models\Organization;
use App\Models\OutboxEvent;
use App\Models\Registration;
use App\Models\SeatAssignment;
use App\Models\TicketType;
use App\Services\Integration\Outbox;

/**
 * The integration event shapes are shared with the Go check-in service
 * (contracts/integration-events-v1.json). Both sides test against the same examples:
 * here, that the API still produces exactly these fields with these types.
 */
$contract = json_decode(file_get_contents(__DIR__.'/../../../../contracts/integration-events-v1.json'), true);

/** @return array<string, string> field => JSON type */
function shape(array $values): array
{
    return array_map(fn ($value) => get_debug_type($value), $values);
}

it('produces the envelopes and payloads of the shared contract', function (string $type, array $example) {
    $venue = venueWithSeats(Organization::factory()->create());
    $event = Event::factory()->for($venue)->published()->create(['seating_mode' => SeatingMode::Assigned]);
    $host = Registration::factory()->for(TicketType::factory()->for($event))->create(['company' => 'Cairo University']);
    $guest = Registration::factory()->for(TicketType::factory()->for($event))->create(['host_registration_id' => $host->id, 'company' => 'Cairo University']);
    SeatAssignment::create(['event_id' => $event->id, 'seat_id' => $venue->sections->first()->seats()->first()->id, 'registration_id' => $guest->id]);
    OutboxEvent::query()->delete();

    $outbox = app(Outbox::class);
    $type === Outbox::REGISTRATION_CHANGED ? $outbox->registrationChanged($guest->fresh()) : $outbox->eventChanged($event);
    $envelope = OutboxEvent::sole()->envelope();

    expect(shape($envelope))->toBe(shape($example))
        ->and($envelope['type'])->toBe($example['type'])
        ->and($envelope['version'])->toBe($example['version'])
        ->and(shape($envelope['payload']))->toBe(shape($example['payload']));
})->with(fn () => collect($contract['examples'])->mapWithKeys(fn ($example) => [$example['type'] => [$example['type'], $example]])->all());
