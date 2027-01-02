# Obszar 1: Koszyk, zamówienie, płatności

**Poziom ryzyka:** krytyczny ([progi](../organizacja-agentow/progi-ryzyka.md)). **Stan karty na:** 2.01.2027.

Zalogowany klient dodaje sprzęt z terminem do koszyka, podaje dane i zgody, a potem płaci przez
Przelewy24 albo rezerwuje z płatnością przy odbiorze. Wypożyczalnia dostaje zamówienie z kwotą
policzoną ze swoich stawek i ze sprzętem zablokowanym na ten termin.

## Granice

**Należy:** koszyk i jego pozycje, porzucanie i czyszczenie koszyków, cena pozycji i kaucja,
formularz zamówienia, utworzenie zamówienia i pozycji, płatność online (rejestracja, powiadomienie
od bramki, weryfikacja), płatność przy odbiorze i jej odnotowanie, wygasanie nieopłaconych
zamówień, strona po złożeniu zamówienia.

| Sąsiad | Gdzie się stykają |
|---|---|
| 2. Dostępność i stany | `app/Services/RentalAvailabilityService.php` (`getAvailableQuantity()`, `calculatePricing()`), `app/Models/OrderItem.php` (`scopeBlockingAvailability()`) |
| 3. Zamówienia i cykl wypożyczenia | `app/StateMachines/OrderStatusStateMachine.php`, `app/Services/Order/OrderService.php` (dalej niż `paid`), `app/Http/Controllers/OrderController.php`, `resources/views/orders/show.blade.php` (gorący, karta 3), `app/Services/RentalExtensionService.php` |
| 4. Katalog i strona produktu | `resources/views/services/show.blade.php` (gorący, karta 4): formularz „dodaj do koszyka" i liczenie ceny w przeglądarce |
| 5. Formularz produktu | `app/Models/Service.php` (gorący, karta 5): `isOrderableOnline()`, `longDailyRate()`, `weeklyRate()`, `deposit_amount` |
| 8. Oddziały | `app/Support/LocationContext.php`, `app/Http/Controllers/LocationSelectionController.php` |
| 9. Konto klienta | logowanie przed koszykiem; dane z profilu wypełniają formularz i wracają do profilu |
| 11. Powiadomienia | zdarzenia `OrderPaid`, `OrderAcceptedOffline`, `OrderCancelled`; nasłuchy w `app/Providers/AppServiceProvider.php` (gorący, karta 17) |
| 13. Ustawienia panelu | `app/Filament/Pages/SystemSettings.php`, `app/Support/Settings/SettingsManager.php` (gorące, karta 13): metody rozliczenia, zgody, PESEL, czas rezerwacji |

## Kluczowe pliki

| Plik | Rola |
|---|---|
| `app/Services/Cart/CartService.php` | tworzenie koszyka i zmiany pozycji na żądanie klienta (`getOrCreateCart`, `addItem`, `updateQuantity`, `removeItem`, `setLocation`, `reactivate`) oraz `convertToOrder()`; koszyk zmieniają też `CheckoutController::show()` (`checkout_started_at`), `DeleteExpiredCarts`, `MarkCartsAbandonedJob` (tylko `abandoned_at`), `CleanupAbandonedCarts`, usuwanie danych (`AccountAnonymizer`, `PurgeClosedOrganizationsCommand`) i `RevertCatalogImport` (pozycje) |
| `app/Http/Controllers/CartController.php`, `app/Http/Requests/Cart/AddToCartRequest.php` | koszyk; limit ilości w pozycji |
| `app/Http/Controllers/CheckoutController.php` | formularz, wysłanie, kompensacja po błędzie bramki, strona powrotu |
| `app/Http/Requests/Checkout/SubmitCheckoutRequest.php` | walidacja danych, zgód, metody rozliczenia i punktu odbioru |
| `app/Services/Payment/Przelewy24Service.php` | `isConfigured()`, `registerTransaction()`, `handleWebhook()` |
| `app/Http/Controllers/WebhookController.php` | odbiór powiadomienia od bramki |
| `app/Services/Order/OrderService.php` | `cancel()`, `recordOfflinePayment()`, `cleanupExpired()` |
| `app/Models/Order.php` | pola niezmienne, `scopeExpired()`, `ttlGraceMinutes()` |
| `app/Models/Cart.php`, `CartItem.php`, `OrderItem.php`, `Payment.php` (w `app/Models/`) | dane; `active_slot`, `hasStalePrice()`, `price_snapshot` |
| `app/Support/Rental/PickupSchedule.php` | godzina odbioru i termin firmy na potwierdzenie; jedyne miejsce, które je liczy |
| `app/Support/Storefront/RentalLinePrice.php` | opis ceny pozycji (dzień / tydzień) w koszyku, zamówieniu i panelu |
| `app/Exceptions/RentalUnavailableException.php` | komunikaty o braku sprzętu i pozycjach nie do zamówienia |
| `resources/views/cart/show.blade.php`, `cart/location-change-confirm.blade.php`, `checkout/show.blade.php`, `checkout/return.blade.php` (w `resources/views/`) | ekrany klienta |
| `config/przelewy24.php` | klucze bramki i dodatkowy czas na płatność |
| `app/Support/Cart/CartLineProblem.php`, `CartPriceChanges.php`, `app/Enums/CartLineProblemReason.php` | dlaczego pozycji nie można zamówić; informacja o zmianie ceny |
| `app/Console/Commands/CleanupExpiredOrders.php`, `DeleteExpiredCarts.php`, `CleanupAbandonedCarts.php`, `app/Jobs/MarkCartsAbandonedJob.php`, `routes/console.php` | sprzątanie z harmonogramu |

Gorące także: `lang/pl/**`, `lang/en/**` (zmiana istniejącego klucza).

## Niezmienniki

| # | Co nigdy nie może się zepsuć | Skąd | Test |
|---|---|---|---|
| 1 | Cena pozycji wynika ze stawek firmy; brak stawki opcjonalnej nie obniża ceny | zasady produktu nr 1; `calculatePricing()` | `ServiceTest::test_normal_rates_are_priced_as_before`, `::test_an_absent_optional_rate_never_lowers_the_price` |
| 2 | Produktu nie do zamówienia online (nieaktywny, „na zapytanie", bez stawki dziennej) nie da się dodać ani zamówić | zasady produktu nr 8; `Service::isOrderableOnline()` | `AddToCartTest::test_a_product_that_cannot_be_ordered_is_not_added`, `CartServiceTest::test_add_item_judges_the_row_it_locks_not_the_callers_copy`, `CheckoutFlowTest::test_checkout_names_every_product_that_cannot_be_ordered_and_creates_no_order` |
| 3 | Suma zamówienia to suma pozycji koszyka, także po rozbiciu na sztuki | `convertToOrder()` | `CartServiceTest::test_convert_to_order_expansion_does_not_change_the_order_total` |
| 4 | Obowiązuje aktualna cena, a klient nie zamawia za kwotę, której nie widział: kwota inna niż w formularzu (`shown_total`) wraca do niego z informacją, bez zamówienia | decyzja właściciela 31.12.2026; `refreshPrices()`, `convertToOrder()` pod blokadą | `CartStepChecksTest::test_the_cart_shows_the_current_price_and_says_what_it_was`, `::test_an_order_is_not_placed_at_a_price_the_company_no_longer_has`, `::test_an_order_is_not_placed_at_an_amount_the_form_did_not_show` |
| 5 | Kaucja nie wchodzi do sumy; koszyk, formularz i zamówienie pokazują tę samą kwotę | `CartService::depositTotal()` | `CartDepositSummaryTest::test_the_cart_shows_the_deposit_of_several_lines_and_quantities`, `::test_cart_checkout_and_order_agree_on_the_amount` |
| 6 | Zamówienia nie przekraczają stanu, także gdy dwie osoby składają je jednocześnie | `rental-availability.md` | `tests/Concurrency/CartCheckoutRaceTest::test_two_concurrent_checkouts_for_the_last_unit_only_one_succeeds` (tylko MySQL), `CartServiceTest::test_convert_to_order_rejects_repeated_add_of_same_item_with_overlapping_dates` |
| 7 | Sprzęt jest sprawdzany i rezerwowany w tym oddziale, z którego klient go odbiera | `rental-availability.md` §9 | `CartLocationStockEnforcementTest::test_add_to_cart_is_rejected_when_the_customers_selected_branch_has_no_stock`, `tests/Concurrency/CartLocationChangeRaceTest::test_add_item_race_against_a_concurrent_location_change_keeps_the_new_cart_item_consistent_with_the_cart` (tylko MySQL) |
| 8 | Koszyk i zamówienie nie sięgają do danych innej firmy | `BelongsToOrganization`, `RequireTenant` | `AddToCartTest::test_another_organizations_product_cannot_be_added`, `CartCheckoutOrderCrossTenantSessionFallbackTest`, `CheckoutPickupLocationTest::test_a_location_belonging_to_another_organization_on_the_cart_is_rejected` |
| 9 | Strona powrotu pokazuje tylko własne zamówienie klienta w tej firmie | `CheckoutController::return()` | brak testu |
| 10 | Bez trzech zgód nie ma zamówienia | `SubmitCheckoutRequest` | brak testu (`ValidationLocaleHttpTest::test_checkout_errors_follow_the_app_locale` sprawdza tylko treść komunikatów) |
| 11 | Zamówienie staje się opłacone przez bramkę tylko po poprawnym podpisie i weryfikacji transakcji | `handleWebhook()` | `Przelewy24ServiceTest::test_handle_webhook_with_invalid_signature_leaves_order_unchanged`, `::test_handle_webhook_verify_failure_does_not_transition_order_to_paid` |
| 12 | Powtórzone powiadomienie bramki nie księguje wpłaty drugi raz | status pod blokadą, unikalny `payments.p24_session_id` | brak testu |
| 13 | Anulowane zamówienie wraca do opłaconego tylko, gdy istnieje udana płatność | `validatorForTransition()` | `OrderTest::test_state_machine_forbids_cancelled_to_paid_without_successful_payment` |
| 14 | Wpłata przy odbiorze w innej kwocie wymaga potwierdzenia i powodu | `recordOfflinePayment()` | `OrderServiceTest::test_record_offline_payment_rejects_a_mismatched_amount_without_confirmation`, `::test_record_offline_payment_rejects_a_mismatched_amount_confirmed_but_without_a_reason` |
| 15 | Koszyk czeka 7 dni od ostatniego użycia (dodanie, zmiana, usunięcie pozycji, otwarcie i wysłanie kasy), także po wylogowaniu i gdy zadanie z harmonogramu trafi w środek żądania | `getOrCreateCart(recordActivity: true)`, `DeleteExpiredCarts` | `DeleteExpiredCartsTest`, `CartActivityTest::test_using_the_cart_restarts_its_thirty_minutes`, `::test_the_cart_waits_for_days_also_after_logging_out` |
| 16 | Statystyka tylko zlicza: `cart.abandoned` raz na przerwę, bez zmiany koszyka | decyzja właściciela 31.12.2026; `MarkCartsAbandonedJob` | `CartActivityTest::test_a_break_is_counted_and_the_customer_keeps_the_cart`, `::test_each_break_is_counted_once` |
| 17 | Pozycja, której nie można zamówić (brak sztuk, termin już się zaczął, wycofana, bez ceny), zostaje w koszyku z informacją i zamyka drogę do kasy; nic nie znika samo | decyzja właściciela 31.12.2026; `lineProblems()` | `CartStepChecksTest` |
| 18 | Dane klienta z profilu i z poprzedniego wysłania trafiają do skryptu formularza bez zmian, cokolwiek zawierają | `@js($formState)` w `checkout/show.blade.php`; `frontend-quality.md` | `CheckoutFormStateTest`, `ViewScriptDataTest` |
| 19 | W wyłączonym oddziale nie powstaje zamówienie: koszyk od razu prosi o wybór innego (także jedynego, który został), a oddział nie zmienia się sam | decyzja właściciela 1.01.2027; `closedBranch()`, `convertToOrder()` pod blokadą oddziału | `SwitchedOffBranchCartTest`, `tests/Concurrency/BranchSwitchedOffRaceTest` (tylko MySQL) |
| 20 | Firma potwierdza zamówienie przed odbiorem: najpóźniej o 20:00 w dniu przed nim, a zamówienie późne albo na dziś do zamknięcia oddziału; zawsze ma co najmniej 2 godziny. Zapisanej godziny i terminu nie zmienia zmiana godzin oddziału ani klient | decyzja właściciela 1.01.2027; `PickupSchedule`, `convertToOrder()` | `PickupScheduleTest`, `PickupTimeAndCompanyDeadlineTest` |

## Testy obszaru

```bash
docker compose exec -T app php artisan test --parallel tests/Feature/Cart
docker compose exec -T app php artisan test --parallel tests/Feature/Webhooks
docker compose exec -T app php artisan test --parallel --filter='CartService|CartDeposit|OrderService|Przelewy24|CleanupExpiredOrders|CleanupAbandonedCarts|DeleteExpiredCarts|OrderTest|CartTest|RentalLinePrice|ZeroRentalRate|RecordOfflinePayment|CrossTenantSessionFallback'
docker compose exec -T app php artisan test tests/Unit/Support/Rental
docker compose exec -T app php artisan test tests/Unit/Models/ServiceTest.php
docker compose exec -T app php artisan test tests/Feature/Localisation/ValidationLocaleHttpTest.php
docker compose exec -T app php artisan test tests/Feature/LocationDeactivationCheckoutGuardTest.php
bash scripts/test-concurrency.sh
```

- Obszar krytyczny: pełny zestaw testów, także na MySQL.
- `tests/Concurrency` nie wchodzi w zwykłe `php artisan test`; uruchamia je osobny skrypt na
  jednorazowym kontenerze MySQL. Zmiana blokad, koszyka albo stanów wymaga tego przebiegu.
- Testy sekwencyjne na SQLite nie dowodzą działania blokad.

## Kto dostarcza treść

| Co | Skąd |
|---|---|
| Nazwa, zdjęcie, stawki, kaucja produktu | administrator wypożyczalni (rola `admin` albo `super-admin`) w formularzu produktu (obszar 5) |
| Treść trzech zgód i uwaga o kaucji | administrator wypożyczalni w ustawieniach, zakładka „Checkout"; wartości domyślne w `SettingsManager::DEFAULTS` |
| Metody rozliczenia, czas rezerwacji przy odbiorze, obowiązek PESEL | ustawienia firmy |
| Dostępność płatności online | ustawienie firmy **i** klucze bramki w środowisku instalacji |
| Dane klienta, dane do faktury, osoba odbierająca | klient; część wypełnia się z profilu |
| Adres punktu odbioru | oddział wpisany w panelu; zamówienie zapisuje jego migawkę |
| Stawka VAT w podpisie „ceny brutto" | ustawienie `general.vat_rate` |
| Numer zamówienia, statusy, termin ważności rezerwacji | system |
| Teksty ekranów i komunikatów | `lang/{pl,en}/cart.php`, `checkout.php`, klucze w plikach JSON |
| Kwota i uwagi przy wpłacie przy odbiorze | administrator wypożyczalni w akcji na zamówieniu |

## Reguły do przeczytania

- `.claude/rules/rental-availability.md`: jedno wejście do dostępności, kolejność blokad (koszyk, potem usługi), punkt odbioru równy lokalizacji stanu.
- `.claude/rules/controllers.md`: wokół SDK płatności łapie się `\Throwable`; `throttle:N,M` zawsze z prefiksem.
- `.claude/rules/services.md`: plik `config/*.php` rzutuje typy, które przyjmuje SDK.
- `.claude/rules/notifications.md`: `notify()` wewnątrz transakcji wymaga `ShouldQueueAfterCommit`.
- `.claude/rules/models.md`: modele firmowe i zachowanie zakresu, gdy firma nie jest rozpoznana.
- `.claude/rules/tests.md`: różnice SQLite i MySQL.
- `.claude/rules/localisation.md`: teksty klienta po polsku i angielsku.

## Dokumentacja do aktualizacji przy zmianie

`app/docs/features/cart-order-system.md`, `payment-settlement-modes.md`,
`checkout-legal-compliance.md`, `checkout-ux-improvements.md`, `orders-security-hardening.md`
(w `app/docs/features/`), `app/docs/features/lokalizacje/kontrakt-dostepnosci.md`,
`docs/features/checkout-order-flow.md`, `docs/features/payment-flow.md`,
`docs/business/purchase-process.md`, `customer-journey-rental.md`, `guest-vs-authenticated.md`
(i ich `.en.md`).

## Jak to działa: rzeczy nieoczywiste

- **Nie ma zakupu bez konta.** Trasy koszyka i zamówienia wymagają logowania, firmy (`RequireTenant`) i włączonego modułu wypożyczeń.
- **Jeden aktywny koszyk na klienta w firmie** pilnuje baza przez `active_slot`, ustawiane w haku modelu. Zapis przez query builder musi ustawić je sam (`reactivate()`).
- **Koniec koszyka** liczy się od `updated_at` wiersza koszyka (7 dni, `retention.carts_days`), nie od `expires_at`. Zapis pozycji nie rusza wiersza koszyka, dlatego dodanie, zmiana ilości, usunięcie, otwarcie i wysłanie kasy wołają `getOrCreateCart(recordActivity: true)`. Samo otwarcie `/koszyk` nie odnawia czasu.
- **Status `abandoned` jest historyczny:** nic go już nie ustawia. Przerwę w używaniu koszyka zapisuje samo `abandoned_at`, dla statystyki.
- **Koszyk i zamówienie oceniają pozycje tą samą metodą** (`judgeLines()`): strona koszyka bez blokad, zamówienie pod blokadą. Nowy powód odmowy dopisuje się tam, nie w kontrolerze ani w widoku.
- **Koszyk nie blokuje sprzętu.** Blokuje dopiero zamówienie: opłacone i dalej, oraz `pending_payment` przed terminem ważności.
- **Kolejność blokad:** najpierw wiersz koszyka, potem usługi rosnąco po id, potem oddział (blokada dzielona; każdy zapis z kluczem obcym do oddziału bierze ją sam, po usłudze). Sam odczyt bez blokady pod MySQL potrafi zwrócić stan sprzed cudzego zatwierdzenia.
- **`unit_price` to cena dnia albo tygodnia;** rozstrzyga `price_snapshot['unit']`. Tę samą regułę liczy PHP (`calculatePricing()`) i JavaScript na stronie produktu; opis pozycji składa `RentalLinePrice`.
- **Ilość N w koszyku to N pozycji zamówienia** po jednej sztuce. Podział sumy przez ilość jest dokładny, bo stawki mają dwa miejsca po przecinku, a mnożniki są całkowite; ułamkowa stawka jednostkowa to złamie.
- **`discount_amount` i `tax_amount` są zapisywane jako 0.** Ceny są brutto.
- **Ważność zamówienia:** online 20 minut; gdy transakcja jest zarejestrowana w bramce, dochodzi czas z `P24_TRANSACTION_GRACE_MINUTES` (domyślnie 120). Przy odbiorze: czas firmy na potwierdzenie (ustawienie 1–168 godzin, domyślnie 48), najpóźniej wieczór przed odbiorem, a zamówienie na dziś albo złożone po 18:00 na jutro do zamknięcia oddziału w dniu odbioru; liczy go `PickupSchedule` razem z `pickup_at`. `Order::scopeExpired()` i `OrderItem::scopeBlockingAvailability()` są lustrzane i zmienia się je razem.
- **Kwoty w dwóch jednostkach:** zamówienie w złotych, `payments.amount` i `p24_amount` w groszach.
- **Klucze bramki są zmiennymi środowiskowymi instalacji,** nie ustawieniem firmy. Bez nich płatność online znika z wyboru, ale zostaje, gdy firma nie ma żadnej innej metody: lista metod nigdy nie jest pusta.
- **Błąd rejestracji w bramce** następuje po zapisaniu zamówienia: kontroler anuluje je bez e-maila i przywraca koszyk.
- **Kolejność `catch` w `submit()` ma znaczenie:** brak sprzętu i brak punktu odbioru to nie błąd płatności. Komunikaty o sprzęcie idą do osobnego worka błędów `availability`.
- **O opłaceniu decyduje powiadomienie serwer–serwer,** nie powrót klienta. Endpoint odpowiada 200 także po błędzie; weryfikacja w bramce odbywa się poza transakcją, status sprawdza się ponownie pod blokadą.
- **Spóźniona wpłata** przywraca anulowane zamówienie do `paid` i wysyła alarm (`PaymentReconciliationAlertNotification`); taki sam alarm idzie, gdy maszyna stanów odmówi przejścia.
- **Przy odbiorze** zamówienie zostaje w `pending_payment`, aż administrator wypożyczalni je potwierdzi (`confirmed`, nadal bez płatności) albo odnotuje wpłatę; bez tego wygasa po czasie blokady. `OrderPaid` leci tu po transakcji, a w obsłudze bramki wewnątrz niej.
- **Limit wysłań formularza** (`checkout-submit`) liczy tylko próby, które utworzyły zamówienie; znacznik ustawia się na `request()`, nie na obiekcie `FormRequest`. Gdy wpisany adres e-mail jest inny niż adres konta, liczy też zamówienia na godzinę: na skrzynkę (`MailboxKey`, jeden klucz dla każdej pisowni), na konto i na adres IP. Na ten adres idą maile, więc bez limitu dałoby się zasypać cudzą skrzynkę; adres konta nie jest liczony, więc nikt nie zablokuje jego właściciela.
- **Formularz ma powtórzone nazwy pól** (e-mail, telefon, NIP) w częściach dla osoby i firmy. Obie są wysyłane, więc muszą dzielić ten sam `x-model`.
- **`convertToOrder()` ma drugiego wywołującego:** `app/Http/Controllers/Dev/FakePaymentController.php` (trasa tylko poza produkcją), który nie przechodzi przez `SubmitCheckoutRequest`.
- **Zmiana oddziału z pełnym koszykiem** pyta klienta, a potem zmniejsza ilości albo usuwa pozycje, zamiast odmawiać.
- **Sumy, numer, kaucja i znaczniki zgód zamówienia są niezmienne;** korekta sum idzie przez `applyFinancialAdjustment()`.
