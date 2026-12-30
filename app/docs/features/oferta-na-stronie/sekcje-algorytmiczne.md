# Sekcje algorytmiczne — opis techniczny (Faza 1, kroki 1.1–1.8)

Plan i uzasadnienia: [faza-1-sekcje-algorytmiczne.md](faza-1-sekcje-algorytmiczne.md). Ten dokument opisuje
**stan kodu**: kontrakt bloku, SQL i pułapki.

## Kontrakt bloku `content_grid`

```json
{ "content_type": "services", "mode": "query",
  "query": { "category_ids": [3], "price_min": 50, "price_max": 100, "only_new": true, "new_days": 30,
             "only_promo": false, "only_featured": false, "only_in_stock": false,
             "sort": "newest", "limit": 6, "see_all_url": "/wypozyczalnia", "see_all_label": "Zobacz wszystkie" } }
```

- **Brak klucza `mode` = tryb ręczny** (`content_items`). Wszystkie bloki sprzed Fazy 1 go nie mają;
  `Select::make('mode')` ma `afterStateHydrated` → `'manual'`, bo bez tego `required()` uczyniłoby każdą
  istniejącą stronę niezapisywalną (test `ContentGridModeEditorTest::test_a_block_saved_before_the_switch_existed…`).
- `mode = query` działa tylko dla `content_type = services`; dla innych typów jest ignorowany.
- Przełączenie istniejącego bloku ręcznego na `query` (i otwarcie bloku `query` z brakującymi kluczami) wypełnia grupę
  `query` domyślnymi: `limit 6`, `sort manual`, `new_days 30`, przełączniki wyłączone (`BuilderBlocks::fillGridQueryDefaults()`);
  samo `->default()` działa tylko dla nowych bloków.
- Zapis w trybie `query` nie niesie `content_items` (ukryte pole nie jest dehydratowane), zapis w trybie
  ręcznym nie niesie `query`. Pole `query.categories_pruned` jest stanem edytora (`Hidden::dehydrated(false)`).
- **`query` jest niezaufane** (strona publiczna): nie-tablica, lista liczb, `null`, brak klucza → blok
  **nic nie renderuje** (`ContentGridResolver::queryCriteria()` zwraca `null`), nigdy „wszystkie produkty".
  Pojedyncze wartości normalizuje `ServiceGridCriteria::fromBlockData()` (nigdy nie rzuca).

## Zapytanie (`App\Support\ContentGrid\ServiceGridQuery`)

- Baza: `Service::visibleOnSite()` + jawne `services.organization_id` — ta sama bramka widoczności co
  picker, mapa strony i `/uslugi` (por. `content-grid-visibility.md`). Brak tenanta → pusta kolekcja.
- Kroki filtra to `filterSteps()` (kategorie, cena, nowe, promocja, polecane, na stanie); **diagnostyka
  edytora stosuje te same kroki po kolei**, więc liczby w panelu nie mogą rozjechać się z renderem.
- **Cena efektywna** (`EFFECTIVE_PRICE_SQL`): rental → `price_per_day`, inaczej `COALESCE(NULLIF(price_from,0),
  NULLIF(price,0))`, całość `NULLIF(…, 0)`; zero = „brak ceny". Granice porównywane jako **grosze (int)**:
  związany dziesiętny string byłby na SQLite porównywany jako TEXT z wyrażeniem `CASE`. Granice włącznie;
  ustawiona jakakolwiek granica wyklucza `price_on_request` i produkty bez ceny.
- **Nowe**: `COALESCE(published_at, created_at)` w `[now − N dni, now]` (zaplanowane na przyszłość odpadają).
- **Na stanie**: `service_type = 'time_slot' OR quantity_total > 0` — lustro stanu, NIE rezerwacje na daty.
- **Promocja**: `Service::scopeOnPromotion($orgId)` = `whereHas('promotions')` z `activeAndValid()` i jawnym
  `promotions.organization_id`. Pivot `promotion_service` nie ma `organization_id` — cross-tenant wiersz
  wstawiony surowym SQL nie zmienia wyniku żadnego tenanta (test).
- **Sortowania** kończą się zawsze unikalnym kluczem (`services.id`) — MySQL i SQLite różnie rozstrzygają remisy.
  Ceny: produkty bez ceny (też `price_on_request`) zawsze na końcu, w obu kierunkach (brak `NULLS LAST` w MySQL),
  a między sobą w kolejności z panelu (`sort_order`, `id`) — ukryta cena nie bierze udziału w sortowaniu.
- **Popularność**: liczba **różnych zamówień** (`COUNT(DISTINCT orders.id)`, nie sztuk) ze statusami
  `paid|confirmed|in_progress|completed` z 90 dni + potwierdzone/zakończone rezerwacje (`appointments`).
  Dwa `LEFT JOIN` na podzapytania zagregowane, **każde z własnym `organization_id`** (surowe `DB::table()` nie
  dziedziczy scope'u tenanta). Brak danych = zera = kolejność ręczna.
- Bez cache'u (świadomie): wynik zależy od widoczności i, dla plakietek, od oddziału w sesji.
- Indeksy pod podzapytania popularności (strona publiczna, bez cache'u): `orders(organization_id, status, created_at)`
  i `appointments(organization_id, status, created_at)` — migracja `2026_12_20_150000_add_popularity_indexes_to_orders_and_appointments`;
  `order_items(service_id)` już istniał.
- Kategorie są ignorowane (filtr i wskazówki), gdy tenant nie obsługuje wypożyczeń — pole jest tam ukryte.

## Plakietka stanu na kafelku

`App\Support\Rental\TileAvailability::for($services)` — jedno wywołanie `availabilityForServices()` dla całej
siatki + `availableQuantityFor()` z `LocationContext::selectedId()`. Woła je widok siatki, nie kafelek
(kafelek renderuje się raz na kartę — zakaz zapytań per karta). Plakietka na blokach w trybie ręcznym jest zamierzona (wcześniej nigdy się tam nie pokazywała, w katalogu i na liście — tak). Kontrolery
`RentalController`/`ServiceController` mają własne kopie tej logiki — refaktor na tę klasę celowo poza fazą
(ścieżka oversell).

## Diagnostyka edytora (`ContentGridDiagnostics`)

`for(criteria, organization, prunedCategories)` → `GridDiagnosis` (liczba pasujących, pokazanych, lejek,
wskazówki). ≤ 12 zapytań dla pełnego zestawu kryteriów; memoizacja per żądanie po `hash()` kryteriów — klasa
jest zarejestrowana `scoped` (pamięć znika z żądaniem). Teksty po polsku (panel), widok
`resources/views/filament/content-grid/diagnosis.blade.php` zawiera tylko markup. Wskazówki **nigdy nie blokują
zapisu** (pusta sekcja jest legalna).

Układ w edytorze (defekt 1.11): podsumowanie (nagłówek, lejek w jednej linijce, wskazówki ogólne) stoi zaraz pod
„Sposób wyboru", przyklejone od `sm` w górę; każda wskazówka o konkretnym polu (`field` ∈ `GridDiagnosis::FIELDS`) jest
pod tym polem. Wejście edytora: `ContentGridDiagnostics::forEditor()`; szczegóły w `faza-1-sekcje-algorytmiczne.md`.

## Produkty objęte promocją

`PromotionResource` → sekcja „Produkty objęte promocją" (`Select::relationship('services')`, tylko z modułem
`services`). Opcje: **wszystkie** produkty tenanta, niewidoczne z `ContentGridResolver::NOT_VISIBLE_SUFFIX`
(zapisana wartość spoza opcji blokuje zapis całego rekordu). **Własna reguła `ownProductsRule()` jest konieczna:**
test z jej usunięciem pokazał, że samo `relationship()->multiple()` przepuszcza cudze identyfikatory.

## Pozostałe

- `App\Support\Terminology` — jedno źródło prawdy dla „Produkty" / „Usługi" / „Oferta" (picker typu treści
  i etykiety `ServiceResource`); w fazie 3 zastąpiło `Organization::usesRentalTerminology()`, której już nie ma.
  Zobacz `faza-3-terminologia.md`.
- `Service::scopeFilterBy` oznaczony `@deprecated` (nieużywany, niebezpieczny dla strony publicznej).
- Martwy `rental_items` usunięty z `service_card_variant->visible()`.

## Testy

`tests/Unit/Support/ContentGrid/{ServiceGridCriteriaTest,ContentGridDiagnosticsTest}.php`,
`tests/Unit/Models/PromotionServiceRelationTest.php`, `tests/Feature/Cms/{ServiceGridQueryTest,
ServiceGridPopularitySortTest,ContentGridQueryModeTest}.php`, `tests/Feature/Filament/{ContentGridModeEditorTest,
ContentGridDiagnosisRenderTest,ContentGridDiagnosisPlacementTest,PromotionServicesRelationTest}.php`
(+ `tests/Unit/Support/ContentGrid/ContentGridHintFieldsTest.php`). Zapytania i popularność sprawdzone też na
MySQL 8.0 (`CASE`/`NULLIF`, `ORDER BY … IS NULL`, `LEFT JOIN` na agregatach, `ONLY_FULL_GROUP_BY`).

## Weryfikacja w przeglądarce (2026-12-20)

Podgląd gałęzi (`offer-php` + `offer-nginx`, port 8445) na **kopii** bazy deweloperskiej
w tymczasowym kontenerze `offer-mysql` (zrzut `mysqldump --single-transaction`, migracje Fazy 1
uruchomione tylko na kopii). Tenant `firma`: 50 produktów (wszystkie z 07.11.2026), 9 kategorii,
0 promocji, 0 zamówień.

| Scenariusz | Wynik w panelu | Wynik na stronie |
|---|---|---|
| Istniejący blok ręczny | otwiera się jako „Ręcznie — wybieram produkty" | bez zmian |
| Automatycznie, bez filtrów | „Pasuje 50 produktów — na stronie pokażemy 6" + wskazówka o linku „Zobacz wszystkie" | — |
| + „Tylko w promocji" (0 promocji) | „Ten blok nie wyświetli się…", lejek 50 → 0, „Nie masz jeszcze promocji — utwórz ją w Promocje." | sekcja ukryta |
| + „Tylko nowe" | lejek 50 → 0, „Żaden produkt nie został dodany w ostatnich 30 dniach (najnowszy: 07.11.2026)." | sekcja ukryta |
| Sort „najczęściej zamawiane", limit 4, link `/wypozyczalnia` | „Brak zamówień z ostatnich 90 dni — … użyje kolejności ręcznej." | 4 produkty w kolejności ręcznej + „Zobacz wszystkie" → `/wypozyczalnia` |
| Promocja z 2 nagrzewnicami + „Tylko w promocji" | „Pasuje 2 produkty — na stronie pokażemy 2" | dokładnie 2 nagrzewnice olejowe z plakietką dostępności |

Przyciski Hero zapisane ze ścieżkami względnymi (`/wypozyczalnia`, `/oferta`) renderują
`href="/wypozyczalnia"`. Błąd znaleziony w tej weryfikacji (pusty „Liczba produktów" po przełączeniu
istniejącego bloku na tryb automatyczny) naprawiony i przypięty testem.

**Braki danych do zasilenia reguł na `firma`:** promocja z przypisanymi produktami (Promocje →
Produkty objęte promocją), produkty dodane w ostatnich 30 dniach (lub dłuższe okno „nowe"),
zamówienia (popularność), zaznaczenie „Polecane" w produktach, miasto w danych oddziału (JSON-LD
`areaServed`).
