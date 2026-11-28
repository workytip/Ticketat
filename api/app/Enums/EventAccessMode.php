<?php

namespace App\Enums;

/**
 * How people get into an event.
 */
enum EventAccessMode: string
{
    /** Anyone can register (free or paid). Listed publicly. */
    case Public = 'public';

    /** Only invited people can confirm. Never listed publicly. */
    case InviteOnly = 'invite_only';
}
