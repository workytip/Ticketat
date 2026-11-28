<?php

namespace App\Http\Requests\Registration;

use App\Enums\RegistrationStatus;
use App\Http\Requests\ApiRequest;
use App\Models\Registration;
use Illuminate\Validation\Rule;

final class RegistrationIndexRequest extends ApiRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('viewAny', Registration::class);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'status' => ['nullable', Rule::enum(RegistrationStatus::class)],
            'ticketTypeId' => ['nullable', 'integer'],
            // Name, email, company or reference
            'search' => ['nullable', 'string', 'max:100'],
            'perPage' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }
}
