# Faza 3 — Nazewnictwo per branża (Produkty / Usługi) i adresy

**Status:** 🔵 zaplanowana. Wymaga decyzji właściciela co do adresów (sekcja „Analiza URL").

## Cel biznesowy

Wypożyczalnia sprzedaje produkty, salon — usługi. Dziś produkty wypożyczalni nazywają się na
stronie „Usługi" (okruszki, adres `/uslugi/…`, typ treści w bloku), co myli klienta i osłabia SEO.
Nazwa ma wynikać z typu tenanta, w panelu i na stronie.

## Stan dziś (zmierzony na `develop` @ 1554ca4)

- Panel już przełącza etykiety w jednym zasobie: `ServiceResource.php:72-95` — gdy
  `TenantFeature::currentTenant()?->booking_type === 'item_rental'` → „Produkt/Produkty", grupa
  „rentals". Tenant mieszany (`both`) celowo zostaje przy „Usługi" (docblock :54-71).
- Nieużywany mechanizm: `Organization::term($key)` (`Organization.php:331`) czyta
  `Industry::terminology()` (`app/Enums/Industry.php:77-91`; EquipmentRental: service →
  „przedmiot"). Nikt nie woła `->term(`.
- Na sztywno „Usługi": `ContentGridResolver.php:26`; `lang/pl/services.php:5,6,12,13,23,97`,
  `lang/pl/cart.php:25-26`, `lang/pl/orders.php:27`; okruszek `services/show.blade.php:32`
  zawsze „Usługi" → `/uslugi`, także dla `$isRental`. W panelu: `ServicesRelationManager.php:16,18`,
  `AppointmentResource.php:46,292,351`, `OrderItemsRelationManager.php:34`.
- Adresy publiczne: `/uslugi` i `/uslugi/{service:slug}` (`routes/web.php:132-133`) obsługują
  i usługi, i produkty; `/wypozyczalnia` i `/wypozyczalnia/{category:slug}` (:143-144). Brak
  trasy szczegółu produktu pod `/wypozyczalnia`.

## Zakres

### 3.1 Jedno źródło terminologii
`App\Support\Terminology` (albo naprawa `Organization::term()`), oparte na `booking_type`
tenanta (`item_rental` → produkt, `time_slot` → usługa, `both` → „oferta"/„produkty i usługi").
Klucze tłumaczeń z wariantami (`offer.label.rental`, `.service`, `.mixed`) w pl i en.

### 3.2 Panel
Wszystkie wskazane etykiety panelu przez 3.1 — w tym tenant mieszany (decyzja nazwy).

### 3.3 CMS
Etykieta typu treści w `ContentGridResolver` i w wyborze elementów — przez 3.1.

### 3.4 Strona klienta
Okruszki produktu wypożyczalni: Start → Wypożyczalnia → Kategoria → Produkt. Teksty koszyka,
zamówień, „Powiązane usługi" — przez 3.1.

## Analiza URL

**Panel (`/admin/services`).** Slug zasobu Filament jest ustalany przy rejestracji tras (boot),
nie per żądanie, więc slug zależny od tenanta nie jest możliwy wprost. Adres panelu nie jest
widoczny dla klientów i nie wpływa na SEO. Opcje:
1. **Zostawić `/admin/services`** (rekomendacja): zero ryzyka; zmieniają się tylko etykiety.
   Twarde odwołania do ścieżki istnieją wyłącznie w testach (`tests/Browser/TenantIsolationTest.php:86,112`,
   `tests/Feature/Security/LivewireAdminTenantIsolationTest.php:117,161,192,234`,
   `LivewireTenantReplaySameOriginTest.php:99,116-117`) i dokumentacji.
2. Neutralny slug `/admin/oferta` dla wszystkich + przekierowanie ze starego: kosmetyka, wymaga
   poprawy testów i zakładek użytkowników.
3. Dwa zasoby (produkty / usługi) — odrzucone: podwaja formularz, który dopiero przeszedł
   przebudowę na zakładki.

**Strona klienta (SEO).** Opcje dla produktów wypożyczalni:
1. **`/wypozyczalnia/{kategoria}/{produkt}`** (rekomendacja): spójne z katalogiem, okruszki
   naturalne. Wymaga: nowej trasy, 301 z `/uslugi/{slug}` dla `item_rental`, zmiany w
   `SitemapBuilder`, `ServiceController` (lub nowego kontrolera), linkach kart, mailach i
   JSON-LD; produkt bez kategorii → `/wypozyczalnia/produkt/{slug}`.
2. `/produkty/{slug}` — prostsze, ale rozjeżdża się z katalogiem.
Zmiana kategorii produktu zmienia adres → 301 ze starego (rejestr przekierowań albo rozwiązanie
po samym slugu produktu, kategoria w ścieżce tylko kosmetyczna — rekomendowane).

## Testy (minimum)
Etykiety per `booking_type` (trzy warianty) w panelu i CMS; 301 ze starego adresu; mapa strony
z nowymi adresami; parytet kluczy pl/en.

## Poza zakresem
Inne branże (Industry) poza podziałem produkt/usługa — mechanizm ma to umożliwić, ale treści
dopisuje się osobno.
