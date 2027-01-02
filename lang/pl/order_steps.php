<?php

// Kroki zamówienia w mailach i na stronach: App\Support\Rental\OrderJourneyWording.
// plain = bez daty, on = jedna data, range = pozycje z różnymi datami.
return [
    'headline' => [
        'customer' => [
            'online_payment' => [
                'plain' => 'Czekamy na płatność',
                'on' => 'Czekamy na płatność do :when',
                'range' => 'Czekamy na płatność',
            ],
            'company_confirmation' => [
                'plain' => 'Czekamy na potwierdzenie wypożyczalni',
                'on' => 'Czekamy na potwierdzenie wypożyczalni',
                'range' => 'Czekamy na potwierdzenie wypożyczalni',
            ],
            'pickup' => [
                'plain' => 'Zamówienie potwierdzone',
                'on' => 'Zamówienie potwierdzone. Odbierz sprzęt :when',
                'range' => 'Zamówienie potwierdzone. Odbierz sprzęt w ustalonych terminach',
            ],
            'pickup_and_payment' => [
                'plain' => 'Zamówienie potwierdzone',
                'on' => 'Zamówienie potwierdzone. Odbierz sprzęt :when i zapłać na miejscu',
                'range' => 'Zamówienie potwierdzone. Odbierz sprzęt i zapłać na miejscu',
            ],
            'return' => [
                'plain' => 'Sprzęt jest u Ciebie',
                'on' => 'Sprzęt jest u Ciebie. Termin zwrotu: :when',
                'range' => 'Sprzęt jest u Ciebie',
            ],
        ],
        'company' => [
            'online_payment' => [
                'plain' => 'Czekamy na płatność klienta',
                'on' => 'Klient ma czas na płatność do :when',
                'range' => 'Czekamy na płatność klienta',
            ],
            'company_confirmation' => [
                'plain' => 'Potwierdź zamówienie',
                'on' => 'Potwierdź zamówienie do :when',
                'range' => 'Potwierdź zamówienie',
            ],
            'pickup' => [
                'plain' => 'Klient odbierze sprzęt',
                'on' => 'Klient odbierze sprzęt :when',
                'range' => 'Klient odbierze sprzęt',
            ],
            'pickup_and_payment' => [
                'plain' => 'Klient odbierze sprzęt i zapłaci na miejscu',
                'on' => 'Klient odbierze sprzęt :when i zapłaci na miejscu',
                'range' => 'Klient odbierze sprzęt i zapłaci na miejscu',
            ],
            'return' => [
                'plain' => 'Sprzęt jest u klienta',
                'on' => 'Sprzęt jest u klienta. Termin zwrotu: :when',
                'range' => 'Sprzęt jest u klienta',
            ],
        ],
        'extension' => 'Wniosek o przedłużenie czeka na Twoją decyzję',
        'finished' => 'Zamówienie zakończone',
        'cancelled' => 'Zamówienie anulowane',
        'cancelled_with_equipment_out' => 'Zamówienie anulowane, ale sprzęt trzeba zwrócić',
    ],
    'overdue' => [
        'online_payment' => 'Termin płatności minął :when',
        'company_confirmation' => 'Termin potwierdzenia minął :when',
        'pickup' => 'Termin odbioru minął :when',
        'return' => 'Termin zwrotu minął :when',
    ],
    'partly_overdue' => [
        'pickup' => 'Termin odbioru części sprzętu minął :when',
        'return' => 'Termin zwrotu części sprzętu minął :when',
    ],
    'to_do' => [
        'nothing' => 'Nie musisz teraz nic robić.',
        'answer' => 'Odpowiedź przyjdzie mailem.',
        'answer_by' => 'Odpowiedź przyjdzie mailem najpóźniej :when.',
        'overdue' => [
            'online_payment' => 'Skontaktuj się z wypożyczalnią.',
            'company_confirmation' => 'Skontaktuj się z wypożyczalnią.',
            'pickup' => 'Skontaktuj się z wypożyczalnią.',
            'return' => 'Zwróć sprzęt jak najszybciej albo skontaktuj się z wypożyczalnią.',
        ],
    ],
    'cancelled_before' => [
        'online_payment' => 'Anulowane przed opłaceniem.',
        'company_confirmation' => 'Anulowane przed potwierdzeniem przez wypożyczalnię.',
        'pickup' => 'Anulowane przed odbiorem sprzętu.',
    ],
    'done' => [
        'placed' => 'Zamówienie złożone',
        'online_payment' => 'Zamówienie opłacone',
        'company_confirmation' => 'Zamówienie potwierdzone',
        'pickup' => 'Sprzęt odebrany',
        'return' => 'Sprzęt zwrócony',
    ],
    'steps' => [
        'customer' => [
            'online_payment' => [
                'plain' => 'Opłacasz zamówienie',
                'on' => 'Opłacasz zamówienie, do :when',
                'range' => 'Opłacasz zamówienie',
            ],
            'company_confirmation' => [
                'plain' => 'Wypożyczalnia potwierdza zamówienie',
                'on' => 'Wypożyczalnia potwierdza zamówienie, do :when',
                'range' => 'Wypożyczalnia potwierdza zamówienie',
            ],
            'pickup' => [
                'plain' => 'Sprzęt czeka na odbiór',
                'on' => 'Sprzęt czeka na odbiór :when',
                'range' => 'Sprzęt czeka na odbiór od :from do :until, zależnie od pozycji',
            ],
            'return' => [
                'plain' => 'Termin zwrotu sprzętu',
                'on' => 'Termin zwrotu sprzętu: :when',
                'range' => 'Termin zwrotu sprzętu: od :from do :until, zależnie od pozycji',
            ],
        ],
        'company' => [
            'online_payment' => [
                'plain' => 'Klient opłaca zamówienie',
                'on' => 'Klient opłaca zamówienie, do :when',
                'range' => 'Klient opłaca zamówienie',
            ],
            'company_confirmation' => [
                'plain' => 'Potwierdzasz zamówienie',
                'on' => 'Potwierdzasz zamówienie, do :when',
                'range' => 'Potwierdzasz zamówienie',
            ],
            'pickup' => [
                'plain' => 'Klient odbiera sprzęt',
                'on' => 'Klient odbiera sprzęt :when',
                'range' => 'Klient odbiera sprzęt od :from do :until, zależnie od pozycji',
            ],
            'return' => [
                'plain' => 'Termin zwrotu sprzętu',
                'on' => 'Termin zwrotu sprzętu: :when',
                'range' => 'Termin zwrotu sprzętu: od :from do :until, zależnie od pozycji',
            ],
        ],
    ],
    'money' => [
        'customer' => 'Przygotuj ze sobą wyliczoną kwotę: :amount.',
        'company' => 'Do pobrania: :amount.',
        'both' => ':rental za wynajem i :deposit kaucji',
        'rental' => ':rental za wynajem',
        'deposit' => ':deposit kaucji',
    ],
    'marks' => [
        'done' => 'Zrobione',
        'now' => 'Teraz',
        'cancelled' => 'Anulowane',
    ],
    'moment' => ':day o :hour',
    'deadline' => ':day, :hour',
    'until_hour' => ':day do godziny :hour',
];
