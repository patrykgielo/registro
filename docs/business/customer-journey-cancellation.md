# Anulowanie (klient + administrator)

**Dla klientów:** możesz samodzielnie anulować własną rezerwację lub
zamówienie, ale tylko do pewnego momentu — rezerwacje mają termin graniczny
anulowania (domyślnie 24h przed terminem), a zamówienia można anulować
samodzielnie tylko w trakcie oczekiwania na płatność. Po tym momencie
anulowanie jest czynnością wyłącznie dla administratora.

Anulowanie działa inaczej dla rezerwacji (`time_slot`) i zamówień
(`item_rental`) — to dwa osobne modele, dwie osobne polityki i dwa osobne
łańcuchy powiadomień. Ta strona omawia oba przypadki i wskazuje, gdzie
anulowanie inicjowane przez klienta różni się od anulowania inicjowanego
przez administratora.

## Anulowanie rezerwacji

### Inicjowane przez klienta

Trasa: `POST /appointments/{appointment}/cancel` → `AppointmentController::cancel()`

1. Sprawdzenie własności: `$appointment->customer_id !== Auth::id()` → `403`
2. Accessor `can_be_cancelled` musi zwrócić `true` — wymaga **wszystkich** z poniższych:
   - `status->isActive()` (`pending` lub `confirmed`)
   - `appointment_date >= today`
   - teraz ≤ `appointmentDateTime - cancellationHours` (domyślnie 24h, konfigurowalne przez `SettingsManager::cancellationHours()`)
3. Po spełnieniu warunków: `status = cancelled`, `cancellation_reason = 'Anulowane przez klienta'`
4. Model `booted()` wykrywa zmianę statusu → wywołuje `AppointmentCancelled` → ustawia `cancelled_at = now()`
5. Klient otrzymuje `AppointmentCancelledNotification` (e-mail, kolejkowany, `ShouldBeUnique` 5 min) + SMS (szablon `APPOINTMENT_CANCELLED`)

Jeśli termin graniczny minął, klient otrzymuje zwykły błąd walidacji — nie ma
ścieżki awaryjnej „poproś o anulowanie”; musi skontaktować się bezpośrednio z
firmą.

### Inicjowane przez administratora

Poprzez stronę edycji `AppointmentResource` w Filamencie. **Brak ograniczeń
polityki** — użytkownik administrator/personel może anulować dowolną
rezerwację, w dowolnym statusie, w dowolnym momencie (w tym rezerwacje z
przeszłości lub te wewnątrz terminu granicznego anulowania). Wywoływane jest
to samo zdarzenie `AppointmentCancelled`, generujące identyczne powiadomienie
klienta (e-mail + SMS) jak w ścieżce samoobsługowej.

```mermaid
flowchart TD
    A[Rezerwacja: pending lub confirmed] --> B{Kto inicjuje?}
    B -- Klient --> C["POST /appointments/id/cancel"]
    C --> D{"Właściciel rezerwacji?"}
    D -- Nie --> E["403"]
    D -- Tak --> F{"can_be_cancelled?\n(aktywna + przyszła + przed terminem granicznym)"}
    F -- Nie --> G["Błąd walidacji —\nbrak dostępnej ścieżki samodzielnego anulowania"]
    F -- Tak --> H["status = cancelled\npowód = 'Anulowane przez klienta'"]

    B -- Administrator --> I["Filament AppointmentResource\nedycja → status = cancelled"]
    I --> J["Brak sprawdzania polityki —\ndowolny status, dowolny czas"]

    H --> K["Zdarzenie AppointmentCancelled\ncancelled_at = now()"]
    J --> K
    K --> L["AppointmentCancelledNotification\ne-mail + SMS do klienta"]
```

## Anulowanie zamówienia

O tym, które zamówienie można anulować, decyduje to, *kto* anuluje.

| Kto anuluje | Dozwolone statusy | Gdzie jest zasada |
|---|---|---|
| Klient (przycisk na stronie zamówienia) | tylko `pending_payment` | `CancellationReason::Customer` |
| Pracownik (przycisk „Anuluj” w panelu) | `pending_payment`, `paid`, `confirmed` | `CancellationReason::Staff` |
| Zamykanie firmy | `pending_payment`, `paid`, `confirmed`, **`in_progress`** | `CancellationReason::Closing` |
| System — wygaśnięcie TTL (`orders:cleanup-expired`, co 5 min) | `pending_payment` po upływie `expires_at` (20 min przy płatności online, [termin potwierdzenia](purchase-process.md#patnosc-przy-odbiorze) przy płatności przy odbiorze) | `Order::scopeExpired()` |

Gdy klient i wypożyczalnia zrobią coś w tej samej chwili, liczy się to, co
zapisało się pierwsze. Jeśli wypożyczalnia właśnie potwierdziła zamówienie albo
odnotowała wpłatę, klient już go nie anuluje. Jeśli klient właśnie anulował,
wypożyczalnia zobaczy, że zamówienia nie da się potwierdzić.

### Co kto przeczyta

Klient dostaje e-mail o anulowaniu w swoim języku i z powodem. Wyjątek: gdy płatność
online w ogóle się nie rozpoczęła, klient zostaje w kasie i próbuje ponownie, bez e-maila.

| Co się stało | Klient czyta | E-mail do firmy |
|---|---|---|
| Firma nie potwierdziła w terminie | „Wypożyczalnia nie potwierdziła zamówienia w wyznaczonym czasie” | tak |
| Klient nie zapłacił online w terminie | „Nie otrzymaliśmy płatności w wyznaczonym czasie” | tak |
| Klient anulował sam | „Zamówienie anulowano na Państwa prośbę” | tak |
| Anulował pracownik | wiadomość od pracownika, a bez niej „Zamówienie anulowała wypożyczalnia” | nie |
| Firma kończy działalność w systemie | „Wypożyczalnia nie obsługuje już zamówień przez internet” | nie |

E-mail do firmy idzie na adres właściciela. Zawiera numer, klienta, kwotę, sprzęt
z datami, powód i przycisk do zamówienia w panelu. Sprzęt jest od razu wolny.

Jeśli klient czekał na decyzję o przedłużeniu, wniosek zamyka się razem
z zamówieniem. Klient dostaje jeden e-mail, o anulowaniu.

### Inicjowane przez klienta

Trasa: `POST /moje-zamowienia/{order}/anuluj` (`orders.cancel`) →
`OrderController::cancel()`

```php
$this->orderService->cancel($order->cancelledBecause(CancellationReason::Customer), 'Anulowane przez klienta');
```

Potwierdzenie dostaje klient, a wiadomość o rezygnacji właściciel firmy. Jest to celowo wąska ścieżka: gdy zamówienie ma już
status `paid` albo `confirmed`, klient nie może już samodzielnie anulować — obsługa
kaucji/zwrotu na tym etapie wymaga człowieka, więc staje się to czynnością
administratora. Przy płatności przy odbiorze klient może anulować do chwili, gdy
wypożyczalnia potwierdzi zamówienie; potem strona zamówienia prosi o kontakt
z wypożyczalnią.

### Inicjowane przez administratora

`OrderResource` w Filamencie — akcja wiersza/nagłówka „Anuluj”, widoczna gdy
`status` to `pending_payment`, `paid` lub `confirmed`. Okno ma dwa pola:

1. **Powód anulowania (klient go nie zobaczy)** (wymagany): notatka, która zapisuje się
   w historii zamówienia.
2. **Wiadomość dla klienta (klient zobaczy tę treść)** (nieobowiązkowa): trafia do
   e-maila o anulowaniu. Wpisz ją w języku klienta. Bez niej klient przeczyta, że
   zamówienie anulowała wypożyczalnia.

### Inicjowane przez system (wygaśnięcie TTL)

`orders:cleanup-expired` (uruchamiane co 5 min, `withoutOverlapping()`,
`onOneServer()`) znajduje wszystkie zamówienia w statusie `pending_payment`
po upływie `expires_at` (20 min po rozpoczęciu checkoutu, a przy płatności
przy odbiorze po terminie, który firma miała na potwierdzenie) i je anuluje.
Klient i właściciel firmy dostają e-mail z powodem.
Zamówienie z płatnością przy odbiorze, które wypożyczalnia potwierdziła, nie wygasa.

### Poprawiony diagram statusów zamówienia (przejścia istotne dla anulowania)

W diagramach w starszej dokumentacji checkoutu/płatności, z której
przeniesiono tę stronę, brakowało dwóch rzeczywistych przejść obecnych w
`app/StateMachines/OrderStatusStateMachine.php` — obu bezpośrednio istotnych
dla anulowania:

- **`in_progress → cancelled`** — wyjątkowa ścieżka używana przy wymuszonym
  offboardingu zamykanego najemcy (nieosiągalna ze standardowego przycisku
  anulowania w UI administratora, który pokazuje się tylko dla
  `pending_payment`/`paid`/`confirmed`, ale jest legalnym przejściem na
  poziomie maszyny stanów i osiągalna przez bezpośrednie wywołanie
  `OrderService::cancel()`).
- **`cancelled → paid`** (tylko rekoncyliacja) — zabezpieczone przez
  `validatorForTransition()`, które wymaga istnienia wiersza
  `Payment(status=success)`, zanim to przejście zostanie dopuszczone. Istnieje
  to dlatego, że rzeczywisty webhook sukcesu P24 może dotrzeć *po tym*, jak
  `orders:cleanup-expired` już anulowało zamówienie (wolne potwierdzenie
  banku/BLIK ścigające się z cronem TTL) — pieniądze zostały faktycznie
  pobrane, więc zamówienie musi być możliwe do odzyskania, a nie trwale
  osierocone. Każdy wywołujący próbujący tego przejścia bez zweryfikowanej
  płatności jest blokowany przez `ValidationException`, „niezależnie od tego,
  kto to wywołuje” (z własnego docbloka kodu).

```mermaid
stateDiagram-v2
    direction LR

    [*] --> pending_payment : CartService::convertToOrder()

    pending_payment --> paid : Webhook P24 verify() OK
    pending_payment --> confirmed : Administrator potwierdza (płatność przy odbiorze)
    pending_payment --> cancelled : Anulowanie przez klienta / Anulowanie przez administratora / Wygaśnięcie (20 min online, termin potwierdzenia przy odbiorze)

    paid --> confirmed : Administrator potwierdza
    paid --> cancelled : Anulowanie przez administratora

    confirmed --> in_progress : Pracownik wydaje sprzęt
    confirmed --> cancelled : Anulowanie przez administratora

    in_progress --> completed : Administrator — po zwrocie przedmiotu
    in_progress --> cancelled : Wymuszony offboarding (wyjątkowe, niedostępne w standardowym UI)

    completed --> refunded : Wniosek o zwrot

    cancelled --> paid : Tylko rekoncyliacja — wymaga istniejącego\nwiersza Payment(status=success), egzekwowane przez\nvalidatorForTransition(), nie tylko konwencję
    cancelled --> [*]
    refunded --> [*]
```

## Anulowanie wypożyczenia (model `Rental`)

**Trzecia, osobna ścieżka** — nieopisana na tej stronie do 2026-08-23, mimo że istnieje w kodzie.
`Rental` to model odrębny od `Order`: zamówienie jest tym, co klient składa w koszyku, wypożyczenie
tym, co administrator prowadzi na wydanym sprzęcie. Anulowanie jednego nie anuluje drugiego.

Wyzwalacz nie jest akcją ani trasą, tylko **zmianą statusu**: hook `updated` na modelu wykrywa
przejście na `RentalStatus::Cancelled`, ustawia `cancelled_at` i rzuca `RentalCancelled`
(`app/Models/Rental.php`). Nasłuchujący `SendRentalCancelledNotification` wysyła klientowi
`RentalCancelledNotification` — mail z nazwą sprzętu, terminem i powodem.

Nie ma tu ścieżki samoobsługowej: klient nie anuluje wypożyczenia sam. Inicjuje wyłącznie
administrator.

> **Do 2026-08-23 ten mail nigdy nie doszedł.** Szablon `rental-cancelled` nie istniał w żadnym
> seederze ani migracji, a `EmailService::sendFromTemplate()` rzuca przy braku szablonu — więc
> każde anulowanie wypożyczenia kończyło się wyjątkiem i wierszem w `failed_jobs`, na każdym
> środowisku, także świeżym. Klient dowiadywał się o anulowaniu tylko wtedy, gdy ktoś zadzwonił.
> Naprawione wraz ze strażnikiem, który nie pozwoli powtórzyć tego przy kolejnym powiadomieniu —
> `tests/Feature/Notifications/EveryNotificationHasItsTemplateTest`.

## Kluczowe pliki

`app/Http/Controllers/AppointmentController.php`, `app/Http/Controllers/OrderController.php`,
`app/Services/Order/OrderService.php`, `app/Enums/CancellationReason.php`,
`app/StateMachines/OrderStatusStateMachine.php`,
`app/Filament/Resources/OrderResource.php`, `app/Filament/Resources/AppointmentResource.php`,
`app/Models/Rental.php` + `app/Listeners/SendRentalCancelledNotification.php` (ścieżka wypożyczenia),
`routes/console.php` (harmonogram `orders:cleanup-expired`).
