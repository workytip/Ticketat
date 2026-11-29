<?php

use App\Models\Event;
use App\Models\TicketType;

it('can create many ticket types', function () {
    TicketType::factory()->for(Event::factory())->count(20)->create();

    expect(TicketType::count())->toBe(20);
});
