<?php

namespace App\Http\Requests\Seating;

use App\Http\Requests\ApiRequest;

/**
 * The attendee picks seats for themselves and their guests, identified by reference.
 * Ownership, sections and availability are checked in SeatController / SeatingService.
 */
final class ChooseSeatsRequest extends ApiRequest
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
            'assignments' => ['required', 'array', 'min:1', 'max:11'],
            'assignments.*.reference' => ['required', 'string', 'distinct'],
            'assignments.*.seatId' => ['present', 'nullable', 'integer'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ['assignments.*.reference' => 'reference', 'assignments.*.seatId' => 'seat'];
    }
}
