<?php

namespace App\Http\Requests\Invitation;

use App\Http\Requests\ApiRequest;

/**
 * The invitee's own details (the email is fixed by the invitation) and their guests.
 * The guest count is checked against the invitation in AcceptInvitation.
 */
final class AcceptInvitationRequest extends ApiRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:30'],
            'company' => ['nullable', 'string', 'max:255'],
            'jobTitle' => ['nullable', 'string', 'max:255'],
            'guests' => ['nullable', 'array', 'max:10'],
            'guests.*.name' => ['required', 'string', 'max:255'],
            'guests.*.email' => ['nullable', 'string', 'email', 'max:255', 'distinct:ignore_case'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ['jobTitle' => 'job title', 'guests.*.name' => 'guest name', 'guests.*.email' => 'guest email'];
    }
}
