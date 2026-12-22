<?php

// Wording per tenant type (App\Support\Terminology): `product` = rental business, `service` = time-slot
// services, `offer` = mixed business. Every text carries all three variants.
return [
    'panel' => [
        'singular' => [
            'product' => 'Product',
            'service' => 'Service',
            'offer' => 'Offer item',
        ],
        'plural' => [
            'product' => 'Products',
            'service' => 'Services',
            'offer' => 'Offer',
        ],
    ],
    'cms' => [
        'plural' => [
            'product' => 'Products',
            'service' => 'Services',
            'offer' => 'Products and services',
        ],
    ],
    'order_item' => [
        'product' => 'Product',
        'service' => 'Service',
        'offer' => 'Item',
    ],
    'browse' => [
        'product' => 'Browse products',
        'service' => 'Browse services',
        'offer' => 'Browse our offer',
    ],
    'cart_empty' => [
        'product' => 'You have no products in your cart yet. Browse our products and add something to your cart.',
        'service' => 'You have nothing in your cart yet. Browse our services and add something to your cart.',
        'offer' => 'You have nothing in your cart yet. Browse our offer and add something to your cart.',
    ],
];
