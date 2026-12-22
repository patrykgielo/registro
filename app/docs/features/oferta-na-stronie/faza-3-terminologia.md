# Faza 3 — Nazewnictwo per branża (Produkty / Usługi) i adresy

**Status:** 🟡 w realizacji (2026-12-22, gałąź `feature/offer-phase3-terminology-urls`).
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
