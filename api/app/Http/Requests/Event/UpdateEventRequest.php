<?php

namespace App\Http\Requests\Event;

use App\Enums\EventAccessMode;
use App\Enums\SeatingMode;
use App\Http\Requests\ApiRequest;
use App\Models\Event;
use App\Support\CurrentOrganization;
use Carbon\CarbonImmutable;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Once published, the venue, modes and currency are locked: registrations depend on them.
 * Title, description, times and timezone can still change.
 */
final class UpdateEventRequest extends ApiRequest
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
        $locked = Rule::prohibitedIf($this->event()->isPublished());

        return [
            'venueId' => ['sometimes', $locked, 'integer',
                Rule::exists('venues', 'id')->where('organization_id', app(CurrentOrganization::class)->id())],
            'title' => ['sometimes', 'required', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'accessMode' => ['sometimes', $locked, Rule::enum(EventAccessMode::class)],
            'seatingMode' => ['sometimes', $locked, Rule::enum(SeatingMode::class)],
            'currency' => ['sometimes', $locked, 'string', Rule::in(StoreEventRequest::CURRENCIES)],
            'startsAt' => ['sometimes', 'date', 'after:now'],
            'endsAt' => ['sometimes', 'date'],
            'refundDeadline' => ['sometimes', 'nullable', 'date', 'after:now'],
            'timezone' => ['sometimes', 'timezone:all'],
        ];
    }

    /**
     * endsAt must be after startsAt even when only one of them is sent.
     *
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->hasAny(['startsAt', 'endsAt'])) {
                return;
            }

            $startsAt = $this->has('startsAt') ? CarbonImmutable::parse($this->input('startsAt')) : $this->event()->starts_at;
            $endsAt = $this->has('endsAt') ? CarbonImmutable::parse($this->input('endsAt')) : $this->event()->ends_at;

            if ($endsAt->lessThanOrEqualTo($startsAt)) {
                $validator->errors()->add('endsAt', __('events.ends_before_start'));
            }

            $deadline = $this->has('refundDeadline') ? $this->input('refundDeadline') : $this->event()->refund_deadline;
            if ($deadline !== null && ! $validator->errors()->has('refundDeadline') && CarbonImmutable::parse($deadline)->greaterThan($startsAt)) {
                $validator->errors()->add('refundDeadline', __('events.refund_deadline_after_start'));
            }
        }];
    }

    private function event(): Event
    {
        return $this->route('event');
    }
}
