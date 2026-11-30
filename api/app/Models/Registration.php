<?php

namespace App\Models;

use App\Enums\RegistrationStatus;
use App\Exceptions\Registration\InvalidRegistrationTransitionException;
use App\Models\Concerns\BelongsToOrganization;
use App\Models\Scopes\OrganizationScope;
use App\Observers\RegistrationObserver;
use Database\Factories\RegistrationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\DB;

/**
 * One attendee's registration for an event.
 *
 * Tenant-owned (organizers list and approve them). Attendees reach their own
 * registration across tenants only through forAttendee(): by reference + token, or user id.
 */
#[Fillable(['event_id', 'ticket_type_id', 'user_id', 'reference', 'access_token', 'name', 'email', 'phone', 'company', 'job_title', 'status', 'expires_at'])]
#[Hidden(['access_token'])]
#[ObservedBy(RegistrationObserver::class)]
class Registration extends Model
{
    use BelongsToOrganization;

    /** @use HasFactory<RegistrationFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => RegistrationStatus::class,
            'access_token' => 'encrypted',
            'expires_at' => 'immutable_datetime',
            'confirmed_at' => 'immutable_datetime',
            'decided_at' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime',
        ];
    }

    /**
     * Loaded without the tenant scope: the registration already belongs to the same organization,
     * and attendees view their registration outside any organization context.
     *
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
     * The invitee this guest came with (null for everyone else).
     *
     * @return BelongsTo<Registration, $this>
     */
    public function host(): BelongsTo
    {
        return $this->belongsTo(Registration::class, 'host_registration_id')->withoutGlobalScope(OrganizationScope::class);
    }

    /**
     * Guests registered by this invitee.
     *
     * @return HasMany<Registration, $this>
     */
    public function guests(): HasMany
    {
        return $this->hasMany(Registration::class, 'host_registration_id')->withoutGlobalScope(OrganizationScope::class);
    }

    /**
     * @return HasOne<CheckIn, $this>
     */
    public function checkIn(): HasOne
    {
        return $this->hasOne(CheckIn::class);
    }

    /**
     * @return HasMany<Payment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class)->withoutGlobalScope(OrganizationScope::class);
    }

    /**
     * @return HasOne<SeatAssignment, $this>
     */
    public function seatAssignment(): HasOne
    {
        return $this->hasOne(SeatAssignment::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Change status through the state machine.
     *
     * Every status change in the app goes through here, never through a plain update:
     * RegistrationStatus::allowedNext() lists the legal moves (pending_approval →
     * awaiting_payment → confirmed → cancelled...), and anything else is refused. A
     * cancelled registration can never become confirmed by a late webhook or a bug.
     *
     * @param  array<string, mixed>  $attributes  Extra columns to save in the same update.
     *
     * @throws InvalidRegistrationTransitionException
     */
    public function moveTo(RegistrationStatus $next, array $attributes = []): self
    {
        DB::transaction(function () use ($next, $attributes): void {
            // Re-read the status with the row locked. Checking $this->status (loaded earlier)
            // is not enough under concurrency: two "cancel" requests would both see
            // "confirmed", both pass, and both cancel and refund. With the lock, the second
            // request waits, then reads "cancelled" and is refused.
            $current = static::withoutGlobalScopes()->whereKey($this->getKey())->lockForUpdate()->value('status');
            $this->status = $current instanceof RegistrationStatus ? $current : RegistrationStatus::from((string) $current);
            $this->syncOriginalAttribute('status');

            if (! $this->status->canMoveTo($next)) {
                throw new InvalidRegistrationTransitionException($this->status, $next);
            }

            // The observer writes the outbox row (and releases seats): all of it commits together
            $this->forceFill(['status' => $next, ...$attributes])->save();
        });

        return $this;
    }

    /**
     * hash_equals() compares in constant time: a plain === stops at the first different
     * character, and measuring how long it takes could reveal the token letter by letter.
     */
    public function tokenMatches(string $token): bool
    {
        return hash_equals($this->access_token, $token);
    }

    /**
     * Registrations that hold a spot. An unpaid registration past its expiry no longer
     * counts, even before the expiry command has marked it expired.
     *
     * @param  Builder<self>  $query
     */
    public function scopeHoldingSpot(Builder $query): void
    {
        $query->whereIn('status', RegistrationStatus::holdingSpot())
            ->where(fn (Builder $q) => $q->where('status', '!=', RegistrationStatus::AwaitingPayment)
                ->orWhere('expires_at', '>', now()));
    }

    /**
     * Cross-tenant lookup for the attendee's own pages (no organization context).
     *
     * @param  Builder<self>  $query
     */
    public function scopeForAttendee(Builder $query, string $reference): void
    {
        $query->withoutGlobalScope(OrganizationScope::class)->where('reference', $reference);
    }
}
