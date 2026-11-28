<?php

namespace App\Enums;

/**
 * "Ended" is not a status: it is derived from ends_at, so it never needs a job to update it.
 */
enum EventStatus: string
{
    /** Being prepared, visible to the organization only. */
    case Draft = 'draft';

    /** Visible (public events) and open for registration. */
    case Published = 'published';
}
