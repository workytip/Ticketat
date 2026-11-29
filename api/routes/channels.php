<?php

use App\Broadcasting\CheckInChannel;
use Illuminate\Support\Facades\Broadcast;

/*
| Broadcast channels.
|
| events.{eventId}.seats (public): seat map changes of an event. Carries seat ids and
| availability only, never who sits where, so it needs no authorization.
|
| presence-check-ins.{eventId}: live check-in dashboard. Organization members with the
| check-in permission; authorized at POST /api/broadcasting/auth with the API token.
*/
Broadcast::channel('check-ins.{eventId}', CheckInChannel::class);
