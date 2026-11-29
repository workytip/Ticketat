<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Payment\HandlePaymentWebhook;
use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Services\Payments\Gateways\FakeGateway;
use App\Services\Payments\PaymentManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The "hosted checkout page" of the fake gateway (local development only).
 * Paying or failing sends a signed webhook through the real webhook pipeline.
 */
final class FakeGatewayController extends Controller
{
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

    public function pay(string $reference, PaymentManager $gateways, HandlePaymentWebhook $handler): JsonResponse
    {
        return $this->send($reference, 'payment.succeeded', null, $gateways, $handler);
    }

    public function fail(string $reference, PaymentManager $gateways, HandlePaymentWebhook $handler): JsonResponse
    {
        return $this->send($reference, 'payment.failed', 'card_declined', $gateways, $handler);
    }

    private function send(string $reference, string $type, ?string $reason, PaymentManager $gateways, HandlePaymentWebhook $handler): JsonResponse
    {
        $this->payment($reference);
        $webhook = FakeGateway::webhook($reference, $type, $reason);

        $request = Request::create('/', 'POST', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_'.str_replace('-', '_', strtoupper(FakeGateway::SIGNATURE_HEADER)) => $webhook['signature'],
        ], content: $webhook['body']);

        $result = $handler->handle('fake', $gateways->driver('fake')->parseWebhook($request));

        return response()->json(['data' => ['result' => $result, 'payment' => $this->payment($reference)->status->value]]);
    }

    private function payment(string $reference): Payment
    {
        return Payment::withoutGlobalScopes()->where('gateway', 'fake')->where('gateway_reference', $reference)->firstOrFail();
    }
}
