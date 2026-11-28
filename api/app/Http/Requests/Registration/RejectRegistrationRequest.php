<?php

namespace App\Http\Requests\Registration;

use App\Http\Requests\ApiRequest;

final class RejectRegistrationRequest extends ApiRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('decide', $this->route('registration'));
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // Sent to the attendee in the rejection email
            'reason' => ['nullable', 'string', 'max:500'],
        ];
    }
}
