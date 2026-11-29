<?php

namespace App\Http\Requests\CheckIn;

use App\Http\Requests\ApiRequest;
use App\Models\CheckIn;

/**
 * Either the scanned QR content or, when a badge cannot be read, the reference.
 */
final class CheckInRequest extends ApiRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('create', CheckIn::class);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'qr' => ['required_without:reference', 'prohibits:reference', 'nullable', 'string', 'max:300'],
            'reference' => ['required_without:qr', 'nullable', 'string', 'max:20'],
            'gate' => ['nullable', 'string', 'max:50'],
        ];
    }
}
