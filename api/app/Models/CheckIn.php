<?php

namespace App\Models;

use Database\Factories\CheckInFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Laravel\Passport\Client;

/**
 * One entry at the door. Child of the event (reached through it), so no organization_id.
 */
#[Fillable(['event_id', 'registration_id', 'checked_in_by', 'scanner_client_id', 'gate', 'method', 'created_at'])]
class CheckIn extends Model
{
    /** @use HasFactory<CheckInFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['created_at' => 'immutable_datetime'];
    }

    /**
     * @return BelongsTo<Registration, $this>
     */
    public function registration(): BelongsTo
    {
        return $this->belongsTo(Registration::class)->withoutGlobalScopes();
    }

    /**
     * @return BelongsTo<Client, $this>
     */
    public function scannerDevice(): BelongsTo
    {
        return $this->belongsTo(Client::class, 'scanner_client_id');
    }

    /**
     * Who scanned: a member's name or a device's name.
     */
    public function scannerName(): ?string
    {
        return $this->scannedBy?->name ?? $this->scannerDevice?->name;
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function scannedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'checked_in_by');
    }
}
