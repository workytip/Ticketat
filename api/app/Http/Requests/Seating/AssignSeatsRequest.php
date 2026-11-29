<?php

namespace App\Http\Requests\Seating;

use App\Enums\OrganizationPermission;
use App\Http\Requests\ApiRequest;
use App\Models\Event;
use Illuminate\Validation\Rule;

/**
 * The organizer places registrations (protocol seating), or moves people in any seated event.
 * seatId null removes the seat.
 */
final class AssignSeatsRequest extends ApiRequest
{
    public function authorize(): bool
    {
        return $this->user()->can(OrganizationPermission::ManageRegistrations->value);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'assignments' => ['required', 'array', 'min:1', 'max:500'],
            'assignments.*.registrationId' => ['required', 'integer', 'distinct',
                Rule::exists('registrations', 'id')->where('event_id', $this->event()->id)],
            'assignments.*.seatId' => ['present', 'nullable', 'integer'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ['assignments.*.registrationId' => 'registration', 'assignments.*.seatId' => 'seat'];
    }

    private function event(): Event
    {
        return $this->route('event');
    }
}
