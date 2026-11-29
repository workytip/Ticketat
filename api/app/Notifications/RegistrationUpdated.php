<?php

namespace App\Notifications;

use App\Enums\RegistrationStatus;
use App\Models\Registration;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Emails the attendee whenever their registration changes status.
 * Sent on demand to the registration email, because attendees may not have an account.
 */
final class RegistrationUpdated extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * @param  int|null  $refundAmount  Minor units being refunded, mentioned in the email
     */
    public function __construct(public readonly Registration $registration, public readonly ?int $refundAmount = null) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $registration = $this->registration->loadMissing('event', 'ticketType');
        $event = $registration->event;

        $message = (new MailMessage)
            ->subject(__('registration_mail.subject.'.$registration->status->value, ['event' => $event->title]))
            ->greeting(__('registration_mail.greeting', ['name' => $registration->name]))
            ->line(__('registration_mail.body.'.$registration->status->value, [
                'event' => $event->title,
                'ticket' => $registration->ticketType->name,
                'expires' => $registration->expires_at?->setTimezone($event->timezone)->format('Y-m-d H:i'),
                'reason' => $registration->rejection_reason ?? '-',
            ]))
            ->line(__('registration_mail.reference', ['reference' => $registration->reference]));

        if ($this->refundAmount) {
            $message->line(__('registration_mail.refund', [
                'amount' => number_format($this->refundAmount / 100, 2),
                'currency' => $event->currency,
            ]));
        }

        if ($registration->status !== RegistrationStatus::Rejected) {
            $message->action(__('registration_mail.action'), self::manageUrl($registration));
        }

        return $message;
    }

    /**
     * Frontend page for the attendee; the token lets guests open it without an account.
     */
    public static function manageUrl(Registration $registration): string
    {
        return rtrim(config('registrations.frontend_url'), '/')
            ."/registrations/{$registration->reference}?token={$registration->access_token}";
    }
}
