<?php

namespace App\Actions\Registration;

use App\Exceptions\Registration\AlreadyRegisteredException;
use App\Exceptions\Registration\RegistrationClosedException;
use App\Exceptions\Registration\SoldOutException;
use App\Models\Event;
use App\Models\Registration;
use App\Models\User;
use App\Notifications\RegistrationUpdated;
use App\Services\RegistrationWriter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Registers one attendee for a public event.
 *
 * The first status depends on the ticket type:
 *   requires approval → pending_approval
 *   free              → confirmed
 *   paid              → awaiting_payment, spot held for config('registrations.payment_window_minutes')
 *
 * Capacity: the ticket type row is locked while counting (RegistrationWriter::lockTicketTypes),
 * so two requests for the last spot are processed one after the other and only one gets it.
 */
final class RegisterForEvent
{
    public function __construct(private readonly RegistrationWriter $writer) {}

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

        // Lock → check → insert, all in one transaction (see RegistrationWriter for why)
        $result = DB::transaction(function () use ($event, $data, $user): array {
            $ticketType = $this->writer->lockTicketTypes([$data['ticket_type_id']])->firstOrFail();

            $this->writer->ensureEmailFree($event, $data['email']);
            $this->writer->ensureSpots($ticketType);

            return $this->writer->create($event, $ticketType, $data, $this->writer->firstStatus($ticketType), ['user_id' => $user?->id]);
        });

        // After the commit. Notification::route() emails an address without a User model
        // (most attendees have no account); the email itself is queued
        Notification::route('mail', $result['registration']->email)->notify(new RegistrationUpdated($result['registration']));

        return $result;
    }
}
