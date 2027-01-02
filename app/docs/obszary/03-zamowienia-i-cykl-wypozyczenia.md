# Obszar 3: Zamówienia i cykl wypożyczenia

**Poziom ryzyka:** wysoki ([progi](../organizacja-agentow/progi-ryzyka.md)). **Stan karty na:** 2.01.2027.

Co dzieje się z zamówieniem po jego złożeniu: wypożyczalnia prowadzi je od płatności przez wydanie
i zwrot sprzętu, z kaucją, protokołami i wnioskami o przedłużenie. Klient widzi swoje zamówienia,
pobiera protokoły, anuluje nieopłacone i prosi o dłuższy termin.

## Granice

**Należy:** statusy zamówienia i maszyna stanów, ekrany zamówień, wniosków o przedłużenie
i wypożyczeń (`Rental`) w panelu, strony zamówień klienta, wydanie i zwrot (egzemplarze,
protokoły, kaucja), przedłużenia, anulowanie i wygasanie.

| Sąsiad | Gdzie się stykają |
|---|---|
| 1. Koszyk, zamówienie, płatności | `app/Services/Cart/CartService.php` (tworzy zamówienie), `app/Http/Controllers/CheckoutController.php` (anuluje zamówienie, gdy rejestracja płatności się nie powiedzie), `app/Services/Payment/Przelewy24Service.php` i `app/Http/Controllers/Dev/FakePaymentController.php` (przejście na `paid`), `app/Models/Payment.php` |
| 2. Dostępność i stany | `app/Services/RentalAvailabilityService.php`, zakresy `blockingAvailability` i `assignedToUnitOverlapping` w `app/Models/OrderItem.php`, `app/Models/ServiceUnit.php` |
| 9. Konto klienta i dane osobowe | `app/Services/Gdpr/AccountDeletionService.php` (otwarte sprawy blokują usunięcie konta), `app/Services/Gdpr/AccountAnonymizer.php` |
| 11. Powiadomienia | zdarzenia `app/Events/Order*.php` i `RentalCancelled.php`, rejestracja w `app/Providers/AppServiceProvider.php` **(gorący, karta 17)**, klasy w `app/Notifications/` |
| 13. Ustawienia, role, audyt | `app/Support/Settings/SettingsManager.php` i `app/Filament/Pages/SystemSettings.php` **(gorące, karta 13)**: włączenie wypożyczalni i przedłużeń, dane kontaktowe, miejsce odbioru |
| 15. Firmy, cykl życia | `app/Jobs/CancelInFlightObligationsJob.php`, `app/Services/TenantObligationService.php`, `app/Services/Lifecycle/OrganizationAnonymizationService.php` |

Zmiana sposobu liczenia dostępności, także przy przedłużeniu, należy do obszaru 2 (poziom krytyczny).

## Kluczowe pliki

| Plik | Rola |
|---|---|
| `app/StateMachines/OrderStatusStateMachine.php` | dozwolone przejścia, historia statusów, zdarzenia po przejściu |
| `app/Models/Order.php` | pola niezmienne po utworzeniu, `applyFinancialAdjustment()`, `scopeExpired()`, audyt |
| `app/Models/OrderItem.php` | pozycje, terminy, przypisany egzemplarz, zakresy blokujące |
| `app/Services/Order/OrderService.php` | anulowanie, płatność poza systemem, wydanie, zwrot, sprzątanie wygasłych |
| `app/Enums/CancellationReason.php` | kto i dlaczego anuluje: dozwolone statusy, zdanie dla klienta i dla firmy |
| `app/Services/Order/OrderProtocolPdfService.php` | kiedy protokół jest dostępny i z czego powstaje |
| `app/Services/RentalExtensionService.php` | wniosek, zatwierdzenie, odrzucenie przedłużenia |
| `app/Models/OrderItemExtensionRequest.php`, `app/Enums/ExtensionRequestStatus.php` | wniosek i jego statusy |
| `app/Http/Controllers/OrderController.php` | lista, szczegóły i anulowanie po stronie klienta |
| `app/Http/Controllers/OrderProtocolController.php` | pobieranie protokołów |
| `app/Http/Controllers/RentalExtensionController.php` | sprawdzenie terminu i złożenie wniosku |
| `app/Http/Middleware/CheckRentalEnabled.php` | trasy zamówień klienta działają przy włączonej wypożyczalni |
| `routes/web.php` | grupa tras `orders.*` |
| `resources/views/orders/show.blade.php` **(gorący)** | strona zamówienia klienta |
| `resources/views/orders/index.blade.php` | lista zamówień |
| `resources/views/orders/protocols/handover.blade.php`, `resources/views/orders/protocols/return.blade.php` | protokoły PDF |
| `app/Filament/Resources/OrderResource.php` | lista i formularz w panelu, akcje wiersza |
| `app/Filament/Resources/OrderResource/Pages/EditOrder.php` | akcje w nagłówku edycji (powtarzają akcje z listy) |
| `app/Filament/Resources/OrderResource/Pages/ViewOrder.php` | podgląd zamówienia |
| `app/Filament/Resources/OrderResource/Support/ServiceUnitAssignmentForms.php` | wspólne formularze wydania i zwrotu |
| `app/Filament/Resources/OrderResource/RelationManagers/OrderItemsRelationManager.php` | pozycje tylko do odczytu |
| `app/Filament/Resources/ExtensionRequestResource.php` | wnioski o przedłużenie: zatwierdź, odrzuć |
| `app/Filament/Resources/RentalResource.php`, `app/Filament/Resources/RentalResource/Pages/` | wypożyczenia prowadzone ręcznie |
| `app/Filament/Support/PanelBranches.php` | oddział w panelu: nazwa z dopiskiem, kolumna, filtr |
| `app/Models/Rental.php`, `app/Enums/RentalStatus.php` | model i statusy wypożyczenia |
| `app/Listeners/SendRentalCancelledNotification.php` | wiadomość o anulowanym wypożyczeniu |
| `app/Console/Commands/CleanupExpiredOrders.php`, `app/Console/Commands/ReleaseExpiredHolds.php` | wygasanie zamówień i blokad |
| `app/Jobs/Reminder/ProcessRentalReturnRemindersJob.php` | przypomnienia o zwrocie |
| `routes/console.php` | harmonogram trzech powyższych |

Gorące także: `lang/pl/**`, `lang/en/**` (zmiana istniejącego klucza).

## Niezmienniki

| # | Co nigdy nie może się zepsuć | Skąd | Test |
|---|---|---|---|
| 1 | Klient nie ogląda i nie anuluje cudzego zamówienia; zamówienie innej firmy daje 404 | `OrderController` (403), zakres `BelongsToOrganization` przy wiązaniu trasy (404) | `CustomerOrdersTest::test_user_cannot_view_another_users_order`, `::test_user_gets_404_for_order_belonging_to_different_organization`, `::test_customer_cannot_cancel_another_users_order`; 404 dla innej firmy sprawdzone tylko dla podglądu |
| 2 | Protokół (dane osobowe) nie trafia do innego klienta, a trasa wydaje tylko zamówienia bieżącej firmy | `OrderProtocolController` | `OrderProtocolDownloadTest::test_handover_protocol_returns_404_for_another_customers_order`, `::test_handover_protocol_returns_404_for_order_in_different_organization`, `::test_staff_of_a_different_tenant_returns_404_for_handover_protocol` (bieżącą firmą w teście jest firma pracownika) |
| 3 | Wniosek o przedłużenie dotyczy tylko własnego zamówienia w bieżącej firmie | `RentalExtensionController` | `RentalExtensionControllerTest::test_store_returns_403_for_another_users_order`, `RentalExtensionCrossTenantSecurityTest::test_store_returns_404_when_order_belongs_to_a_different_tenant` |
| 4 | Status zmienia się przez `status()->transitionTo()`, tylko dozwolonym przejściem; z `cancelled` do `paid` tylko z udaną płatnością | `OrderStatusStateMachine` | `OrderTest::test_state_machine_forbids_completed_to_paid`, `::test_state_machine_forbids_cancelled_to_paid_without_successful_payment` i pozostałe `test_state_machine_forbids_*` w `OrderTest` |
| 5 | Kwota i kaucja zamówienia nie zmieniają się zwykłym zapisem; przedłużenie zmienia kwotę z wpisem w audycie | `Order` | `OrderSecurityTest::test_updating_total_amount_throws_logic_exception`, `::test_updating_deposit_amount_throws_logic_exception`, `RentalExtensionServiceTest::test_approve_writes_an_audit_log_entry_for_the_order_financial_change` |
| 6 | Klient i automat anulują tylko zamówienie `pending_payment`; potwierdzone albo opłacone w tej samej chwili zostaje | `CancellationReason::cancellableStatuses()`, `OrderService::cancel()` (sprawdzenie po blokadzie wiersza) | `CustomerOrdersTest::test_customer_cannot_cancel_paid_order`, `OrderCancellationTest::test_a_change_made_in_the_meantime_is_not_overwritten`, `OrderCancelRaceTest` (MySQL, `scripts/test-concurrency.sh`) |
| 7 | Płatność poza systemem tylko dla zamówienia, które na nią czeka (oczekujące albo potwierdzone bez wpłaty), i tylko raz; inna kwota wymaga potwierdzenia i powodu | `OrderService::recordOfflinePayment()` | `OrderServiceTest::test_record_offline_payment_throws_when_order_is_not_pending_payment`, `::test_record_offline_payment_rejects_a_mismatched_amount_without_confirmation`, `::test_record_offline_payment_rejects_a_mismatched_amount_confirmed_but_without_a_reason` |
| 8 | Zamówienie z rozpoczętą płatnością Przelewy24 nie wygasa w okresie karencji i nadal blokuje sprzęt | `Order::scopeExpired()`, `OrderItem::scopeBlockingAvailability()` | `CleanupExpiredOrdersTest::test_does_not_cancel_order_with_p24_token_past_normal_ttl`, `OrderItemTest::test_scope_blocking_availability_returns_items_from_p24_registered_order_past_normal_ttl_within_grace` |
| 9 | Egzemplarz nie wychodzi do dwóch nakładających się zamówień ani do zamówienia innej firmy | `OrderService::handOver()` | `OrderServiceUnitAssignmentTest::test_hand_over_rejects_a_unit_already_handed_out_for_an_overlapping_order`, `::test_hand_over_rejects_a_unit_of_a_different_tenant` |
| 10 | Zwrot innego egzemplarza niż wydany wymaga potwierdzenia | `OrderService::completeReturn()` | `OrderServiceUnitAssignmentTest::test_complete_return_with_an_unconfirmed_mismatch_throws_and_does_not_transition` |
| 11 | Zatwierdzenie przedłużenia sprawdza dostępność ponownie; odmowa nie zmienia pozycji ani kwot | `RentalExtensionService::approve()`, `rental-availability.md` | `RentalExtensionServiceTest::test_approve_rejects_when_a_competing_reservation_commits_after_the_request_was_created` |
| 12 | Wypożyczenie dodane w panelu nie przekracza dostępnej liczby sztuk | `CreateRental`, `rental-availability.md` | `RentalAvailabilityGuardTest::test_create_rental_is_blocked_when_stock_unavailable` |
| 13 | Przypomnienie o zwrocie nie niesie zamówienia innej firmy | `ProcessRentalReturnRemindersJob` | `ProcessRentalReturnRemindersJobTest::test_tenant_scoping_never_crosses_reminders_between_organizations` |
| 14 | Pobrana, nierozliczona kaucja nie znika wraz z usunięciem konta | `AccountDeletionService` | `AccountDeletionBlockersTest::test_collected_deposit_blocks_whatever_the_order_status` |
| 15 | Akcje kaucji w panelu idą po kolei: pobrana, potem zwrócona albo przepadła | `OrderResource`, `EditOrder` | brak testu |
| 16 | Zamówienie z płatnością przy odbiorze potwierdzone przez firmę nie wygasa i trzyma sprzęt; po terminie nie da się go potwierdzić ani odnotować wpłaty | decyzja właściciela 1.01.2027; `OrderService::confirm()`, `cleanupExpired()` | `ConfirmPayOnPickupOrderTest`, `ConfirmAtExpiryRaceTest` (MySQL, `scripts/test-concurrency.sh`) |
| 17 | `confirmed` nie znaczy „zapłacone": sprzęt wychodzi dopiero po odnotowaniu wpłaty; nieopłaconego zamówienia online nie da się potwierdzić | `Order::awaitsOfflinePayment()`, `OrderService::handOver()`, `OrderStatusStateMachine` | `ConfirmPayOnPickupOrderTest::test_the_equipment_is_handed_over_only_after_the_payment`, `::test_an_unpaid_online_order_cannot_be_confirmed` |
| 18 | Notatka pracownika i wewnętrzny powód nie trafiają do klienta; klient czyta zdanie z kodu powodu albo treść z pola „klient zobaczy tę treść” | `OrderCancelledNotification`, `OrderResource::cancelFields()` | `OrderCancellationTest::test_the_customer_reads_the_real_reason`, `::test_the_message_from_staff_reaches_the_customer_as_plain_text` |
| 19 | Otwarte wnioski o przedłużenie zamykają się dopiero po zatwierdzeniu anulowania | `RentalExtensionService::closeForCancelledOrder()` | `OrderCancellationTest::test_extension_requests_wait_for_the_cancellation_to_be_final`, `OrderCancelRaceTest::test_closing_the_requests_does_not_deadlock_with_an_approval` |
| 20 | Niezakończone zamówienie (po punkcie odbioru albo pozycji) i wypożyczenie blokują przeniesienie sprzętu i zamknięcie oddziału; zamówienia bez oddziału nie blokują | `BranchOpenMatters` | `CloseBranchTest::test_open_matters_are_counted_per_branch`, `::test_orders_without_a_branch_do_not_block`, `MoveBranchEquipmentTest::test_nothing_moves_while_something_is_unfinished` |

## Testy obszaru

```bash
docker compose exec -T app php artisan test --parallel tests/Feature/Orders
docker compose exec -T app php artisan test --parallel tests/Feature/Rental
docker compose exec -T app php artisan test --parallel --filter='OrderTest|OrderItemTest|OrderService|OrderProtocol|CleanupExpiredOrders'
docker compose exec -T app php artisan test --parallel --filter='RentalAvailabilityGuard|ProcessRentalReturnReminders|AccountDeletionBlockers|CancelInFlightObligations'
docker compose exec -T app php artisan test --parallel --filter='RecordOfflinePayment|OrderListFilters|RentalListFilters|OrderItemsRelationManager|RentalResource|RentalTest|RentalCancelled|PanelWalkthrough|ResourceAuthorizationWiring'
```

- Obszar ma poziom wysoki: **pełny zestaw testów** i powtórzenie dowodów przez `verifier` przed PR-em.
- `php artisan test` nie obejmuje `tests/Concurrency` (MySQL, `scripts/test-concurrency.sh`) ani `tests/Browser`.

## Kto dostarcza treść

| Co | Skąd |
|---|---|
| Dane klienta i faktury na zamówieniu | klient przy składaniu zamówienia; personel może je poprawić w formularzu zamówienia, dopóki zamówienie nie jest `completed`, `cancelled` ani `refunded` |
| Nazwa sprzętu, ilość, kwoty pozycji | zapisane na pozycji przy składaniu zamówienia, z produktu wpisanego przez wypożyczalnię; termin, liczbę dni i kwotę zmienia zatwierdzone przedłużenie |
| Numery egzemplarzy na protokole | z jednostek produktu; numer można uzupełnić przy wydaniu i zwrocie |
| Miejsce odbioru | kopia na zamówieniu i ustawienia firmy (`SettingsManager::pickupDetailsFor()`) |
| Dane kontaktowe firmy | ustawienia firmy (`SettingsManager::contactDetailsFor()`) |
| Powód przepadku kaucji, powód odrzucenia przedłużenia | wpisuje personel |
| Powód anulowania | zdanie dla klienta i firmy z `lang/{pl,en}/orders.php`; w panelu personel wpisuje notatkę dla siebie i, jeśli chce, osobną wiadomość dla klienta |
| Uwagi do wniosku o przedłużenie | wpisuje klient (opcjonalne) |
| Etykiety statusów i teksty stron klienta | `lang/pl/orders.php`, `lang/en/orders.php`; etykiety w panelu są w `OrderResource.php` |
| Protokół PDF | generowany przy każdym pobraniu z aktualnych danych zamówienia; nie jest zapisywany |

## Reguły do przeczytania

- `.claude/rules/rental-availability.md`: obejmuje `RentalExtensionService` i `OrderItem`; zakresy blokujące muszą zgadzać się z wygasaniem, a sprawdzenie z zapisem odbywa się pod blokadą.
- `.claude/rules/models.md`: pola niezmienne zamówienia, cykl kaucji, zakres firmy w modelach.
- `.claude/rules/filament-resources.md`: uprawnienia akcji i zasobów w panelu.
- `.claude/rules/notifications.md`: kiedy powiadomienie ma implementować `ShouldQueueAfterCommit`; zdarzenia maszyny stanów wychodzą z hooków po zapisie statusu, a przy wydaniu i zwrocie wewnątrz transakcji `OrderService`.
- `.claude/rules/events-listeners.md`, `.claude/rules/console-commands.md`: zdarzenia i polecenia harmonogramu.
- `.claude/rules/controllers.md`, `.claude/rules/blade-components.md`, `.claude/rules/frontend-quality.md`: kontrolery i widoki klienta.
- `.claude/rules/localisation.md`, `.claude/rules/tests.md`.

## Dokumentacja do aktualizacji przy zmianie

`app/docs/features/order-protocols.md`, `app/docs/features/order-notifications.md`,
`app/docs/features/rental-extension.md`, `app/docs/features/rental-return-reminders.md`,
`app/docs/features/orders-security-hardening.md`, `docs/features/rental-flow.md`,
`docs/business/customer-journey-rental.md`, `docs/business/customer-journey-cancellation.md`,
`docs/business/admin-business-overview.md` (dokumenty biznesowe zawsze z wersją `.en.md`).

## Jak to działa: rzeczy nieoczywiste

**Statusy zamówienia** (`OrderStatusStateMachine`):

| Z | Do |
|---|---|
| `pending_payment` | `paid`, `cancelled` |
| `paid` | `confirmed`, `cancelled` |
| `confirmed` | `in_progress`, `cancelled` |
| `in_progress` | `completed`, `cancelled` |
| `completed` | `refunded` |
| `cancelled` | `paid` (wymaga udanej płatności) |
| `refunded` | brak |

- **Na `in_progress` przenosi wydanie w panelu** (`OrderService::handOver()`), nie nadejście daty rozpoczęcia.
- **Zdarzenia wychodzą po przejściu** na `confirmed`, `cancelled`, `in_progress` i `completed`. `OrderPaid` wysyłają usługi płatności, nie maszyna stanów.
- **Anulowanie ma różny zasięg:** klient tylko `pending_payment`; przycisk w panelu `pending_payment`, `paid`, `confirmed`; `OrderService::cancel()` przyjmuje też `in_progress` (używa tego zamykanie firmy). `CheckoutController` anuluje bez wiadomości do klienta, gdy rejestracja płatności w Przelewy24 się nie powiedzie.
- **Kaucja to osobne pole** (`deposit_status`: `not_required`, `pending`, `collected`, `returned`, `partial_return`, `forfeited`), niezależne od statusu zamówienia i nie wliczane w kwotę. Akcje w panelu zależą od niego. `partial_return` ma etykiety, ale żadna akcja w panelu go nie ustawia.
- **Lista zamówień z gotowymi filtrami:** `OrderResource::unfinishedOrdersUrl($oddzial)` (woła ją strona „Zamknij oddział") otwiera listę zawężoną do oddziału i do czterech statusów z `TenantObligationService::IN_FLIGHT_ORDER_STATUSES`. Używa zwykłych filtrów listy; osobnej pozycji „Niezakończone” celowo nie ma (decyzja właściciela, 31.12.2026). Nowy status trzeba zaliczyć do niezakończonych albo końcowych, pilnuje tego `OrderListFiltersTest`.
- **Filtr „Oddział” na liście zamówień** łapie zamówienie, gdy w tym oddziale jest odbiór albo którakolwiek pozycja (`Order::scopeAtBranch()`). Tak samo liczy `BranchOpenMatters`, więc „Pokaż zamówienia” ze strony zamykania pokazuje dokładnie policzone. Filtr wypożyczeń patrzy na ich własną kolumnę.
- **Oddział przy zamówieniach i na liście wypożyczeń ma jedno źródło nazw:** `app/Filament/Support/PanelBranches.php` daje kolumnę i filtr listom zamówień i wypożyczeń oraz wiersz „Oddział odbioru” na stronach edycji i podglądu zamówienia. Dopiski: „(zamknięty)”, „(wyłączony)”, „(usunięty)”. Wypożyczenie nie zapisuje nazwy oddziału, więc po jego usunięciu pokazuje kreskę.
- **Filtr „Oddział” przy nieznanym numerze** daje pustą listę z etykietą „nieznany lub usunięty”, żeby nie wyglądała jak oddział bez zamówień. Przy jednym oddziale filtr, kolumna i wiersz „Oddział odbioru” są ukryte. Wiersz pojawia się jednak, gdy oddział tego zamówienia usunięto, a filtr, gdy adres niesie jego wartość, bo ukryty filtr Filament by pominął.
- **Akcje dla zamówień zamkniętych są na liście:** `canEdit()` wyłącza edycję dla `completed`, `cancelled`, `refunded`.
- **Protokół wydania** jest dostępny dla `in_progress`, `completed`, `refunded` oraz anulowanego po wydaniu; protokół zwrotu dla `completed` i `refunded`.
- **Linki do protokołów w panelu to zwykłe odnośniki** do tras klienta, nie akcje Livewire. Trasy sprawdzają uprawnienia w kontrolerze.
- **Cała grupa tras zamówień klienta, także protokoły, stoi za `CheckRentalEnabled`.**
- **Egzemplarz przy wydaniu jest opcjonalny.** Wydanie nie zmienia statusu ani oddziału jednostki. Egzemplarz zamówienia anulowanego po wydaniu nadal liczy się jako wydany.
- **Przedłużenie:** przełącznik firmy, domyślnie wyłączony; dla `paid`, `confirmed`, `in_progress`; jeden oczekujący wniosek na pozycję; dni liczone kalendarzowo, dopłata z aktualnych stawek dla samych dni przedłużenia. Wniosek nie rezerwuje terminu, dopiero zatwierdzenie zmienia pozycję.
- **Wygasanie:** `orders:cleanup-expired` co 5 minut anuluje nieopłacone po terminie i powiadamia klienta. Termin ustawia się przy składaniu zamówienia: 20 minut dla płatności online, a przy odbiorze czas firmy na potwierdzenie (`PickupSchedule`, karta 1).
- **`pickup_at`** to godzina odbioru zapisana przy składaniu zamówienia; zmiana godzin oddziału jej nie rusza. `null` przy zamówieniach sprzed 2.01.2027. Okno „Potwierdź” w panelu czyta godziny aktualne i ostrzega, gdy oddział jest zamknięty w dniu odbioru.
- **`Order` i `Rental` to osobne byty.** Zamówienie z koszyka nie tworzy wiersza `Rental`; anulowanie jednego nie anuluje drugiego. Dostępność liczy oba źródła.
- **`Rental` nie ma maszyny stanów:** statusy `held`, `pending`, `confirmed`, `active`, `returned`, `cancelled`, `expired`; pierwsze cztery blokują sprzęt. Zmiana na `cancelled` przez model wysyła zdarzenie; `rentals:release-expired-holds` zapisuje zbiorczo, bez zdarzeń modelu.
- **Role w panelu:** zasoby zamówień, wniosków i wypożyczeń są dla `admin` i `super-admin` (na stacku dedykowanym `super-admin` nie występuje); moduł `rentals` steruje widocznością tych pozycji w menu.
- **Powiadomienia do firmy** o wniosku o przedłużenie idą do właściciela organizacji.
