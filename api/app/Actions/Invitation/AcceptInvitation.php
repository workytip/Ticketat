<?php

namespace App\Actions\Invitation;

use App\Enums\InvitationStatus;
use App\Exceptions\Invitation\InvitationClosedException;
use App\Exceptions\Invitation\TooManyGuestsException;
use App\Models\Invitation;
use App\Models\Registration;
use App\Models\User;
use App\Notifications\RegistrationUpdated;
use App\Services\RegistrationWriter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Accepting an invitation (POST /invitations/{token}/accept, docs/api/invitations.md).
 *
 * The organizer invites a person by email (e.g. a graduate), with an allowance of guests
 * (e.g. 2 family members). Accepting creates the invitee's registration plus one
 * registration per guest (each guest gets their own badge), all or nothing: one
 * transaction, so either everybody is registered or nobody is.
 *
 * - Approval is skipped: the organizer chose the invitee.
 * - The invitee's email is the invited one (cannot be changed by whoever holds the link).
 * - The invitation row is locked so a double click cannot accept twice; ticket types are
 *   locked (in id order) so capacity holds under concurrent acceptances.
 */
final class AcceptInvitation
{
    public function __construct(private readonly RegistrationWriter $writer) {}

    /**
     * @param  array{name?: string|null, phone?: string|null, company?: string|null, job_title?: string|null}  $attendee
     * @param  list<array{name: string, email?: string|null}>  $guests
     * @return array{registration: Registration, token: string}
     */
    public function handle(Invitation $invitation, array $attendee, array $guests, ?User $user): array
    {
        if (count($guests) > $invitation->guest_allowance) {
            throw new TooManyGuestsException($invitation->guest_allowance);
        }

        $result = DB::transaction(function () use ($invitation, $attendee, $guests, $user): array {
            // Re-read the invitation *with a lock*. Without it, a double click sends two
            // requests that both read "pending", both pass the check below, and both create
            // registrations. With it, the second request waits, then reads "accepted".
            $invitation = Invitation::withoutGlobalScopes()->whereKey($invitation->id)->lockForUpdate()->firstOrFail();
            $event = $invitation->event;

            if ($invitation->status !== InvitationStatus::Pending || $invitation->isExpired() || $event->starts_at->isPast()) {
                throw new InvitationClosedException;
            }

            // Guests may have their own ticket type ("Guest") or share the invitee's: lock
            // both (the writer removes duplicates and locks in id order)
            $ticketTypes = $this->writer->lockTicketTypes([$invitation->ticket_type_id, $invitation->guestTicketTypeId()]);
            $hostType = $ticketTypes[$invitation->ticket_type_id];
            $guestType = $ticketTypes[$invitation->guestTicketTypeId()];

            $this->writer->ensureEmailFree($event, $invitation->email);
            foreach ($guests as $guest) {
                $this->writer->ensureEmailFree($event, $guest['email'] ?? null);
            }

            // Same ticket type: the invitee and the guests need room together
            if ($hostType->is($guestType)) {
                $this->writer->ensureSpots($hostType, 1 + count($guests));
            } else {
                $this->writer->ensureSpots($hostType);
                $this->writer->ensureSpots($guestType, count($guests));
            }

            $host = $this->writer->create(
                $event,
                $hostType,
                [...$attendee, 'name' => $attendee['name'] ?? $invitation->name, 'email' => $invitation->email],
                $this->writer->firstStatus($hostType, skipApproval: true),
                ['user_id' => $user?->id, 'invitation_id' => $invitation->id],
            );

            // host_registration_id links each guest to the invitee: guests are cancelled with
            // them, and paid for in the same checkout
            foreach ($guests as $guest) {
                $this->writer->create($event, $guestType, $guest, $this->writer->firstStatus($guestType, skipApproval: true), [
                    'invitation_id' => $invitation->id,
                    'host_registration_id' => $host['registration']->id,
                ]);
            }

            $invitation->update(['status' => InvitationStatus::Accepted, 'responded_at' => now()]);

            return $host;
        });

        // Emails after the commit (and queued: RegistrationUpdated implements ShouldQueue),
        // so nobody is emailed about a registration that was rolled back
        $this->notify($result['registration']->load('guests'));

        return $result;
    }

    /**
     * The invitee, and every guest who gave an email.
     */
    private function notify(Registration $host): void
    {
        foreach ([$host, ...$host->guests] as $registration) {
            if ($registration->email !== null) {
                Notification::route('mail', $registration->email)->notify(new RegistrationUpdated($registration));
            }
        }
    }
}
