<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Payment\HandlePaymentWebhook;
use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Services\Payments\PaymentGateways;
use Illuminate\Http\JsonResponse;
use Workytip\EgyptPayments\Enums\PaymentStatus;
use Workytip\EgyptPayments\Gateways\Fake\FakeGateway;

/**
 * The "hosted checkout page" of the fake gateway (local development and the demo only).
 *
 * The web app opens /fake-gateway/{reference} (the checkout URL the package's fake gateway
 * returns, see config/egypt-payments.php) and shows a Pay and a Fail button. Each one asks
 * the fake gateway for a signed webhook and sends it through the real webhook pipeline
 * (signature check, HandlePaymentWebhook), so local payments behave like real ones.
 *
 * {reference} is our checkout reference ("ticketat-payment-42").
 */
final class FakeGatewayController extends Controller
{
    public function __construct(private readonly PaymentGateways $gateways) {}

    public function show(string $reference): JsonResponse
    {
        $payment = $this->payment($reference);

        return response()->json(['data' => [
            'reference' => $reference,
            'amount' => $payment->amount,
            'currency' => $payment->currency,
            'status' => $payment->status->value,
            'payUrl' => route('v1.fake-gateway.pay', $reference),
            'failUrl' => route('v1.fake-gateway.fail', $reference),
        ]]);
    }

    public function pay(string $reference, HandlePaymentWebhook $handler): JsonResponse
    {
        return $this->send($reference, PaymentStatus::Succeeded, null, $handler);
    }

    public function fail(string $reference, HandlePaymentWebhook $handler): JsonResponse
    {
        return $this->send($reference, PaymentStatus::Failed, 'card_declined', $handler);
    }

    private function send(string $reference, PaymentStatus $status, ?string $reason, HandlePaymentWebhook $handler): JsonResponse
    {
        $this->payment($reference);
        /** @var FakeGateway $fake */
        $fake = $this->gateways->gateway('fake');

        $result = $handler->handle('fake', $fake->parseWebhook($fake->webhook($reference, $status, $reason)));

        return response()->json(['data' => ['result' => $result, 'payment' => $this->payment($reference)->status->value]]);
    }

    private function payment(string $reference): Payment
    {
        $payment = Payment::findByCheckoutReference($reference);
        abort_unless($payment?->gateway === 'fake', 404);

        return $payment;
    }
}
