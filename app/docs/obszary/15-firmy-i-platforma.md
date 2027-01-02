# Obszar 15: Firmy, platforma, cykl życia firmy

**Poziom ryzyka:** krytyczny ([progi](../organizacja-agentow/progi-ryzyka.md)). **Stan karty na:** 30.12.2026.

Skąd aplikacja wie, do której firmy (`Organization`) należy żądanie, rekord, zadanie z kolejki,
polecenie i wiadomość, i jak dane jednej firmy pozostają niewidoczne dla drugiej. Oraz życie
firmy: założenie, zawieszenie, zamknięcie, eksport i anonimizacja danych, panel platformy.

## Granice

**Należy:** rozpoznanie firmy i kontrola przynależności pracownika, zakres `BelongsToOrganization`,
dwa modele wdrożenia po stronie kodu aplikacji, zakładanie firmy poleceniem, stany firmy i to, co
widzi wtedy odwiedzający, panel platformy (`/platform`), eksport i usuwanie danych przy zamknięciu,
unikalność, klucze pamięci podręcznej i adresy plików w obrębie firmy.

| Sąsiad | Gdzie się stykają |
|---|---|
| 13. Ustawienia, użytkownicy, role | `app/Support/Settings/SettingsManager.php`, `app/Filament/Pages/SystemSettings.php` (zakładka „Konto”: wniosek o zamknięcie), `app/Filament/Resources/BaseResource.php`, `UserResource.php` |
| 9. Konto klienta | `app/Http/Controllers/Auth/RegisterController.php` (przypisanie klienta do firmy przy rejestracji), `app/Models/User.php` |
| 11. Powiadomienia | `app/Support/TenantUrl.php`: firma i adres w wiadomości z kolejki |
| 17. Infrastruktura | zmienne `TENANT_SLUG`, `TENANT_HOSTS`, `APP_DOMAIN`, `APP_URL`; polecenia `tenants:hostnames` i `registro:tenant-provisioned` |

## Kluczowe pliki

| Plik | Rola |
|---|---|
| `app/Http/Middleware/ResolveTenant.php` | firma z nazwy hosta albo z `TENANT_SLUG`, strony stanów, przynależność pracownika w `/admin`, adresy URL i dysku `public` |
| `app/Http/Middleware/RequireTenant.php` | 404 bez rozpoznanej firmy |
| `app/Traits/BelongsToOrganization.php` | filtr zapytań i przypisanie `organization_id` przy tworzeniu |
| `app/Support/TenantFeature.php` | `currentTenant()`: jedno pytanie „która firma” |
| `bootstrap/app.php`, `bootstrap/providers.php` | kolejność middleware grupy `web`; rejestracja panelu platformy |
| `app/Providers/AppServiceProvider.php` **(gorący, karta 17)** | `registerLivewireTenantIsolation()`, zdarzenie `TenantRegistered` |
| `app/Providers/Filament/AdminPanelProvider.php`, `PlatformPanelProvider.php` | middleware obu paneli |
| `app/Models/Organization.php`, `app/Observers/OrganizationObserver.php` | firma; strażnicy zmiany stanu i usunięcia |
| `app/StateMachines/OrganizationLifecycleStateMachine.php`, `app/Enums/OrganizationLifecycleState.php` | stany i dozwolone przejścia |
| `app/Actions/Onboarding/ProvisionTenantOrganization.php`, `app/Console/Commands/ProvisionTenantCommand.php` | założenie firmy i właściciela |
| `app/Actions/Offboarding/StartOrganizationOffboarding.php`, `app/Jobs/CancelInFlightObligationsJob.php`, `app/Services/TenantObligationService.php` | rozpoczęcie zamknięcia i otwarte zobowiązania |
| `app/Console/Commands/FinalizeClosingOrganizationsCommand.php`, `PurgeClosedOrganizationsCommand.php`, `ExportOrganizationDataCommand.php`, `CleanupOrganizationExportsCommand.php` | dalsze etapy zamknięcia |
| `app/Services/Lifecycle/OrganizationAnonymizationService.php`, `OrganizationDataExportService.php` | anonimizacja i eksport |
| `app/Http/Controllers/Platform/OrganizationDataExportController.php` | pobranie eksportu |
| `app/Filament/Platform/` | firmy, role, dziennik cyklu życia, ustawienia platformy, statystyki |
| `app/Filament/Support/TenantScopedUniqueRule.php` | unikalność pola formularza w obrębie firmy |
| `app/Support/TenantUrl.php`, `TrustedTenantHosts.php` | adresy poza żądaniem; dozwolone hosty |
| `config/retention.php` | terminy zamknięcia i przechowywania |

## Niezmienniki

| # | Co nigdy nie może się zepsuć | Test |
|---|---|---|
| 1 | Trasa publiczna czytająca dane firmy nie działa bez rozpoznanej firmy (404 albo puste wyniki, nigdy dane wszystkich firm) | `RootDomainTenantIsolationTest`, `BelongsToOrganizationFailClosedTest`, `CartCheckoutOrderCrossTenantSessionFallbackTest`, `BookingCrossTenantSessionFallbackTest` |
| 2 | Adres rekordu jednej firmy otwarty na hoście drugiej nie pokazuje cudzego rekordu | `StorefrontWalkthroughTest::test_storefront_walkthrough_covers_public_content_isolation_and_auth`, `RentalExtensionCrossTenantSecurityTest` |
| 3 | O firmie decyduje bieżące żądanie (serwer współdzielony: host, dedykowany: `TENANT_SLUG`), także przy aktualizacji Livewire; wartość w sesji nie rozstrzyga | `LivewireAdminTenantIsolationTest`, `LivewireTenantReplaySameOriginTest` |
| 4 | Konto z rolą `admin` lub `staff` wchodzi do `/admin` tylko firmy, do której należy (`organization_user`) | `ResolveTenantTest::test_staff_outside_the_resolved_tenant_is_redirected_to_root`, `ResolveTenantPinnedTest::test_staff_outside_the_pinned_tenant_is_denied_admin_access` |
| 5 | Zapytania w poleceniach i zadaniach z kolejki same zawężają się po `organization_id` (filtr traitu tam nie działa) | brak testu pilnującego reguły (pod PHPUnit filtr nie wyłącza się dla konsoli, więc firma z żądania albo sesji może zamaskować brak warunku); pojedyncze przypadki: `CancelInFlightObligationsJobTest::test_other_org_obligations_not_touched` |
| 6 | Serwer dedykowany nie ma panelu platformy, a host spoza `TENANT_HOSTS` dostaje 404 | `TenantSlugGatingTest::test_platform_panel_is_not_registered`, `ResolveTenantPinnedTest::test_host_outside_tenant_hosts_is_404_even_though_slug_resolves` |
| 7 | W bazie serwera dedykowanego jest jedna firma (kolumna `organizations.singleton`, tylko MySQL) i polecenie nie zakłada w nim innej niż `TENANT_SLUG` | `TenantProvisionCommandTest::test_it_refuses_to_provision_the_wrong_slug_for_this_container`; blokada w bazie: brak testu |
| 8 | Polecenie nie daje istniejącemu kontu własności nowej firmy bez jawnej zgody (`--attach-existing-owner`) | `TenantProvisioningGuardsTest::test_it_refuses_to_hand_an_existing_account_ownership_of_a_new_organization` |
| 9 | Witryna działa tylko dla firmy aktywnej: zawieszona 503, zamykana i zamknięta 410 (serwer współdzielony) | `ResolveTenantTest` (`test_suspended_lifecycle_tenant_shows_business_suspended_page`, `test_closed_lifecycle_tenant_shows_business_closed_page`) |
| 10 | Firma niezamknięta, z otwartymi zobowiązaniami albo z dokumentami księgowymi nie daje się usunąć (poza `organizations:purge`, który anonimizuje i usuwa miękko) | `OrganizationObserverTest` |
| 11 | Eksport i anonimizacja dotykają tylko danych tej jednej firmy, a plik eksportu pobiera tylko `super-admin` (z kodem z telefonu) albo posiadacz podpisanego linku | `OrganizationDataExportTest` (zamówienia, podpisany link), `InquiryDataLifecycleTest::test_the_company_export_includes_its_inquiries`, `OrganizationPurgeTest::test_anonymize_does_not_touch_other_org_data` (tylko zamówienia) |
| 12 | Klucz pamięci podręcznej z treścią firmy zawiera identyfikator tej firmy (albo jej slug) | `NavigationCacheTenantIsolationTest` (menu), `ServiceAreaValidationTest::test_cache_is_isolated_per_tenant` (obszary usług); dla pozostałych kluczy brak testu izolacji |
| 13 | Unikalność adresów i numerów liczy się w obrębie firmy | `MultiTenantUniqueConstraintsTest`, klasy `*SlugUniqueScopeTest` w `tests/Feature/Filament/` |
| 14 | Link w wiadomości prowadzi na stronę firmy, której dotyczy wiadomość | `MessageLinksPointAtTheCompanyTest`, `TenantUrlTest` |
| 15 | Panel `/platform` i pobranie eksportu odpowiadają tylko pod głównym adresem platformy; na adresie firmy 404 | `PlatformMainAddressTest` |

## Testy obszaru

```bash
docker compose exec -T app php artisan test --parallel --filter='Tenant|Organization|Offboarding|Onboarding|Lifecycle|Platform'
docker compose exec -T app php artisan test --parallel tests/Feature/Security tests/Feature/Middleware
docker compose exec -T app php artisan test --parallel --filter='Storefront|MessageLinks|SlugUniqueScope|Closure'
```

Zmiana traitu, `TenantFeature`, `ResolveTenant` albo kolejności middleware dotyka całej aplikacji:
pełny zestaw.

## Kto dostarcza treść

| Co | Skąd |
|---|---|
| Nazwa firmy, slug, branża, właściciel | operator: opcje polecenia `registro:tenant-provision` albo formularz w panelu platformy |
| Domyślne ustawienia i pierwszy oddział („Siedziba główna”, bez adresu) | system przy provisioningu (`SeedOrganizationDefaults`); oddział uzupełnia potem pracownik |
| Katalog nowej firmy | nic automatycznie; ręcznie `onboarding:seed-vertical` albo import (karta 5) |
| Strona główna i menu | ręcznie `onboarding:seed-website` (karta 6) |
| Strony „firma zawieszona” i „firma zamknięta” | teksty z `lang/pl/errors.php` i `lang/en/errors.php`, nazwa firmy z bazy |
| Adresy operatora (wnioski o zamknięcie, nowe firmy) | operator w ustawieniach platformy (serwer współdzielony); na dedykowanym panelu platformy nie ma, adres wniosków o zamknięcie pochodzi z `SettingSeeder` |

## Reguły do przeczytania

- `.claude/rules/architecture-models.md`: najpierw ustal model wdrożenia; komponent na serwerze dedykowanym nie wybiera firmy sam.
- `.claude/rules/middleware.md`: `ResolveTenant` przed wiązaniem modeli trasy; `RequireTenant` na trasach z danymi firmy.
- `.claude/rules/models.md`: zapis wiersza globalnego i działanie zakresu bez firmy.
- `.claude/rules/onboarding.md`: brak publicznej rejestracji firm; seedery omijają zakres traitu.
- `.claude/rules/spatie-roles.md`: na serwerze dedykowanym nie ma `super-admin`; rola nie może być jedyną drogą ani odbiorcą wiadomości.
- `.claude/rules/console-commands.md`, `migrations.md`.

## Dokumentacja do aktualizacji przy zmianie

`app/docs/architecture/data-isolation.md`, `panel-isolation.md`, `request-flow.md`,
`app/docs/features/tenant-lifecycle.md`, `tenant-stack-provisioning.md`,
`app/docs/security/patterns/livewire-tenant-isolation.md`,
`app/docs/deployment/instalacja-tenanta-od-zera.md`,
`docs/business/admin-business-overview.md` i `.en.md`,
`docs/business/onboarding-registration.md` i `.en.md`.

## Jak to działa: rzeczy nieoczywiste

**Dwa modele.** Puste `TENANT_SLUG`: serwer współdzielony, firma z subdomeny `{slug}.{APP_DOMAIN}`.
Ustawione: serwer dedykowany, firma ze zmiennej, host tylko z listy `TENANT_HOSTS` (pusta lista
odrzuca wszystko), a firma nieaktywna daje zwykłe 404 bez stron 503 i 410. Model czytaj przez
`config('app.tenant_slug')`.

**Rozpoznanie firmy**

- Domena główna nie ma firmy i to jest stan poprawny. `ResolveTenant` jest w całej grupie `web`, więc każda trasa `web` bez `RequireTenant` (m.in. `/`, logowanie, reset hasła, rejestracja klienta, webhook płatności) oraz `/api/track` same obsługują brak firmy.
- Trasy `api` i panele nie dziedziczą middleware grupy `web`: `ResolveTenant` i `RequireTenant` trzeba dodać jawnie. Trwałe middleware Livewire powtarza je przy aktualizacjach.
- Filtr traitu ma trzy wyniki: jest firma (filtr po niej); brak firmy po przejściu przez `ResolveTenant` (zero wierszy); konsola, kolejka, goły test bez żądania i żądania omijające `ResolveTenant`, np. panel `/platform` (brak filtra). `creating` uzupełnia `organization_id` tylko gdy firma jest rozpoznana i pole jest puste.
- W testach `QUEUE_CONNECTION=sync`, a wyłączenie filtra dla konsoli nie działa pod PHPUnit: zadanie może odziedziczyć firmę z żądania albo sesji i błąd zawężenia nie wyjdzie sam. Zadanie dostaje identyfikator firmy albo model i pyta jawnie.
- Sesyjna furtka w `currentTenant()` istnieje tylko dla `Livewire::test()`.
- Bez traitu są m.in. `AnalyticsEvent`, `StatisticsSnapshot`, `CatalogImportBatch`, `CatalogImportItem`, `TenantPayment`, `OrganizationLifecycleLog` (mają `organization_id`, zawężasz ręcznie), `User` (firmy przez `organization_user`), `CartItem` i `OrderItem` (przez rodzica) oraz słowniki i listy wypisania (`CarBrand`, `CarModel`, `VehicleType`, `EmailSuppression`, `SmsSuppression`). Zasoby panelu dla `User` zawężają się własnym `getEloquentQuery()`.
- `BaseResource::isScopedToTenant()` wynika z obecności traitu w modelu.

**Pamięć podręczna i pliki**

- Rozpoznanie firmy po slugu jest buforowane 5 minut razem z całym modelem; obserwator czyści wpis przy zmianie stanu. Zmiana innych pól może być widoczna z opóźnieniem.
- Długo żyjący proces iterujący po firmach musi wyczyścić `LocationContext` (`scoped`, nie `singleton`).
- `ResolveTenant` przestawia adres generatora URL i dysku `public` (`forgetDisk`). Poza żądaniem oba wracają do `APP_URL`: do linków służy `TenantUrl`.
- Katalog wgrywanego pliku na dysku `public` zwykle nie zawiera identyfikatora firmy; o tym, czyj jest plik, mówi rekord, który go wskazuje. Eksporty leżą na prywatnym dysku `local`, w `exports/org-{id}/`.
- Unikalność w formularzu: `->unique()` pyta bazę bez zakresu firmy, więc przy indeksie `(organization_id, pole)` potrzebuje `TenantScopedUniqueRule`.

**Cykl życia**

- Przejścia: aktywna ↔ zawieszona; aktywna lub zawieszona → zamykana; zamykana → aktywna albo zamknięta (bez powrotu). `is_active` wynika ze stanu; `lifecycle_state` nie jest w `$fillable`.
- Przejście do zamykanej albo zamkniętej blokują otwarte zobowiązania, chyba że ustawiono `forceLifecycleTransition` (robi to offboarding, który anuluje je zadaniem). Zwrotów pieniędzy i kaucji aplikacja nie wykonuje; obsługuje się je ręcznie.
- Terminy: 14 dni zamykania (`organizations:finalize-closing`), potem 30 dni do `organizations:purge`, który anonimizuje zamówienia, wizyty, wypożyczenia i płatności, usuwa zapytania, koszyki, zdarzenia analityczne i migawki statystyk, a firmę usuwa miękko.
- Eksport (ZIP, JSON i CSV): zamówienia, wizyty, wypożyczenia, płatności, płatności firmy za usługę, zapytania, ustawienia. Nowa tabela z danymi firmy wymaga decyzji, czy wchodzi do eksportu i do anonimizacji.
- Link do eksportu (7 dni) powstaje tylko na serwerze współdzielonym; na dedykowanym zadanie zapisuje ścieżkę w logu. Pliki usuwa `organizations:cleanup-exports`.
- Akcje zawieszenia, reaktywacji i zamknięcia są w panelu platformy, czyli na serwerze współdzielonym. Wniosek firmy o zamknięcie nie zmienia stanu: ustawia znacznik i wysyła wiadomość na adres operatora.

**Zakładanie i panel platformy**

- Polecenie jest idempotentne po slugu: ponowne uruchomienie nie nadpisuje ustawień, ale uzupełnia brakujący pierwszy oddział. Seedery globalne (role, ustawienia, szablony) działają tylko przy pierwszym provisioningu bazy (`TenantProvisioningState`).
- Domyślne ustawienia, pierwszy oddział, rolę i przynależność właściciela zakłada `ProvisionTenantOrganization` (polecenie); formularz tworzenia w panelu platformy to zwykły zapis rekordu firmy.
- Do panelu `/platform` wchodzi tylko `super-admin`, pod głównym adresem i z kodem z telefonu (`app/docs/deployment/logowanie-do-platformy.md`); trasa pobrania eksportu pod `/platform` wpuszcza też posiadacza podpisanego linku, bez logowania. Panel nie rozpoznaje firmy, więc ustawienia czyta i zapisuje przez `getGlobal()` i `setGlobal()`.
