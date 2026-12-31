# Obszar 12: Wizyty i grafik pracowników

**Poziom ryzyka:** średni ([progi](../organizacja-agentow/progi-ryzyka.md)). **Stan karty na:** 30.12.2026.

Zalogowany klient firmy usługowej (`booking_type` `time_slot` albo `both`) wybiera usługę, dzień i
godzinę, a system przydziela wolnego pracownika. Firma prowadzi wizyty w panelu, razem z
pracownikami, ich godzinami pracy, urlopami i przypisaniem do usług.

## Granice

**Należy:** kreator rezerwacji, liczenie wolnych terminów, model wizyty i jej statusy, anulowanie i
zmiana terminu, „Moje wizyty", zasób i kalendarz wizyt w panelu, pracownicy, grafik, wyjątki i
urlopy, przypisanie pracownika do usługi, obszary działania i lista oczekujących poza obszarem.

| Sąsiad | Gdzie się stykają |
|---|---|
| 2. Dostępność i stany | osobna mechanika (sprzęt na dni); wizyty jej nie używają |
| 5. Formularz produktu | `app/Models/Service.php` (gorący, karta 5): `duration_minutes`, `price`, relacja `staff()` |
| 8. Oddziały i godziny | terminy wizyt liczą się z ustawień rezerwacji i grafików, nie z godzin oddziałów |
| 9. Konto klienta i dane osobowe | `app/Services/Gdpr/AccountDeletionService.php`, `app/Services/Gdpr/AccountAnonymizer.php`, `app/Services/Gdpr/DataExportService.php` |
| 11. Powiadomienia | zdarzenia `AppointmentCreated`, `Confirmed`, `Rescheduled`, `Cancelled`; nasłuchy w `app/Providers/AppServiceProvider.php` (gorący, karta 17); przypomnienia `app/Jobs/Reminder/ProcessRemindersJob.php` |
| 13. Ustawienia, użytkownicy, role | `app/Filament/Pages/SystemSettings.php`, `app/Support/Settings/SettingsManager.php` (gorące, karta 13); role `staff` i `customer` |
| 15. Firmy i platforma | moduły i cechy firmy; `app/Jobs/CancelInFlightObligationsJob.php`, `app/Services/Lifecycle/OrganizationAnonymizationService.php` |

## Kluczowe pliki

| Plik | Rola |
|---|---|
| `app/Http/Controllers/BookingController.php` | kreator, endpointy terminów, `confirm()`, potwierdzenie, plik iCal |
| `app/Http/Controllers/AppointmentController.php` | „Moje wizyty", anulowanie przez klienta, druga ścieżka zapisu `store()` |
| `app/Services/AppointmentService.php` | wolne godziny, kalendarz dni, konflikt, wybór pracownika, blokada |
| `app/Services/StaffScheduleService.php` | czy pracownik pracuje w danej chwili: urlop, wyjątek, grafik |
| `app/Models/Appointment.php`, `app/Enums/AppointmentStatus.php` | dane, statusy, zdarzenia, `active_slot`, `can_be_cancelled` |
| `app/Observers/AppointmentObserver.php`, `app/Rules/StaffRoleRule.php` | przypisany musi mieć rolę `staff` |
| `app/Models/StaffSchedule.php`, `StaffDateException.php`, `StaffVacationPeriod.php` (w `app/Models/`) | grafik tygodniowy, wyjątki na dzień, urlopy |
| `app/Filament/Resources/AppointmentResource.php` i `app/Filament/Resources/AppointmentResource/Pages/` | wizyty w panelu, walidacja terminu przy zapisie |
| `app/Filament/Widgets/AppointmentsCalendar.php` | kalendarz wizyt |
| `app/Filament/Resources/EmployeeResource.php` i `app/Filament/Resources/EmployeeResource/RelationManagers/` | pracownicy: usługi, grafiki, wyjątki, urlopy |
| `app/Filament/Resources/StaffScheduleResource.php`, `StaffDateExceptionResource.php`, `StaffVacationPeriodResource.php` (w `app/Filament/Resources/`) | osobne ekrany grafiku, wyjątków i urlopów |
| `app/Filament/Traits/ScopesStaffToOwnRecords.php` | pracownik widzi i zmienia tylko własny grafik i wyjątki |
| `resources/views/booking-wizard/`, `resources/views/components/booking-wizard/`, `resources/views/appointments/index.blade.php` | ekrany klienta |
| `app/Services/CalendarService.php` | linki kalendarzy i plik iCal |
| `app/Services/ServiceAreaValidator.php`, `app/Http/Controllers/ServiceAreaWaitlistController.php` | obszar działania i lista oczekujących |
| `app/Http/Middleware/CheckBookingEnabled.php`, `routes/web.php`, `routes/api.php` | trasy i wyłącznik rezerwacji |

Gorące także: `lang/pl/**`, `lang/en/**` (zmiana istniejącego klucza).

## Niezmienniki

| # | Co nigdy nie może się zepsuć | Skąd | Test |
|---|---|---|---|
| 1 | Dwie nieanulowane wizyty jednego pracownika nie zaczynają się o tej samej godzinie; anulowana zwalnia termin | unikalny indeks `appointments_staff_slot_unique`, `Appointment::booted()` | `AppointmentDoubleBookingTest::test_unique_constraint_rejects_direct_duplicate_insert`, `::test_cancelled_appointment_does_not_block_the_slot`, `::test_booking_confirm_returns_friendly_error_when_db_constraint_catches_a_conflict_missed_by_the_select_check` |
| 2 | Nowa ani przenoszona wizyta nie nachodzi na wizytę `pending` lub `confirmed` tego pracownika, także przy innej godzinie startu | `checkStaffAvailability()` | brak testu |
| 3 | Do wizyty przypisuje się tylko użytkownika z rolą `staff` | `AppointmentObserver` | `AppointmentStaffValidationTest::test_it_rejects_appointment_with_admin_role`, `::test_it_rejects_updating_to_non_staff_user` |
| 4 | Klient nie zarezerwuje przez `store()` usługi ani pracownika innej firmy | `AppointmentController::store()` | `AppointmentServiceTenantScopingTest::test_cross_tenant_service_id_is_rejected_by_validation`, `::test_cross_tenant_staff_id_is_rejected_by_validation` |
| 5 | Na domenie bez firmy kreator i „Moje wizyty" odpowiadają 404 (model współdzielony) | `RequireTenant` w `routes/web.php` | `BookingCrossTenantSessionFallbackTest::test_booking_step_returns_404_on_root_domain_with_poisoned_session`, `::test_booking_confirm_post_returns_404_on_root_domain_with_poisoned_session`, `::test_appointments_index_returns_404_on_root_domain_with_poisoned_session` |
| 6 | Potwierdzenie, plik iCal i anulowanie działają tylko dla właściciela wizyty | kontrolery | potwierdzenie: `BookingConfirmationSecurityTest::test_confirmation_blocks_other_users_appointments`; iCal i anulowanie: brak testu |
| 7 | Klient anuluje tylko wizytę oczekującą albo potwierdzoną, przed terminem granicznym firmy | `Appointment::getCanBeCancelledAttribute()` | brak testu |
| 8 | Termin bliższy niż wymagane wyprzedzenie nie jest oferowany, liczone dla każdej godziny osobno | `AppointmentService` | `BookingAdvanceBookingPerSlotTest::test_tomorrow_afternoon_slots_are_returned_when_browsing_during_business_hours_today`, `::test_calculate_available_slots_for_day_also_applies_the_per_slot_advance_booking_rule` (ten drugi sprawdza tylko, że dzień nie wychodzi jako niedostępny) |
| 9 | Przy włączonej cesze `service_area` i kroku lokalizacji adres spoza obszaru nie tworzy wizyty w kreatorze | `BookingController::confirm()` | `BookingServiceAreaBypassTest::test_confirm_blocks_booking_outside_service_area`, `::test_confirm_blocks_booking_without_coordinates` |
| 10 | Zapis bez zmiany terminu nie wysyła wiadomości o zmianie terminu | `Appointment::booted()` | `AppointmentTest::test_no_op_save_does_not_dispatch_rescheduled_event` |
| 11 | Pracownik (bez roli administratora) widzi i zmienia tylko własny grafik i wyjątki | `ScopesStaffToOwnRecords` | `StaffOwnScheduleTest` |
| 12 | Akcje usuwania na liście pracowników (pojedyncza i grupowa) zatrzymują się, gdy osoba ma w tej firmie wizytę `pending` lub `confirmed` od dziś | `EmployeeResource::table()` | `StaffDeleteGuardTest` sprawdza samo wykrywanie przyszłych wizyt; akcji usunięcia brak testu |
| 13 | Wyczyszczenie danych zamkniętej firmy usuwa z wizyt dane kontaktowe i adres miejsca usługi; dane do faktury zostają | `OrganizationAnonymizationService` | `OrganizationPurgeTest::test_anonymize_clears_appointment_pii_but_keeps_invoice_fields` |

## Testy obszaru

```bash
docker compose exec -T app php artisan test --parallel --filter='Appointment|Booking|StaffOwnSchedule|StaffSchedule|StaffVacation|StaffDeleteGuard|ServiceArea|CalendarService'
docker compose exec -T app php artisan test --parallel --filter='OrganizationPurge|AccountDeletion|CancelInFlightObligations|PanelWalkthrough|ResourceAuthorizationWiring|ProfileSynchronization|Localisation'
```

- Blokady wierszy działają tylko na MySQL; SQLite ignoruje `lockForUpdate()`.

## Kto dostarcza treść

| Co | Skąd |
|---|---|
| Usługa: nazwa, czas trwania, cena | administrator firmy w formularzu produktu (karta 5) |
| Pracownicy i ich usługi | administrator w „Pracownicy" (moduł `staff`) |
| Grafik i wyjątki | administrator albo sam pracownik |
| Urlopy | dodaje pracownik albo administrator; do wolnych terminów liczą się tylko zatwierdzone |
| Godziny rezerwacji, odstęp terminów, wyprzedzenie, czas na anulowanie, wyłącznik rezerwacji | administrator w ustawieniach, zakładka „Booking" (moduł `bookings`); wartości domyślne w `SettingsManager` |
| Lista „Przed wizytą", typy miejsca postoju | administrator, zakładka „System rezerwacji" (moduł `bookings`); bez wpisów lista „Przed wizytą" się nie pokazuje |
| Typy pojazdów | administrator w panelu (moduł `vehicles`) |
| Obszary działania | administrator w panelu (moduł `service_area`) |
| Termin, kontakt, faktura, pojazd, adres | klient w kreatorze; puste pola kontaktowe (imię, nazwisko, e-mail, telefon) wypełniają się z profilu |
| Wpisy na liście oczekujących | przez `POST /api/service-area/waitlist`; w panelu widzi je tylko `super-admin` (model współdzielony) |
| Pracownik przy wizycie, status początkowy, migawka nazwy, ceny i czasu usługi | system (kreator) |
| Treść e-maili i SMS | karta 11 |

## Reguły do przeczytania

- `.claude/rules/filament-resources.md`: uprawnienia zasobu przez metody `can*()`; wizyty są otwarte także dla roli `staff`.
- `.claude/rules/spatie-roles.md`: na stacku dedykowanym nie ma `super-admin`.
- `.claude/rules/controllers.md`: ograniczenia liczby żądań na trasach.
- `.claude/rules/api-endpoints.md`: limity endpointów obszaru działania zależne od środowiska.
- `.claude/rules/models.md`, `.claude/rules/migrations.md`: zakres firmy i ograniczenia unikalne.
- `.claude/rules/events-listeners.md`, `.claude/rules/console-commands.md`.
- `.claude/rules/localisation.md`.

## Dokumentacja do aktualizacji przy zmianie

`app/docs/features/appointment-booking-integrity.md`, `app/docs/guides/booking-vs-rental.md`,
`docs/features/booking-wizard-flow.md`, `docs/features/booking-system/README.md`,
`docs/business/customer-journey-booking.md`, `docs/business/customer-journey-cancellation.md`
(strony z `docs/business/` także w `.en.md`).

## Jak to działa: rzeczy nieoczywiste

- **Wolne terminy liczą dwa osobne algorytmy.** Dni w kalendarzu: `getBulkAvailability()` i `calculateAvailableSlotsForDay()`, na danych pobranych z góry. Godziny dnia i `confirm()`: `getAvailableSlotsAcrossAllStaff()`, przez `checkStaffAvailability()` i `StaffScheduleService`. Zmiana reguły dostępności dotyczy obu.
- **Kalendarz dni jest w cache 15 minut,** pod kluczem z id usługi i bieżącą godziną zegarową.
- **Termin blokują statusy `pending` i `confirmed`.** Indeks w bazie obejmuje każdy status poza `cancelled`, także `completed`.
- **Statusy:** `pending`, `confirmed`, `cancelled`, `completed`. Kreator i `store()` tworzą `pending`. Potwierdzenie i zakończenie ustawia się formularzem w panelu. Anulują: klient, panel, zadanie zamykania firmy.
- **Zmiana terminu odbywa się w panelu.** Klient w „Moich wizytach" ma anulowanie.
- **Zapis w panelu przechodzi przez `validateAppointment()`,** które wymaga wyprzedzenia, godzin rezerwacji i dostępnego pracownika. Edycja sprawdza to tylko po zmianie pracownika, daty albo godziny.
- **Zdarzenia i znaczniki `cancelled_at`, `completed_at` powstają w hakach modelu.** `saveQuietly()` i zapis przez query builder je pomijają, razem z `active_slot`.
- **`start_time` i `end_time` hak sprowadza do `H:i:s`,** bo indeks porównuje zapisane wartości.
- **Indeks unikalny nie zawiera firmy:** pracownik wspólny dla dwóch firm nie dostanie w obu wizyty o tej samej godzinie startu (model współdzielony).
- **Są dwie ścieżki zapisu klienta:** `BookingController::confirm()` (kreator) i `AppointmentController::store()`, która ma własne reguły .
- **Liczba kroków kreatora zależy od cech firmy:** `vehicles` albo `mobile_service` dodaje krok „pojazd i lokalizacja". Stan kreatora siedzi w sesji pod `booking.*`, a potwierdzenie pokazuje się raz.
- **Moduły i cechy to dwie różne listy.** Firma `time_slot` ma domyślnie moduły `services`, `bookings`, `website`; `staff`, `vehicles`, `service_area` trzeba włączyć (panel platformy, model współdzielony). Cechy `vehicles`, `mobile_service`, `service_area` domyślnie ma branża detailingu.
- **Kreator i endpointy terminów są wyłączone dla `item_rental`** niezależnie od ustawienia (`isBookingEnabled()`). Strony potwierdzenia, iCal, „Moje wizyty" i anulowanie działają także po wyłączeniu.
- **Brak aktywnych obszarów działania oznacza, że każdy adres przechodzi.** Lista obszarów jest w cache per firma, do godziny.
- **Usunięcie konta klienta blokują wizyty `pending` i `confirmed` od dziś;** anonimizacja konta zostawia wiersze wizyt.
- **`staff_id` może być puste** po usunięciu konta pracownika (MySQL).
