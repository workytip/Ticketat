<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One seat given to one registration for an event.
 * Child of the event (reached through it), so no organization_id.
 */
#[Fillable(['event_id', 'seat_id', 'registration_id', 'assigned_by'])]
class SeatAssignment extends Model
{
    /**
     * @return BelongsTo<Seat, $this>
     */
    public function seat(): BelongsTo
    {
        return $this->belongsTo(Seat::class);
    }

    /**
     * @return BelongsTo<Registration, $this>
     */
    public function registration(): BelongsTo
    {
        return $this->belongsTo(Registration::class)->withoutGlobalScopes();
    }
}
