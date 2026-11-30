<?php

namespace App\Models;

use App\Enums\EventAccessMode;
use App\Enums\EventStatus;
use App\Enums\RegistrationStatus;
use App\Enums\SeatingMode;
use App\Models\Concerns\BelongsToOrganization;
use App\Models\Scopes\OrganizationScope;
use App\Observers\EventObserver;
use Database\Factories\EventFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A formal event (conference, ceremony, graduation, workshop) held at a venue.
 *
 * access_mode and seating_mode decide how people get in and where they sit.
 */
#[ObservedBy(EventObserver::class)]
#[Fillable(['venue_id', 'title', 'slug', 'description', 'access_mode', 'seating_mode', 'currency', 'starts_at', 'ends_at', 'refund_deadline', 'timezone', 'status', 'published_at'])]
class Event extends Model
{
    use BelongsToOrganization;

    /** @use HasFactory<EventFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'access_mode' => EventAccessMode::class,
            'seating_mode' => SeatingMode::class,
            'status' => EventStatus::class,
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
            'refund_deadline' => 'immutable_datetime',
            'published_at' => 'immutable_datetime',
        ];
    }

    /**
     * The event is already limited to its organization, and its venue_id was validated
     * against the same organization, so the venue is loaded without the tenant scope.
     * That keeps public pages (no current organization) working.
     *
     * @return BelongsTo<Venue, $this>
     */
    public function venue(): BelongsTo
    {
        return $this->belongsTo(Venue::class)->withoutGlobalScope(OrganizationScope::class);
    }

    /**
     * @return HasMany<TicketType, $this>
     */
    public function ticketTypes(): HasMany
    {
        return $this->hasMany(TicketType::class)->orderBy('sort_order');
    }

    /**
     * @return HasMany<Registration, $this>
     */
    public function registrations(): HasMany
    {
        return $this->hasMany(Registration::class);
    }

    /**
     * @return HasMany<Invitation, $this>
     */
    public function invitations(): HasMany
    {
        return $this->hasMany(Invitation::class);
    }

    /**
     * @return HasMany<SeatAssignment, $this>
     */
    public function seatAssignments(): HasMany
    {
        return $this->hasMany(SeatAssignment::class);
    }

    /**
     * @return HasMany<Payment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    /**
     * Whether an attendee cancelling now gets their money back automatically.
     */
    public function refundsOnCancellation(): bool
    {
        return $this->refund_deadline !== null && $this->refund_deadline->isFuture();
    }

    /**
     * @return HasMany<CheckIn, $this>
     */
    public function checkIns(): HasMany
    {
        return $this->hasMany(CheckIn::class);
    }

    /**
     * Check-in opens a few hours before the start (config) and closes when the event ends.
     */
    public function checkInIsOpen(): bool
    {
        return now()->between($this->starts_at->subMinutes(config('badges.check_in_opens_minutes_before')), $this->ends_at);
    }

    /**
     * Who has entered, out of the confirmed registrations.
     *
     * @return array{checkedIn: int, expected: int}
     */
    public function checkInTotals(): array
    {
        return [
            'checkedIn' => $this->checkIns()->count(),
            'expected' => $this->registrations()->where('status', RegistrationStatus::Confirmed)->count(),
        ];
    }

    public function isPublished(): bool
    {
        return $this->status === EventStatus::Published;
    }

    /**
     * Published, public and not ended, across every organization (for the public pages).
     *
     * @param  Builder<self>  $query
     */
    public function scopeListedPublicly(Builder $query): void
    {
        $query->withoutGlobalScope(OrganizationScope::class)
            ->where('status', EventStatus::Published)
            ->where('access_mode', EventAccessMode::Public)
            ->where('ends_at', '>', now());
    }
}
