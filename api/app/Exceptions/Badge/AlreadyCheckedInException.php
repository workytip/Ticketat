<?php

namespace App\Exceptions\Badge;

use App\Exceptions\DomainException;
use App\Models\CheckIn;
use Illuminate\Http\JsonResponse;

/**
 * The badge was already used: tells the gate staff when and where, so they can tell
 * a returning attendee from a copied badge.
 */
final class AlreadyCheckedInException extends DomainException
{
    public function __construct(public readonly CheckIn $checkIn)
    {
        $event = $checkIn->registration->event;

        parent::__construct(__('check_in.already', [
            'time' => $checkIn->created_at->setTimezone($event->timezone)->format('H:i'),
            'gate' => $checkIn->gate ? __('check_in.at_gate', ['gate' => $checkIn->gate]) : '',
        ]));
    }

    public function status(): int
    {
        return 409;
    }

    public function render(): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'checkIn' => [
                'checkedInAt' => $this->checkIn->created_at->toIso8601String(),
                'gate' => $this->checkIn->gate,
                'name' => $this->checkIn->registration->name,
            ],
        ], 409);
    }
}
