<?php

// Order steps in e-mails and on pages: App\Support\Rental\OrderJourneyWording.
// plain = no date, on = one date, range = items with different dates.
return [
    'headline' => [
        'customer' => [
            'online_payment' => [
                'plain' => 'We are waiting for your payment',
                'on' => 'We are waiting for your payment until :when',
                'range' => 'We are waiting for your payment',
            ],
            'company_confirmation' => [
                'plain' => 'Waiting for the rental company to confirm',
                'on' => 'Waiting for the rental company to confirm',
                'range' => 'Waiting for the rental company to confirm',
            ],
            'pickup' => [
                'plain' => 'Order confirmed',
                'on' => 'Order confirmed. Pick up the equipment on :when',
                'range' => 'Order confirmed. Pick up the equipment on the agreed dates',
            ],
            'pickup_and_payment' => [
                'plain' => 'Order confirmed',
                'on' => 'Order confirmed. Pick up the equipment on :when and pay on site',
                'range' => 'Order confirmed. Pick up the equipment and pay on site',
            ],
            'return' => [
                'plain' => 'You have the equipment',
                'on' => 'You have the equipment. Please return it on :when',
                'range' => 'You have the equipment',
            ],
        ],
        'company' => [
            'online_payment' => [
                'plain' => 'Waiting for the customer\'s payment',
                'on' => 'The customer has until :when to pay',
                'range' => 'Waiting for the customer\'s payment',
            ],
            'company_confirmation' => [
                'plain' => 'Confirm the order',
                'on' => 'Confirm the order by :when',
                'range' => 'Confirm the order',
            ],
            'pickup' => [
                'plain' => 'The customer will pick up the equipment',
                'on' => 'The customer will pick up the equipment on :when',
                'range' => 'The customer will pick up the equipment',
            ],
            'pickup_and_payment' => [
                'plain' => 'The customer will pick up the equipment and pay on site',
                'on' => 'The customer will pick up the equipment on :when and pay on site',
                'range' => 'The customer will pick up the equipment and pay on site',
            ],
            'return' => [
                'plain' => 'The customer has the equipment',
                'on' => 'The customer has the equipment. It is due back on :when',
                'range' => 'The customer has the equipment',
            ],
        ],
        'extension' => 'An extension request is waiting for your decision',
        'finished' => 'Order completed',
        'cancelled' => 'Order cancelled',
        'cancelled_with_equipment_out' => 'Order cancelled, but the equipment has to be returned',
    ],
    'overdue' => [
        'online_payment' => 'The payment was due on :when',
        'company_confirmation' => 'The confirmation was due on :when',
        'pickup' => 'The pickup was due on :when',
        'return' => 'The return was due on :when',
    ],
    'partly_overdue' => [
        'pickup' => 'Some of the equipment was due for pickup on :when',
        'return' => 'Some of the equipment was due back on :when',
    ],
    'to_do' => [
        'nothing' => 'You do not need to do anything for now.',
        'answer' => 'You will get an answer by email.',
        'answer_by' => 'You will get an answer by email no later than :when.',
        'overdue' => [
            'online_payment' => 'Please contact the rental company.',
            'company_confirmation' => 'Please contact the rental company.',
            'pickup' => 'Please contact the rental company.',
            'return' => 'Return the equipment as soon as possible or contact the rental company.',
        ],
    ],
    'cancelled_before' => [
        'online_payment' => 'Cancelled before the payment.',
        'company_confirmation' => 'Cancelled before the rental company confirmed it.',
        'pickup' => 'Cancelled before the pickup.',
    ],
    'done' => [
        'placed' => 'Order placed',
        'online_payment' => 'Order paid',
        'company_confirmation' => 'Order confirmed',
        'pickup' => 'Equipment picked up',
        'return' => 'Equipment returned',
    ],
    'steps' => [
        'customer' => [
            'online_payment' => [
                'plain' => 'You pay for the order',
                'on' => 'You pay for the order, by :when',
                'range' => 'You pay for the order',
            ],
            'company_confirmation' => [
                'plain' => 'The rental company confirms the order',
                'on' => 'The rental company confirms the order, by :when',
                'range' => 'The rental company confirms the order',
            ],
            'pickup' => [
                'plain' => 'The equipment is ready for pickup',
                'on' => 'The equipment is ready for pickup on :when',
                'range' => 'The equipment is ready for pickup from :from to :until, depending on the item',
            ],
            'return' => [
                'plain' => 'Return the equipment',
                'on' => 'Return the equipment on :when',
                'range' => 'Return the equipment from :from to :until, depending on the item',
            ],
        ],
        'company' => [
            'online_payment' => [
                'plain' => 'The customer pays for the order',
                'on' => 'The customer pays for the order, by :when',
                'range' => 'The customer pays for the order',
            ],
            'company_confirmation' => [
                'plain' => 'You confirm the order',
                'on' => 'You confirm the order, by :when',
                'range' => 'You confirm the order',
            ],
            'pickup' => [
                'plain' => 'The customer picks up the equipment',
                'on' => 'The customer picks up the equipment on :when',
                'range' => 'The customer picks up the equipment from :from to :until, depending on the item',
            ],
            'return' => [
                'plain' => 'Equipment due back',
                'on' => 'Equipment due back on :when',
                'range' => 'Equipment due back from :from to :until, depending on the item',
            ],
        ],
    ],
    'money' => [
        'customer' => 'Please bring the exact amount: :amount.',
        'company' => 'To collect: :amount.',
        'both' => ':rental for the rental plus a deposit of :deposit',
        'rental' => ':rental for the rental',
        'deposit' => 'a deposit of :deposit',
    ],
    'marks' => [
        'done' => 'Done',
        'now' => 'Now',
        'cancelled' => 'Cancelled',
    ],
    'moment' => ':day at :hour',
    'deadline' => ':day, :hour',
    'until_hour' => ':day by :hour',
];
