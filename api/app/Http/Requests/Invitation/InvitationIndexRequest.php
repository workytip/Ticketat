<?php

namespace App\Http\Requests\Invitation;

use App\Http\Requests\ApiRequest;
use App\Models\Invitation;
use Illuminate\Validation\Rule;

final class InvitationIndexRequest extends ApiRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('viewAny', Invitation::class);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'status' => ['nullable', Rule::in(['pending', 'accepted', 'declined', 'revoked', 'expired'])],
            'search' => ['nullable', 'string', 'max:100'],
            'perPage' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }
}
