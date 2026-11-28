<?php

return [
    'closed' => 'This invitation can no longer be answered.',
    'event_not_published' => 'Publish the event before sending invitations.',
    'too_many_guests' => 'This invitation allows up to :allowance guest(s).',
    'skipped_duplicate' => 'Already has a live invitation for this event.',
    'skipped_repeated' => 'Repeated in this request.',
    'declined' => 'Invitation declined.',
    'revoked' => 'Invitation revoked.',
    'resent' => 'Invitation sent again. The previous link no longer works.',
    'only_pending' => 'Only pending invitations can be :action.',
    'expires_after_start' => 'The invitation must expire before the event starts.',
    'mail' => [
        'subject' => 'You are invited to :event',
        'greeting' => 'Hello :name,',
        'intro' => ':organizer invites you to :event on :date.',
        'guests' => 'You may bring up to :count guest(s).',
        'deadline' => 'Please answer before :deadline.',
        'action' => 'View invitation',
    ],
];
