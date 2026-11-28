<?php

namespace App\Enums;

/**
 * Registration lifecycle. allowedNext() is the state machine: any other move is rejected.
 *
 *   pending_approval ──approve──▶ awaiting_payment ──paid──▶ confirmed
 *        │      └──approve (free)──────────────────────────▶ confirmed
 *        └──reject──▶ rejected          │ timeout ▶ expired
 *   pending_approval / awaiting_payment / confirmed ──cancel──▶ cancelled
 */
enum RegistrationStatus: string
{
    case PendingApproval = 'pending_approval';
    case AwaitingPayment = 'awaiting_payment';
    case Confirmed = 'confirmed';
    case Rejected = 'rejected';
    case Expired = 'expired';
    case Cancelled = 'cancelled';

    /**
     * @return list<self>
     */
    public function allowedNext(): array
    {
        return match ($this) {
            self::PendingApproval => [self::AwaitingPayment, self::Confirmed, self::Rejected, self::Cancelled],
            self::AwaitingPayment => [self::Confirmed, self::Expired, self::Cancelled],
            self::Confirmed => [self::Cancelled],
            self::Rejected, self::Expired, self::Cancelled => [],
        };
    }

    public function canMoveTo(self $next): bool
    {
        return in_array($next, $this->allowedNext(), true);
    }

    /**
     * Statuses that hold a spot (count towards the ticket type capacity).
     *
     * @return list<self>
     */
    public static function holdingSpot(): array
    {
        return [self::PendingApproval, self::AwaitingPayment, self::Confirmed];
    }
}
