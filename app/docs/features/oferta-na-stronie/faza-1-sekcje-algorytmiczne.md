# Oferta na stronie — Faza 1: sekcje algorytmiczne

Status: projekt (nie wdrożone). Stan kodu: worktree `app-offer` na `origin/develop` (1554ca4), Laravel 12.73, Filament 4.17.0.
Ścieżki względne do korzenia repo. Zależność: Faza 0, punkt 0.2 (`SafeLinkTarget` używany w polu „Zobacz wszystkie") i 0.1 (`x-cms.columns-grid`) — bez nich Faza 1 nie startuje; 0.5 (przemianowanie `is_popular` na „Polecane") musi być wdrożone przed 1.4.

## Cel biznesowy

Właściciel sklepu ma budować strony z listami produktów **bez ręcznego wybierania pozycji**: „Nowości z ostatnich 30 dni", „W promocji", „Polecane", „Elektronarzędzia do 100 zł/dzień", „Najczęściej wynajmowane". Lista aktualizuje się sama, gdy dodaje produkt, kończy promocję albo zbiera zamówienia — strona główna przestaje być zamrożona w dniu seedowania. Panel ma przy tym **mówić, czego brakuje w danych** („żaden produkt nie został dodany w ostatnich 30 dniach, najnowszy: 07.11.2026"), bo pusta sekcja jest niewidoczna na stronie, a admin nie wie dlaczego. Wartość dla sprzedaży: to fundament pod późniejsze silniki rekomendacji (Faza po 4) i pod promocje z cenami (osobna faza z Omnibus) — filtr „w promocji" powstaje tu, mechanika rabatu nie.

Kolejność: 1.1 → 1.2 → 1.3 → 1.4 → 1.5 → 1.6 → 1.7 → 1.8 → 1.9. Gałąź `feature/oferta-faza-1`. Jedyna migracja schematu: tabela `promotion_service`.

## Zakres

### 1.1 Model danych: produkty objęte promocją

**Problem.** „W promocji" nie ma modelu danych: tabela `promotions` (`title, slug, body, content, valid_from, valid_until, active`, `app/Models/Promotion.php`) jest stroną CMS bez żadnego powiązania z produktem i bez pól rabatu. Zakres pozostaje „oznaczenie", nie „cena": **żadnej mechaniki ceny/rabatu** (Faza z Omnibus).

**Decyzja.** Tabela pośrednia `promotion_service`:
- `promotion_id` FK → `promotions` `cascadeOnDelete`, `service_id` FK → `services` `cascadeOnDelete`, klucz główny `(promotion_id, service_id)`, indeks `service_id`, bez timestampów, bez `organization_id` (tenant wynika z `promotions.organization_id`; ochrona patrz niżej).
- `cascadeOnDelete` po stronie `service_id` jest świadome: `restrictOnDelete` zablokowałoby usunięcie produktu objętego promocją (ten sam błąd miał `service_location_stocks`, naprawiony w Fazie 2 lokalizacji), a powiązanie nie jest danymi księgowymi. Zamówienia dalej chronią produkt przez `order_items.service_id restrictOnDelete`.
- `Promotion::services(): BelongsToMany`, `Service::promotions(): BelongsToMany` (`belongsToMany(…, 'promotion_service')`).
- `Promotion` dostaje `HasFactory` + **nowa `database/factories/PromotionFactory.php`** (jej dziś nie ma) ze stanami `active()`, `inactive()`, `expired()`, `upcoming()`, `forServices(Service ...)`.
- Migracja z `down()` (`dropIfExists`); nazwa i `down()` zgodne z `MigrationRollbackTest`; wszystkie FK z jawnymi nazwami indeksów (`migrations.md`). Brak backfillu — tabela startuje pusta.
- Kategorie jako zakres promocji (`promotion_rental_category`: „-20% na wszystkie wiertarki", automatycznie obejmuje nowe produkty) — **nie w tej fazie**; filtr jest `EXISTS`-podzapytaniem, więc rozszerzenie później nie zmienia kontraktu bloku.

**Izolacja tenantów.** Pivot nie może łączyć produktów innego tenanta z promocją. Trzy warstwy: (1) formularz (1.2) waliduje identyfikatory zapytaniem przez model `Service` ze scope'em tenanta; (2) filtr zapytania (1.3) wymaga `promotions.organization_id = :org` ORAZ `services.organization_id = :org`; (3) test integralności: promocja tenanta A z identyfikatorem produktu B (wstawionym surowym SQL) nie zmienia wyniku żadnego bloku tenanta B ani A.

**Pliki.** nowe: `database/migrations/2026_12_xx_create_promotion_service_table.php`, `database/factories/PromotionFactory.php`; zmieniane: `app/Models/Promotion.php`, `app/Models/Service.php`.

**Testy.** `tests/Unit/Models/PromotionServiceRelationTest.php`: relacja w obie strony; kasowanie produktu i promocji kasuje wiersze pivotu, ale nie drugą stronę; `$promotion->services` nie zwraca produktu innego tenanta wstawionego surowym `DB::table()` (global scope `BelongsToOrganization` w teście jednostkowym działa — `runningUnitTests()`); stany fabryki (`expired` ma `valid_until` w przeszłości itd.). `MigrationRollbackTest` i test migracji na MySQL (bramka `deploy-production.yml`) zielone.

**Kryteria akceptacji.** `php artisan migrate` i `migrate:rollback --step=1` przechodzą na SQLite i MySQL 8.0; brak zmian w istniejących danych.

**Ryzyka.** Bezpieczeństwo przy konsoli/kolejce: `BelongsToOrganization` nie filtruje poza HTTP i testami (`app/Traits/BelongsToOrganization.php`: `runningInConsole() && ! runningUnitTests()` → brak scope'u) — dlatego każde zapytanie w 1.3/1.4 niesie jawne `organization_id`, jak `SitemapBuilder` i `LocationContext`.

### 1.2 Panel: „Produkty objęte promocją"

**Decyzja.** W `app/Filament/Resources/Promotions/PromotionResource.php` nowa sekcja po „Podstawowe informacje": „Produkty objęte promocją" — `Select::make('services')->relationship('services', 'name')->multiple()->searchable()->preload()`, widoczna tylko gdy tenant ma moduł `services` (`TenantFeature::currentTenant()?->hasModule('services')`; moduły to kontrakt `BaseResource::$module`/`Organization::hasModule`). Opcje = **wszystkie produkty tenanta** (także nieaktywne, z sufiksem `ContentGridResolver::NOT_VISIBLE_SUFFIX`), nie tylko widoczne — wniosek z `filament-resources.md` („Zapisana wartość spoza opcji Selecta blokuje zapis CAŁEGO rekordu"): produkt dezaktywowany po przypisaniu nie może zablokować edycji promocji. Helper: „Promocja pojawi się w sekcjach „Tylko w promocji" tylko dla tych produktów. Cen nie zmieniamy."
- Walidacja własna: `->rules([fn () => function ($attr, $value, $fail) { zliczenie przez Service::whereIn('id', $value) (scope tenanta) ≠ count($value) → $fail('Wybrano produkt spoza Twojego katalogu.') }])` — nie polegać wyłącznie na regule `in` relacji (nie zakładać, że `relationship()` na `BelongsToMany` zawsze odrzuca cudze id; udowodnić testem).
- Lista promocji: kolumna „Produkty" (`counts('services')`, badge, `0` → szary „brak") — pierwszy sygnał danych dla admina, zanim wejdzie w blok.
- Strony zapisu promocji (`CreatePromotion`, `EditPromotion`, `ManagePromotions`) nie wymagają zmian; relację `BelongsToMany` zapisuje Filament — nie nadpisywać `handleRecordUpdate`.
- Pułapka z `filament-resources.md`: zapis bez zmian nie może skasować pivotu — test.

**Pliki.** `PromotionResource.php`.

**Testy.** `tests/Feature/Filament/PromotionServicesRelationTest.php`: przypisanie własnych produktów zapisuje pivot; **cudze id → błąd formularza i pivot nietknięty** (to test, który ma być sfalsyfikowany: usunąć własną regułę i sprawdzić, czy sama relacja przepuszcza — wtedy reguła jest konieczna); zapis edycji bez ruszania pola zachowuje pivot; produkt nieaktywny przypisany wcześniej nie blokuje zapisu; tenant bez modułu `services` nie widzi sekcji; kolumna „Produkty" liczy poprawnie.

**Kryteria akceptacji.** Admin przypisuje 3 produkty do aktywnej promocji; filtr z 1.3 je widzi; edycja promocji po dezaktywacji jednego produktu zapisuje się.

### 1.3 Kryteria i zapytanie: `ServiceGridCriteria` + `ServiceGridQuery`

**Decyzja o istniejącym `Service::scopeFilterBy`** (`app/Models/Service.php:252-268`, `ServiceQueryParams`, `ServiceScopeFilterByTest`): **nie rozszerzamy, nie używamy.** Powody: bazuje na `active()`, nie `visibleOnSite()` (pokazałby nieopublikowane usługi terminowe, które trasa publiczna zwraca jako 404 — złamanie niezmiennika z `app/docs/features/content-grid-visibility.md`); kategoria po slugu zamiast po identyfikatorach; sortowanie ceny po `price_per_day, price` błędnie miesza typy (usługi terminowe mają `price_per_day = NULL`, wchodzą na początek rosnąco) i ignoruje `price_from`; nie ma żadnego wywołania w kodzie. Zostaje nietknięty (jego testy go przypinają); oznaczyć `@deprecated` z odsyłaczem i usunąć w osobnym sprzątaniu.

**Kryteria (bloki typu `services`, tryb `query`):**

| Klucz | Znaczenie | Filtr SQL |
|---|---|---|
| `category_ids` | kategorie (multi, `RentalCategory`; jedna na produkt, płaskie, bez hierarchii) | `services.rental_category_id IN (…)` |
| `price_min`, `price_max` | cena efektywna, zł | patrz niżej |
| `only_new`, `new_days` (1–365, domyślnie 30) | tylko nowe | `COALESCE(published_at, created_at)` ∈ `[now − N dni, now]` |
| `only_promo` | tylko w promocji | `EXISTS` aktywna+ważna promocja tego tenanta z tym produktem |
| `only_featured` | tylko polecane | `is_popular = 1` (po 0.5 — „Polecane") |
| `only_in_stock` | tylko na stanie | `(service_type = 'time_slot' OR quantity_total > 0)` |
| `sort` | `manual` (domyślnie), `newest`, `price_asc`, `price_desc`, `popular` | patrz 1.4 |
| `limit` | 1–24, domyślnie 6 | `LIMIT` |
| `see_all_url`, `see_all_label` | opcjonalny link pod siatką | patrz 1.5 |

**Cena efektywna** (jedna stała, jeden test): `NULLIF(CASE WHEN services.service_type = 'item_rental' THEN services.price_per_day ELSE COALESCE(NULLIF(services.price_from, 0), NULLIF(services.price, 0)) END, 0)`. Zero = „brak ceny" (decyzja właściciela 2026-11-22). Gdy ustawiona jakakolwiek granica ceny: wykluczeni `price_on_request = 1` i produkty o cenie `NULL`; sort po cenie: produkty bez ceny i „na zapytanie" na końcu, między sobą po `sort_order, id` (ich cena nie bierze udziału w sortowaniu), pozostałe po `expr ASC|DESC, services.id` — jawny tie-breaker (MySQL i SQLite różnie porządkują remisy; `tests.md`, „Asercje, które psuje MySQL"). `price` rentala jest lustrem `price_per_day` (`SyncsRentalPriceWithDailyRate`), ale wyrażenie czyta `price_per_day` wprost — nie zakładamy, że backfill dotarł wszędzie.

**„Nowe"**: `created_at` dla wypożyczeń jest zarazem `published_at` (formularz domyślnie ustawia `now()`, import `now()`), dla usług terminowych `published_at` to moment publikacji (szkic stworzony miesiąc temu a opublikowany wczoraj jest nowy). `COALESCE(published_at, created_at)` obejmuje oba; górna granica `≤ now` odrzuca zaplanowane. Ręczna zmiana „Data publikacji" przesuwa produkt w „nowościach" — udokumentować w opisie pola.

**„Na stanie"**: tania, zapytaniowa wersja (`quantity_total > 0`, lustro sumy aktywnych stanów lokalizacyjnych); NIE sprawdza rezerwacji na daty. Decyzja: wersja SQL w tej fazie, etykieta „Tylko produkty z ilością na stanie" z dopiskiem „nie uwzględnia rezerwacji na wybrane daty"; filtr po rzeczywistej dostępności (`RentalAvailabilityService`, zależny od wybranego oddziału w sesji) wymagałby nadpróbkowania po `LIMIT` i uniemożliwiałby jakikolwiek cache — poza zakresem (patrz niżej). Zamiast tego 1.5 podaje kafelkom bieżącą dostępność (plakietka stanu).

**Architektura.**
- `App\Support\ContentGrid\ServiceGridCriteria` (`readonly`, `fromBlockData(array): self` — wejście jest niezaufane na stronie publicznej: tablica `query` może być uszkodzona, nie tablica, z obcymi typami → normalizacja do domyślnych, nigdy 500; `ids` rzutowane na int, max 50; granice ceny: nieujemne, `min > max` → obie ignorowane + znacznik w diagnostyce; `limit` zaciśnięty do `MAX_QUERY_ITEMS = 24`; nieznany `sort` → `manual`).
- `App\Support\ContentGrid\ServiceGridQuery`: `builder(ServiceGridCriteria, Organization): Builder` (baza **zawsze** `Service::visibleOnSite()` + `where('services.organization_id', $org->id)`), `resolve(...): Collection`. Kroki filtra jako prywatne metody — tego samego użyje diagnostyka (1.7) do zliczania „krok po kroku", więc nie zszywane w jedną nieczytelną funkcję.
- Brak rozwiązanego tenanta → pusta kolekcja (fail-closed).
- `Service` dostaje czytelne scope'y tylko tam, gdzie mają sens poza siatką: `scopeFeatured`, `scopeOnPromotion` (przez `whereHas('promotions', fn ($q) => $q->activeAndValid()->where('promotions.organization_id', …))`). Reszta zostaje w `ServiceGridQuery`.

**Testy.** `tests/Unit/Support/ContentGrid/ServiceGridCriteriaTest.php` (normalizacja: śmieci, min>max, granice limitu, brak klucza → domyślne); `tests/Feature/Cms/ServiceGridQueryTest.php` — każde kryterium osobno i kombinacje, z danymi mieszanymi (usługa terminowa + wypożyczenie): kategoria; cena (granice włącznie; `price_on_request` i cena 0 wykluczone przy ustawionej granicy, ale obecne bez granicy); nowe (granica 30 dni: produkt sprzed 29 d wchodzi, sprzed 31 d nie; zaplanowany na przyszłość nie); polecane; na stanie (`quantity_total = 0` wykluczony, usługa terminowa nigdy wykluczona); promocja (patrz niżej); sort (każdy, z `NULL`-ami i remisami); **widoczność**: nieaktywne, nieopublikowane usługi terminowe, produkty innego tenanta nigdy w wyniku; limit i cap. Test integralności tenantów dla pivotu (1.1). Wszystkie na SQLite w CI; dodatkowo uruchomienie na MySQL 8.0 w bramce (wyrażenie `CASE`/`NULLIF`, `ORDER BY expr IS NULL`).

### 1.4 Sortowanie „najczęściej zamawiane" z prawdziwych zamówień

**Problem.** Liczniki `booking_count_*` nigdy nie są zapisywane (`BookingStatsService::incrementBookingCount` bez wywołań) — nie nadają się. Źródłem prawdy są zamówienia.

**Decyzja.** Popularność = liczba **różnych zamówień** (nie sztuk — jeden klient biorący 10 sztuk to nie 10-krotny popyt), z ostatnich 90 dni (`orders.created_at`), w statusach „realnych": `paid`, `confirmed`, `in_progress`, `completed` (`OrderStatusStateMachine::transitions()`: `pending_payment` = niezapłacone/niezwiązane, w tym rozliczenie przy odbiorze do czasu zaksięgowania; `cancelled`, `refunded` odpadają). Rezerwacje usług terminowych (`appointments`, statusy `confirmed`, `completed`, `created_at` w oknie) liczone tak samo — usługa terminowa nie ma zamówień, więc inaczej sort „popularne" byłby dla tych tenantów zawsze pusty.
- Implementacja: dwa `LEFT JOIN` na podzapytania zagregowane (`GROUP BY service_id`), każde z jawnym `orders.organization_id = :org` / `appointments.organization_id = :org` (podzapytanie surowe omija scope modelu); `ORDER BY COALESCE(o.cnt,0) + COALESCE(a.cnt,0) DESC, services.sort_order, services.id`. Brak danych w oknie = wszystkie zera = kolejność ręczna (naturalny fallback bez gałęzi kodu).
- Liczba ani plakietka nigdzie na stronie nie jest wyświetlana (zgodnie z zakazem „zmierzone albo wcale" — pokazujemy porządek, nie liczby).
- Brak cache'u w v1: koszt to jedno zapytanie agregujące po indeksach `orders(organization_id, status)` i `order_items(service_id)` (oba istnieją). Cache samej mapy popularności (10 min, klucz po `org`) byłby bezpieczny dla niezmiennika widoczności (wpływa tylko na kolejność), ale dochodzi invalidacja i nieszczelność testów — dodać dopiero po pomiarze.
- `ORDER BY` po agregacie z `ONLY_FULL_GROUP_BY` (MySQL): agregacja jest w podzapytaniu, nie w zapytaniu głównym.

**Testy.** `tests/Feature/Cms/ServiceGridPopularitySortTest.php`: produkt z 3 zamówieniami przed produktem z 1; zamówienie anulowane/zwrócone/`pending_payment` nie liczy się; zamówienie sprzed 91 dni nie liczy się; zamówienie innego tenanta na produkt o tym samym id nie wpływa na kolejność; jedno zamówienie z 10 sztukami = 1; zero zamówień → kolejność ręczna; usługa terminowa z potwierdzonymi wizytami wyprzedza taką bez; deterministyczność remisów (dwa uruchomienia = ta sama kolejność).

### 1.5 Integracja z blokiem `content_grid` na stronie publicznej

**Stan.** `ContentGridResolver` (`app/Support/ContentGridResolver.php`): rejestr `:25`, `visibleQuery` `:65`, `resolveItems` `:184` (po identyfikatorach, `MAX_ITEMS = 100`, bez cache'u); widok `content-grid.blade.php:36` woła resolver, `:75` nie renderuje nic przy pustym wyniku, `:97` renderuje `<x-ios.service-card>` **bez** `availableQuantity` (plakietka stanu na kafelku z siatki nigdy się nie pokazuje — w katalogu i na liście tak).

**Decyzja.**
- Nowy punkt wejścia `ContentGridResolver::resolve(mixed $type, mixed $blockData): Collection`: dla `services` + `data['mode'] === 'query'` → `ServiceGridQuery::resolve(ServiceGridCriteria::fromBlockData($blockData['query'] ?? []), TenantFeature::currentTenant())`; w każdym innym przypadku → dotychczasowe `resolveItems($type, $blockData['content_items'] ?? [])`. **Brak klucza `mode` = tryb ręczny** — tak zachowują się wszystkie istniejące bloki; widok zmienia jedną linię (`:36`).
- Dostępność na kafelkach: nowa klasa `App\Support\Rental\TileAvailability::for(Collection $services): array` — jedno wywołanie `RentalAvailabilityService::availabilityForServices()` + `availableQuantityFor()` z `LocationContext::selectedId()` (ta sama logika, którą dziś duplikują `RentalController::locationAvailabilityFor` i `ServiceController::locationAvailabilityFor`; zwiększa się o trzecią kopię → wydzielić klasę i użyć jej w siatce; zamiana w dwóch kontrolerach to osobny, bezpieczny refaktor — nie w tej fazie, żeby nie dotykać krytycznej ścieżki oversell). Wywołanie robi komponent Blade siatki, nie kafelek (kafelek renderuje się raz na kartę — zakaz zapytań per karta, komentarz w `service-card.blade.php:11-19`). Stała liczba zapytań niezależnie od liczby kart (test).
- „Zobacz wszystkie": `see_all_url` walidowany `SafeLinkTarget` (0.2), `see_all_label` (domyślnie `__('storefront.cms.see_all')`, nowy klucz pl+en); render pod siatką tylko gdy `url` niepusty, przez `LinkTarget::href()`. Automatyczne wyprowadzanie linku z kategorii/filtra — Faza 2 (autosuggest).
- Pusty wynik → blok nie renderuje się w ogóle (istniejące zachowanie `:75`); to dobra decyzja dla odwiedzającego, ale ukrywa problem przed adminem — stąd 1.7.
- **Cache: brak** (świadomie). Wynik zależy od widoczności produktów (niezmiennik: dezaktywowany produkt nie może się wyrenderować, `content-grid-visibility.md`) i, dla kafelków, od oddziału w sesji. Koszt na blok w trybie query: 1 zapytanie główne + do 2 agregatów popularności + 3 zapytania zbiorcze dostępności; 3 takie bloki na stronie głównej ≈ 15 zapytań — akceptowalne; zmierzyć na tenancie `firma` i dopiero wtedy rozważać krótki cache (klucz: org + hash kryteriów, TTL ≤ 60 s) tylko dla identyfikatorów.
- Odznaki „Nowość" / „Promocja" na kafelku: **nie w tej fazie.** Kafelek `ios/service-card` ma być przeprojektowany (uwagi właściciela: nieczytelny, za dużo danych), więc inwestycja w jego obecny układ byłaby wyrzucona. Minimalny dotyk: zapytanie `query` może doselectować flagi `is_new`, `on_promotion` jako atrybuty modelu (zero dodatkowych zapytań) — dodać dopiero przy przeprojektowaniu kafelka. Sekcja nowości ma nagłówek „Nowości", co spełnia potrzebę biznesową.

**Pliki.** `app/Support/ContentGridResolver.php`, `resources/views/components/content-blocks/content-grid.blade.php`, nowe `app/Support/Rental/TileAvailability.php`, `lang/{pl,en}/storefront.php`.

**Testy.** Rozszerzenie `tests/Feature/Cms/ContentGridVisibilityTest.php` (regresja: dotychczasowe testy zielone bez zmian) + nowy `tests/Feature/Cms/ContentGridQueryModeTest.php`: blok `mode=query` renderuje dokładnie produkty z kryteriów; blok bez `mode` działa jak dziś (`content_items`); `mode=query` z uszkodzonym `query` (string, `null`, tablica liczb) → brak 500, blok pusty; dezaktywowany produkt znika, wraca po aktywacji; produkt innego tenanta nigdy; `mode=query` dla typu `posts` ignorowany (zostaje ręczny); liczba zapytań renderu niezależna od liczby kart (`10` vs `24` produktów, ta sama liczba); kafelek rentala pokazuje plakietkę stanu zgodną z wybranym oddziałem (`RentalCatalogueLocationAvailabilityTest` jako wzorzec); link „Zobacz wszystkie" z `javascript:` renderuje `#`/nie renderuje się.

### 1.6 Edytor bloku: tryb ręczny / algorytmiczny

**Stan.** `BuilderBlocks.php:516-588`: `content_type` (Select `live`, czyści `content_items` po zmianie), `content_items` (multi-select, `required()` `:532-537`), `service_card_variant` (`visible` dla `['services','rental_items']` — `rental_items` martwe, `test_rental_items_not_a_content_type`), `columns`, `heading`, `subheading`.

**Decyzja.**
- Nowy `Select::make('mode')` („Sposób wyboru": „Ręcznie — wybieram produkty" / „Automatycznie — według kryteriów"), `visible` tylko dla `content_type = services`, `live()`. **Obowiązkowo `afterStateHydrated`: brak klucza → `'manual'`**: istniejące bloki nie mają `mode`, a `required()` bez tego uczyniłoby każdą istniejącą stronę niezapisywalną (ta sama klasa błędu co `ContentGridHiddenItemSaveTest`). Nie polegać na `->default()` przy hydratacji istniejących danych (blok zapisany bez klucza); test to pinuje.
- `content_items`: `visible` i `required` tylko gdy tryb ręczny (`fn ($get) => ($get('mode') ?? 'manual') === 'manual'`). Przełączenie na „Automatycznie" nie czyści `content_items` w stanie formularza (żeby powrót nie gubił wyboru w trakcie sesji); ukryte pole nie dehydratuje się przy zapisie — zapis w trybie `query` nie niesie `content_items` (Filament pomija pola ukryte, „NIE zeruje" wcześniejszego stanu bazy, ale tu Builder zapisuje cały obiekt bloku od nowa, więc klucz znika). Zmiana `content_type` czyści `content_items` i ustawia `mode = 'manual'`.
- Grupa kryteriów `Group::make()->statePath('query')` (w JSON: `{"mode":"query","query":{…}}`, czytelne i bez kolizji z kluczami trybu ręcznego), widoczna w trybie `query`:
  - „Kategorie" — `Select::multiple()` z opcji `RentalCategory` tenanta, **wszystkich** (także nieaktywnych, z dopiskiem „(nieaktywna)"), widoczna tylko gdy tenant `supportsRentals()` (kategoria istnieje tylko dla wypożyczeń: `ServiceResource.php:394-398` w sekcji `isRentalType`). `afterStateHydrated` usuwa z zapisanej wartości identyfikatory nieistniejących kategorii (FK `nullOnDelete` zeruje produktom kategorię, ale zapisane w bloku id zostaje; bez przycięcia stara wartość spoza opcji zablokuje zapis całej strony — ta sama pułapka, co w `filament-resources.md`). Przycięcie jest widoczne w diagnostyce („Usunięto kategorię, której już nie ma").
  - „Cena od / do (zł)" — `TextInput` numeryczne `minValue(0)`, reguła `price_min ≤ price_max`, `live(onBlur: true)`.
  - Przełączniki: „Tylko nowe" (+ „z ostatnich … dni", domyślnie 30), „Tylko w promocji", „Tylko polecane", „Tylko na stanie".
  - „Kolejność": `Select` (Ręczna kolejność produktów / Najnowsze / Cena rosnąco / Cena malejąco / Najczęściej zamawiane — z podpisem „ostatnie 90 dni").
  - „Liczba produktów" (1–24, domyślnie 6), „Link „Zobacz wszystkie"" (`SafeLinkTarget`) i etykieta.
- Czyszczenie: usunąć martwe `rental_items` z `service_card_variant->visible()` (`:549`).
- Wydajność edytora: pola `live()` w Builderze przerysowują blok; tekstowe/liczbowe `live(onBlur: true)`, selecty/przełączniki `live()`. Sprawdzić odczuwalną wolność na stronie głównej z 6 blokami (wniosek z `ServiceResource`: `partiallyRenderAfterActionsCalled(false)` — rozważyć na Builderze strony).
- UI-polish (układ grupy, ikony, ostrzeżenia kolorem) → `frontend-ui-architect` po schemacie.

**Testy.** `tests/Feature/Filament/ContentGridModeEditorTest.php` (Livewire `EditPage`): **stary blok bez `mode` zapisuje się bez błędów i pozostaje ręczny** (regresja); przełączenie na `query` bez `content_items` zapisuje się; przełączenie z powrotem na ręczny wymaga `content_items`; zapis w trybie `query` produkuje JSON `{"mode":"query","query":{…}}` bez `content_items`; kategoria usunięta po zapisaniu bloku nie blokuje zapisu strony; `price_min > price_max` → błąd na polu; `limit` 0 i 25 → błąd; tenant `time_slot` nie widzi pola kategorii; `ContentGridHiddenItemSaveTest` zielony bez zmian.

### 1.7 Sygnały danych w edytorze (wymaganie właściciela)

**Cel.** Pod kryteriami admin widzi na żywo: **„Pasuje N produktów"** (liczba po wszystkich filtrach, ile z nich się pokaże przy limicie) i **konkretne wskazówki, czego brakuje w danych**, z wartościami z jego katalogu.

**Decyzja.**
- `App\Support\ContentGrid\ContentGridDiagnostics::for(ServiceGridCriteria, Organization): GridDiagnosis` — `matching`, `shown`, `funnel` (kroki z liczbami) i `hints` (`level`: `info|warning|danger`, `message`). Używa metod kroków z `ServiceGridQuery` (1.3), więc liczby nie mogą się rozjechać z renderem; pojedyncze zapytanie `COUNT` per krok (≤ 8 przy pełnym zestawie kryteriów), tylko w panelu, memoizowane per żądanie po hashu kryteriów (Filament woła closure kilkakrotnie na żądanie).
- Render: `Html::make(fn (Get $get) => view('filament.content-grid.diagnosis', …))` pod polami (widok w `resources/views/filament/**` — panel po polsku, `localisation.md`). Wszystkie liczby i daty formatowane po polsku (`d.m.Y`).
- Hierarchia: nagłówek „Pasuje 12 produktów — na stronie pokażemy 6" (`danger` „Ten blok nie wyświetli się na stronie: żaden produkt nie spełnia kryteriów", gdy 0); lejek „Widoczne w sklepie 50 → w wybranych kategoriach 12 → nowe 0" (pierwszy krok, który zeruje wynik, wyróżniony); wskazówki poniżej.

**Katalog wskazówek** (komunikat → warunek → dane do podstawienia):
1. Brak widocznych produktów → „W sklepie nie ma jeszcze widocznych produktów — dodaj je w Produkty i opublikuj."
2. Nieaktywne/robocze pasujące do kryteriów (to samo zapytanie na bazie bez `visibleOnSite()`, różnica liczb) → „N produktów pasuje do kryteriów, ale jest nieaktywnych albo w wersji roboczej — nie pokażą się."
3. „Tylko nowe": brak produktów w oknie → „Żaden produkt nie został dodany w ostatnich 30 dniach (najnowszy: 07.11.2026)." — data z `MAX(COALESCE(published_at, created_at))`. Gdy **wszystkie** widoczne produkty są w oknie → „Wszystkie produkty (50) dodano w ciągu ostatnich 30 dni (np. po imporcie katalogu) — filtr „nowe" niczego nie zawęża."
4. „Tylko w promocji": rozróżnić trzy przypadki — brak promocji w ogóle („Nie masz jeszcze promocji — utwórz ją w Promocje."), są, ale żadna nie jest teraz aktywna i ważna („Masz 2 promocje, ale żadna nie jest teraz aktywna; najbliższa zaczyna się 05.01.2027."), aktywne bez produktów („Brak aktywnych promocji z przypisanymi produktami — przypisz produkty w Promocje → Produkty objęte promocją.").
5. „Tylko polecane": żaden produkt nie ma znacznika → „Żaden produkt nie jest oznaczony jako Polecany — zaznacz go w Produkt → SEO i konwersja → Wyróżnienie na liście." (nazwa zakładki/sekcji zgodna z 0.5).
6. Sort „najczęściej zamawiane": brak zamówień w 90 dniach → „Brak zamówień z ostatnich 90 dni — sortowanie „najczęściej zamawiane" użyje kolejności ręcznej."; częściowo: „Zamówienia obejmują tylko 3 z 12 pasujących produktów; reszta w kolejności ręcznej."; tenant z rezerwacjami terminowymi: źródło „rezerwacje" zamiast „zamówienia".
7. Kategorie: wybrana kategoria bez aktywnych produktów → „Kategoria „Wiertarki" nie ma aktywnych produktów."; nieaktywna kategoria → „Kategoria „X" jest nieaktywna — jej strona jest ukryta, produkty nadal się pokażą w tym bloku."; usunięta → patrz 1.6.
8. Cena: „N produktów „cena na zapytanie" lub bez ceny pominięto przez filtr ceny."; zakres rozłączny z katalogiem → „Najtańszy produkt kosztuje 12 zł, najdroższy 480 zł — Twój zakres nie obejmuje żadnego."; `min > max` → ostrzeżenie (a w zapisie błąd).
9. „Tylko na stanie": „N produktów ma stan 0 — pominięte (filtr nie uwzględnia rezerwacji na daty)."; dla tenanta bez wypożyczeń: „Filtr dotyczy tylko produktów do wypożyczenia."
10. Limit: „Pasuje 37 produktów, na stronie pokażemy 6 — dodaj link „Zobacz wszystkie"." (info, gdy `matching > limit` i `see_all_url` pusty).
11. Tenant bez wypożyczeń + kategorie → pole kategorii ukryte (nie wskazówka).

Dla lokalnego tenanta (50 produktów utworzonych 07.11.2026, 9 kategorii, 0 promocji, 0 zamówień) komplet wskazówek dla „nowych", „w promocji" i „najczęściej zamawianych" pokaże się od razu — to jest przypadek testowy walidacji wizualnej w Chrome.

**Testy.** `tests/Unit/Support/ContentGrid/ContentGridDiagnosticsTest.php` — każda wskazówka z powyższego katalogu: warunek wyzwalający, treść z poprawnymi liczbami/datą (z `Carbon::setTestNow`), brak wskazówki, gdy warunek nie zachodzi; lejek wskazuje pierwszy zerujący krok; **izolacja tenantów** (dane drugiego tenanta nie wpływają na żadną liczbę ani datę); liczba zapytań ≤ 12 dla pełnego zestawu kryteriów. `tests/Feature/Filament/ContentGridDiagnosisRenderTest.php` — Livewire: zmiana `only_new` odświeża panel i pokazuje „najnowszy: …"; panel nie wywołuje błędu przy pustej kategorii/uszkodzonym stanie.

**Kryteria akceptacji.** W Chrome (sesja panelu tenanta `firma`) dla każdej z trzech niepustych kombinacji i trzech pustych admin widzi właściwą liczbę i właściwą wskazówkę; po dodaniu produktu liczba rośnie po zmianie dowolnego pola bez przeładowania.

**Ryzyka.** Obciążenie zapytaniami przy szybkim przełączaniu (kontrolowane `onBlur`, memoizacja); wskazówki to nie walidacja — nigdy nie blokują zapisu (zapisywanie pustej sekcji jest legalne: przygotowanie na przyszłość).

### 1.8 Sprzątanie i etykieta typu

- `ContentGridResolver::CONTENT_TYPES['services']['label']` (`:26`) „Usługi" → dla tenanta czysto wypożyczeniowego „Produkty". Banalne, więc w tej fazie: nowa metoda `Organization::usesRentalTerminology(): bool` (`booking_type === 'item_rental'`) i użycie jej zarówno w `ContentGridResolver::availableContentTypes()`, jak i w `ServiceResource::isPureRentalTenant()` (`ServiceResource.php:72-95`) — jedno miejsce prawdy; pełna terminologia per typ (strona publiczna, nawigacja, adresy) zostaje w Fazie 3. Test w `ContentGridResolverTest` (tenant `item_rental` → „Produkty"; `both`/`time_slot` → „Usługi").
- Usunięcie `rental_items` z `visible()` (1.6).
- `@deprecated` na `Service::scopeFilterBy` (1.3).

### 1.9 Dokumentacja, reguły, weryfikacja

- Opis techniczny: `app/docs/features/oferta-na-stronie/sekcje-algorytmiczne.md` (kontrakt `query`, SQL ceny/nowości/popularności, diagnostyka, decyzje o cache i `filterBy`), aktualizacja `app/docs/features/content-grid-visibility.md` (nowy tryb używa tej samej definicji widoczności; `ServiceGridQuery` jest „tą samą bramką" co `visibleQuery`).
- Reguły: `.claude/rules/models.md` lub `services.md` — surowe podzapytania nie dziedziczą scope'u tenanta, zawsze `organization_id`; `filament-resources.md` — pułapka `mode` bez klucza w istniejących blokach.
- Dokumentacja biznesowa (para `.md` + `.en.md`, `docs/business/README*.md`, `nav` w `docs-site/mkdocs.yml`; bez identyfikatorów zgłoszeń, bez języka usterek): „Jak zbudować sekcję Nowości / Promocje / Polecane / Najczęściej zamawiane" — kroki, nie ograniczenia.
- Walidacja wizualna w Chrome (sesja główna): strona główna tenanta `firma` — cztery bloki trybu `query`, wszystkie wskazówki z 1.7, przełączenie oddziału zmienia plakietki stanu, widok mobilny; `npm run build` po zmianach Blade; Pint + pełny `php artisan test --parallel` (zmiana dotyka formularza i zasobów Filament — grupa `slow` także).
- Obowiązkowa sekwencja: code review → security review (izolacja tenantów w pivocie i w surowych podzapytaniach, `SafeLinkTarget`, niezaufane dane bloku na stronie publicznej) → ponowne code review.

## Poza zakresem

- Promocje z ceną/rabatem, cena przekreślona, Omnibus (osobna faza).
- Promocja przypisywana do **kategorii** (decyzja: później, bez zmiany kontraktu filtra).
- Filtr po rzeczywistej dostępności na daty/oddział (wymaga nadpróbkowania i wyklucza cache) oraz odznaki „Nowość"/„Promocja" na kafelku (czeka na przeprojektowanie kafelka).
- Tryb `query` dla innych typów (`posts`, `promotions`, `portfolio`, `locations`).
- Silnik rekomendacji (powiązania ręczne, historia zamówień klienta) i autosuggest linków (Fazy 2+).
- Terminologia per typ tenanta poza etykietą w pickerze (Faza 3).
- Refaktor dwóch kontrolerów na `TileAvailability`; usunięcie `Service::scopeFilterBy`; cache wyników siatki.
- Domyślny blok „Nowości" w `SeedTenantWebsite` (seeder zostaje przy trybie ręcznym — bez zmiany zachowania onboardingu).

## Decyzje (2026-12-20, w ramach autonomii nadanej przez właściciela — odwracalne)

1. Promocje obejmują **listę produktów** teraz; promocja per kategoria to rozszerzenie (Faza 8
   lub osobne zadanie) — kontrakt filtra „Tylko w promocji" się nie zmienia.
2. Sort „najczęściej zamawiane" liczy **zamówienia i potwierdzone rezerwacje** — inaczej opcja
   byłaby martwa dla tenantów z usługami terminowymi.

## Znane usterki po wdrożeniu (do poprawy)

- **1.11 Podpowiedzi o danych są za nisko — zrealizowane w kodzie 2026-12-21, czeka na walidację w Chrome** (zgłoszone przez właściciela 2026-12-21 przy przeglądzie
  raportu). Wynik „Pasuje N produktów” i wskazówki renderują się pod wszystkimi polami bloku
  (`resources/views/filament/content-grid/diagnosis.blade.php`, wstawiany na końcu grupy kryteriów
  w `BuilderBlocks.php`), więc po przełączeniu filtru u góry skutku nie widać bez przewijania.
  Plan: wynik na górze bloku zaraz pod „Sposób wyboru” (przyklejony przy przewijaniu), wskazówka
  przy polu, które ją wywołuje („Tylko nowe”, „Tylko w promocji”, sortowanie), lejek jako jedna
  linijka pod wynikiem. Sama treść wskazówek i ich liczenie (`ContentGridDiagnostics`) bez zmian.

### 1.11 — specyfikacja (2026-12-21, przed implementacją)

**Cel:** właściciel, przełączając filtr, od razu widzi, ile produktów pokaże blok i co przeszkadza —
bez przewijania i bez szukania, której wskazówki dotyczy który przełącznik.

**Układ bloku „Siatka treści” w trybie automatycznym (od góry):**

1. „Typ treści”, „Sposób wyboru” — bez zmian.
2. **Podsumowanie** (nowe miejsce dotychczasowego wyniku), zaraz pod „Sposób wyboru”, przed sekcją
   „Co pokazać”:
   - nagłówek „Pasuje N produktów — pokażemy M” (ten sam tekst i kolor co dziś, nadal jedyny
     region `aria-live="polite"`);
   - lejek w **jednej linijce** pod nagłówkiem (zawija się dopiero na wąskim ekranie), krok, który
     zeruje listę, wyróżniony jak dziś;
   - tylko wskazówki **ogólne**, niezwiązane z żadnym polem (brak widocznych produktów w sklepie,
     produkty pasujące, ale nieaktywne).
   - Podsumowanie jest **przyklejone** przy przewijaniu kryteriów tego bloku (zostaje pod paskiem
     górnym panelu, dopóki widać sekcje kryteriów) — na szerokości od `sm` w górę; na telefonie
     zwykły blok, żeby nie zasłaniał pól. Nie może przykrywać rozwijanych list (Select) ani
     dymków — warstwa niżej niż one.
3. Sekcje „Co pokazać”, „Zawęź”, „Kolejność i liczba” — **wskazówka przy polu, które ją wywołuje**,
   bezpośrednio pod tym polem:

   | Wskazówka (`ContentGridDiagnostics::hints`) | Pole |
   |---|---|
   | 1. brak widocznych produktów | podsumowanie (ogólna) |
   | 2. pasują, ale nieaktywne / wersja robocza | podsumowanie (ogólna) |
   | 3. „Tylko nowe” — nic nowego / wszystkie nowe | `only_new` |
   | 4. „Tylko w promocji” — brak promocji / pusta / wygasła | `only_promo` |
   | 5. „Tylko polecane” — żaden nie jest polecany | `only_featured` |
   | 6. „Najczęściej zamawiane” — brak zamówień itp. | `sort` |
   | 7. kategorie (usunięte, puste, bez produktów) | `category_ids` |
   | 8. cena (od > do, bez ceny, zakres poza ofertą) | `price_min` (jedna wskazówka dla pary pól ceny) |
   | 9. „Tylko na stanie” | `only_in_stock` |
   | 10. więcej pasuje niż limit, brak linku „Zobacz wszystkie” | `see_all_url` |

4. „Styl kart” (od fazy 5: „Kolorystyka kafelków”), „Kolumny” i reszta — bez zmian.

**Bez zmian:** treść zdań, progi i liczenie (`ContentGridDiagnostics`), poziomy (informacja / uwaga /
problem) z ikoną i prefiksem dla czytnika ekranu, zasada „wskazówki nigdy nie blokują zapisu”,
zachowanie przy błędzie (nic się nie renderuje, wpis w logu).

**Technicznie:**

- Każda wskazówka dostaje klucz `field` (nazwa pola z tabeli albo `null` = ogólna); `GridDiagnosis`
  bez innych zmian. Kolejność wskazówek w obrębie pola jak dziś.
- Diagnoza liczona **raz na render**: wszystkie miejsca (podsumowanie i wskazówki przy polach) biorą
  ją z pamięci `ContentGridDiagnostics::for()` (klucz: firma + hash kryteriów + usunięte kategorie) —
  żadnych dodatkowych zapytań do bazy względem stanu sprzed zmiany; test liczby zapytań.
- Wskazówka przy polu renderuje się pod polem (mechanizm pola Filament v4, nie osobny komponent
  między polami, żeby nie rozbić siatki dwóch kolumn); bez wskazówki pole wygląda jak dziś.
- Przyklejenie: CSS `position: sticky` z górnym odstępem równym wysokości paska górnego panelu;
  sprawdzić, czy żaden przodek w Builderze nie ma `overflow` łamiącego sticky. Klasy muszą istnieć
  w CSS panelu (motyw Filament), nie tylko w CSS sklepu.

**Testy (minimum):** mapowanie każdej wskazówki na pole (jednostkowo, wszystkie 10 przypadków);
w edytorze strony podsumowanie stoi w HTML przed sekcją „Co pokazać”; wskazówka „Tylko polecane”
pojawia się przy tym przełączniku, a nie w podsumowaniu; wskazówki ogólne zostają w podsumowaniu;
tryb ręczny nie renderuje niczego; liczba zapytań na render edytora nie rośnie.

**Jak zrobione (2026-12-21).**

- **Układ:** `BuilderBlocks` — jeden wspólny `Group` (`.fi-content-grid-auto`, bez `statePath`, więc ścieżki stanu bez
  zmian) trzyma podsumowanie i grupę `query`. Powód: `position: sticky` porusza się tylko wewnątrz rodzica wyższego od
  siebie, a element siatki jest uwięziony w swoim polu siatki — dlatego `.fi-sc` tego wrappera jest w
  `resources/css/filament/admin.css` przestawione na kolumnę flex (przerwy Filamenta zostają).
- **Przyklejenie:** CSS panelu (`admin.css`, nie CSS sklepu), od `sm` (40rem), `top: calc(var(--topbar-height) + .5rem)`,
  `z-index: 1` (nad pozycjonowanymi częściami pól, pod listami Filamenta z `z-index: 10` i dymkami), pełne tło karty
  zakładki, `max-height` z przewijaniem własnym. Komórkę siatki z podsumowaniem znajduje `:has()` (Filament nie daje klasy
  na tym wrapperze); przeglądarka bez `:has()` pokaże zwykły blok. Przodkowie Buildera/Zakładek/Sekcji nie mają
  `overflow` innego niż `clip` (sprawdzone w skompilowanym CSS Filamenta).
- **Wskazówka przy polu:** `->helperText(closure)` pola — wbudowany slot Filamenta pod polem. Wskazówki doklejają się do
  zdania pomocniczego, więc zostają w komórce siatki, są czytane razem z polem (`aria-describedby` wskazuje na ten sam
  element) i pole bez wskazówki renderuje dokładnie to samo zdanie co wcześniej. `helperText()` i `belowContent()`
  dzielą jeden slot (`BELOW_CONTENT`; ostatnie wywołanie wygrywa), a `Field::getHelperTextId()` działa tylko dla
  `helperText()` — stąd nie `belowContent()`. Wyjątek: `LinkPicker` (pole linku „Zobacz wszystkie") nie ma własnego
  helperText w slocie Filamenta, więc dostał opcjonalny parametr `belowContent`. **Ograniczenie:** wskazówka pod tym
  polem leży bezpośrednio pod kontrolką, ale nie jest w jej `aria-describedby` (pole wyszukiwania nie ma dziś żadnego
  opisu, a stan „karta / wyszukiwarka" przełącza Alpine) — czytnik ekranu trafia na nią jako na listę o nazwie „Wskazówki
  do tego pola".
- **Dane:** `ContentGridDiagnostics::hints()` dopisuje `field` (stałe `GridDiagnosis::FIELD_*`, `FIELDS`) — zdania, progi i
  liczenie bez zmian; `GridDiagnosis::generalHints()` / `hintsFor($field)`. Para pól ceny ma jedną wskazówkę, pod „Cena od".
- **Raz na render:** wszyscy konsumenci idą przez `ContentGridDiagnostics::forEditor()` (`for()` z pamięcią; błąd
  logowany raz na żądanie z `organization_id`, klasą wyjątku i skróconą wiadomością, potem `null` = nic się nie
  renderuje). Wszystkie części (podsumowanie i listy przy polach) powstają w **jednym przebiegu Blade**
  (`diagnosis.blade.php` definiuje je jako `@section`, zbiera `BuilderBlocks::renderedDiagnosis()` przez
  `View::renderSections()`), bo każdy widok kosztuje globalny view composer (`AppServiceProvider::shareFeatureFlags` —
  ustawienia + w testach zapytanie o organizację na KAŻDY widok), a Filament woła closure pola kilka razy na render.
- **Dwa bloki na jednej stronie:** nazwy sekcji mają prefiks unikalny dla każdej diagnozy (`cg1-summary`, `cg2-…`).
  Podczas renderu strony fabryka widoków nie jest czyszczona, a `@section` o istniejącej nazwie **zachowuje PIERWSZĄ
  treść** — bez prefiksu drugi blok pokazywałby liczby pierwszego. Blade jest w `try/catch`: wyjątek widoku = pusty wynik,
  jeden wpis w logu, wynik zapamiętany jak każdy inny.
- **Lejek:** jedna linijka (`flex-wrap`); zdanie wprowadzające („Jak zawęża się lista…") jest teraz nazwą listy
  (`aria-label`), nie osobnym wierszem — żeby przyklejone podsumowanie było niskie.
- **Testy:** `tests/Unit/Support/ContentGrid/ContentGridHintFieldsTest.php` (10 grup → pole),
  `tests/Feature/Filament/ContentGridDiagnosisPlacementTest.php` (kolejność w HTML, wskazówka przy właściwym
  przełączniku, ogólne w podsumowaniu, tryb ręczny, błąd diagnozy i błąd widoku, dwa bloki na stronie, wskazówka w opisie
  każdego z 8 pól (data provider), struktura znaczników, od której zależy CSS `sticky`, koszt: widok diagnozy renderowany
  i agregat `new_cnt` liczony dokładnie raz na blok — 1 / 2 / 0 dla jednego, dwóch i ręcznego bloku; bez bezwzględnej liczby
  zapytań).

**Walidacja w Chrome (kopia bazy):** włączenie „Tylko polecane” i „Tylko w promocji” w bloku
strony głównej — wynik widoczny bez przewijania, wskazówka pod przełącznikiem, przewinięcie
kryteriów z przyklejonym podsumowaniem, motyw jasny i ciemny, szerokość telefonu.
