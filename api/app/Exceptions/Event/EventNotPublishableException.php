<?php

namespace App\Exceptions\Event;

use App\Exceptions\DomainException;
use Illuminate\Http\JsonResponse;

/**
 * The event is missing something it needs before people can register.
 */
final class EventNotPublishableException extends DomainException
{
    /**
     * @param  list<string>  $reasons  Every problem at once, so the organizer can fix them together.
     */
    public function __construct(public readonly array $reasons)
    {
        parent::__construct(__('events.not_publishable'));
    }

    public function status(): int
    {
        return 422;
    }

    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage(), 'reasons' => $this->reasons], $this->status());
    }
}
