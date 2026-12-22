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
    'form' => [
        'name' => [
            'product' => 'Product name',
            'service' => 'Service name',
            'offer' => 'Item name',
        ],
        'type' => [
            'product' => 'Product type',
            'service' => 'Service type',
            'offer' => 'Item type',
        ],
        'type_locked' => [
            'product' => 'The product type cannot be changed after creation',
            'service' => 'The service type cannot be changed after creation',
            'offer' => 'The item type cannot be changed after creation',
        ],
        'icon' => [
            'product' => 'Product icon',
            'service' => 'Service icon',
            'offer' => 'Item icon',
        ],
        'icon_hint' => [
            'product' => 'Icon shown on the product card',
            'service' => 'Icon shown on the service card',
            'offer' => 'Icon shown on the item card',
        ],
        'features_block' => [
            'product' => 'Product features (automatic)',
            'service' => 'Service features (automatic)',
            'offer' => 'Item features (automatic)',
        ],
        'features_block_info' => [
            'product' => 'Automatically lists "What is included" from this product\'s data.',
            'service' => 'Automatically lists "What is included" from this service\'s data.',
            'offer' => 'Automatically lists "What is included" from this item\'s data.',
        ],
        'features_heading' => [
            'product' => 'What the product includes',
            'service' => 'What the service includes',
            'offer' => 'What the item includes',
        ],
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
