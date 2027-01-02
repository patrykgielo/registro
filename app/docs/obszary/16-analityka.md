# Obszar 16: Analityka

**Poziom ryzyka:** niski ([progi](../organizacja-agentow/progi-ryzyka.md)). **Stan karty na:** 30.12.2026.

Liczby, które wypożyczalnia widzi o własnym biznesie (pulpit, „Statystyki") i o ruchu na swojej
witrynie („Analityka"). Obejmuje zbieranie zdarzeń od odwiedzających, tabele i zadania, które je
liczą i czyszczą, oraz Google Tag Manager firmy.

## Granice

**Należy:** własny tracker (`resources/js/tracker/`) i `POST /api/track`, zdarzenia serwerowe lejka,
tabele `analytics_events`, `analytics_events_hourly`, `statistics_daily_snapshots`, strony
`/admin/statystyki` i `/admin/analityka`, widżety liczbowe pulpitu, eksport CSV i PDF, skrypty GTM.

| Sąsiad | Gdzie się stykają |
|---|---|
| 1. Koszyk, zamówienie, płatności i 3. Zamówienia | liczby czytają `orders`, `order_items`, `rentals`; `app/Http/Controllers/CheckoutController.php` i `app/Listeners/RecordAnalyticsOnOrderPaid.php` wysyłają zdarzenia |
| 4. Katalog i strona produktu | `resources/views/services/show.blade.php` **(gorący, karta 4)**: dane produktu dla trackera i zdarzenie wyboru daty; popularność „najczęściej zamawiane" należy do karty 4 |
| 7. Strona główna, szkielet witryny, SEO | `resources/views/layouts/app.blade.php`: GTM, `data-page-type`, skrypt z trackerem |
| 9. Konto i dane osobowe | `app/Services/Gdpr/AccountAnonymizer.php` |
| 12. Wizyty | liczby czytają `appointments` |
| 13. Ustawienia, role, audyt | zakładka „Integrations" w `app/Filament/Pages/SystemSettings.php` **(gorący, karta 13)**; dziennik zmian należy do karty 13 |
| 15. Firmy i platforma | panel `/platform` i jego statystyki; rozpoznanie firmy; usuwanie danych zamkniętej firmy |

Na pulpicie leży też `app/Filament/Widgets/CacheClearWidget.php` (czyszczenie pamięci podręcznej całej instalacji: na stacku współdzielonym tylko `super-admin`, na dedykowanym też `admin`);
nie pokazuje liczb.

## Kluczowe pliki

| Plik | Rola |
|---|---|
| `resources/js/tracker/registro-tracker.js`, `resources/js/tracker/alpine-tracker-plugin.js` | zdarzenia przeglądarki, identyfikator anonimowy, parametry UTM, Do Not Track; ładowane przez `resources/js/app.js` |
| `routes/api.php`, `app/Http/Controllers/Api/EventTrackingController.php` | przyjęcie paczki, walidacja, identyfikator sesji |
| `app/Jobs/IngestAnalyticsEventsJob.php` | lista dozwolonych zdarzeń, czyszczenie adresów, zapis do `analytics_events` |
| `app/Services/Analytics/AnalyticsEventDispatcher.php`, `app/Jobs/MarkCartsAbandonedJob.php` | zdarzenia wysyłane przez serwer |
| `app/View/Composers/PageTypeComposer.php` | typ strony dla trackera |
| `app/Services/Statistics/StatisticsService.php`, `app/Services/Statistics/StatisticsExportService.php` | okresy, sumy, dane na żywo, eksport |
| `app/Jobs/RecalculateDailyStatisticsJob.php`, `app/Models/StatisticsSnapshot.php` | dzienne sumy per firma i źródło |
| `app/Filament/Pages/Statistics.php`, `app/Filament/Pages/AnalyticsOverview.php` | dwie strony raportów i ich widoki w `resources/views/filament/pages/` |
| `app/Filament/Widgets/TenantStatsOverviewWidget.php`, `app/Filament/Widgets/RevenueChartWidget.php` | pulpit: bieżący miesiąc i przychód z 30 dni |
| `app/Console/Commands/RollupAnalyticsHourlyCommand.php`, `app/Console/Commands/PruneAnalyticsEventsCommand.php`, `app/Console/Commands/StatisticsRecalculateCommand.php`, `app/Console/Commands/StatisticsBackfillCommand.php` | godzinowe sumy zdarzeń, retencja, przeliczanie |
| `routes/console.php` | harmonogram |
| `resources/views/components/gtm-head.blade.php`, `resources/views/components/gtm-body.blade.php` | GTM na witrynie |

## Niezmienniki

| # | Co nigdy nie może się zepsuć | Skąd | Test |
|---|---|---|---|
| 1 | Firma widzi tylko swoje liczby. `AnalyticsEvent` i `StatisticsSnapshot` nie mają `BelongsToOrganization`, więc zapytania, których wynik widzi firma, filtrują `organization_id` ręcznie (sprzątanie i zwinięcie godzinowe obejmują wszystkie firmy naraz) | komentarze w obu modelach | `AnalyticsOverviewPageTest::test_kpi_data_is_isolated_per_organization` (tylko licznik odsłon); „Statystyki", widżety i pozostałe sekcje: brak testu |
| 2 | Firma zdarzenia z przeglądarki pochodzi z rozpoznanej firmy, nie z treści żądania (zdarzenia serwera biorą ją z koszyka lub zamówienia); żądanie bez firmy nic nie zapisuje | `EventTrackingController` | `EventTrackingTest::test_tenant_id_cannot_be_spoofed_from_client`, `EventTrackingTest::test_request_without_tenant_returns_400` (sprawdza tylko kod 400) |
| 3 | Jednorazowy token ze ścieżki adresu nie trafia do statystyk (zapisuje się `{token}`) | `IngestAnalyticsEventsJob` | `IngestAnalyticsEventsJobTest::test_one_time_tokens_never_reach_the_statistics`, `::test_every_route_with_a_token_is_covered` |
| 4 | Kolumny `url` i `referrer` przechowują tylko adresy http(s) bez parametrów zapytania | `IngestAnalyticsEventsJob`, `EventTrackingController` | `IngestAnalyticsEventsJobTest::test_query_string_is_stripped_from_url`, `::test_query_string_is_stripped_from_referrer`, `::test_javascript_scheme_url_is_stored_as_null_in_job`, `EventTrackingTest::test_javascript_url_is_rejected_with_422` |
| 5 | Statystyki ruchu nie zapisują surowego adresu IP; identyfikator sesji zdarzeń z przeglądarki to skrót liczony na serwerze, inny każdego dnia | `EventTrackingController`, `app/docs/legal/analytics-gdpr-lia.md` | `EventTrackingTest::test_ip_hash_is_not_present_in_server_props` (tylko brak `ip_hash` w danych zadania); zmiana dzienna: brak testu |
| 6 | Przy włączonym Do Not Track własny tracker niczego nie zapisuje w przeglądarce i nie wysyła | `registro-tracker.js`, LIA | brak testu |
| 7 | Śledzenie formularza zamówienia wysyła nazwy pól, nigdy wpisane wartości | `registro-tracker.js` (`setupCheckoutTracking()`) | brak testu |
| 8 | Raporty i widżety liczbowe widzi administrator (`admin`, na serwerze współdzielonym także `super-admin`), nie `staff` | `canAccess()` i `canView()` | `AnalyticsOverviewPageTest::test_analytics_page_requires_admin_role` (rola `customer`, którą odrzuca już wejście do panelu, więc test nie pilnuje `canAccess()` strony); `staff`, „Statystyki" i widżety: brak testu |
| 9 | Zdarzenia starsze niż 13 miesięcy usuwa `analytics:prune`, uruchamiane raz w miesiącu | LIA, `app/docs/compliance/data-retention-policy.md` | `PruneAnalyticsEventsCommandTest::test_prune_deletes_events_older_than_13_months` (sprzed 14 miesięcy znikają, wczorajsze zostają; granica 13 miesięcy i harmonogram bez testu) |
| 10 | Usunięcie konta odłącza `user_id` od zdarzeń; usunięcie danych zamkniętej firmy kasuje jej `analytics_events` i `statistics_daily_snapshots` | `AccountAnonymizer`, `app/Console/Commands/PurgeClosedOrganizationsCommand.php` | `AccountDeletionDataTest::test_data_of_both_companies_is_removed_and_other_peoples_stays`, `OrganizationPurgeTest::test_purge_command_processes_eligible_closed_org` |

Poza tymi punktami obszar ma mało reguł: to głównie odczyt i zliczanie. `MarkCartsAbandonedJob` zapisuje w koszyku tylko `abandoned_at`, żeby jedną przerwę policzyć raz; statusu, pozycji ani `updated_at` nie zmienia, bo statystyka nie bierze udziału w działaniu koszyka (decyzja właściciela, 31.12.2026; niezmiennik 16 obszaru 1).

## Testy obszaru

```bash
docker compose exec -T app php artisan test --parallel tests/Feature/Analytics
docker compose exec -T app php artisan test --parallel --filter='StatisticsPdfExportAction|AccountDeletionData|OrganizationPurge'
```

Poziom niski nie wymaga sam z siebie pełnego zestawu. Zmiana trackera lub widoków wymaga
`npm run build` i sprawdzenia w przeglądarce.

## Kto dostarcza treść

| Co | Skąd |
|---|---|
| Liczby w raportach i na pulpicie | system, z zamówień, wizyt, wypożyczeń i zdarzeń |
| Identyfikator kontenera GTM i włącznik | administrator firmy, Ustawienia → „Integrations" (zakładka przy module `website`) |
| Tagi i baner zgody na ciasteczka | firma we własnym kontenerze GTM (panel podpowiada CookieYes i Consent Mode v2) |
| Zapis o analityce w polityce prywatności | firma; proponowane brzmienie w LIA |
| Dane demonstracyjne ruchu | `app/Actions/Demo/Seeders/AnalyticsDemoSeeder.php` |

## Reguły do przeczytania

- `.claude/rules/architecture-models.md`: zadania w kolejce nie mają żądania; firma idzie w danych zadania.
- `.claude/rules/models.md`, `.claude/rules/migrations.md`: tabele tego obszaru są efemeryczne (klucze obce mogą kasować).
- `.claude/rules/filament.md`: strony i widżety panelu.
- `.claude/rules/console-commands.md`: polecenia i harmonogram.
- `.claude/rules/events-listeners.md`: `RecordAnalyticsOnOrderPaid`.
- `.claude/rules/localisation.md`, `.claude/rules/tests.md`.

## Dokumentacja do aktualizacji przy zmianie

`app/docs/features/analytics-event-tracking.md`, `app/docs/features/statistics-analytics.md`,
`app/docs/analytics/README.md`, `app/docs/analytics/technical-reference.md`,
`app/docs/analytics/client-guide.md`, `app/docs/legal/analytics-gdpr-lia.md` (nowe zbierane pole),
`app/docs/compliance/data-retention-policy.md`, `docs/features/analytics-panel.md`,
`docs/business/admin-business-overview.md` i `.en.md`.

## Jak to działa: rzeczy nieoczywiste

- **Dwa niezależne tory liczb.** „Statystyki" i pulpit liczą pieniądze i sztuki z tabel operacyjnych; „Analityka" liczy ruch z `analytics_events`. Panel platformy nie używa `StatisticsService` (karta 15).
- **Co się liczy do przychodu:** `orders` w statusie `paid` (dzień z `paid_at`, `total_amount`); `appointments` `confirmed`, `completed` (`appointment_date`); `rentals` `confirmed`, `active`, `returned` (`start_date`). Te same reguły są zapisane dwa razy: `RecalculateDailyStatisticsJob` i `StatisticsService::liveForDate()`. „Top 10 usług" liczy osobno z `order_items`.
- **Dzienne sumy:** co godzinę przeliczane są wczoraj i dziś dla każdej firmy. Inny zakres przelicza `statistics:recalculate` albo `statistics:backfill`. Odczyt dzisiejszego dnia sięga do tabel operacyjnych, gdy sumy brak albo ma ponad 2 godziny.
- **„Dziś" i podział na dni w „Statystykach" i na pulpicie** liczone są w strefie aplikacji (`config/app.php`, domyślnie `Europe/Warsaw`), jednej dla całego stacku.
- **Moduły:** wejście na obie strony raportów nie zależy od modułów. Na „Statystykach" kafel „Wizyty" zależy od typu firmy (`supportsAppointments()`) i ustawienia `booking.booking_enabled`, a „Wypożyczenia" od `supportsRentals()`; na pulpicie te kafle zależą od modułów `bookings` i `rentals`.
- **Tracker i GTM to osobne mechanizmy.** Tracker sprawdza ustawienie Do Not Track; baner zgody żyje w GTM. Tracker działa wszędzie, gdzie ładuje się `resources/js/app.js`; GTM i `data-page-type` są w `resources/views/layouts/app.blade.php`.
- **GTM w `<head>`** pojawia się przy włączonym ustawieniu i identyfikatorze `GTM-` + 6–8 znaków. Ustawienie firmy bez własnej wartości dziedziczy globalną. Nowa zewnętrzna domena skryptu wymaga zmiany Content-Security-Policy w `docker/nginx/**` **(gorący, karta 17)**.
- **Nowe zdarzenie** trzeba dopisać do `IngestAnalyticsEventsJob::VALID_EVENTS`, inaczej znika bez błędu.
- **Trasa z tokenem w ścieżce** musi nazywać parametr `{token}`; po nim zadanie rozpoznaje, co zamaskować.
- **Nowy typ strony** dopisuje się w `PageTypeComposer` po nazwie trasy.
- **Tracker czyta adresy i atrybuty:** dodanie do koszyka wnioskuje z adresu poprzedniej strony (wzorzec `PRODUCT_PATH` musi zgadzać się z `Service::publicUrl()`); śledzenie formularza szuka adresu `/koszyk/zamowienie` i atrybutu `data-checkout-form`; dane produktu ustawia skrypt w `resources/views/services/show.blade.php`.
- **Zdarzenia serwera** mają pusty adres i sztuczny identyfikator sesji (`server-cart-…`, `server-order-…`).
- **Limity `/api/track`:** 30 zdarzeń w paczce, 120 żądań na minutę z adresu i 600 na firmę. Zapis idzie kolejką `analytics`.
- **SQLite a MySQL:** średni czas na stronie i najczęściej porzucane pola liczone są tylko na MySQL; zwinięcie godzinowe ma osobne zapytanie dla każdej bazy. Panel czyta surowe zdarzenia, nie `analytics_events_hourly`.
