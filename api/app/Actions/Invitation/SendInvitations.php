<?php

namespace App\Actions\Invitation;

use App\Enums\InvitationStatus;
use App\Exceptions\Invitation\EventNotPublishedException;
use App\Models\Event;
use App\Models\Invitation;
use App\Models\User;
use App\Notifications\InvitationSent;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

/**
 * Sends many invitations at once. Emails that already have a live invitation for the
 * event, or appear twice in the request, are skipped and reported instead of failing
 * the whole batch, so the organizer can paste a list and see what happened.
 */
final class SendInvitations
{
    /**
     * @param  array{ticket_type_id: int, guest_ticket_type_id?: int|null, guest_allowance?: int|null, expires_at?: string|null, invitations: list<array{email: string, name?: string|null, guest_allowance?: int|null}>}  $data
     * @return array{created: list<Invitation>, skipped: list<array{email: string, reason: string}>}
     */
    public function handle(Event $event, array $data, User $inviter): array
    {
        if (! $event->isPublished()) {
            throw new EventNotPublishedException;
        }

        $expiresAt = isset($data['expires_at']) ? CarbonImmutable::parse($data['expires_at'])->utc() : $event->starts_at;
        $alreadyInvited = $event->invitations()->live()->pluck('email')->all();
        $seen = [];
        $created = [];
        $skipped = [];

        DB::transaction(function () use ($event, $data, $inviter, $expiresAt, $alreadyInvited, &$seen, &$created, &$skipped): void {
            foreach ($data['invitations'] as $invitee) {
                $email = Str::lower($invitee['email']);

                if (isset($seen[$email]) || in_array($email, $alreadyInvited, true)) {
                    $skipped[] = ['email' => $email, 'reason' => __(isset($seen[$email]) ? 'invitations.skipped_repeated' : 'invitations.skipped_duplicate')];

                    continue;
                }
                $seen[$email] = true;

                // The link token: the plain value goes only into the email; the database
                // keeps its hash (like a password). Someone who reads the database, or a
                // backup, cannot use the hashes to accept invitations. The link is checked
                // by hashing the token it carries and looking for that hash.
                $token = Str::random(40);
                $invitation = $event->invitations()->create([
                    'ticket_type_id' => $data['ticket_type_id'],
                    'guest_ticket_type_id' => $data['guest_ticket_type_id'] ?? null,
                    'guest_allowance' => $invitee['guest_allowance'] ?? $data['guest_allowance'] ?? 0,
                    'email' => $email,
                    'name' => $invitee['name'] ?? null,
                    'token_hash' => Invitation::hashToken($token),
                    'status' => InvitationStatus::Pending,
                    'expires_at' => $expiresAt,
                    'sent_at' => now(),
                    'invited_by' => $inviter->id,
                ]);

                // Queued after commit: no email for an invitation that was rolled back.
                Notification::route('mail', $email)->notify((new InvitationSent($invitation, $token))->afterCommit());
                $created[] = $invitation;
            }
        });

        return ['created' => $created, 'skipped' => $skipped];
    }
}
