<?php

namespace App\Notifications;

use App\Models\Invitation;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The invitation email. The plain token is passed in because only its hash is stored.
 */
final class InvitationSent extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly Invitation $invitation, public readonly string $token) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $invitation = $this->invitation->loadMissing('event.organization');
        $event = $invitation->event;
        $local = fn ($date) => $date->setTimezone($event->timezone)->format('Y-m-d H:i');

        $message = (new MailMessage)
            ->subject(__('invitations.mail.subject', ['event' => $event->title]))
            ->greeting(__('invitations.mail.greeting', ['name' => $invitation->name ?? $invitation->email]))
            ->line(__('invitations.mail.intro', ['organizer' => $event->organization->name, 'event' => $event->title, 'date' => $local($event->starts_at)]));

        if ($invitation->guest_allowance > 0) {
            $message->line(__('invitations.mail.guests', ['count' => $invitation->guest_allowance]));
        }

        return $message
            ->line(__('invitations.mail.deadline', ['deadline' => $local($invitation->expires_at)]))
            ->action(__('invitations.mail.action'), self::url($this->token));
    }

    public static function url(string $token): string
    {
        return rtrim(config('registrations.frontend_url'), '/')."/invitations/{$token}";
    }
}
