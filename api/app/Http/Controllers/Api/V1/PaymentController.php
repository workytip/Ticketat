<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Payment\HandlePaymentWebhook;
use App\Actions\Payment\StartCheckout;
use App\Exceptions\Payment\InvalidWebhookException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Payment\CheckoutRequest;
use App\Http\Resources\PaymentResource;
use App\Services\Payments\PaymentGateways;
use App\Services\RegistrationAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Workytip\EgyptPayments\Exceptions\InvalidSignatureException;

/**
 * Attendee checkout and provider webhooks.
 *
 * Docs: docs/api/payments.md
 */
final class PaymentController extends Controller
{
    public function __construct(private readonly RegistrationAccess $access) {}

    /**
     * 201 with the checkout URL to send the attendee to (or the still-open one).
     */
    public function checkout(CheckoutRequest $request, string $reference, StartCheckout $action): JsonResponse
    {
        $payment = $action->handle($this->access->findOwned($request, $reference), $request->gateway());

        return (new PaymentResource($payment->load('items.registration')))->response()->setStatusCode(201);
    }

    /**
     * The attendee's payment attempts, newest first.
     */
    public function index(Request $request, string $reference): AnonymousResourceCollection
    {
        $registration = $this->access->findOwned($request, $reference);

        return PaymentResource::collection($registration->payments()->with('items.registration', 'refunds')->latest('id')->get());
    }

    /**
     * Provider webhooks. 404 for gateways that are not enabled, 400 for bad signatures,
     * 200 otherwise (also for duplicates, so the provider stops retrying).
     */
    public function webhook(Request $request, string $gateway, PaymentGateways $gateways, HandlePaymentWebhook $handler): JsonResponse
    {
        abort_unless(in_array($gateway, $gateways->available(), true), 404);

        try {
            $event = $gateways->gateway($gateway)->parseWebhook($request);
        } catch (InvalidSignatureException) {
            throw new InvalidWebhookException;
        }

        $result = $handler->handle($gateway, $event);

        return response()->json(['received' => true, 'result' => $result]);
    }
}
