<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Registration\CancelRegistration;
use App\Actions\Registration\RegisterForEvent;
use App\Http\Controllers\Controller;
use App\Http\Requests\Registration\RegisterRequest;
use App\Http\Resources\RegistrationResource;
use App\Models\Registration;
use App\Models\Scopes\OrganizationScope;
use App\Models\User;
use App\Services\RegistrationAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Attendee side: register (account optional), view and cancel own registrations.
 * Access rules: RegistrationAccess (reference + token or owning account).
 *
 * Docs: docs/api/registrations.md
 */
final class RegistrationController extends Controller
{
    public function store(RegisterRequest $request, RegisterForEvent $action): JsonResponse
    {
        $result = $action->handle($request->event(), $request->prepareForDatabase(), $this->optionalUser($request));

        $resource = new RegistrationResource($result['registration']->load('event', 'ticketType'));
        $resource->manageToken = $result['token'];

        return $resource->response()->setStatusCode(201);
    }

    public function show(Request $request, string $reference): RegistrationResource
    {
        return new RegistrationResource($this->findOwned($request, $reference));
    }

    public function cancel(Request $request, string $reference, CancelRegistration $action): JsonResponse
    {
        $result = $action->handle($this->findOwned($request, $reference));
        $currency = $result['registration']->event->currency;

        $message = match (true) {
            $result['refunded'] > 0 => __('registrations.cancelled_refunded', ['amount' => number_format($result['refunded'] / 100, 2), 'currency' => $currency]),
            $result['kept'] > 0 => __('registrations.cancelled_not_refunded'),
            default => __('registrations.cancelled'),
        };

        return (new RegistrationResource($result['registration']))
            ->additional(['message' => $message, 'refund' => ['amount' => $result['refunded'], 'currency' => $currency]])
            ->response();
    }

    /**
     * Registrations made while signed in, newest first.
     */
    public function mine(Request $request): AnonymousResourceCollection
    {
        return RegistrationResource::collection(
            Registration::withoutGlobalScope(OrganizationScope::class)
                ->where('user_id', $request->user()->id)
                ->with('event', 'ticketType')
                ->latest('id')
                ->get(),
        );
    }

    private function findOwned(Request $request, string $reference): Registration
    {
        return app(RegistrationAccess::class)->findOwned($request, $reference);
    }

    /**
     * These routes are public; a Bearer token is used when present.
     */
    private function optionalUser(Request $request): ?User
    {
        return $request->user('sanctum');
    }
}
