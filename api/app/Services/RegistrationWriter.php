<?php

namespace App\Services;

use App\Enums\RegistrationStatus;
use App\Exceptions\Registration\AlreadyRegisteredException;
use App\Exceptions\Registration\SoldOutException;
use App\Models\Event;
use App\Models\Registration;
use App\Models\TicketType;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;

/**
 * Shared building blocks for creating registrations (public registration and invitations).
 * Every method must run inside a DB transaction opened by the caller.
 */
final class RegistrationWriter
{
    /**
     * Lock ticket type rows (SELECT ... FOR UPDATE) until the transaction ends, so concurrent
     * requests count and insert one after the other. Always locked in id order: two requests
     * locking the same rows in opposite orders would deadlock.
     *
     * @param  list<int>  $ids
     * @return Collection<int, TicketType> keyed by id
     */
    public function lockTicketTypes(array $ids): Collection
    {
        $ids = array_values(array_unique($ids));
        sort($ids);

        return TicketType::whereKey($ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
    }

    /**
     * @throws SoldOutException when fewer than $spots spots are left
     */
    public function ensureSpots(TicketType $ticketType, int $spots = 1): void
    {
        $taken = Registration::withoutGlobalScopes()
            ->where('ticket_type_id', $ticketType->id)
            ->holdingSpot()
            ->count();

        if ($taken + $spots > $ticketType->capacity) {
            throw new SoldOutException;
        }
    }

    /**
     * @throws AlreadyRegisteredException
     */
    public function ensureEmailFree(Event $event, ?string $email): void
    {
        if ($email === null) {
            return;
        }

        $exists = Registration::withoutGlobalScopes()
            ->where('event_id', $event->id)
            ->where('email', Str::lower($email))
            ->holdingSpot()
            ->exists();

        if ($exists) {
            throw new AlreadyRegisteredException;
        }
    }

    /**
     * First status of a new registration:
     *   needs approval → pending_approval, free → confirmed, paid → awaiting_payment.
     */
    public function firstStatus(TicketType $ticketType, bool $skipApproval = false): RegistrationStatus
    {
        return match (true) {
            $ticketType->requires_approval && ! $skipApproval => RegistrationStatus::PendingApproval,
            $ticketType->isFree() => RegistrationStatus::Confirmed,
            default => RegistrationStatus::AwaitingPayment,
        };
    }

    /**
     * @param  array{name: string, email?: string|null, phone?: string|null, company?: string|null, job_title?: string|null}  $attendee
     * @param  array{user_id?: int|null, invitation_id?: int|null, host_registration_id?: int|null}  $links
     * @return array{registration: Registration, token: string}
     */
    public function create(Event $event, TicketType $ticketType, array $attendee, RegistrationStatus $status, array $links = []): array
    {
        $token = Str::random(40);

        $registration = new Registration([
            'event_id' => $event->id,
            'ticket_type_id' => $ticketType->id,
            'user_id' => $links['user_id'] ?? null,
            'reference' => $this->newReference(),
            'access_token' => $token,
            'name' => $attendee['name'],
            'email' => isset($attendee['email']) ? Str::lower($attendee['email']) : null,
            'phone' => $attendee['phone'] ?? null,
            'company' => $attendee['company'] ?? null,
            'job_title' => $attendee['job_title'] ?? null,
            'status' => $status,
            'expires_at' => $status === RegistrationStatus::AwaitingPayment
                ? now()->addMinutes(config('registrations.payment_window_minutes'))
                : null,
        ]);
        // Set explicitly: these flows run without a current organization.
        $registration->organization_id = $event->organization_id;
        $registration->invitation_id = $links['invitation_id'] ?? null;
        $registration->host_registration_id = $links['host_registration_id'] ?? null;
        $registration->confirmed_at = $status === RegistrationStatus::Confirmed ? now() : null;
        $registration->save();

        return ['registration' => $registration, 'token' => $token];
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
