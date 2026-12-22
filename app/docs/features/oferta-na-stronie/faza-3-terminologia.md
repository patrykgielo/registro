# Faza 3 — Nazewnictwo per branża (Produkty / Usługi) i adresy

**Status:** ✅ zmergowana 2026-12-22 ([PR #334](https://github.com/patrykgielo/registro/pull/334), `8007aaf`); na UAT jeszcze nie ma — czeka w paczce na najbliższy tag rc. Sekcja „Implementacja” na końcu.
Decyzja właściciela o adresach zapadła 2026-12-22 — sekcja „Decyzje".

## Cel biznesowy

Wypożyczalnia sprzedaje produkty, salon — usługi. Dziś produkty wypożyczalni nazywają się na
stronie „Usługi" (okruszki, adres `/uslugi/…`, typ treści w bloku), co myli klienta i osłabia SEO.
Nazwa ma wynikać z typu tenanta, w panelu i na stronie.

## Decyzje (2026-12-22)

Właściciel: *„Nie trzeba robić przekierowania, nic nie stoi na produkcji — wystarczy poprawić
i zmienić linki URL, jeżeli gdzieś są."* Pozostałe punkty rozstrzygnięte w ramach przyznanej
autonomii, z uzasadnieniem.

| # | Pytanie | Decyzja | Dlaczego |
|---|---|---|---|
| D1 | Adres panelu | zostaje `/admin/services`; zmieniają się tylko etykiety | slug zasobu Filament ustalany przy rejestracji tras, nie per żądanie; panel nie wpływa na SEO |
| D2 | Adres produktu wypożyczalni | `/wypozyczalnia/{kategoria}/{produkt}`; bez kategorii `/wypozyczalnia/produkt/{produkt}` | spójne z katalogiem `/wypozyczalnia/{kategoria}`, naturalne okruszki |
| D3 | Przekierowania ze starych adresów | **brak** — produkt wypożyczalni pod `/uslugi/{produkt}` odpowiada 404, usługa z terminem pod `/wypozyczalnia/…` też 404; wszystkie linki generowane w kodzie zmienione | decyzja właściciela; strona nie stoi na produkcji |
| D4 | Od czego zależy adres | od **typu pozycji** (`services.service_type`), nie od typu firmy | firma mieszana (`both`) trzyma oba typy w jednej tabeli — każda pozycja zna swój typ |
| D5 | Jak trasa znajduje produkt | kategoria + produkt (powiązanie zawężone: produkt musi należeć do tej kategorii); niezgodność → 404 | jeden kanoniczny adres; zgodne z D3 (bez przekierowań) |
| D6 | Kolizja `produkt` | slug kategorii `produkt` zarezerwowany (walidacja w panelu, automatyczny slug i import dostają przyrostek) | adres produktu bez kategorii ma ten sam kształt co adres w kategorii |
| D7 | Produkt w nieaktywnej kategorii | widoczność bez zmian — strona produktu działa pod adresem z kategorią; okruszek nie linkuje do nieaktywnej kategorii | zmiana widoczności to inna decyzja, poza zakresem tej fazy |
| D8 | Nazwa dla firmy mieszanej (`both`) | panel: „Oferta" (pojedynczo „Pozycja oferty"); CMS: „Produkty i usługi" | jedno słowo dla obu typów, bez łamania odmiany w przyciskach Filament |
| D9 | Źródło terminologii | nowe `App\Support\Terminology` na podstawie `organizations.booking_type`; `Organization::term()` / `Industry::terminology()` (oparte na `industry`, nieużywane) bez zmian | panel już przełącza się po `booking_type` (`usesRentalTerminology()`); dwa źródła byłyby sprzeczne |
| D10 | Linki „przeglądaj ofertę" (koszyk, zamówienia, potwierdzenie) | wypożyczalnia → `/wypozyczalnia`; usługi i firma mieszana → `/uslugi` | `/uslugi` w firmie mieszanej pokazuje oba typy |

Uwaga do D7: nazwa nieaktywnej kategorii **zostaje widoczna** na stronie produktu jako zwykły tekst w okruszku (bez linku, bez wpisu
w JSON-LD). To zamierzone — produkt jest nadal dostępny i jego okruszek ma mówić, gdzie leży; ukrycie samej nazwy to ta sama
decyzja o widoczności, której D7 świadomie nie rusza.

## Stan przed zmianą (zmierzony 2026-12-22 na `develop` @ dd0798d)

- Trasy: `/uslugi` (`services.index`), `/uslugi/{service:slug}` (`service.show`) — obsługuje oba
  typy; `/wypozyczalnia` (`rental.index`), `/wypozyczalnia/{category:slug}` (`rental.category`).
  Brak trasy szczegółu produktu pod `/wypozyczalnia`. Catch-all `/{slug}` (`page.show`) na końcu.
- Typ pozycji: `services.service_type` (enum `ServiceType`, niezmienny po utworzeniu). Kategoria:
  jedna, opcjonalna (`services.rental_category_id`, `nullOnDelete`).
- Adres produktu budowany przez `route('service.show', …)` w 9 miejscach: JSON-LD i okruszki
  JSON-LD (`ServiceController`), `SitemapBuilder`, `LinkResolver::loadProducts`, akcja „Podgląd"
  w `ServiceResource`, karta `ios/service-card`, `services/index`, `services/show` (`og:url`,
  powiązane produkty, powiązane usługi).
- Zależne od ścieżki: `LinkTargetMatcher` (tylko 1–2 segmenty — nowy adres ma 3),
  `registro-tracker.js` (`add_to_cart` czyta slug z referera `/uslugi/`), `PageTypeComposer`
  (nazwa trasy → typ strony), `LinkTargetObserver` (nie obserwuje `rental_category_id`, a ta
  zmienia adres).
- Kategoria nigdzie nie jest dociągana z wyprzedzeniem — adres z kategorią bez eager loadingu = N+1.
- Etykiety: panel przełącza się tylko w `ServiceResource` i `ContentGridResolver` (czysta
  wypożyczalnia → „Produkty"); na sztywno „Usługi" w okruszku, `lang/*/services.php`,
  `cart.php`, `orders.php`, `OrderItemsRelationManager`.
- Linki zapisane w bazie: pozycje menu i przyciski ze wskazaniem `{type,id}` rozwiązują się przy
  renderze świeżo (nowy adres automatycznie). Linki wpisane ręcznie bez wskazania i `<a href>`
  w treściach — renderowane tak, jak zapisane.

## Zakres

### 3.1 Jedno źródło terminologii
`App\Support\Terminology` oparte na `booking_type` tenanta (`item_rental` → produkt,
`time_slot` → usługa, `both` → oferta). Klucze tłumaczeń z wariantami w pl i en.

### 3.2 Panel
Etykiety `ServiceResource` (także firma mieszana, D8) i pozycji zamówienia przez 3.1. Etykiety
wizyt (`AppointmentResource`) i usług pracownika zostają „Usługa" — dotyczą wyłącznie usług z terminem.

### 3.3 CMS
Etykieta typu treści w `ContentGridResolver` i w wyborze elementów — przez 3.1.

### 3.4 Strona klienta
Okruszki produktu wypożyczalni: Start → Wypożyczalnia → Kategoria → Produkt (także w JSON-LD).
Teksty koszyka, zamówień, „Powiązane usługi" — przez 3.1.

### 3.5 Adresy
Nowe trasy wg D2/D5/D6, jedna metoda budująca adres publiczny pozycji (wszystkie 9 miejsc),
eager loading kategorii, `LinkTargetMatcher` z obsługą 3 segmentów, tracker, `PageTypeComposer`,
unieważnianie menu przy zmianie kategorii.

## Testy (minimum)
Etykiety per `booking_type` (trzy warianty) w panelu i CMS; nowy adres produktu (z kategorią,
bez kategorii, niezgodna kategoria → 404, stary `/uslugi/{produkt}` → 404, usługa pod
`/wypozyczalnia` → 404); rezerwacja slugu `produkt`; mapa strony, JSON-LD i karty z nowymi
adresami; brak N+1 na liście kategorii; parytet kluczy pl/en; MySQL i SQLite.

## Poza zakresem
- Inne branże (Industry) poza podziałem produkt/usługa.
- Przepisywanie linków wpisanych ręcznie w treściach (bez wskazania) — `cms:relativize-links
  --references` po tej fazie rozpoznaje nowe adresy i potrafi je zamienić na wskazania.
- Zmiana widoczności produktów w nieaktywnych kategoriach (D7).
- Treść listy `/uslugi` w czystej wypożyczalni.

## Implementacja

### Adres publiczny — jedna metoda
`Service::publicUrl(bool $absolute = true)` (`app/Models/Service.php:170`) — **jedyne** miejsce budujące adres pozycji.
Decyduje własny `service_type` pozycji (D4): produkt wypożyczalni z kategorią → `rental.product`, bez kategorii →
`rental.product.uncategorised`, usługa z terminem → `service.show`. Metoda na modelu, nie osobna klasa: każde z 9 miejsc ma
już `Service` w ręku, a „adres pozycji” jest jej własnością (jak `getRouteKeyName()`); `$absolute = false` daje ścieżkę
(menu, `LinkResolver`). Czyta relację `category` — **każdy kod renderujący listę ją dociąga** (`->with('category')`), inaczej
to jedno zapytanie na pozycję; usługa z terminem nigdy jej nie dotyka.

Wołający (wszystkie przez `publicUrl()`): `ServiceController` (JSON-LD `url` + okruszki), `SitemapBuilder::addServices`,
`LinkResolver::loadProducts` (`productPath()`), `ServiceResource` („Podgląd”), `ios/service-card`, `services/index`,
`services/show` (`og:url`, powiązane ×2).

### Trasy (`routes/web.php:142-157`, grupa z `throttle:60,1`, przed catch-all `/{slug}`)
| Trasa | Nazwa | Akcja |
|---|---|---|
| `/wypozyczalnia/produkt/{service:slug}` | `rental.product.uncategorised` | `ServiceController::showUncategorisedRentalProduct` — 404, gdy `Service::publicCategory()` nie jest `null` (pozycja ma kategorię rozwiązującą się w tym tenancie) albo nie jest produktem wypożyczalni |
| `/wypozyczalnia/{category:slug}/{service:slug}` | `rental.product` | `ServiceController::showRentalProduct` — `{service}` wiązany **przez** `RentalCategory::services()` |
| `/uslugi/{service:slug}` | `service.show` | `ServiceController::show` — `abort_if` produkt wypożyczalni (D3) |

Kolejność ma znaczenie: literalny segment `produkt` przed `{category}/{service}` (stąd rezerwacja slugu, D6). Powiązanie
zawężone to zawężanie Laravela (`{service:slug}` pod `{category:slug}` → relacja `services()` od nazwy parametru w liczbie
mnogiej); `->scopeBindings()` w trasie czyni je jawnym. Gdyby relacja zniknęła albo zmieniła nazwę, zawężenie **nie** wyłączy się po
cichu: `scopeBindings()` rzuca wtedy `BadMethodCallException` (500) przy pierwszym żądaniu (sprawdzone mutacją: relacja przemianowana
→ testy tras czerwone). `RentalCategory::services()` ma `where service_type = item_rental`, więc usługa z terminem (nawet
z zabłąkanym `rental_category_id`) też daje 404. Kategoria
nieaktywna **nie** blokuje trasy produktu (D7; `RentalController::showCategory` nadal ją blokuje dla własnej strony).
Dodatkowy `abort_unless` na zgodność `rental_category_id` jest pasem bezpieczeństwa na wypadek zmiany tego powiązania.

`PageTypeComposer`: `rental.product*` → `service`. Formularz zapytania `POST /uslugi/{service:slug}/zapytaj` **zostaje** —
to akcja formularza, nie strona; klient ani wyszukiwarka nigdy nie widzą jej adresu, a zmiana wymagałaby trzeciej trasy
bez żadnej korzyści (test: `RentalProductUrlTest::test_the_price_inquiry_post_still_accepts_a_rental_item`).

### Okruszki (3.4)
`App\Support\Seo\ServiceBreadcrumbs` — jedna ścieżka dla widocznego `<nav>` i dla JSON-LD (`for()` buduje ścieżkę raz, `listItems($trail)` zamienia ją na węzły JSON-LD):
produkt wypożyczalni Start → Wypożyczalnia → [Kategoria] → Produkt, usługa Start → Usługi → Usługa. Nieaktywna kategoria =
tekst bez linku w HTML i **pominięta** w JSON-LD (element listy bez adresu jest niepoprawny). „Powiązane usługi”
zostają w gałęzi usług z terminem; gałąź wypożyczalni używa `related_products` (sprawdzone).

### Slug `produkt` (D6)
`RentalCategory::RESERVED_SLUG` + `storableSlug()` (`app/Models/RentalCategory.php`, porównanie bez rozróżniania wielkości liter).
Panel: reguła w `RentalCategoryResource` (też bez rozróżniania wielkości liter), auto-slug z nazwy „Produkt” daje `produkt-kategoria`.
Model: `creating` (slug wygenerowany z nazwy) i `saving` (każda zmiana sluga, także przy edycji istniejącej kategorii) dopisują
`-kategoria` także dla jawnie podanego `produkt` / `Produkt` (seedery, tinker). Import katalogu
(`ImportCatalog::resolveCategory/countPlan`) szuka i tworzy po slugu **zapisanym**, a pamięta po slugu **z paczki** — kolejny
import tej samej kategorii znajduje ją zamiast tworzyć duplikat. `Page::RESERVED_SLUGS` + `wypozyczalnia` (strona o tym
slugu i tak była przysłonięta trasą; teraz panel jej nie przyjmie — **istniejąca** strona-zaślepka o tym slugu przestanie
przechodzić walidację przy następnej edycji).

**Istniejące wiersze nie są migrowane.** Kategoria, która już ma slug `produkt` (zapisana przed wprowadzeniem reguły), zachowuje go,
dopóki ktoś nie zmieni sluga — nic nie przepisuje zapisanego adresu za plecami operatora (`saving` rusza tylko zmieniony slug).
Do tego czasu trasa produktu bez kategorii ma pierwszeństwo, więc strony produktów z tej kategorii odpowiadają 404, a panel nie
zapisze tej kategorii, dopóki slug nie zostanie zmieniony. Krok dla operatora: otworzyć taką kategorię i podać inny slug.
Sprawdzenie (2026-12-22, kopia bazy podglądu, tylko odczyt): 0 z 9 kategorii ma slug `produkt`; 0 produktów wskazuje kategorię
obcej organizacji.

### Terminologia (3.1-3.3)
`App\Support\Terminology` (`app/Support/Terminology.php`): `forOrganization()` / `forBookingType()` / `forCurrentTenant()`;
warianty `product` (`item_rental`) / `service` (`time_slot`, brak tenanta, nieznany typ) / `offer` (`both`). API: `panelSingular()`,
`panelPlural()`, `cmsPlural()`, `orderItem()`, `browseLabel()`, `cartEmptyText()`, `catalogueRoute()`/`catalogueUrl()`,
`navigationGroup()`/`navigationSort()` oraz (runda poprawek) etykiety formularza i tabeli: `nameLabel()`, `typeLabel()`, `typeLockedHint()`,
`iconLabel()`, `iconHint()`, `featuresBlockLabel()`, `featuresBlockInfo()`, `featuresHeading()`. Teksty: `lang/{pl,en}/terminology.php` (klucze `panel.singular|plural.*`,
`cms.plural.*`, `order_item.*`, `browse.*`, `cart_empty.*`, `form.*`, każdy z `product|service|offer`); `match` w klasie wypisuje
każdy klucz dosłownie — test pokrycia kluczy nie zweryfikuje klucza składanego ze zmiennej.
Podłączone: `ServiceResource` (etykiety, grupa, sort; firma mieszana: „Oferta”/„Pozycja oferty”, grupa `content`, sort 1),
`ContentGridResolver::availableContentTypes` („Produkty i usługi” dla `both`), `OrderItemsRelationManager`. Usunięte:
`Organization::usesRentalTerminology()` (zastąpione; nic innego jej nie czytało) oraz klucze `cart.empty_text`, `cart.browse`,
`orders.browse`. Poprawiony błędny docblock `ServiceResource` (firma mieszana trzyma produkty wypożyczalni w tym samym zasobie,
nie w `RentalResource`). Etykiety wizyt i usług pracownika bez zmian („Usługa”).
Linki „przeglądaj ofertę” (D10): koszyk, lista zamówień, potwierdzenie rezerwacji → `Terminology::catalogueUrl()` + `browseLabel()`.

### Pozostałe powiązania
- `LinkTargetMatcher`: 3 segmenty `/wypozyczalnia/{kat}/{prod}` i `/wypozyczalnia/produkt/{prod}` → `product`; dopasowanie po slugu
  produktu, a **kategorię rozstrzyga test „w obie strony”** (wskazanie musi rozwiązać się do tej samej ścieżki). `/uslugi/{slug}`
  zostaje tolerancyjne z tego samego powodu: produkt wypożyczalni rozwiązuje się gdzie indziej, więc stary adres (404) nigdy
  nie staje się wskazaniem — świadomie, bo `url` zapisany obok wskazania zostałby martwą ścieżką.
- `LinkTargetObserver`: obserwuje `rental_category_id`; zmiana sluga kategorii już była obserwowana (`slug` na `RentalCategory`) —
  oba przypadki unieważniają cache menu (`RentalProductMenuInvalidationTest`).
- `registro-tracker.js`: `add_to_cart` czyta slug z adresu poprzedniej strony wzorcem trzech kształtów (`productSlugFromReferrer()`);
  `body.dataset.serviceSlug` opisuje stronę **bieżącą**, a koszyk to inny dokument, więc referer zostaje źródłem.
- Eager loading `category`: `ServiceController::index`/powiązane, `RentalController::index` (+ `setRelation` na stronie
  kategorii — zero zapytań), `ServiceGridQuery::resolve`, `ContentGridResolver::resolveItems`, `SitemapBuilder`, `LinkResolver`,
  `ServiceResource` (tabela), `BookingController` (wybór usługi).
- `ServiceFactory::itemRental()`: kategoria należy teraz do **tej samej organizacji** co pozycja (wcześniej: kategoria obcego
  tenanta — niewidoczne, dopóki adres nie zawierał kategorii; po tej zmianie takie dane dają 404 strony produktu).

### Testy
Nowe: `Feature/Rental/RentalProductUrlTest` (trasy, 404-ki, okruszki HTML i JSON-LD, D7, zapytanie), `RentalProductLinksQueryCountTest`
(brak N+1: indeks wypożyczalni, `/uslugi`, kategoria, powiązane, siatka CMS, mapa strony), `RentalCategoryReservedSlugTest`,
`PageReservedSlugWypozyczalniaTest`, `Feature/Catalog/CatalogImportReservedCategorySlugTest`, `Feature/Cms/RentalProductLinkTargetsTest`,
`Feature/Navigation/RentalProductMenuInvalidationTest`, `Feature/Seo/SitemapRentalProductUrlTest`,
`Feature/Storefront/BrowseLinkByTenantTypeTest`, `Unit/Support/TerminologyTest`. Zaktualizowane: etykiety (`ServiceResourceTenantLabelTest`,
`ContentGridResolverTest`) i wszystkie testy z adresem produktu wypożyczalni. Każdy nowy test falsyfikowany mutacją kodu
(trasa bez powiązania zawężonego, brak `abort_if`, brak `with('category')` w 5 miejscach, obserwator bez `rental_category_id`,
matcher bez 3 segmentów, brak sufiksu sluga, importer bez sufiksu, okruszek z linkiem do nieaktywnej kategorii).

### Runda poprawek po przeglądzie kodu i bezpieczeństwa (2026-12-22)

Decyzje z tabeli bez zmian; poprawiono wykonanie.

| Co | Zmiana | Dlaczego |
|---|---|---|
| Kategoria obcego tenanta | `Service`: strażnik `rental_category_id` także przy `creating` (`assertCategoryBelongsToOrganization`, porównanie jako `int`); `ServiceResource`: reguła `Rule::exists('rental_categories','id')->where('organization_id', tenant ?? -1)` na polu kategorii; `LinkResolver::loadProducts`: kategoria dociągana z jawnym `where rental_categories.organization_id` (jak `SitemapBuilder`) | slug obcej kategorii wchodził do adresu publicznego; opcje selecta były zawężone, ale zgłoszone `id` nie było sprawdzane |
| Jeden adres i jedna trasa | `Service::publicCategory()` = kategoria, która należy do adresu (rental + `rental_category_id` + ta sama organizacja), inaczej `null`; używają jej `publicUrl()`, `ServiceBreadcrumbs` i `showUncategorisedRentalProduct` | wiersz sprzed strażnika z obcą kategorią: `publicUrl()` dawał `/wypozyczalnia/produkt/x`, a trasa odrzucała go (`rental_category_id !== null`) — strona linkowała pod adres, który odpowiadał 404 |
| Slug `produkt` | patrz „Slug `produkt`” wyżej: `saving`, porównanie bez wielkości liter, wiersze istniejące nie są migrowane | `update` omijał strażnika, `Produkt` go przechodził |
| Etykiety | `Terminology::form.*` (`nameLabel()`… `featuresHeading()`), podłączone w `ServiceResource` (kolumna i pole nazwy, typ + podpowiedź, ikona + podpowiedź, blok „cechy” w kreatorze treści z domyślnym nagłówkiem); zostają „usługa” teksty tylko dla usług z terminem (cena, czas trwania, „Co zawiera usługa” w zakładce Treść) i „Opis produktu” (ogólna etykieta sekcji, przypięta testami układu) | czysta wypożyczalnia widziała „Nazwa usługi” w kolumnie i polu |
| Mapa strony | `SitemapCacheObserver` dopięty do `Service` i `RentalCategory`; `saved` czyści cache tylko po zmianie `slug`/`is_active`/`published_at`/`rental_category_id`/`service_type` (produkt) albo `slug`/`is_active` (kategoria), `created`/`deleted` zawsze | adres produktu zależy od sluga kategorii, a mapa żyje w cache godzinę |
| Drobiazgi | `publicUrl()` bez sluga (kolumna nullable) wraca do `id` jak dawna karta (adres 404, ale lista się renderuje); usunięty przestarzały akapit „Known narrow gap” i martwe statyczne `$navigationGroup`/`$navigationSort` w `ServiceResource` (Filament czyta je tylko przez `getNavigationGroup()`/`getNavigationSort()`, nadpisane); JSON-LD dostaje gotowe okruszki (`listItems($trail)`) zamiast liczyć je drugi raz | |

Testy dodane w tej rundzie: `Rental/RentalCategoryTenantGuardTest` (zapis create/update, wiersz sprzed strażnika: `publicUrl()`,
trasa, okruszki, lista, `LinkResolver`, matcher, mapa strony, JSON-LD, brak sluga), `Filament/ServiceFormForeignCategoryTest`
(panel: obca i nieistniejąca kategoria odrzucone, własna i brak przechodzą), `Seo/SitemapCacheInvalidationTest`,
`Filament/ServiceResourceTenantWordingTest` (kolumna i pola dla trzech `booking_type`, pl i en), `Filament/ServiceResourceListQueryCountTest`;
rozszerzone: `RentalCategoryReservedSlugTest` (update, wielkość liter, wiersz istniejący), `RentalProductLinksQueryCountTest`
(krok wyboru usługi w kreatorze rezerwacji, menu z wieloma linkami do produktów). Test „3 segmenty, produkt dobry, kategoria zła →
`null`” już istniał (`RentalProductLinkTargetsTest::test_the_matcher_refuses_a_path_that_would_not_resolve_back_to_itself`).
Mutacje nowych strażników (harness `p3fix-mut.py`): strażnik bez `creating`, `publicCategory()` bez sprawdzenia
organizacji, trasa „bez kategorii” ze starą regułą, porównanie sluga z uwzględnieniem wielkości liter, `saving` usunięty, obserwator
niepodpięty do `Service`/`RentalCategory`, `rental_category_id` poza obserwowanymi, brak `created`, kolumna z powrotem na sztywno,
brak `with('category')` w tabeli / kreatorze / `LinkResolver`, `publicUrl()` bez zapasowego `id` — każda czerwona (usunięcie samego
`where` z `LinkResolver` zostaje zielone z założenia: `publicCategory()` jest drugą warstwą tego samego zabezpieczenia; to samo dotyczy
reguły `Rule::exists` na polu kategorii — Select z relacją i `preload()` już sam odrzuca identyfikator spoza swoich, zawężonych do
tenanta opcji, więc test panelu zostaje zielony także bez tej reguły. Reguła przypina sprawdzenie do organizacji jawnie, niezależnie
od ambientowego scope'u, i jest zamierzoną nadmiarowością).
