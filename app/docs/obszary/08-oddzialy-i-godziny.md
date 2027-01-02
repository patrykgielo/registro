# Obszar 8: Oddziały i godziny

**Poziom ryzyka:** średni ([progi](../organizacja-agentow/progi-ryzyka.md)). **Stan karty na:** 2.01.2027.

Wypożyczalnia opisuje swoje punkty: adres, kontakt, zdjęcia, godziny i dni wyjątkowe. Klient widzi
je na stronie i w pasku kontaktu, sprawdza, czy jest otwarte, wyznacza trasę i przy kilku
oddziałach wybiera swój.

## Granice

**Należy:** model i zasób panelu oddziału, oddział główny, wyłączanie i zamykanie, wybór oddziału
przez odwiedzającego i jego pamięć w sesji, przełącznik, godziny i ich edytor, święta i wyjątki,
„czy teraz otwarte", karty oddziałów z „Wyznacz trasę", treść i ustawienia paska kontaktu, dane
strukturalne oddziału.

| Sąsiad | Gdzie się stykają |
|---|---|
| 1. Koszyk, zamówienie, płatności | `app/Http/Controllers/LocationSelectionController.php` woła `CartService::previewLocationChange()` i `setLocation()`; `CartService::getOrCreateCart()` i `convertToOrder()`; `app/Http/Requests/Checkout/SubmitCheckoutRequest.php` |
| 2. Dostępność i stany | `app/Observers/ServiceLocationStockObserver.php`, `app/Actions/Inventory/SyncServiceLocationStock.php`, `app/Support/Rental/TileAvailability.php` |
| 3. Zamówienia i cykl wypożyczenia | punkt odbioru zapisany w zamówieniu, wydanie i zwrot, `app/Filament/Resources/RentalResource.php` |
| 4. Katalog i strona produktu | `app/Http/Controllers/ServiceController.php` (stan w wybranym oddziale, „Dostępne też w"), `resources/views/services/show.blade.php` (gorący, karta 4): formularz `location.select` |
| 6. CMS | blok `content_grid` z typem `locations`: `app/Support/ContentGridResolver.php`, `app/Filament/Support/BuilderBlocks.php` i `resources/views/components/content-blocks/content-grid.blade.php` (gorące, karta 6) |
| 7. Strona główna i szkielet | `resources/views/components/nav/header.blade.php`: gdzie stoi pasek i przełącznik |
| 10. Zapytania i formularze | `app/Http/Controllers/InquiryFormController.php` zapisuje wybrany oddział; `app/Support/Storefront/InquiryFormBlock.php` pokazuje kontakt |
| 12. Wizyty i grafik | godziny pracy pracowników to osobne dane, nie godziny oddziału |
| 13. Ustawienia panelu | `app/Support/Settings/SettingsManager.php` (gorący, karta 13): `contact_bar.*`, `contact.*` |
| 15. Firmy | `app/Actions/Onboarding/SeedOrganizationDefaults.php`: pierwszy oddział przy zakładaniu firmy poleceniem `registro:tenant-provision` |

## Kluczowe pliki

| Plik | Rola |
|---|---|
| `app/Models/Location.php` | pola, `scopeActive()`, `scopeOrdered()`, `promoteToPrimary()`, predykaty strażników |
| `app/Observers/LocationObserver.php` | oddział główny, blokada usunięcia i wyłączenia; zamkniętego nie włączy |
| `app/Filament/Resources/Locations/LocationResource.php` | dostęp, komunikaty strażników |
| `app/Filament/Resources/Locations/Schemas/LocationForm.php`, `app/Filament/Resources/Locations/Tables/LocationsTable.php`, `app/Filament/Resources/Locations/Pages/EditLocation.php` | formularz, lista z „Ustaw jako główną", zapis |
| `app/Filament/Resources/Locations/Pages/CloseLocation.php`, `resources/views/filament/resources/locations/close-location.blade.php` | strona „Zamknij oddział" |
| `app/Actions/Inventory/CloseBranch.php`, `MoveBranchEquipment.php`, `BranchOpenMatters.php`, `BranchEquipment.php` | reguły zamykania i otwierania, przenoszenie i wycofanie sprzętu, co blokuje |
| `app/Filament/Resources/Locations/Actions/ReopenBranchAction.php` | „Otwórz ponownie”: to samo okno i powiadomienie na liście, w edycji i na stronie zamykania |
| `app/Actions/Inventory/ClosedBranchGuard.php` | do zamkniętego oddziału nic nie trafia |
| `app/Support/LocationContext.php` | jedno miejsce odpowiadające, jaki oddział jest wybrany i czy trzeba wybierać |
| `app/Http/Middleware/ShareSelectedLocation.php` | czyści nieaktualny wybór z sesji |
| `app/Http/Controllers/LocationSelectionController.php` | zmiana oddziału (`location.select`) |
| `app/Support/Storefront/WeeklyHours.php`, `app/Support/Seo/OpeningHoursParser.php` | odczyt tygodnia z zapisanych wierszy |
| `app/Support/Storefront/OpeningExceptions.php`, `app/Support/Storefront/PolishHolidays.php` | wyjątki po datach, święta ustawowe |
| `app/Support/Storefront/BranchHours.php` | to, co witryna mówi o godzinach: stan „teraz", tydzień, najbliższe wyjątki; `on()` podaje godziny wybranej daty (godzina odbioru i termin firmy w karcie 1) |
| `app/Support/Storefront/OpeningHoursEditor.php`, `app/Filament/Forms/Components/OpeningWeekField.php`, `app/Filament/Forms/Components/OpeningExceptionsField.php` | edytor godzin i walidacja |
| `app/Support/Storefront/ContactChrome.php`, `app/Support/Storefront/ChromeBranch.php`, `app/Support/Storefront/ContactDetails.php` | skąd pasek i karta kontaktu biorą numer, adres i godziny |
| `app/Support/Storefront/BranchRoute.php`, `app/Support/Seo/LocalBusinessSchema.php` | link trasy, JSON-LD |
| `resources/views/components/ios/location-card.blade.php` | karta oddziału |
| `resources/views/components/nav/contact-bar.blade.php`, `resources/views/components/nav/contact-panel.blade.php`, `resources/views/components/nav/branch-switcher.blade.php` | pasek, panel godzin, przełącznik w nagłówku |
| `resources/js/contact-bar.js`, `resources/css/contact-bar.css`, `resources/css/branch-card.css` | zachowanie i wygląd |
| `resources/views/components/nav/contact-dock.blade.php`, `resources/js/contact-dock.js` | przyciski „Zadzwoń" i „Zapytaj" na telefonie |
| `app/Filament/Pages/ContactBarSettings.php`, `app/Support/Storefront/ContactBarColours.php` | ekran „Pasek kontaktu", kolory |

Gorące także: `lang/pl/**`, `lang/en/**` (zmiana istniejącego klucza), `resources/css/app.css`
(karta 14).

## Niezmienniki

| # | Co nigdy nie może się zepsuć | Skąd | Test |
|---|---|---|---|
| 1 | Wybór oddziału i przełącznik sięgają tylko oddziałów bieżącej firmy, także w konsoli i kolejce | `LocationContext::activeLocations()` | `LocationSwitcherTest::test_multi_location_tenant_sees_the_switcher_with_both_own_options_and_no_foreign_one`, `LocationContextConsoleGuardTest::test_console_context_with_no_resolved_tenant_does_not_auto_select_another_tenants_only_active_location`, `ContactChromeTest::test_one_company_never_sees_anothers_contact_or_settings` |
| 2 | Cudzego ani wyłączonego oddziału nie da się wybrać | `LocationSelectionController`, `LocationContext::set()` | `LocationSwitcherTest::test_selecting_another_tenants_location_is_denied_without_a_500_and_leaves_context_unchanged`, `::test_selecting_an_inactive_location_is_denied_without_a_500_and_leaves_context_unchanged` |
| 3 | Wybór, który przestał być ważny, znika z sesji | `ShareSelectedLocation` | `ShareSelectedLocationTest::test_an_inactive_locations_id_is_cleared_and_the_page_still_loads`, `::test_a_deleted_location_id_is_cleared_and_the_page_still_loads` |
| 4 | Powrót po zmianie oddziału tylko na własny adres, poza panelami | `resolveRedirectTarget()`, `IntendedDestination::isSafeUrl()` | `LocationSwitcherTest::test_an_off_origin_redirect_to_is_not_followed`, `::test_a_same_origin_but_denylisted_path_redirect_to_is_not_followed` |
| 5 | Wyłączony oddział znika z sekcji „Oddziały", a po włączeniu wraca | `Location::active()` | `ContentGridVisibilityTest::test_a_deactivated_branch_disappears_and_comes_back_when_reactivated` |
| 6 | Administrator widzi i edytuje tylko oddziały swojej firmy; pracownik (`staff`) nie ma do nich dostępu | `BelongsToOrganization`, `BaseResource`, `LocationResource::canViewAny()` | `LocationResourceTenantScopeTest::test_admin_only_sees_their_own_organizations_locations_on_the_list`, `OpeningHoursFormTest::test_another_companys_branch_cannot_be_edited`, `LocationResourceAuthorizationTest::test_staff_cannot_view_locations` (test `staff`: podgląd i edycja) |
| 7 | Ostatniego oddziału ani głównego (gdy są inne) nie da się usunąć | `LocationObserver::deleting()` | `LocationDeletionGuardTest::test_deleting_the_only_location_of_a_tenant_throws_even_outside_filament`, `::test_deleting_the_primary_location_while_siblings_exist_throws_even_outside_filament` |
| 8 | Edycja nie wyłączy jedynego aktywnego oddziału (klient z koszykiem nie miałby gdzie odebrać) | `LocationObserver::updating()` | `LocationDeactivationGuardTest::test_deactivating_the_only_active_location_of_a_tenant_throws_even_outside_filament`, `LocationDeactivationCheckoutGuardTest::test_full_sequence_admin_cannot_strand_a_customers_existing_cart_by_deactivating_the_only_location` |
| 9 | Firma ma najwyżej jeden oddział główny, a zmiana przyciskiem „Ustaw jako główną" jest w całości albo wcale | `UNIQUE(organization_id, primary_slot)`, `promoteToPrimary()` | `LocationPrimarySlotTest::test_database_rejects_two_primary_rows_for_the_same_organization_even_bypassing_the_model`, `::test_promote_to_primary_is_atomic_a_failure_on_the_second_write_rolls_back_the_first_too` |
| 10 | Witryna nie zgaduje „otwarte": tydzień z choćby jednym nieczytelnym wpisem albo święto bez odpowiedzi nie dają stanu; wyjątek na datę wygrywa | `BranchHours` | `BranchHoursTest::test_a_week_not_wholly_understood_is_shown_as_typed_without_a_state`, `::test_a_holiday_without_a_holiday_row_is_unknown`, `::test_an_exception_always_wins` |
| 11 | Zapis innego pola nie ogłasza zamkniętych dni i nie gubi starego wpisu o godzinach (trafia do dopisku) | `OpeningHoursEditor` | `OpeningHoursFormTest::test_saving_another_field_states_nothing_about_unread_days`, `::test_entries_nobody_can_read_are_never_saved_as_a_closed_week` |
| 12 | Tekst wpisany przez firmę nie staje się kodem na stronie (testy obok obejmują pasek kontaktu i dane strukturalne) | widoki Blade, flagi JSON | `ContactBarRenderTest::test_branch_texts_are_escaped`, `LocalBusinessSchemaTest::test_tenant_text_cannot_close_the_script_tag` |
| 13 | Po usunięciu oddziału w kodzie łączna liczba sztuk jego produktów jest aktualna, a przerwane usunięcie niczego nie zmienia | `Location::delete()` | `LocationDeletionStockTotalTest::test_total_drops_by_the_quantity_typed_for_the_deleted_branch`, `::test_a_failure_after_the_delete_leaves_branch_stock_and_total_as_they_were`; wyścigi: `tests/Concurrency/LocationDeletionRaceTest` (tylko MySQL, poza CI) |
| 14 | Zamknąć można tylko oddział wyłączony, nie główny, bez niezakończonych zamówień i wypożyczeń i bez sprzętu; warunki sprawdza transakcja zamknięcia | `CloseBranch::close()` | `CloseBranchTest::test_the_refusal_says_what_is_in_the_way`, `::test_equipment_to_decide_blocks`, `CloseLocationPageTest::test_closing_reports_what_came_in_since_the_page_opened`; wyścigi: `tests/Concurrency/CloseBranchRaceTest::test_an_order_being_placed_is_seen_by_the_closing`, `::test_a_unit_being_moved_in_is_seen_by_the_closing` |
| 15 | Zamkniętego oddziału nie włączy ani nie ustawi głównym nic poza „Otwórz ponownie"; otwarty wraca wyłączony i pusty | `LocationObserver::updating()`, `CloseBranch::reopen()` | `CloseBranchTest::test_a_closed_branch_cannot_be_switched_on_or_made_primary`, `::test_reopening_gives_a_switched_off_empty_branch` |
| 16 | Stronę i jej akcje ma tylko `admin` i `super-admin`, i tylko dla oddziału własnej firmy | `CloseLocation::canAccess()`, `CloseBranch::authorize()` | `CloseLocationPageTest::test_admin_and_super_admin_open_the_page_and_staff_does_not`, `::test_another_companys_branch_is_not_found`, `::test_a_role_taken_away_stops_the_open_page`, `MoveBranchEquipmentTest::test_an_employee_without_the_role_cannot_move` |

## Testy obszaru

```bash
docker compose exec -T app php artisan test --parallel --filter='Location|CloseBranch|MoveBranch|OpeningHours|BranchHours|BranchRoute|BranchCard|ContactBar|ContactChrome|LocalBusinessSchema|ContentGrid'
docker compose exec -T app php artisan test --parallel tests/Feature/Localisation
```

Zmiana dotykająca koszyka, stanów albo blokad podnosi poziom do krytycznego: obowiązują testy
z kart 1 i 2.

## Kto dostarcza treść

| Co | Skąd |
|---|---|
| Nazwa, symbol, adres, telefon, e-mail, opis, zdjęcie, galeria oddziału | administrator wypożyczalni w panelu, „Lokalizacje" (`admin`, na wspólnym serwerze także `super-admin`) |
| Godziny tygodnia, wyjątki z powodem, dopisek | tam samo, sekcja „Godziny otwarcia" |
| Nazwy i daty świąt | system (`PolishHolidays`, `lang/*/opening_hours.php`); przycisk dodaje je jako dni zamknięte |
| „Otwarte do…", „Zamknięte…" | system, przy wyświetlaniu strony, w strefie czasowej aplikacji |
| Punkt na mapie | administrator na mapie w formularzu; mapa wymaga klucza Google Maps w środowisku instalacji |
| Pierwszy oddział „Siedziba główna" (bez adresu) | system przy zakładaniu firmy poleceniem `registro:tenant-provision` |
| Karty oddziałów na stronie | administrator dodaje sekcję „Oddziały" (moduł `website`) i wybiera „Wszystkie aktywne" albo listę |
| Pasek i przyciski na telefonie: włączenie, kolor | administrator, „Treść → Pasek kontaktu" (w menu przy module `website`); pasek i przyciski domyślnie włączone |
| Telefon, e-mail i adres firmy (stopka; w pasku i karcie kontaktu zastępczo) | ustawienia kontaktowe firmy |
| Teksty witryny | `lang/{pl,en}/storefront.php`, część napisów karty oddziału w `lang/{pl,en}.json`; nazwy, powody i dopiski są wyświetlane tak, jak je wpisano |

## Reguły do przeczytania

- `.claude/rules/models.md`: w konsoli i kolejce zakres firmy nie filtruje, `organization_id` podaje się jawnie.
- `.claude/rules/architecture-models.md`: `LocationContext` jest `scoped`, nigdy `singleton`; listę oddziałów pamięta osobno dla każdej firmy.
- `.claude/rules/middleware.md`: rola `ShareSelectedLocation`; firma z żądania, nie z sesji.
- `.claude/rules/filament-resources.md`: unikalność adresu oddziału w obrębie firmy, autoryzacja zasobu.
- `.claude/rules/onboarding.md`: pierwszy oddział przy zakładaniu i ponownym uruchomieniu.
- `.claude/rules/localisation.md`, `.claude/rules/frontend-quality.md`, `.claude/rules/dark-theme.md`: teksty i widoki witryny.
- `.claude/rules/rental-availability.md`: gdy zmiana dotyka oddziału w koszyku albo stanach.

## Dokumentacja do aktualizacji przy zmianie

`app/docs/features/lokalizacje/README.md`, `app/docs/features/lokalizacje/tryb-jednooddzialowy.md`,
`app/docs/features/lokalizacje/model-danych.md`, `app/docs/features/lokalizacje/zamykanie-oddzialu.md`, `app/docs/features/seo-meta-tags.md`,
`app/docs/features/content-grid-visibility.md`, `app/docs/features/section-library.md`,
`docs/business/customer-journey-locations.md`, `docs/business/admin-business-overview.md`,
`docs/business/oferta-na-stronie.md` (i ich `.en.md`).

## Jak to działa: rzeczy nieoczywiste

- **Wybór pojawia się od dwóch aktywnych oddziałów.** Przy jednym `selected()` zwraca go sam i nie zapisuje w sesji. Przy kilku i braku wyboru zwraca `null`: liczby sztuk są wtedy łączne, a pasek pokazuje oddział główny (gdy główny jest wyłączony: „Wybierz oddział").
- **Firma przychodzi z hosta (wspólny serwer) albo z `TENANT_SLUG` (osobny);** `LocationContext` bierze ją z `TenantFeature::currentTenant()`.
- **Wybór żyje w dwóch miejscach:** w sesji (`selected_location_id`) i w koszyku (`carts.location_id`). Koszyk dostaje go przy utworzeniu; później zmienia go `location.select` u zalogowanego klienta przy włączonych wypożyczeniach. Niepusty koszyk najpierw dostaje ekran potwierdzenia. Gdy firma wyłączy oddział z koszyka, wybór innego jest w samym koszyku, a pusty koszyk przechodzi sam do wybranego albo jedynego oddziału (karta 1, niezmiennik 19).
- **Przełącznik jest w kilku miejscach:** panel paska, lista w nagłówku przy wyłączonym pasku i lista w menu mobilnym, a na stronie produktu także lista „Dostępne też w". Zmiana oddziału to `POST` i przeładowanie strony; obejrzenie godzin innego oddziału w panelu niczego nie wybiera.
- **W bazie godziny to wiersze `{label, hours}` z polskimi etykietami,** w edytorze siedem dni. Dzień otwarty, zamknięty albo nieznany; nieznany nie ma wiersza. Otwarcie formularza nic nie zapisuje.
- **Stare wpisy** tekstowe edytor rozkłada na dni, nieczytelne przenosi do dopisku, a wiersze o świętach proponuje jako wyjątki na dwanaście miesięcy.
- **Święto w otwarty dzień tygodnia** bez wyjątku i bez starego wiersza o świętach daje „brak informacji". Karta oddziału pokazuje zwykły tydzień, pasek tydzień bieżący z uwzględnionymi świętami i wyjątkami (daty ma tylko lista najbliższych wyjątków).
- **Przeszłe wyjątki** znikają przy zapisie. Puste `hours` w wyjątku znaczy „zamknięte".
- **JSON-LD ma własną drogę:** tydzień czyta przez `OpeningHoursParser::parseSpecifications()` z surowych wierszy, nie przez `WeeklyHours`. Zmianę rozumienia godzin sprawdza się w obu. Wypisuje go karta oddziału.
- **Numer telefonu** w pasku szuka osobno: oddział, potem główny, potem firma. `ContactDetails` (karta kontaktu) bierze całość z jednego źródła.
- **Pasek i karta kontaktu** (`ContactDetails::companyValues()`) na wspólnym serwerze czytają dane firmy tylko z jej wierszy; na osobnym także z globalnych.
- **Trasa** prowadzi do współrzędnych, gdy są obie, inaczej do adresu tekstem; bez jednego i drugiego przycisku nie ma.
- **Lista w sekcji „Oddziały":** „Wszystkie aktywne" bierze kolejność z panelu; brak klucza `locations_scope` znaczy lista ręczna.
- **Nowy oddział** dostaje wiersze stanów dla produktów do wypożyczenia: zero, a jedyny oddział firmy przejmuje `quantity_total` produktów bez wierszy (karta 2).
- **Panel nie usuwa oddziału, tylko go zamyka** (`locations.closed_at`, [opis](../features/lokalizacje/zamykanie-oddzialu.md)). Zamknięty zostaje w historii zamówień i wypożyczeń.
- **Usunięcie oddziału w kodzie** kasuje w bazie jego stany i egzemplarze bez zdarzeń modeli; `quantity_total` przelicza `Location::delete()` w tej samej transakcji (usunięcie zapytaniem to omija). Rezerwacje, pozycje zamówień i koszyków, koszyki i zapytania tracą `location_id`; zamówienie traci `pickup_location_id`, a zachowuje nazwę i adres punktu odbioru.
- **Trwałe usunięcie firmy** (`forceDelete()`) usuwa oddziały kaskadą w bazie, bez obserwatora; zwykłe, miękkie usunięcie oddziałów nie rusza.
