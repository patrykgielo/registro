<?php

// Wording per tenant type (App\Support\Terminology): `product` = wypożyczalnia, `service` = usługi
// z terminem, `offer` = firma mieszana. Każdy tekst ma wszystkie trzy warianty.
return [
    'panel' => [
        'singular' => [
            'product' => 'Produkt',
            'service' => 'Usługa',
            'offer' => 'Pozycja oferty',
        ],
        'plural' => [
            'product' => 'Produkty',
            'service' => 'Usługi',
            'offer' => 'Oferta',
        ],
    ],
    'cms' => [
        'plural' => [
            'product' => 'Produkty',
            'service' => 'Usługi',
            'offer' => 'Produkty i usługi',
        ],
    ],
    'order_item' => [
        'product' => 'Produkt',
        'service' => 'Usługa',
        'offer' => 'Pozycja',
    ],
    'browse' => [
        'product' => 'Przeglądaj produkty',
        'service' => 'Przeglądaj usługi',
        'offer' => 'Przeglądaj ofertę',
    ],
    'cart_empty' => [
        'product' => 'Nie masz jeszcze żadnych produktów w koszyku. Przeglądaj nasze produkty i dodaj coś do koszyka.',
        'service' => 'Nie masz jeszcze żadnych pozycji w koszyku. Przeglądaj nasze usługi i dodaj coś do koszyka.',
        'offer' => 'Nie masz jeszcze żadnych pozycji w koszyku. Przeglądaj naszą ofertę i dodaj coś do koszyka.',
    ],
];
