<?php

namespace App\Http\Requests\Event;

use App\Http\Requests\ApiRequest;
use App\Models\Event;
use App\Models\Seat;
use App\Models\TicketType;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Create (POST) and update (PATCH) a ticket type.
 *
 * - price: minor units of the event currency (150000 = EGP 1,500.00), 0 = free.
 * - sectionIds: required for seated events, must be sections of the event's venue;
 *   not allowed for open seating.
 * - Seated events: capacity cannot exceed the seats in the chosen sections.
 */
final class TicketTypeRequest extends ApiRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('update', $this->event());
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $creating = $this->isMethod('POST');
        $sometimes = $creating ? [] : ['sometimes'];
        $seated = $this->event()->seating_mode->usesSeats();

        return [
            'name' => [...$sometimes, 'required', 'string', 'max:100',
                Rule::unique('ticket_types', 'name')->where('event_id', $this->event()->id)->ignore($this->ticketType())],
            'price' => [...$sometimes, 'required', 'integer', 'min:0', 'max:100000000'],
            'capacity' => [...$sometimes, 'required', 'integer', 'min:1', 'max:100000'],
            'requiresApproval' => ['sometimes', 'boolean'],
            'sectionIds' => $seated
                ? [...$sometimes, 'required', 'array', 'min:1']
                : ['prohibited'],
            'sectionIds.*' => ['integer', 'distinct',
                Rule::exists('sections', 'id')->where('venue_id', $this->event()->venue_id)],
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if (! $this->event()->seating_mode->usesSeats() || $validator->errors()->hasAny(['capacity', 'sectionIds', 'sectionIds.*'])) {
                return;
            }

            $capacity = (int) $this->input('capacity', $this->ticketType()?->capacity);
            $sectionIds = $this->input('sectionIds', $this->ticketType()?->sections()->pluck('sections.id')->all() ?? []);
            $seats = Seat::whereIn('section_id', $sectionIds)->count();

            if ($capacity > $seats) {
                $validator->errors()->add('capacity', __('events.capacity_exceeds_seats', ['capacity' => $capacity, 'seats' => $seats]));
            }
        }];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ['sectionIds' => 'sections', 'sectionIds.*' => 'section', 'requiresApproval' => 'requires approval'];
    }

    private function event(): Event
    {
        return $this->route('event');
    }

    private function ticketType(): ?TicketType
    {
        return $this->route('ticketType');
    }
}
