# Lokalizacje (oddziały) — dokumentacja funkcji

Wielooddziałowość: sprzęt stoi w konkretnych oddziałach, klient wybiera oddział jak sklep,
stan magazynowy zdejmuje się z tego oddziału i wraca do niego po zwrocie.

**Status:** 🟡 w toku.
**Faza 0 — zmergowana na `develop`** 2026-08-27 ([PR #227](https://github.com/patrykgielo/registro/pull/227)):
naprawa realnego oversellu w koszyku, usunięcie dwóch martwych kopii matematyki dostępności,
harness współbieżności.
**Faza 1 — zmergowana na `develop`** 2026-08-27 ([PR #228](https://github.com/patrykgielo/registro/pull/228)):
oddział jako encja — tabela, model, zasób w panelu, picker mapy, typ treści dla stron CMS.
Zweryfikowana w przeglądarce, nie tylko testami.
**Faza 2 — zmergowana na `develop`** 2026-08-28 ([PR #231](https://github.com/patrykgielo/registro/pull/231)): kotwica
`service_location_stocks`, backfill z `quantity_total`, `quantity_total` jako mirror, panel bez
regresji dla tenanta jednooddziałowego. Dostępność **nietknięta** — wchodzi w Fazie 4.
**Fazy 3-9 — nierozpoczęte, ale odblokowane.** Bramka postawiona 2026-08-28 (weryfikacja
testów pół-automatycznych panelu tenanta i frontu) została **zdjęta 2026-08-30**: oba testy
walkthrough przechodzą i są stałą częścią suite'u.
**Faza 3 — zmergowana na `develop`** 2026-09-08 (PR #257 kroki 3.1-3.3, PR #259 kroki 3.4-3.8):
egzemplarze (`service_units`), obserwator utrzymujący kotwicę, wydanie/zwrot konkretnej sztuki
z numerem na protokole. Wdrożona na UAT.
**Faza 4 etap A — zmergowana na `develop`** 2026-09-09 (PR #263): kroki 4.1 (`getAvailableQuantity(...,
?int $locationId = null)`, gałąź `null` bit w bit dzisiejsza), 4.2 (filtr lokalizacji w outer
WHERE na `order_items`), 4.3 (pojemność z kotwicy `service_location_stocks`, blokowana wewnątrz
już zdobytego locka na `services`) i 4.8 (`location_id` nullable + indeks na `rentals`/
`order_items`/`cart_items`, backfill otwartych rezerwacji do oddziału głównego). **Żadne z 9
wywołań `getAvailableQuantity()` jeszcze nie przekazuje `$locationId`** — to kroki 4.4-4.7,
świadomie poza zakresem tej dostawy, do zrobienia po review. Do tego czasu zachowanie jest
bit w bit identyczne jak przed etapem A (dowód: 26 testów charakteryzujących z kroku 0.2 bez
zmiany + harness współbieżności `tests/Concurrency` zielony bez nowego scenariusza per-oddział).

**Faza 4 etap B — zmergowana na `develop`** 2026-09-09 (PR #264): kroki 4.4 i 4.5. Osiem z dziewięciu
wywołań `getAvailableQuantity()` przekazuje `$locationId` — trzy ścieżki `CartService`
(`addItem`/`updateQuantity`/`convertToOrder`, wraz z agregacją popytu rodzeństwa Zasady 7
przepiętą z per-usługa na per-(usługa,oddział)), `CreateRental`/`EditRental` (nowe pole
`location_id` w `RentalResource::form()`, formularz nie miał go wcale) i „dziewiąte wywołanie"
`RentalExtensionService::checkAvailabilityForExtension()` — przelotka z trzema wywołującymi
(`requestExtension()`, `approve()`, `RentalExtensionController::checkAvailability()`), wszystkie
trzy teraz przekazują `$item->location_id`. Trzeci wywołujący (endpoint HTTP) był pominięty
w pierwszym przebiegu i doprawiony po code review — pełny opis w `kontrakt-dostepnosci.md`
Zasada 3. Harness `tests/Concurrency` ma dwa nowe scenariusze per-oddział.

**Faza 4 etap C — gałąź `feature/lokalizacje-faza4-kalendarz`** 2026-09-09, jeszcze nie
zmergowana: kroki 4.6 i 4.7, **Faza 4 zamknięta w całości**.
`getMonthlyAvailability(..., ?int $locationId = null)` mirroruje `getAvailableQuantity()`'s
gałąź `null`/dyscyplinę locków (nigdy nie blokuje). `availabilityForServices(Collection
$services, Carbon $start, Carbon $end): array` — 3 zapytania zbiorcze zawsze, niezależnie od
liczby usług; `location_id = NULL` na rezerwacji rozwiązane sumowaniem osobnej „grupy NULL"
per usługa i dołożeniem jej w PHP do każdego realnego oddziału (nie da się jednym
`GROUP BY`) — **nie wpięte jeszcze do żadnego widoku**, to zadanie Fazy 5.
`RentalBookingController` dostał opcjonalny, fail-closed query param `location_id`
(zwalidowany przeciwko `organization_id` ORAZ `is_active` oddziału) na obu endpointach naraz —
nie czeka na `LocationContext` (Faza 5.1), bo param jest bezstanowy.

**Faza 5 krok 5.1 — gałąź `feature/lokalizacje-faza5-kontekst`** 2026-09-09, jeszcze nie
zmergowana: `App\Support\LocationContext` (jedyne źródło prawdy dla `selectionRequired()` —
`false` dla 0 lub 1 aktywnej lokalizacji, `true` dla 2+, niezależnie od tego, czy coś jest
aktualnie wybrane) i middleware `App\Http\Middleware\ShareSelectedLocation`, dopisany do
globalnej grupy `web` w `bootstrap/app.php` zaraz po `CheckMaintenanceMode` (po `ResolveTenant`,
zgodnie z porządkiem Layer 7). Middleware czyści `session('selected_location_id')`, gdy nie
rozwiązuje się do aktywnej lokalizacji bieżącego tenanta (obcy tenant, usunięta, nieaktywna) —
nigdy nie rzuca. `LocationContext::selected()` jest samodzielnie bezpieczny nawet bez tego
middleware (rewalidacja przy każdym odczycie) — middleware istnieje wyłącznie po to, żeby surowa
wartość w sesji nie została „duchem" dla przyszłego kodu czytającego ją bezpośrednio. Tenant
zawsze pochodzi z `TenantFeature::currentTenant()` (request attribute), nigdy z sesji — sesja
niesie wyłącznie wybór lokalizacji.

Ustalenie o zasięgu ciasteczka sesji (istotne dla scenariusza „stale session po zmianie
subdomeny" z opisu zgłoszenia): `SESSION_DOMAIN` jest fałszywe w KAŻDYM środowisku tego projektu
(`.env.example`: literalne `null`, które `env()` zamienia na prawdziwe `null`;
`docker-compose.prod.yml`: pusty string `""`) — obie wartości są falsy, więc
`Symfony\Component\HttpFoundation\Cookie::__toString()` nigdy nie dokleja atrybutu `Domain=`.
Ciasteczko sesji jest więc **host-only** (RFC 6265) w każdym środowisku — przeglądarka NIE wyśle
ciasteczka z `tenant-a.{domena}` na `tenant-b.{domena}` ani na domenę główną. Realna „stara
sesja po zmianie subdomeny" przez carry-over ciasteczka jest więc dziś niemożliwa; middleware
i tak waliduje defensywnie (błędny tenant nie jest jedynym źródłem nieaktualnego wyboru —
usunięcie/dezaktywacja lokalizacji na TYM SAMYM hoście wystarczy).

Nic jeszcze nie czyta `LocationContext` poza middleware i testami — żaden widok nie został
dotknięty (przełącznik w headerze to krok 5.2).

Weryfikacja: `pint --test` 966 plików / 0 problemów (baseline 962 + 4 nowe pliki); pełny
`php artisan test` (SQLite) 1899 passed / 5 skipped / 0 failed (baseline 1878 + 21 nowych
testów, dokładna zgodność). MySQL 8.0 nie uruchamiany osobno dla tego kroku — brak nowych
migracji ani zapytań wrażliwych na silnik.

**Faza 5 krok 5.2 — gałąź `feature/lokalizacje-faza5-przelacznik`** 2026-09-09, jeszcze nie
zmergowana: przełącznik oddziału w `components/nav/header.blade.php` (desktop dropdown + lista
w mobilnym drawerze), czytający wyłącznie `LocationContext::selectionRequired()` — tenant
jednooddziałowy dostaje dziś identyczny header, bez śladu bloku w HTML. Nowa trasa `POST
/lokalizacja/wybierz` (`location.select`, publiczna, bez `auth`) →
`App\Http\Controllers\LocationSelectionController`, walidująca przynależność do bieżącego
tenanta i aktywność oddziału przed wywołaniem `LocationContext::set()`, więc hand-crafted
`location_id` dostaje zwykłą odmowę, nigdy 500. Powrót po wyborze przez ukryte pole
`redirect_to` (renderowane serwerowo z `url()->full()`, nigdy z `Referer`), zwalidowane
`IntendedDestination::isSameOrigin()` z `auth-redirects.md`.

**Odstępstwo od enumeracji API zgłoszenia:** `LocationContext::activeLocations()` zmieniona
z `private` na `public` — przełącznik potrzebuje rzeczywistych wierszy do wyrenderowania opcji,
a druga wersja tego zapytania w widoku byłaby dokładnie duplikacją, przed którą ostrzega
docblock klasy. Pełne uzasadnienie i trzy falsyfikowalne dowody: `plan-wdrozenia.md`, sekcja
kroku 5.2.

Poprawki z code review (2026-09-09, ten sam dzień): powrót po wyborze waliduje teraz origin
**i** ścieżkę (`IntendedDestination::isSafeUrl()`, upubliczniona — denylist `/admin`, `/platform`,
`/livewire`, `/api`, `/webhooks`, bo trasa jest publiczna i bez uwierzytelnienia); zbyt długi
`redirect_to` nie blokuje już samego wyboru oddziału (spada tylko na `route('home')`); obie listy
oddziałów mają `max-h-72 overflow-y-auto` (brak limitu oddziałów na tenanta). Pełne uzasadnienie
i dowody falsyfikowalności: `plan-wdrozenia.md`, sekcja kroku 5.2.

Weryfikacja: `pint --test` 969/969 (bez zmiany — `IntendedDestination.php` już istniał);
`php artisan test` (SQLite) 1913 passed / 5 skipped / 0 failed (1910 + 3 nowe testy);
`npm run build` wykonany.

**Faza 6 krok 6.5 — gałąź `feature/lokalizacje-faza6-adres-odbioru`** 2026-09-19, jeszcze nie
zmergowana: protokół wydania/zwrotu (PDF) i maile zamówienia pokazują adres oddziału odbioru
zamiast adresu firmy (ClickUp `86cbahqhb`). Jeden resolver —
`SettingsManager::pickupDetailsFor(Order $order)` — czyta snapshot zamówienia
(`pickup_location_name`/`pickup_location_address`, krok 6.3), nigdy żywy wiersz `Location`;
bez snapshotu zachowuje się bit w bit jak dziś (`contactDetailsFor()`). Tożsamość firmy
(nazwa, telefon, e-mail) na PDF-ach zostaje firmowa — nowy, osobno podpisany blok „Punkt
odbioru/zwrotu sprzętu" pojawia się TYLKO gdy snapshot istnieje, zwrot pokazuje ten sam
oddział co wydanie. Maile: zero zmian w treściach szablonów — `{{pickup_address}}`/
`{{pickup_phone}}` (jedyne dwa klucze, `ORDER_ACCEPTED_OFFLINE`/`ORDER_PAID`) rozwiązują się
przez ten sam resolver; dwie nowe zmienne (`pickup_location_name`/`_address`) zbudowane pod
przyszłą edycję treści, nieużywane dziś przez żaden szablon. **Telefon/e-mail przy adresie
oddziału zostają firmowe (ogólne), nie oddziałowe** — `Location` ma własne `phone`/`email`,
świadomie nieujawnione tutaj; decyzja właściciela produktu 2026-09-19, rozszerzenie
migawki o telefon/e-mail oddziału to osobne zgłoszenie (ClickUp `123k99cvcvw`). Pełny opis i falsyfikacja: `plan-wdrozenia.md`, sekcja kroku 6.5.

Weryfikacja: `pint --test` 993/993; `php artisan test` (SQLite) 2047 passed/5 skipped/0 failed
(2027 + 20 nowych testów); `npm run build` wykonany.

**Poprawki onboardingu/magazynu (ClickUp `123k99cvc53`/`123k99cvcc3`/`123k99cvc54`) — gałąź
`feature/lokalizacje-onboarding-stan`** 2026-09-19, jeszcze nie zmergowana: trzy błędy znalezione
przy czytaniu kodu rc37, wszystkie w torze „nowy tenant → produkt → dostępność", żaden nie
wymagał migracji (zmierzone na dev: 0/8 organizacji bez lokalizacji, 0/26 usług `item_rental` bez
wiersza stanu). (1) `registro:tenant-provision` nie zakładał żadnej `Location` —
`SeedOrganizationDefaults::ensurePrimaryLocation()` teraz zakłada „Siedziba główna" tak jak Faza 1's
jednorazowy backfill robił dla starszych tenantów. (2) `SeedEquipmentRental`/`onboarding:seed-
vertical` tworzyły usługi bez `service_location_stocks` — `SyncServiceLocationStock::forService()`
wołane teraz z obu miejsc; kolejność odwrotna (oddział zakładany PO katalogu) naprawiona w
`forLocation()` — genuine pierwszy oddział organizacji dziedziczy `quantity_total` zamiast zera.
(3) pierwszy `ServiceUnit` nadpisywał ręcznie wpisaną ilość magazynową wartością `COUNT()` —
`ServiceUnitObserver::materializePlaceholdersForFirstUnit()` dopełnia różnicę bezimiennymi
egzemplarzami; pole „Ilość w magazynie" i inline-edycja w „Stany magazynowe" wyłączają się per
(usługa, oddział) od pierwszego egzemplarza. Pełny opis: `model-danych.md`, `tryb-jednooddzialowy.md`.

**Code review tego samego dnia, dwa poprawione bloki:** (a) `ensurePrimaryLocation()` w
pierwszej wersji leczyła tylko NOWO tworzoną organizację (`$orgWasCreated`) — ponowne
uruchomienie komendy na już istniejącym, bezoddziałowym tenancie nigdy go nie leczyło; wołana
teraz bezwarunkowo, osobno od `SeedOrganizationDefaults::execute()` (który zostaje
`$orgWasCreated`-only — `updateOrCreate` na ustawieniach nadpisałby to, co admin już zmienił).
(b) `ServiceUnitObserver::materializePlaceholdersForFirstUnit()`'s `COUNT()` był bez blokady —
dwa niemal-równoczesne pierwsze egzemplarze tej samej pary (usługa, oddział) mogły OBA uznać się
za pierwsze i obie dopełnić kotwicę. Warunek wstępny zmierzony, nie założony: gołe
`ServiceUnit::create()` (domyślne zachowanie panelu — żaden panel nie włącza
`databaseTransactions()`; transakcje per strona z ADR-016 obejmują tylko zapis formularza
produktu, nie akcje `UnitsRelationManager`) autocommituje INSERT egzemplarza ZANIM obserwator w ogóle otworzy
własną transakcję, co czyni „dwa procesy jednocześnie nie widzą siebie nawzajem" matematycznie
nieosiągalnym dla dwóch OSOBNYCH takich wywołań — realny wyścig wymaga wywołującego z już
otwartą transakcją otaczającą (masowe tworzenie, przyszły panel z `databaseTransactions(true)`) —
dokładnie ta konwencja, którą klasa już deklaruje we własnym docblocku. Naprawione
`lockForUpdate()` na wierszu kotwicy PRZED sprawdzeniem liczby egzemplarzy, a samo liczenie też
jako blokujący odczyt (REPEATABLE READ nie odświeża zwykłego SELECT-a po samym czekaniu na inny
lock — Zasada 3 w `rental-availability.md`). **Wynik falsyfikacji zmierzony, nie przewidziany:**
cofnięcie blokady nie dało cichej inflacji — dało prawdziwy `SQLSTATE[40001]: 1213 Deadlock
found` na drugim `insertOrIgnore` (ten sam bezpieczny tryb awarii co „Realny deadlock InnoDB" w
`rental-availability.md`, inny mechanizm). Kolejność blokad tego obserwatora (kotwica →
`services`) zostaje ODWROTNA względem koszyka (`services` → kotwica) — ryzyko istniało już PRZED
tą poprawką, niepogorszone, nienaprawione w tym kroku (dotyka gorącej ścieżki checkoutu,
wymagałoby własnego harnessu współbieżności) — patrz `ServiceUnitObserver.php`'s docblock.
**Od 2027-01-01 (ClickUp 123k99d4uyw)** przeniesienie i usunięcie egzemplarza blokują `services` jako
pierwsze, jak koszyk; testy: `tests/Concurrency/ServiceUnitMoveRaceTest.php`.

Weryfikacja: `pint --test` 997/997; `php artisan test` (SQLite) 2067 passed/5 skipped/0 failed
(2051 + 16 nowych testów w domyślnym testsuite, dokładna zgodność —
`ServiceUnitFirstUnitRaceTest` żyje w `tests/Concurrency`, poza domyślnym testsuite);
`bash scripts/test-concurrency.sh` 7/7 (1 nowy scenariusz: dwa równoczesne pierwsze egzemplarze
tej samej pary, prawdziwy MySQL).

**Faza 5 kroki 5.3 i 5.4 — zmergowane na `develop`** 2026-09-09 (PR #269). Kafelki i strona
sprzętu pokazują dostępność **wybranego oddziału**, a nie stanu całej firmy.

Oba kroki weszły **razem, nie osobno** — zgłoszenie 5.4 wymaga tego wprost („inaczej strona
kłamie o dostępności"). Kafelek pokazujący liczbę oddziału obok strony pokazującej stan całej
firmy dawałby klientowi dwie różne liczby o tym samym sprzęcie w odstępie jednego kliknięcia.

Ożywiona została martwa zmienna `$quantityAvailable` w `service-card.blade.php` — liczona
i nigdzie nierenderowana od czasu powstania komponentu. **Oba** listingi zostały pokryte:
wypożyczalnia przez wspólny komponent, katalog usług przez własny markup inline. Zgłoszenie
ostrzegało przed tym wprost, bo zmiana w jednym miejscu wygląda na skończoną robotę.

> **Od fazy 5 oferty (2026-12):** oba listingi i siatka CMS używają `x-product-grid`. Liczba sztuk jest na kafelku,
> gdy klient ma wybór oddziału i jeden wybrał; „Obecnie niedostępne" zawsze przy zerze.

Odczyt kontraktu `availabilityForServices()` („brak klucza znaczy pojemność zero, nie brak
ograniczenia") jest scentralizowany w `RentalAvailabilityService::availableQuantityFor()` —
jedno miejsce zamiast trzech kopii w kontrolerach. Sfalsyfikowane niezależnie przez autora
i recenzenta: podmiana zera na sumę globalną czerwieni test.

Klient bez wybranego oddziału widzi sumę globalną, czyli dokładnie dzisiejsze zachowanie —
pokazanie liczby konkretnego oddziału sugerowałoby wybór, którego nie dokonał.

Brak N+1 pilnuje test **liczący zapytania**, nie sprawdzający wyniki: listing 3 pozycji i 20
pozycji daje tę samą liczbę zapytań. Autor opisał dwie pułapki pomiaru, na które sam wpadł
(porównywanie różnych tenantów, brak czyszczenia logu zapytań między pomiarami) — obie
zaadresowane w kodzie testu, nie tylko w komentarzu.

Kalendarz nie wymagał dodatkowego JavaScriptu: przełącznik oddziału powoduje pełne
przeładowanie strony, więc wystarczyło dołożyć identyfikator oddziału do dwóch wywołań AJAX.
Ustalone przez sprawdzenie kodu przełącznika, nie założone.

Zmiana zachowania zgłoszona jawnie: usługa bez prowadzonego stanu magazynowego wcześniej nie
pokazywała na stronie sprzętu **żadnej** plakietki, teraz pokazuje „Obecnie niedostępne".
Recenzent potwierdził, że `quantity_total = 0` u sprzętu zawsze znaczy realny brak magazynu,
więc to poprawna informacja, nie regresja.

**Dług wprowadzony tym krokiem:** plakietka dostępności ma kontrast 2,69:1 i 3,44:1 przy
wymaganych 4,5:1 (dwa niezależne pomiary). To **nowy** problem, nie odziedziczony — te warianty
komponentu nie były renderowane nigdzie przed tą zmianą. Świadomie nie naprawiony punktową
łatką, bo komponent jest kanoniczny; zgłoszenie `123k99cu9u0`.

Weryfikacja: `pint --test` 970/970; `php artisan test` 1922 passed / 5 skipped / 0 failed.
Sprawdzone w przeglądarce: kafelek dla oddziału bez stanu → „Obecnie niedostępne", dla oddziału
ze stanem → „Dostępne: 9 szt."; strona sprzętu ta sama liczba, kalendarz z 6 na dniach zajętych
przez istniejące zamówienie.

## Mapa dokumentów

| Dokument | Odpowiada na pytanie |
|---|---|
| [plan-wdrozenia.md](plan-wdrozenia.md) | Co robimy, w jakiej kolejności, jak weryfikujemy |
| [model-danych.md](model-danych.md) | Jakie tabele, jakie relacje i **dlaczego akurat takie** |
| [kontrakt-dostepnosci.md](kontrakt-dostepnosci.md) | Jak liczy się dostępność i czego **nie wolno** przy niej ruszać |
| [tryb-jednooddzialowy.md](tryb-jednooddzialowy.md) | Co widzi klient z jedną siedzibą (czyli dziś: każdy) |
| [zamykanie-oddzialu.md](zamykanie-oddzialu.md) | Jak zamyka się oddział, co się przenosi i czego pilnują blokady |

Dokumentacja biznesowa (ścieżki użytkownika) mieszka zgodnie z konwencją repo w `docs/business/`:
`customer-journey-locations.md` i `staff-journey-locations.md` (+ wersje `.en.md`).

## Status faz

| Faza | Zakres | ClickUp | Status |
|---|---|---|---|
| 0 | Higiena, dowód współbieżności + naprawa żywego oversellu | [`86cbahqbv`](https://app.clickup.com/t/86cbahqbv) | ✅ **ukończona** 2026-08-27 |
| 1 | Lokalizacja jako encja (adres, geo, zdjęcie, galeria, CMS) | [`86cbahqc9`](https://app.clickup.com/t/86cbahqc9) | ✅ **ukończona** (PR #228/#229/#230) |
| 2 | Stan magazynowy per oddział (kotwica) | [`86cbahqd9`](https://app.clickup.com/t/86cbahqd9) | ✅ **ukończona** (PR #231) |
| 3 | Egzemplarze (numery seryjne) | [`86cbahqdx`](https://app.clickup.com/t/86cbahqdx) | ✅ **ukończona** (PR #257/#259) |
| 4 | Rdzeń dostępności | [`86cbahqen`](https://app.clickup.com/t/86cbahqen) | 🟡 **ukończona (4.1-4.8), etap C niezmergowany** (PR #263/#264 zmergowane; etap C na `feature/lokalizacje-faza4-kalendarz`, code review w toku) |
| 5 | Front klienta (przełącznik, dostępność) | [`86cbahqfy`](https://app.clickup.com/t/86cbahqfy) | ✅ **ukończona** (PR #267, #268, #269, #270 — kroki 5.1-5.5 wszystkie na `develop`) |
| 6 | Koszyk i checkout | [`86cbahqgr`](https://app.clickup.com/t/86cbahqgr) | 🟡 kroki 6.1-6.4 zmergowane (etap A + #277), 6.5 na `feature/lokalizacje-faza6-adres-odbioru` |
| 7 | Przesunięcia między oddziałami | [`86cbahqhc`](https://app.clickup.com/t/86cbahqhc) | ⬜ nierozpoczęta |
| 8 | Uprawnienia pracowników | [`86cbahqj5`](https://app.clickup.com/t/86cbahqj5) | ⬜ nierozpoczęta |
| 9 | Statystyki per oddział | [`86cbahqk0`](https://app.clickup.com/t/86cbahqk0) | ⬜ nierozpoczęta |

Każde zadanie główne ma subtaski odpowiadające krokom z
[planu wdrożenia](plan-wdrozenia.md), z kryterium akceptacji i sposobem weryfikacji.

## Znaleziony przy okazji: żywy oversell

Podczas przeglądu ClickUp okazało się, że zgłoszenie
[`86cb93tfw`](https://app.clickup.com/t/86cb93tfw) („Zamówienie tego samego produktu mimo
dostępnej 1 sztuki") opisuje **błąd, który dzieje się dziś** — i nie jest to problem
współbieżności, tylko brak sumowania popytu w pętli walidacji `convertToOrder()`.

Przyczyna i naprawa: [`kontrakt-dostepnosci.md`](kontrakt-dostepnosci.md) → Zasada 7,
zadanie **0.4**.

## Skąd się wziął ten zakres

Audyt konkurencji (5 wypożyczalni sprzętu budowlanego, sierpień 2026) wskazał brak pojęcia
oddziału jako **jedyną** z 22 luk, która zmienia model danych. Pozostałe to warstwa treści
i marketingu.

Plan powstał z pomiaru kodu (7 równoległych sond), trzech niezależnych wariantów projektowych
i trzech sędziów oceniających je w soczewkach poprawności, produktu i wdrażalności — nie
z założeń. Każdy fakt w dokumentach ma dowód `plik:linia`.

## Znane ograniczenia (stan 2026-12-29)

| Ograniczenie | Skutek | Zgłoszenie |
|---|---|---|
| Brak trasy pojedynczego oddziału | Oddział istnieje wyłącznie jako karta w siatce; `slug` jest w schemacie, ale nic go nie konsumuje | — |

Nowego oddziału nie ma na stronie? Sprawdź najpierw blok „Oddziały”: przy „Wybrane ręcznie” (także każdy blok zapisany przed 6D)
trzeba go dopisać do listy, przy „Wszystkie aktywne” pojawia się sam.
