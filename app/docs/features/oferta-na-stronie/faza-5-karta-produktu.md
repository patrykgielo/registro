# Faza 5 — Karta produktu w siatkach: analiza UI i przeprojektowanie

**Status:** 🔵 zaplanowana (dalszy etap, decyzja właściciela 2026-12-20). Podstawa projektowa
ustalona 2026-12-22: karta `ProductCard/Offer` z Rental Web Kit (sekcja „Podstawa projektowa").

## Cel biznesowy

Obecna karta (`resources/views/components/ios/service-card.blade.php`) jest nieczytelna:
zdjęcie tylko jako przyciemnione tło, na pierwszym planie ogólna ikona, dużo danych, brak `<img>`
z ALT (zdjęcie niewidoczne dla Google). Właściciel: „do przerobienia na coś nowoczesnego albo
do wyrzucenia". Karta ma się dać ocenić w sekundę.

## Podstawa projektowa (decyzja właściciela 2026-12-22)

Faza 5 **nie zaczyna od nowego researchu**. Bazą jest karta zaprojektowana i zaakceptowana
w październiku 2026 w projekcie `astro-figma-prototype` (Rental Web Kit):

- Opis i węzły Figmy: `astro-figma-prototype/design/claude/rental-web/17-offer-sections.md`
  (komponent `ProductCard/Offer`, zestaw 572:12973; sekcje `FeaturedEquipment/Offer`,
  `CategoryProductRows`, `CatalogPreview`, `MachineSpotlight`; strona „Offer Prototypes").
- Research, na którym stoi: 207 stron wypożyczalni, z tego 69 z produktami na stronie głównej
  (`astro-figma-prototype/design/claude/archive/market-benchmark-2026-10.md`). Karty: cena 50/69,
  cała karta-link 31, przycisk 23, kaucja 13, druga stawka 8, koszyk 9, telefon 2; najczęściej
  siatka po 4 w rzędzie.
- Warianty `ProductCard/Offer`: układ **Grid** / **Horizontal** (rząd) / **Compact** × motyw
  **jasny / ciemny** × stan zwykły / najechanie. Elementy włączane: odznaka, kategoria nad
  nazwą, 3 parametry, druga stawka, kaucja, przycisk.
- Budowa karty: zdjęcie w ramce (stałe proporcje) z odznaką → kategoria → nazwa (stała
  wysokość 2 linii — równe karty w rzędzie) → 3 parametry → linia → cena brutto „X zł / doba"
  z etykietą podatku, druga stawka, kaucja → przycisk „Zobacz szczegóły" (Compact: sama strzałka).
- Zachowanie: najechanie i fokus unoszą kartę o 4 px, zdjęcie powiększa się ×1,06 w ramce,
  300 ms; bez animacji przy `prefers-reduced-motion`.

**Decyzje z 2026-10-15 (obowiązują w tej fazie):**
1. Na karcie **bez telefonu i koszyka** — jedyny cel karty to strona produktu.
2. **Cała karta jest linkiem** do strony produktu, z przyciskiem „Zobacz szczegóły".
3. Na karcie **tylko cena brutto za dobę** (z etykietą podatku); netto i brutto razem dopiero
   na stronie produktu.

## Zakres
- **5.1 Przeniesienie `ProductCard/Offer` na Registro** (`frontend-ui-architect`):
  1. Mapa danych: które pola karty Registro ma (parametry z `highlight` w `metadata.specs`,
     druga stawka, kaucja, kategoria, cena brutto / netto, dostępność, odznaki z Fazy 1) —
     i ile produktów na tenancie `firma` je wypełnia. Braki → raport „co dodać w danych".
  2. Różnice względem dzisiejszej karty (`ios/service-card`): co znika (np. koszyk, ikona na
     pierwszym planie), co dochodzi, co zmienia miejsce.
  3. Makieta w wyglądzie Registro (kolory, typografia, tryb ciemny, polskie teksty) — trzy
     układy × dwa motywy, na prawdziwych produktach — **do akceptacji właściciela przed kodem**.
  Nowy research tylko wtedy, gdy mapa danych pokaże lukę, której kit nie rozwiązuje.
- **5.2 Komponent** `x-product-card` (nowy) z wariantami z kitu: siatka (Grid), rząd
  (Horizontal), kompakt (Compact — rzędy kategorii z Fazy 4, koszyk, rekomendacje); motyw
  jasny / ciemny wybierany w bloku (to zamyka usterkę 5.0); `<img>` z `alt`, `loading="lazy"`, `srcset`; odznaki „Nowość" (z Fazy 1),
  „Promocja" (z Fazy 1/8), „Polecane"; stan dostępności z `availableQuantity` (dziś siatka
  CMS go nie przekazuje — zbiorcze pobranie przez `RentalAvailabilityService::availabilityForServices()`).
- **5.3 Migracja** wszystkich miejsc użycia `x-ios.service-card` (siatka CMS, `/uslugi`,
  `/wypozyczalnia`, podobne, rekomendacje); stary komponent usunięty.
- **5.4 Dostępność i jakość:** WCAG 2.2 AA (kontrast, focus, cała karta jako jeden link bez
  zagnieżdżonych linków), CLS przez stałe proporcje zdjęcia, test wizualny na mobile.

## Znana usterka obecnej karty (przed przeprojektowaniem)

- **5.0 „Styl kart: jasny” jest ignorowany** (zgłoszone przez właściciela 2026-12-21). Blok
  Siatka treści przekazuje wybór do karty (`content-grid.blade.php`, `service_card_variant` →
  `<x-ios.service-card :variant>`), ale karta wymusza ciemny wygląd, gdy produkt ma zdjęcie:
  `resources/views/components/ios/service-card.blade.php:65`
  `$isDark = $variant === 'dark' || $featuredImage;`. Na tenancie `firma` wszystkie produkty mają
  zdjęcia, więc „jasny” nigdy nie działa. Plan (2026-12-22): poprawka jako pierwszy krok fazy — wybór
  z bloku wygrywa nad zdjęciem — a w nowej karcie motyw jest osobnym wariantem (5.2).

## Testy (minimum)
Render z ALT i ceną brutto dla obu typów; brak przycisku koszyka i telefonu na karcie;
motyw jasny przy produkcie ze zdjęciem; produkt bez zdjęcia — placeholder z ALT nazwy; „na zapytanie";
brak zagnieżdżonych `<a>`; snapshot HTML kluczowych wariantów.

## Poza zakresem
Strona szczegółu produktu (osobny projekt).
