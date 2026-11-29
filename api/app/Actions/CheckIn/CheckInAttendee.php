<?php

namespace App\Actions\CheckIn;

use App\Enums\RegistrationStatus;
use App\Events\AttendeeCheckedIn;
use App\Exceptions\Badge\AlreadyCheckedInException;
use App\Exceptions\Badge\BadgeForAnotherEventException;
use App\Exceptions\Badge\CheckInClosedException;
use App\Exceptions\Badge\InvalidBadgeException;
use App\Exceptions\Badge\RegistrationCannotEnterException;
use App\Models\CheckIn;
use App\Models\Event;
use App\Models\Registration;
use App\Models\User;
use App\Services\BadgeSigner;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Laravel\Passport\Client;

/**
 * Lets one attendee in, from a scanned QR (signature verified) or a typed reference
 * (when a badge cannot be read). Checks, in order: badge authentic, same event, check-in
 * window open, not already in, registration confirmed. The unique index on
 * check_ins.registration_id settles two gates scanning the same badge at once.
 */
final class CheckInAttendee
{
    public function __construct(private readonly BadgeSigner $signer) {}

    /**
     * @param  User|Client  $scanner  A gate member, or a scanner device (Passport client)
     */
    public function handle(Event $event, ?string $qr, ?string $reference, ?string $gate, User|Client $scanner): CheckIn
    {
        if ($qr !== null) {
            $badge = $this->signer->verify($qr);

            if ($badge['event_id'] !== $event->id) {
                throw new BadgeForAnotherEventException;
            }

            $reference = $badge['reference'];
        }

        $registration = $event->registrations()->with('ticketType', 'checkIn')->where('reference', $reference)->first()
            // A correctly signed badge whose registration no longer exists is treated as invalid
            ?? throw ($qr !== null ? new InvalidBadgeException : (new ModelNotFoundException)->setModel(Registration::class));

        if (! $event->checkInIsOpen()) {
            throw new CheckInClosedException;
        }

        if ($registration->checkIn) {
            throw new AlreadyCheckedInException($registration->checkIn->setRelation('registration', $registration));
        }

        if ($registration->status !== RegistrationStatus::Confirmed) {
            throw new RegistrationCannotEnterException($registration->status);
        }

        try {
            $checkIn = CheckIn::create([
                'event_id' => $event->id,
                'registration_id' => $registration->id,
                'checked_in_by' => $scanner instanceof User ? $scanner->id : null,
                'scanner_client_id' => $scanner instanceof Client ? $scanner->getKey() : null,
                'gate' => $gate,
                'method' => $qr !== null ? 'scan' : 'manual',
                'created_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            // Another gate let this badge in a moment ago
            throw new AlreadyCheckedInException($registration->checkIn()->firstOrFail()->setRelation('registration', $registration));
        }

        $checkIn->setRelation('registration', $registration);
        AttendeeCheckedIn::dispatch($checkIn, $this->totals($event));

        return $checkIn;
    }

    /**
     * @return array{checkedIn: int, expected: int}
     */
    public function totals(Event $event): array
    {
        return [
            'checkedIn' => $event->checkIns()->count(),
            'expected' => $event->registrations()->where('status', RegistrationStatus::Confirmed)->count(),
        ];
    }
}
