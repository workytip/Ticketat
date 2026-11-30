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
 * Shared building blocks for creating registrations, used by every flow that creates one:
 * RegisterForEvent (the public form), AcceptInvitation (an invitee and their guests) and
 * HandlePaymentWebhook (checks again when a late payment arrives).
 *
 * The problem it solves is **overselling**. A ticket type has a capacity (say 100). Two
 * people registering for the last spot at the same moment could both count 99 taken,
 * both see room, and both insert: 101. Unlike seats, there is no single row a unique
 * index can protect ("one of 100 spots" is not a row), so a lock is used instead:
 *
 *   1. lockTicketTypes(): SELECT ... FOR UPDATE on the ticket type rows. A second request
 *      that wants the same rows waits here until the first one's transaction ends.
 *   2. ensureSpots(): count, now that nobody else can change the count in between.
 *   3. create(): insert.
 *   4. The caller's transaction commits, the lock is released, the waiting request goes
 *      on and counts again, now seeing the new registration.
 *
 * That is why **every method must run inside a DB transaction opened by the caller**: a
 * lock taken outside a transaction is released at once and protects nothing.
 */
final class RegistrationWriter
{
    /**
     * Lock ticket type rows (SELECT ... FOR UPDATE) until the transaction ends, so concurrent
     * requests count and insert one after the other.
     *
     * Always locked in id order. An invitation can register a guest on another ticket type
     * than the host, so one request may lock two rows. If request A locks 1 then 2 while
     * request B locks 2 then 1, each waits for the other forever (a deadlock); the database
     * would kill one of them. Locking in the same order everywhere makes that impossible.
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
     * Refuses when the ticket type has fewer than $spots spots left. Call it after
     * lockTicketTypes(), in the same transaction, or the count can be stale.
     *
     * "Taken" means holding a spot (Registration::scopeHoldingSpot): pending approval,
     * confirmed, or awaiting payment and not yet past expires_at. An unpaid registration
     * frees its spot the moment its payment window ends, even before the scheduler marks
     * it expired.
     *
     * withoutGlobalScopes(): the public registration runs without a current organization
     * (the visitor is not a member), so the tenant scope must be lifted to count.
     *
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
     * One active registration per email per event. A cancelled or expired one does not
     * count, so a person can register again after cancelling. Emails are compared in
     * lower case (they are stored lower case by create()).
     *
     * Guests registered by an invitee may have no email: nothing to check then.
     *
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
     *
     * $skipApproval: an invitation is already the organizer's approval, so invited people
     * skip pending_approval. The full state machine is in RegistrationStatus.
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
     * Inserts the registration and returns it with its access token.
     *
     * The access token ("manage token") is what lets an attendee without an account see,
     * pay for or cancel their registration from the link in their email. It is returned
     * here once, in plain text, to be put in that link; the database keeps it encrypted
     * (the "encrypted" cast on Registration), and it is compared with hash_equals().
     *
     * A registration awaiting payment gets expires_at = now + the payment window
     * (REGISTRATION_PAYMENT_WINDOW_MINUTES, 15): unpaid by then, it stops holding its spot
     * and `registrations:expire` (the scheduler) marks it expired.
     *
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
        // Set one by one, not in the array above: these columns are not mass-assignable
        // (#[Fillable] on the model), so a request can never set them. organization_id is
        // normally filled from the current organization, but these flows run without one.
        $registration->organization_id = $event->organization_id;
        $registration->invitation_id = $links['invitation_id'] ?? null;
        $registration->host_registration_id = $links['host_registration_id'] ?? null;
        $registration->confirmed_at = $status === RegistrationStatus::Confirmed ? now() : null;
        $registration->save();

        return ['registration' => $registration, 'token' => $token];
    }

    /**
     * TK- plus 8 characters without look-alikes (no 0/O, 1/I/L), easy to read out at the door.
     *
     * 31 possible characters, 8 positions: 31^8 ≈ 850 billion references, so a collision
     * is very unlikely; the loop draws again if one happens. random_int() uses a
     * cryptographically secure generator, so references cannot be predicted. The column is
     * also unique in the database, the final guarantee.
     */
    private function newReference(): string
    {
        do {
            $reference = 'TK-'.collect(range(1, 8))->map(fn () => '23456789ABCDEFGHJKMNPQRSTUVWXYZ'[random_int(0, 30)])->implode('');
        } while (Registration::withoutGlobalScopes()->where('reference', $reference)->exists());

        return $reference;
    }
}
