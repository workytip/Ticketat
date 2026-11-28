<?php

namespace App\Actions\Registration;

use App\Enums\RegistrationStatus;
use App\Exceptions\Registration\AlreadyRegisteredException;
use App\Exceptions\Registration\RegistrationClosedException;
use App\Exceptions\Registration\SoldOutException;
use App\Models\Event;
use App\Models\Registration;
use App\Models\TicketType;
use App\Models\User;
use App\Notifications\RegistrationUpdated;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

/**
 * Registers one attendee for a public event.
 *
 * The first status depends on the ticket type:
 *   requires approval → pending_approval
 *   free              → confirmed
 *   paid              → awaiting_payment, spot held for config('registrations.payment_window_minutes')
 *
 * Capacity: the ticket type row is locked (SELECT ... FOR UPDATE) while counting, so two
 * requests for the last spot are processed one after the other and only one gets it.
 */
final class RegisterForEvent
{
    /**
     * @param  array{ticket_type_id: int, name: string, email: string, phone?: string|null, company?: string|null, job_title?: string|null}  $data
     * @return array{registration: Registration, token: string}
     *
     * @throws RegistrationClosedException|SoldOutException|AlreadyRegisteredException
     */
    public function handle(Event $event, array $data, ?User $user): array
    {
        if ($event->starts_at->isPast()) {
            throw new RegistrationClosedException;
        }

        $token = Str::random(40);
        $email = Str::lower($data['email']);

        $registration = DB::transaction(function () use ($event, $data, $user, $token, $email): Registration {
            $ticketType = TicketType::whereKey($data['ticket_type_id'])->lockForUpdate()->firstOrFail();

            $this->ensureNotRegistered($event, $email);
            $this->ensureSpotLeft($ticketType);

            [$status, $expiresAt] = $this->firstStatus($ticketType);

            $registration = new Registration([
                'event_id' => $event->id,
                'ticket_type_id' => $ticketType->id,
                'user_id' => $user?->id,
                'reference' => $this->newReference(),
                'access_token' => $token,
                'name' => $data['name'],
                'email' => $email,
                'phone' => $data['phone'] ?? null,
                'company' => $data['company'] ?? null,
                'job_title' => $data['job_title'] ?? null,
                'status' => $status,
                'expires_at' => $expiresAt,
            ]);
            // Set explicitly: public registration runs without a current organization.
            $registration->organization_id = $event->organization_id;
            $registration->confirmed_at = $status === RegistrationStatus::Confirmed ? now() : null;
            $registration->save();

            return $registration;
        });

        Notification::route('mail', $registration->email)->notify(new RegistrationUpdated($registration));

        return ['registration' => $registration, 'token' => $token];
    }

    private function ensureNotRegistered(Event $event, string $email): void
    {
        $exists = Registration::withoutGlobalScopes()
            ->where('event_id', $event->id)
            ->where('email', $email)
            ->holdingSpot()
            ->exists();

        if ($exists) {
            throw new AlreadyRegisteredException;
        }
    }

    private function ensureSpotLeft(TicketType $ticketType): void
    {
        $taken = Registration::withoutGlobalScopes()
            ->where('ticket_type_id', $ticketType->id)
            ->holdingSpot()
            ->count();

        if ($taken >= $ticketType->capacity) {
            throw new SoldOutException;
        }
    }

    /**
     * @return array{RegistrationStatus, Carbon|null}
     */
    private function firstStatus(TicketType $ticketType): array
    {
        return match (true) {
            $ticketType->requires_approval => [RegistrationStatus::PendingApproval, null],
            $ticketType->isFree() => [RegistrationStatus::Confirmed, null],
            default => [RegistrationStatus::AwaitingPayment, now()->addMinutes(config('registrations.payment_window_minutes'))],
        };
    }

    /**
     * TK- plus 8 characters without look-alikes (no 0/O, 1/I/L), easy to read out at the door.
     */
    private function newReference(): string
    {
        do {
            $reference = 'TK-'.collect(range(1, 8))->map(fn () => '23456789ABCDEFGHJKMNPQRSTUVWXYZ'[random_int(0, 30)])->implode('');
        } while (Registration::withoutGlobalScopes()->where('reference', $reference)->exists());

        return $reference;
    }
}
