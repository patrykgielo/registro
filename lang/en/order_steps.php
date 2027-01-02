<?php

// Order steps in e-mails and on pages: App\Support\Rental\OrderJourneyWording.
return [
    'titles' => [
        'placed' => 'Order placed',
        'online_payment' => 'Online payment',
        'company_confirmation' => 'Confirmation by the rental company',
        'pickup' => 'Equipment pickup',
        'pickup_and_payment' => 'Equipment pickup and payment',
        'return' => 'Equipment return',
    ],
    'states' => [
        'done' => 'Done',
        'now' => 'Now',
        'later' => 'Later',
        'stopped' => 'Stopped',
        'dropped' => 'Cancelled',
    ],
    'headline' => [
        'current' => 'Step :number of :count: :step',
        'finished' => 'All steps completed',
        'cancelled' => 'Order cancelled',
    ],
    'cancelled_at' => 'Stopped at step :number of :count: :step.',
    'cancelled_with_equipment_out' => 'The order is cancelled. The equipment still has to be returned.',
    'turn' => [
        'extension' => 'The extension request is waiting for your decision.',
        'yours' => 'It is your turn now.',
        'customer' => 'It is the customer\'s turn now.',
        'company' => 'It is the rental company\'s turn now.',
    ],
    'when' => 'Date: :when.',
    'current_return' => 'Current return date: :when.',
    'deadline' => 'Deadline: :when.',
    'overdue' => 'The date has passed: :when.',
    'partly_overdue' => 'The date of some items has passed: :when.',
    'until' => 'by :when',
    'range' => 'from :from to :until, depending on the item',
    'next' => 'Next: :step.',
];
