<?php

return [
    'greeting' => 'Hello :name,',
    'reference' => 'Your registration reference: :reference',
    'refund' => 'A refund of :amount :currency is on its way. Banks usually take 5 to 10 business days.',
    'action' => 'View your registration',
    'subject' => [
        'pending_approval' => 'We received your registration for :event',
        'awaiting_payment' => 'Complete your payment for :event',
        'confirmed' => 'You are registered for :event',
        'rejected' => 'Your registration for :event',
        'expired' => 'Your reservation for :event expired',
        'cancelled' => 'Your registration for :event was cancelled',
    ],
    'body' => [
        'pending_approval' => 'Your :ticket registration for :event is waiting for the organizer\'s approval. We will email you when it is reviewed.',
        'awaiting_payment' => 'Your :ticket spot for :event is reserved until :expires. Complete the payment before then to confirm it.',
        'confirmed' => 'Your :ticket registration for :event is confirmed.',
        'rejected' => 'The organizer could not accept your :ticket registration for :event. Reason: :reason',
        'expired' => 'The payment for your :ticket registration for :event was not completed in time, so the spot was released.',
        'cancelled' => 'Your :ticket registration for :event has been cancelled.',
    ],
];
