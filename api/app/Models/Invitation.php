<?php

namespace App\Models;

use App\Enums\InvitationStatus;
use App\Models\Concerns\BelongsToOrganization;
use App\Models\Scopes\OrganizationScope;
use Database\Factories\InvitationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * An invitation to an event, answered through a secret link (/invitations/{token}).
 *
 * Tenant-owned. Invitees reach it across tenants only through findByToken().
 */
#[Fillable(['event_id', 'ticket_type_id', 'guest_ticket_type_id', 'guest_allowance', 'email', 'name', 'token_hash', 'status', 'expires_at', 'sent_at', 'responded_at', 'invited_by'])]
#[Hidden(['token_hash'])]
class Invitation extends Model
{
    use BelongsToOrganization;

    /** @use HasFactory<InvitationFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => InvitationStatus::class,
            'guest_allowance' => 'integer',
            'expires_at' => 'immutable_datetime',
            'sent_at' => 'immutable_datetime',
            'responded_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<Event, $this>
     */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class)->withoutGlobalScope(OrganizationScope::class);
    }

    /**
     * @return BelongsTo<TicketType, $this>
     */
    public function ticketType(): BelongsTo
    {
        return $this->belongsTo(TicketType::class);
    }

    /**
     * @return BelongsTo<TicketType, $this>
     */
    public function guestTicketType(): BelongsTo
    {
        return $this->belongsTo(TicketType::class, 'guest_ticket_type_id');
    }

    /**
     * The invitee's registration, once accepted.
     *
     * @return HasOne<Registration, $this>
     */
    public function hostRegistration(): HasOne
    {
        return $this->hasOne(Registration::class)->whereNull('host_registration_id')->withoutGlobalScope(OrganizationScope::class);
    }

    /**
     * Guests use the host's ticket type unless the invitation sets another one.
     */
    public function guestTicketTypeId(): int
    {
        return $this->guest_ticket_type_id ?? $this->ticket_type_id;
    }

    public function isExpired(): bool
    {
        return $this->status === InvitationStatus::Pending && $this->expires_at->isPast();
    }

    /**
     * The status shown to people: pending invitations past their deadline read as "expired".
     */
    public function displayStatus(): string
    {
        return $this->isExpired() ? 'expired' : $this->status->value;
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * Cross-tenant lookup from the invitation link. Revoked invitations are not found.
     *
     * @param  Builder<self>  $query
     */
    public function scopeByToken(Builder $query, string $token): void
    {
        $query->withoutGlobalScope(OrganizationScope::class)
            ->where('token_hash', self::hashToken($token))
            ->where('status', '!=', InvitationStatus::Revoked);
    }

    /**
     * Pending (not expired) or accepted: the email already has a live invitation.
     *
     * @param  Builder<self>  $query
     */
    public function scopeLive(Builder $query): void
    {
        $query->where(fn (Builder $q) => $q
            ->where('status', InvitationStatus::Accepted)
            ->orWhere(fn (Builder $q) => $q->where('status', InvitationStatus::Pending)->where('expires_at', '>', now())));
    }
}
