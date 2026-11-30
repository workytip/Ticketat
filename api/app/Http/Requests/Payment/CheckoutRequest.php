<?php

namespace App\Http\Requests\Payment;

use App\Http\Requests\ApiRequest;
use App\Services\Payments\PaymentGateways;
use Illuminate\Validation\Rule;

final class CheckoutRequest extends ApiRequest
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
            // Optional: the server default (PAYMENT_GATEWAY) is used when missing
            'gateway' => ['nullable', 'string', Rule::in(app(PaymentGateways::class)->available())],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['gateway.in' => __('payments.unavailable_gateway')];
    }

    public function gateway(): string
    {
        return $this->validated('gateway') ?? config('payments.default');
    }
}
