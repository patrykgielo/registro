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
    'form' => [
        'name' => [
            'product' => 'Nazwa produktu',
            'service' => 'Nazwa usługi',
            'offer' => 'Nazwa pozycji',
        ],
        'type' => [
            'product' => 'Typ produktu',
            'service' => 'Typ usługi',
            'offer' => 'Typ pozycji',
        ],
        'type_locked' => [
            'product' => 'Typ produktu nie może być zmieniony po utworzeniu',
            'service' => 'Typ usługi nie może być zmieniony po utworzeniu',
            'offer' => 'Typ pozycji nie może być zmieniony po utworzeniu',
        ],
        'icon' => [
            'product' => 'Ikona produktu',
            'service' => 'Ikona usługi',
            'offer' => 'Ikona pozycji',
        ],
        'icon_hint' => [
            'product' => 'Ikona wyświetlana na karcie produktu',
            'service' => 'Ikona wyświetlana na karcie usługi',
            'offer' => 'Ikona wyświetlana na karcie pozycji',
        ],
        'features_block' => [
            'product' => 'Cechy produktu (automatyczne)',
            'service' => 'Cechy usługi (automatyczne)',
            'offer' => 'Cechy pozycji (automatyczne)',
        ],
        'features_block_info' => [
            'product' => 'Automatycznie wyświetla listę "Co zawiera produkt" z danych tego produktu.',
            'service' => 'Automatycznie wyświetla listę "Co zawiera usługa" z danych tej usługi.',
            'offer' => 'Automatycznie wyświetla listę "Co zawiera pozycja" z danych tej pozycji.',
        ],
        'features_heading' => [
            'product' => 'Co zawiera produkt',
            'service' => 'Co zawiera usługa',
            'offer' => 'Co zawiera pozycja',
        ],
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
