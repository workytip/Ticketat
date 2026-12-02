<?php

namespace App\Http\Resources;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin User
 */
final class UserResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'emailVerifiedAt' => $this->email_verified_at?->toIso8601String(),
            'createdAt' => $this->created_at?->toIso8601String(),
            // Only on the signed-in user's own record (auth/me), so the app can show the admin
            // link. Member lists never reveal who the platform admins are.
            'isAdmin' => $this->when($request->user()?->is($this->resource) === true, fn () => (bool) $this->is_admin),
        ];
    }
}
