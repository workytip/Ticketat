<?php

namespace App\Http\Requests\Registration;

use App\Http\Requests\ApiRequest;
use App\Models\Event;
use App\Services\PublicEventService;
use Illuminate\Validation\Rule;

/**
 * Public registration: signing in is optional.
 */
final class RegisterRequest extends ApiRequest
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
            'ticketTypeId' => ['required', 'integer', Rule::exists('ticket_types', 'id')->where('event_id', $this->event()->id)],
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:30'],
            'company' => ['nullable', 'string', 'max:255'],
            'jobTitle' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ['ticketTypeId' => 'ticket type', 'jobTitle' => 'job title'];
    }

    private ?Event $event = null;

    /**
     * The published public event from the URL; drafts and invite-only events are a 404.
     */
    public function event(): Event
    {
        return $this->event ??= app(PublicEventService::class)->findBySlug($this->route('slug'));
    }
}
