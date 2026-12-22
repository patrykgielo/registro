# Faza 3 — Nazewnictwo per branża (Produkty / Usługi) i adresy

**Status:** ✅ zaimplementowana (2026-12-22, gałąź `feature/offer-phase3-terminology-urls`) — sekcja „Implementacja” na końcu.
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
| `/wypozyczalnia/produkt/{service:slug}` | `rental.product.uncategorised` | `ServiceController::showUncategorisedRentalProduct` — 404, gdy pozycja ma kategorię albo nie jest produktem wypożyczalni |
| `/wypozyczalnia/{category:slug}/{service:slug}` | `rental.product` | `ServiceController::showRentalProduct` — `{service}` wiązany **przez** `RentalCategory::services()` |
| `/uslugi/{service:slug}` | `service.show` | `ServiceController::show` — `abort_if` produkt wypożyczalni (D3) |

Kolejność ma znaczenie: literalny segment `produkt` przed `{category}/{service}` (stąd rezerwacja slugu, D6). Powiązanie
zawężone to **automatyczne** zawężanie Laravela (`{service:slug}` pod `{category:slug}` → relacja `services()` od nazwy parametru
w liczbie mnogiej) — `->scopeBindings()` w trasie jest jawnym potwierdzeniem, nie wymogiem; `RentalCategory::services()` ma
`where service_type = item_rental`, więc usługa z terminem (nawet z zabłąkanym `rental_category_id`) też daje 404. Kategoria
nieaktywna **nie** blokuje trasy produktu (D7; `RentalController::showCategory` nadal ją blokuje dla własnej strony).
Dodatkowy `abort_unless` na zgodność `rental_category_id` jest pasem bezpieczeństwa na wypadek zmiany tego powiązania.

`PageTypeComposer`: `rental.product*` → `service`. Formularz zapytania `POST /uslugi/{service:slug}/zapytaj` **zostaje** —
to akcja formularza, nie strona; klient ani wyszukiwarka nigdy nie widzą jej adresu, a zmiana wymagałaby trzeciej trasy
bez żadnej korzyści (test: `RentalProductUrlTest::test_the_price_inquiry_post_still_accepts_a_rental_item`).

### Okruszki (3.4)
`App\Support\Seo\ServiceBreadcrumbs` — jedna ścieżka dla widocznego `<nav>` i dla JSON-LD (`for()` / `listItems()`):
produkt wypożyczalni Start → Wypożyczalnia → [Kategoria] → Produkt, usługa Start → Usługi → Usługa. Nieaktywna kategoria =
tekst bez linku w HTML i **pominięta** w JSON-LD (element listy bez adresu jest niepoprawny). „Powiązane usługi”
zostają w gałęzi usług z terminem; gałąź wypożyczalni używa `related_products` (sprawdzone).

### Slug `produkt` (D6)
`RentalCategory::RESERVED_SLUG` + `storableSlug()` (`app/Models/RentalCategory.php:21,53`). Panel: reguła w
`RentalCategoryResource` (bez rozróżniania wielkości liter), auto-slug z nazwy „Produkt” daje `produkt-kategoria`. Model:
hak `creating` dopisuje `-kategoria` także dla jawnie podanego `produkt` (seedery, tinker). Import katalogu
(`ImportCatalog::resolveCategory/countPlan`) szuka i tworzy po slugu **zapisanym**, a pamięta po slugu **z paczki** — kolejny
import tej samej kategorii znajduje ją zamiast tworzyć duplikat. `Page::RESERVED_SLUGS` + `wypozyczalnia` (strona o tym
slugu i tak była przysłonięta trasą; teraz panel jej nie przyjmie — **istniejąca** strona-zaślepka o tym slugu przestanie
przechodzić walidację przy następnej edycji).

### Terminologia (3.1-3.3)
`App\Support\Terminology` (`app/Support/Terminology.php`): `forOrganization()` / `forBookingType()` / `forCurrentTenant()`;
warianty `product` (`item_rental`) / `service` (`time_slot`, brak tenanta, nieznany typ) / `offer` (`both`). API: `panelSingular()`,
`panelPlural()`, `cmsPlural()`, `orderItem()`, `browseLabel()`, `cartEmptyText()`, `catalogueRoute()`/`catalogueUrl()`,
`navigationGroup()`/`navigationSort()`. Teksty: `lang/{pl,en}/terminology.php` (klucze `panel.singular|plural.*`,
`cms.plural.*`, `order_item.*`, `browse.*`, `cart_empty.*`, każdy z `product|service|offer`); `match` w klasie wypisuje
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
