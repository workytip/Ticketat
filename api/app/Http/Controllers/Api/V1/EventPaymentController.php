<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\PaymentStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\PaymentResource;
use App\Models\Event;
use App\Models\Organization;
use App\Models\Payment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

/**
 * Organizer side: payments of an event and the money summary. Owners and managers only.
 *
 * Docs: docs/api/payments.md#organizer
 */
final class EventPaymentController extends Controller
{
    public function index(Request $request, Organization $organization, Event $event): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', Payment::class);

        $payments = $event->payments()
            ->with('items.registration', 'refunds')
            ->when($request->query('status'), fn ($q, $status) => $q->where('status', $status))
            ->latest('id')
            ->paginate(min((int) $request->query('perPage', 25), 100))
            ->withQueryString();

        return PaymentResource::collection($payments)->additional(['summary' => $this->summary($event)]);
    }

    /**
     * Collected = succeeded (including partly refunded) amounts; net = collected - refunded.
     *
     * @return array{currency: string, collected: int, refunded: int, net: int, payments: int}
     */
    private function summary(Event $event): array
    {
        $paid = $event->payments()->whereIn('status', [PaymentStatus::Succeeded, PaymentStatus::PartiallyRefunded, PaymentStatus::Refunded]);

        $collected = (int) (clone $paid)->sum('amount');
        $refunded = (int) (clone $paid)->sum('refunded_amount');

        return [
            'currency' => $event->currency,
            'collected' => $collected,
            'refunded' => $refunded,
            'net' => $collected - $refunded,
            'payments' => (clone $paid)->count(),
        ];
    }
}
