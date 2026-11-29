<?php

namespace App\Enums;

enum RefundStatus: string
{
    /** Waiting for the provider (queued, retried on errors). */
    case Pending = 'pending';

    case Succeeded = 'succeeded';

    /** The provider kept refusing after every retry: needs a person. */
    case Failed = 'failed';
}
