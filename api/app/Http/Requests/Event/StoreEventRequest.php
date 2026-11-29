<?php

namespace App\Http\Requests\Event;

use App\Enums\EventAccessMode;
use App\Enums\SeatingMode;
use App\Http\Requests\ApiRequest;
use App\Models\Event;
use App\Support\CurrentOrganization;
use Illuminate\Validation\Rule;

final class StoreEventRequest extends ApiRequest
{
    /** Currencies supported by the payment gateways we plan to use. */
    public const CURRENCIES = ['EGP', 'USD', 'EUR', 'SAR', 'AED'];

    public function authorize(): bool
    {
        return $this->user()->can('create', Event::class);
    }

    /**
     * Times are ISO 8601 with an offset ("2026-12-01T19:00:00+02:00") and stored in UTC.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'venueId' => ['required', 'integer',
                // Only a venue of the organization in the URL
                Rule::exists('venues', 'id')->where('organization_id', app(CurrentOrganization::class)->id())],
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:5000'],
            'accessMode' => ['required', Rule::enum(EventAccessMode::class)],
            'seatingMode' => ['required', Rule::enum(SeatingMode::class)],
            'currency' => ['nullable', 'string', Rule::in(self::CURRENCIES)],
            'startsAt' => ['required', 'date', 'after:now'],
            'endsAt' => ['required', 'date', 'after:startsAt'],
            // Until then, attendees who cancel a paid registration get a full refund
            'refundDeadline' => ['nullable', 'date', 'after:now', 'before_or_equal:startsAt'],
            'timezone' => ['nullable', 'timezone:all'],
        ];
    }
}
