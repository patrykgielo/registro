# Obszar 2: Dostępność i stany magazynowe

**Poziom ryzyka:** krytyczny ([progi](../organizacja-agentow/progi-ryzyka.md)). **Stan karty na:** 30.12.2026.

Czy dany sprzęt da się wypożyczyć w danym terminie i ile sztuk jest wolnych: stany per oddział,
egzemplarze, rezerwacje, które zajmują sztuki, blokady przy zapisie. Wynik widzi klient (kafelek,
strona produktu, kalendarz, koszyk) i pracownik (formularz wypożyczenia, przedłużenia, stany).

## Granice

**Należy:** liczenie dostępności (`RentalAvailabilityService`), stany per oddział i egzemplarze,
mirror `quantity_total`, które statusy i daty zajmują sztuki, blokady i kolejność ich brania,
wygasanie rezerwacji tymczasowych, publiczne zapytania o dostępność i kalendarz.

| Sąsiad | Gdzie się stykają |
|---|---|
| 1. Koszyk, zamówienie, płatności | `app/Services/Cart/CartService.php` (`addItem`, `updateQuantity`, `convertToOrder`, `setLocation`), `Order::scopeExpired()`, `app/Console/Commands/CleanupExpiredOrders.php`, `app/Services/Payment/Przelewy24Service.php` |
| 3. Zamówienia i cykl wypożyczenia | `app/Services/RentalExtensionService.php`, `app/StateMachines/OrderStatusStateMachine.php`, `OrderService::handOver()` / `completeReturn()`, `app/Filament/Resources/RentalResource.php` |
| 4. Katalog i strona produktu | `resources/views/services/show.blade.php` **(gorący, karta 4)**, `ServiceController`, `RentalController`, `app/Support/Storefront/RentalListingPage.php`, `app/Support/Storefront/ProductTabsBlock.php` |
| 5. Formularz produktu i import | `app/Filament/Resources/ServiceResource.php` i `app/Models/Service.php` **(gorące, karta 5)**, `app/Filament/Resources/ServiceResource/Pages/CreateService.php`, `app/Filament/Resources/ServiceResource/Pages/EditService.php`, `app/Actions/Catalog/ImportCatalog.php` |
| 6. CMS | `resources/views/components/content-blocks/content-grid.blade.php` **(gorący, karta 6)**, `app/Support/ContentGrid/ServiceGridQuery.php` |
| 8. Oddziały | `app/Models/Location.php`, `app/Observers/LocationObserver.php`, `app/Support/LocationContext.php` |

## Kluczowe pliki

| Plik | Rola |
|---|---|
| `app/Services/RentalAvailabilityService.php` | `getAvailableQuantity()` (termin), `getMonthlyAvailability()` (kalendarz), `availabilityForServices()` i `availableQuantityFor()` (listy i strona produktu) |
| `app/Models/OrderItem.php` | `scopeOverlappingDates()`, `scopeBlockingAvailability()`, `scopeAssignedToUnitOverlapping()` |
| `app/Models/Order.php` | `scopeExpired()`, `ttlGraceMinutes()` |
| `app/Enums/RentalStatus.php` | `blocksAvailability()` |
| `app/Models/ServiceLocationStock.php` | wiersz kotwicy: ilość produktu w oddziale |
| `app/Models/ServiceUnit.php`, `app/Enums/ServiceUnitStatus.php` | egzemplarz i jego stan |
| `app/Observers/ServiceUnitObserver.php` | egzemplarze przeliczają kotwicę i `quantity_total` |
| `app/Observers/ServiceLocationStockObserver.php`, `app/Actions/Inventory/SyncServiceLocationStock.php` | zakładanie brakujących wierszy stanów |
| `app/Actions/Inventory/RouteQuantityFieldToPrimaryLocationStock.php` | pole „Ilość w magazynie" trafia do oddziału głównego |
| `app/Filament/Resources/ServiceResource/RelationManagers/LocationStocksRelationManager.php`, `app/Filament/Resources/ServiceResource/RelationManagers/UnitsRelationManager.php` | zakładki „Stany magazynowe" i „Egzemplarze" |
| `app/Filament/Resources/RentalResource/Pages/CreateRental.php`, `app/Filament/Resources/RentalResource/Pages/EditRental.php` | ręczne wypożyczenie z panelu, ze sprawdzeniem stanu |
| `app/Http/Controllers/RentalBookingController.php` | publiczne `/api/rental/{slug}/dostepnosc` i `/kalendarz` |
| `app/Support/Rental/TileAvailability.php` | „wolne dziś" dla zestawu kafelków |
| `app/Console/Commands/ReleaseExpiredHolds.php` | wygasza `Held` po `held_until` (harmonogram w `routes/console.php`) |
| `scripts/test-concurrency.sh`, `tests/Concurrency/` | dowody wyścigów na MySQL |

## Niezmienniki

| # | Co nigdy nie może się zepsuć | Skąd | Test |
|---|---|---|---|
| 1 | Ostatnią sztukę dostaje dokładnie jeden z dwóch równoczesnych checkoutów | `CartService::convertToOrder()`, kontrakt dostępności | `tests/Concurrency/CartCheckoutRaceTest::test_two_concurrent_checkouts_for_the_last_unit_only_one_succeeds` i `..._in_the_same_location_only_one_succeeds` (tylko MySQL, poza CI) |
| 2 | Klient nie przekroczy stanu kilkoma pozycjami we własnym koszyku | `CartService` (popyt rodzeństwa) | `CartServiceTest::test_convert_to_order_rejects_repeated_add_of_same_item_with_overlapping_dates` |
| 3 | Sztukę zajmują wypożyczenia `Held`/`Pending`/`Confirmed`/`Active` oraz zamówienia `paid`/`confirmed`/`in_progress` i nieopłacone `pending_payment` przed upływem terminu płatności; wygasłe nieopłacone nie | `RentalStatus`, `scopeBlockingAvailability()` | `RentalAvailabilityServiceTest::test_deducts_held_rental_from_available_quantity`, `test_deducts_paid_order_items_from_available_quantity`, `test_does_not_deduct_expired_pending_payment_order_items` |
| 4 | Nieopłacone zamówienie zajmuje sztuki dokładnie tak długo, jak sprzątanie nie uznaje go jeszcze za wygasłe (lustro obu zakresów) | `Order::scopeExpired()`, `OrderItem::scopeBlockingAvailability()` | `OrderItemTest::test_scope_blocking_availability_returns_items_from_p24_registered_order_past_normal_ttl_within_grace`, `CleanupExpiredOrdersTest::test_does_not_cancel_order_with_p24_token_past_normal_ttl` |
| 5 | Granice terminu liczą się z obu stron: zwrot i wydanie tego samego dnia kolidują | zapytania o nakładanie dat | `RentalAvailabilityServiceTest::test_touching_boundary_day_counts_as_overlap_for_rental` i `..._for_order_item` |
| 6 | Rezerwacja bez oddziału zajmuje sztukę w każdym oddziale | `RentalAvailabilityService` | `RentalAvailabilityServiceLocationTest::test_an_order_item_with_no_location_assigned_blocks_every_location` |
| 7 | Brak wiersza stanu w oddziale to zero sztuk, nie brak limitu | `locationCapacity()`, `availableQuantityFor()` | `RentalAvailabilityServiceLocationTest::test_location_with_no_anchor_row_at_all_has_zero_capacity_not_an_error` |
| 8 | Koszyk z wybranym oddziałem sprawdza stan tego oddziału i zapisuje oddział na pozycji koszyka | `CartService::addItem()` | `tests/Feature/Cart/CartLocationStockEnforcementTest::test_add_to_cart_is_rejected_when_the_customers_selected_branch_has_no_stock`, `test_add_to_cart_succeeds_when_the_customers_selected_branch_has_stock` |
| 9 | Sprzęt wypożyczony nie zmienia statusu ani oddziału egzemplarza (inaczej odejmie się dwa razy) | `ServiceUnitStatus` | `ServiceUnitObserverTest::test_the_anchor_is_unaffected_by_an_overlapping_rental_because_units_never_change_status_for_it`, `OrderServiceUnitAssignmentTest::test_hand_over_does_not_change_the_units_status_or_location` |
| 10 | Jeden egzemplarz nie jest wydany dwóm klientom w nakładających się terminach | `OrderService::handOver()` | `OrderServiceUnitAssignmentTest::test_hand_over_rejects_a_unit_already_handed_out_for_an_overlapping_order` (sekwencyjny) |
| 11 | Zatwierdzenie przedłużenia sprawdza stan od nowa i przy braku niczego nie zmienia | `RentalExtensionService::approve()` | `RentalExtensionServiceTest::test_approve_rejects_when_a_competing_reservation_commits_after_the_request_was_created`; wyścig: brak testu |
| 12 | Ręczne wypożyczenie z panelu nie przekracza stanu | `CreateRental`, `EditRental` | `tests/Feature/Filament/RentalAvailabilityGuardTest::test_create_rental_is_blocked_when_stock_unavailable`; wyścig: brak testu |
| 13 | Ta sama liczba na kafelku i stronie produktu, a liczenie zbiorcze równe pojedynczemu | `TileAvailability`, `ServiceController` | `RentalCatalogueLocationAvailabilityTest::test_product_page_agrees_with_the_tile_for_the_same_selected_location`, `RentalAvailabilityServiceBulkTest::test_bulk_result_matches_individual_get_available_quantity_calls_with_mixed_reservations` |
| 14 | Stany i zapytania o dostępność są osobne dla każdej firmy; cudzy oddział jest odrzucany | `BelongsToOrganization`, `locationIdRules()` | `ServiceLocationStockTenantIsolationTest::test_tenant_a_cannot_see_tenant_bs_stock_rows`, `RentalBookingControllerTest::test_check_availability_rejects_a_location_id_belonging_to_another_tenant` |
| 15 | Dodanie pierwszego egzemplarza nie zmniejsza wpisanej wcześniej ilości | `ServiceUnitObserver` | `tests/Feature/Filament/UnitCreationPreservesManualStockQuantityTest::test_adding_the_first_unit_backfills_placeholders_so_the_available_count_stays_at_the_previous_stock` |
| 16 | Przeterminowana rezerwacja `Held` przestaje zajmować sztukę po przebiegu polecenia wygaszającego | `ReleaseExpiredHolds` | brak testu |
| 17 | Przeniesienie egzemplarza dolicza go do ilości wpisanej w oddziale docelowym, także przy dwóch przeniesieniach naraz; oddział, z którego wychodzi ostatnia sztuka, nie zyskuje nieistniejącej; egzemplarz usunięty w chwili przenoszenia ubywa z oddziału, do którego trafił | `ServiceUnitObserver::updating()`, `ServiceUnit::save()` i `delete()` | `tests/Feature/Organizations/ServiceUnitMoveKeepsTypedStockTest::test_moved_units_are_added_to_the_quantity_typed_in_the_target_branch`, `::test_deleting_a_unit_that_was_moved_after_it_was_loaded_recalculates_its_present_branch`, `tests/Concurrency/ServiceUnitMoveRaceTest` (tylko MySQL, poza CI) |
| 18 | Usunięcie oddziału zdejmuje jego sprzęt z łącznej liczby sztuk | `Location::delete()` | `LocationDeletionStockTotalTest` (karta 8, niezmiennik 13) |
| 19 | Do zamkniętego oddziału nie trafia egzemplarz, ilość większa od zera ani wypożyczenie, także w trakcie zamykania | `ClosedBranchGuard`, `ServiceUnit`, `ServiceLocationStock`, `Rental::save()` | `CloseBranchTest::test_no_unit_enters_a_closed_branch`, `::test_no_stock_enters_a_closed_branch`, `::test_no_rental_enters_a_closed_branch`; wyścig: `tests/Concurrency/CloseBranchRaceTest::test_a_unit_moved_in_during_the_closing_is_turned_away` |
| 20 | Przeniesienie całego sprzętu produktu nie gubi i nie dubluje sztuk ani numerów, także przy dwóch naraz i obok ręcznego wypożyczenia | `MoveBranchEquipment` | `MoveBranchEquipmentTest::test_the_numbers_agree_after_a_move`, `::test_a_second_move_of_the_same_product_does_nothing`; wyścigi: `tests/Concurrency/CloseBranchRaceTest::test_the_same_product_moved_twice_at_once_is_not_duplicated`, `::test_a_move_waits_for_a_staff_rental_and_then_refuses`, `::test_a_staff_rental_waits_for_a_move_and_finds_nothing` |

## Testy obszaru

```bash
docker compose exec -T app php artisan test --parallel --filter='Availability|Cart|ServiceUnit|UnitsRelationManager|UnitCreation|LocationStock|CloseBranch|MoveBranch|CloseLocation|LocationDeletion|QuantityField|QuantityTotal|RentalExtension|RentalBooking|RentalResource|CleanupExpired|OrderItem|OrderTest'
bash scripts/test-concurrency.sh
```

- Poziom krytyczny: pełny zestaw testów, niezależne powtórzenie dowodów z raportu przed PR-em (rola `verifier`), test odtwarzający problem przed zmianą, lista nadużyć
  w zleceniu, a przy zmianie rezerwacji, koszyka albo stanów test współbieżności na MySQL.
- `.env.testing` to SQLite: testy sekwencyjne przechodzą także bez blokad wierszy.
- `tests/Concurrency` pomija się bez MySQL i nie jest częścią CI; uruchamia się je skryptem wyżej.
  Obejmują: dwa checkouty (terminy i oddziały), zmianę oddziału w trakcie checkoutu i dodawania
  do koszyka, dwa pierwsze egzemplarze naraz, przeniesienie równoległe z innym przeniesieniem albo usunięciem, zamówienie równoległe z przeniesieniem, usunięciem i dodaniem egzemplarza, usunięcie oddziału w trakcie zmiany stanu w innym oddziale i w trakcie checkoutu, zamykanie oddziału i przenoszenie sprzętu obok zamówienia, przeniesienia i ręcznego wypożyczenia.

## Kto dostarcza treść

| Co | Skąd |
|---|---|
| Ilość sztuk przy jednym oddziale | pracownik w polu „Ilość w magazynie" |
| Ilość per oddział | pracownik w zakładce „Stany magazynowe" |
| Egzemplarze, ich stan i numery | pracownik w zakładce „Egzemplarze"; numer można też nadać przy wydaniu lub zwrocie |
| Stany przy imporcie katalogu i zasianiu branży | plik importu, seeder |
| Zajęte terminy | system: zamówienia klientów i wypożyczenia wpisane przez pracownika w panelu |
| Prośba o przedłużenie | klient; zatwierdza pracownik |
| Plakietki, legenda kalendarza, komunikaty o braku | tłumaczenia w `lang/pl`, `lang/en` oraz `lang/pl.json` i `lang/en.json`; odmowy przy przedłużeniu i w panelu mają tekst po polsku wpisany w kodzie; liczby liczy system |

## Reguły do przeczytania

- `.claude/rules/rental-availability.md`: przeczytaj w całości przed każdą zmianą; blokady, oddziały, popyt w jednej transakcji.
- `.claude/rules/tests.md`: harness `tests/Concurrency`.
- `.claude/rules/models.md`, `services.md`, `controllers.md`, `migrations.md`.
- `.claude/rules/filament-resources.md`: zakładki stanów, autoryzacja relation managerów, listy wyboru.
- `.claude/rules/architecture-models.md`: kontekst oddziału i polecenia konsoli.

## Dokumentacja do aktualizacji przy zmianie

`app/docs/features/lokalizacje/kontrakt-dostepnosci.md`, `app/docs/features/lokalizacje/model-danych.md`, `app/docs/features/lokalizacje/tryb-jednooddzialowy.md`,
`app/docs/features/rental-extension.md`, `app/docs/features/cart-order-system.md`,
`app/docs/guides/booking-vs-rental.md`, `docs/features/rental-flow.md`;
`docs/business/customer-journey-rental.md`, `docs/business/customer-journey-locations.md`,
`docs/business/staff-journey-locations.md` z bliźniakami `.en.md`.

## Jak to działa: rzeczy nieoczywiste

- **Dostępność = pojemność minus suma dwóch źródeł:** `rentals` (starsza ścieżka i panel) oraz `order_items` z koszyka. Wynik nie schodzi poniżej zera.
- **Trzy metody liczą to samo i zmienia się je razem:** punkt, kalendarz miesiąca, liczenie zbiorcze.
- **Pojemność zależy od tego, czy podano oddział.** Bez oddziału: `services.quantity_total` i wszystkie rezerwacje. Z oddziałem: wiersz kotwicy i rezerwacje tego oddziału oraz te bez oddziału.
- **Liczy się po oknie, nie po szczycie:** odejmowane są wszystkie rezerwacje dotykające terminu, więc zakres może wyjść zajęty, choć każdy dzień kalendarza osobno ma wolną sztukę.
- **`quantity_total` to mirror sumy wierszy stanów.** `recalculateQuantityTotal()` wołają: routing pola ilości, zakładka „Stany magazynowe", obserwator egzemplarzy, import, `MoveBranchEquipment` i `Location::delete()` (kaskada w bazie nie budzi obserwatora); nowa ścieżka zmieniająca wiersze musi ją zawołać.
- **Od pierwszego egzemplarza w oddziale kotwica = liczba egzemplarzy `Available` w tym oddziale;** ręczna edycja tej pary jest wyłączona. `Maintenance`, `InTransit` i `Retired` zmniejszają pojemność bez zakresu dat. `InTransit` nie da się wybrać w formularzu.
- **Pole „Ilość w magazynie"** działa tylko przy jednym aktywnym oddziale i wtedy, gdy produkt nie ma stanów poza oddziałem głównym ani egzemplarzy w głównym.
- **Blokady na ścieżce zapisu to para:** `Service::lockForUpdate()` i `forUpdate: true` w zapytaniu o dostępność. Sama blokada usługi nie odświeża odczytów pod REPEATABLE READ.
- **Kolejność blokad w koszyku:** wiersz koszyka, potem usługi rosnąco po id, przy każdej jej wiersz kotwicy. Przedłużenie bierze najpierw pozycję zamówienia.
- **Blokada usługi idzie przed wierszami stanów.** `ServiceUnit::save()` (nowy, przeniesiony, każda zmiana statusu), `ServiceUnit::delete()` i `MoveBranchEquipment` biorą ją same; transakcja, która trzyma już wiersz stanu, nie może zmieniać `status` ani `location_id` egzemplarza, bo obserwator wstawia wtedy kotwicę (`insertOrIgnore`).
- **Zapis do oddziału czyta `closed_at` pod blokadą współdzieloną** (`ClosedBranchGuard`), w tej samej transakcji, po blokadzie usługi. Zapis z pominięciem modelu tej kontroli nie ma.
- **Filtr oddziału idzie do zewnętrznego WHERE, a `scopeBlockingAvailability()` łączy `orders` JOIN-em,** nie `whereHas`: inaczej `FOR UPDATE` nie obejmie odczytu.
- **Sam koszyk niczego nie rezerwuje wobec innych klientów;** robi to dopiero zamówienie. Nieopłacone trzyma sztuki do `expires_at` (online 20 minut, z zarejestrowaną transakcją dłużej o `przelewy24.transaction_grace_minutes`; offline tyle godzin, ile ustawiono w firmie).
- **Wywołujący `getAvailableQuantity()`:** `RentalBookingController`, `CartService` (dodanie, zmiana ilości, checkout, zmiana oddziału), `RentalExtensionService`, `CreateRental`, `EditRental`. `createHold()` i `confirmHold()` są oznaczone `@deprecated`.
- **Przedłużenie sprawdza okno od dnia po dotychczasowym końcu** w oddziale pozycji; to samo robi podgląd w `RentalExtensionController`.
- **„Wolne dziś"** to okno jednego dnia w strefie aplikacji (domyślnie `Europe/Warsaw`), dla wybranego oddziału albo łącznie, gdy klient nie wybrał. `LocationContext` sam wybiera oddział, gdy aktywny jest jeden.
- **Kalendarz** dostaje dla dnia `available`, `partial` albo `unavailable`; dni minione wyszarza przeglądarka, a `location_id` dokłada do obu zapytań.
- **Filtr siatek „tylko na stanie"** patrzy na `quantity_total`, nie na rezerwacje.
- **Polecenia konsoli nie mają zakresu firmy** (`BelongsToOrganization` go pomija); zapytania o kotwicę w usłudze świadomie zdejmują `organization` scope i podają identyfikatory wprost.
