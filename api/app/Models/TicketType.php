<?php

namespace App\Models;

use App\Models\Scopes\OrganizationScope;
use Database\Factories\TicketTypeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A kind of ticket for an event (Attendee, VIP, Student, Press).
 * Only reached through its event, which is tenant-scoped.
 *
 * price is in minor units of the event currency (150000 = EGP 1,500.00); 0 means free.
 */
#[Fillable(['name', 'price', 'capacity', 'requires_approval', 'sort_order'])]
class TicketType extends Model
{
    /** @use HasFactory<TicketTypeFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'price' => 'integer',
            'capacity' => 'integer',
            'requires_approval' => 'boolean',
        ];
    }

    /**
     * Without the tenant scope: a ticket type is only reached through its (scoped) event,
     * and public pages and jobs read it with no current organization.
     *
     * @return BelongsTo<Event, $this>
     */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class)->withoutGlobalScope(OrganizationScope::class);
    }

    /**
     * Sections this ticket type may sit in (seated events only).
     *
     * @return BelongsToMany<Section, $this>
     */
    public function sections(): BelongsToMany
    {
        return $this->belongsToMany(Section::class)->orderBy('sort_order');
    }

    /**
     * @return HasMany<Registration, $this>
     */
    public function registrations(): HasMany
    {
        return $this->hasMany(Registration::class)->withoutGlobalScopes();
    }

    public function isFree(): bool
    {
        return $this->price === 0;
    }
}
