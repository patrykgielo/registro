<?php

// Kroki zamówienia w mailach i na stronach: App\Support\Rental\OrderJourneyWording.
return [
    'titles' => [
        'placed' => 'Złożenie zamówienia',
        'online_payment' => 'Płatność online',
        'company_confirmation' => 'Potwierdzenie przez wypożyczalnię',
        'pickup' => 'Odbiór sprzętu',
        'pickup_and_payment' => 'Odbiór sprzętu i zapłata',
        'return' => 'Zwrot sprzętu',
    ],
    'states' => [
        'done' => 'Gotowe',
        'now' => 'Teraz',
        'later' => 'Później',
        'stopped' => 'Przerwane',
        'dropped' => 'Odwołane',
    ],
    'headline' => [
        'current' => 'Krok :number z :count: :step',
        'finished' => 'Wszystkie kroki zakończone',
        'cancelled' => 'Zamówienie anulowane',
    ],
    'cancelled_at' => 'Przerwane w kroku :number z :count: :step.',
    'cancelled_with_equipment_out' => 'Zamówienie jest anulowane, ale sprzęt nadal trzeba zwrócić.',
    'turn' => [
        'extension' => 'Wniosek o przedłużenie czeka na Twoją decyzję.',
        'yours' => 'Teraz Twoja kolej.',
        'customer' => 'Teraz kolej na klienta.',
        'company' => 'Teraz kolej na wypożyczalnię.',
    ],
    'when' => 'Termin: :when.',
    'current_return' => 'Obecny termin zwrotu: :when.',
    'deadline' => 'Termin: :when.',
    'overdue' => 'Termin minął: :when.',
    'partly_overdue' => 'Termin części pozycji minął: :when.',
    'until' => 'do :when',
    'range' => 'od :from do :until, zależnie od pozycji',
    'next' => 'Potem: :step.',
];
