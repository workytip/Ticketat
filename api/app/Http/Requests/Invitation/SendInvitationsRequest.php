<?php

namespace App\Http\Requests\Invitation;

use App\Http\Requests\ApiRequest;
use App\Models\Event;
use App\Models\Invitation;
use Carbon\CarbonImmutable;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Up to 500 invitations per request, sharing the same ticket types and deadline.
 * guestAllowance can be set for everyone and overridden per invitee.
 */
final class SendInvitationsRequest extends ApiRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('create', Invitation::class);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $ticketTypeOfEvent = Rule::exists('ticket_types', 'id')->where('event_id', $this->event()->id);

        return [
            'ticketTypeId' => ['required', 'integer', $ticketTypeOfEvent],
            'guestTicketTypeId' => ['nullable', 'integer', $ticketTypeOfEvent],
            'guestAllowance' => ['nullable', 'integer', 'min:0', 'max:10'],
            'expiresAt' => ['nullable', 'date', 'after:now'],
            'invitations' => ['required', 'array', 'min:1', 'max:500'],
            'invitations.*.email' => ['required', 'string', 'email', 'max:255'],
            'invitations.*.name' => ['nullable', 'string', 'max:255'],
            'invitations.*.guestAllowance' => ['nullable', 'integer', 'min:0', 'max:10'],
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($this->filled('expiresAt') && ! $validator->errors()->has('expiresAt')
                && CarbonImmutable::parse($this->input('expiresAt'))->greaterThan($this->event()->starts_at)) {
                $validator->errors()->add('expiresAt', __('invitations.expires_after_start'));
            }
        }];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'ticketTypeId' => 'ticket type',
            'guestTicketTypeId' => 'guest ticket type',
            'invitations.*.email' => 'email',
            'invitations.*.guestAllowance' => 'guest allowance',
        ];
    }

    private function event(): Event
    {
        return $this->route('event');
    }
}
