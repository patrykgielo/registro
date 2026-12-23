# Faza 5 — Karta produktu w siatkach: analiza UI i przeprojektowanie

**Status:** 🟡 w toku od 2026-12-22: 5.0 naprawione, 5.1 — pierwsza makieta
odrzucona przez właściciela (jakość UX/UI, brak wariantów stylu); po badaniu rynku gotowych jest sześciu
kandydatów A–F, czekają na wybór (bez niego nie zaczyna się 5.2). Decyzja o fazie: 2026-12-20.

## Cel biznesowy

Obecna karta (`resources/views/components/ios/service-card.blade.php`) jest nieczytelna:
zdjęcie tylko jako przyciemnione tło, na pierwszym planie ogólna ikona, dużo danych, brak `<img>`
z ALT (zdjęcie niewidoczne dla Google). Właściciel: „do przerobienia na coś nowoczesnego albo
do wyrzucenia". Karta ma się dać ocenić w sekundę.

## Podstawa projektowa (decyzja właściciela 2026-12-22)

> **Zmiana tego samego dnia:** właściciel obejrzał makietę opartą na kicie i ją odrzucił: odstępy,
> proporcje, długie nazwy, brak wyboru stylu, przycisków i reakcji na najechanie. O wyglądzie decyduje
> teraz sekcja „Badanie i kandydaci (5.1)". Z kitu zostają zakres treści karty i decyzje z 2026-10-15.

Pierwotnie bazą była karta zaprojektowana i zaakceptowana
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
  4. Badanie rynku i kandydaci stylu — sekcja „Badanie i kandydaci (5.1)".
- **5.2 Komponent** `x-product-card` (nowy) z wariantami z kitu: siatka (Grid), rząd
  (Horizontal), kompakt (Compact — rzędy kategorii z Fazy 4, koszyk, rekomendacje); motyw
  jasny / ciemny wybierany w bloku; `<img>` z `alt`, `loading="lazy"`, `srcset`; odznaki „Nowość" (z Fazy 1),
  „Promocja" (z Fazy 1/8), „Polecane"; stan dostępności z `availableQuantity` (siatka CMS przekazuje go już dziś, zbiorczo przez `TileAvailability`).
- **5.3 Migracja** wszystkich miejsc użycia `x-ios.service-card` (siatka CMS, `/uslugi`,
  `/wypozyczalnia`, podobne, rekomendacje); stary komponent usunięty.
- **5.4 Dostępność i jakość:** WCAG 2.2 AA (kontrast, focus, cała karta jako jeden link bez
  zagnieżdżonych linków), CLS przez stałe proporcje zdjęcia, test wizualny na mobile.

## 5.1 Mapa danych (tenant `firma`, 2026-12-22)

Policzone na kopii bazy: 50 produktów, wszystkie typu `item_rental` i aktywne.

| Element karty | Pole | Wypełnione | Uwagi |
|---|---|---|---|
| Zdjęcie | `featured_image` | 50/50 | część pionowa na białym tle — kadrowanie do 4:3 obcina maszynę |
| Kategoria | `rental_category_id` | 50/50 | |
| Nazwa | `name` | 50/50 | średnio 51 znaków, najdłuższa 65 |
| Parametry | `metadata.specs` | 50/50 (4–12 na produkt) | **`highlight` ma 0/50**; bywają długie wartości |
| Cena za dobę | `price_per_day` | 50/50 | brutto; „na zapytanie” 0/50 |
| Druga stawka | `price_per_day_long` + `price_threshold_days` | 50/50 | „od 14 dni: X zł / doba” zamiast „Weekend” z kitu (takiego pola nie ma) |
| Kaucja | `deposit_amount` | 50/50 | |
| Stan | `availableQuantity` | 50/50 | |
| Odznaka „Polecane” | `is_popular` | **0/50** | odznaki na makiecie są przykładowe |

**Do uzupełnienia w danych:** oznaczyć po 3 najważniejsze parametry na produkt (`highlight`)
i wybrać produkty polecane. Część zdjęć pokazuje inny model niż nazwa (np. „PFT G4 X” ma zdjęcie
PFT Ritmo L, „Honda EU 22i” zdjęcie EU 2000i) — do podmiany.

**Różnice pierwszej (odrzuconej) makiety względem kitu**, wymuszone przez dane:
- parametry jako wiersze „etykieta — wartość” (kit: ikona + sama wartość; u nas parametry nie mają ikon);
- gdy żaden parametr nie ma `highlight`, karta bierze pierwsze trzy;
- nazwa: 2 linie w siatce 3-kolumnowej, 3 linie w 4 kolumnach i w kompakcie;
- zdjęcie pionowe jest wpisane w ramkę na białym tle, pozostałe wypełniają ramkę;
- plakietka stanu leży na zdjęciu.

**Propozycja do akceptacji właściciela (wyjątek od decyzji 2 z 2026-10-15):** na telefonie układ
„rząd” ma mniejsze zdjęcie i nie pokazuje parametrów ani przycisku „Zobacz szczegóły”; cała karta
pozostaje linkiem. Bez zgody przycisk zostaje.

**Względem dzisiejszej karty:** znikają ikona, opis, powtórzona cena i lista „✓”; dochodzą kategoria,
druga stawka i kaucja; zdjęcie przechodzi z tła na pierwszy plan.

Makieta i kandydaci są prywatni; link jest w zgłoszeniu ClickUp 123k99d43mm.

## Badanie i kandydaci (5.1)

**Jak badano (2026-12-22):** 18 list produktów z 17 firm zmierzonych automatycznie w oknie 1440 px (siatka,
odstępy, zaokrąglenia, kadr, typografia, przyciski, reakcja na najechanie, telefon 390 px), trzy kolejne
(Ramirent FI, Galaxus, Coolblue) obejrzane ręcznie. Wypożyczalnie z PL, NL, BE, DE, FR, UK, SE i FI oraz
europejskie sklepy techniczne. Część serwisów (m.in. Kiloutou, Contorion, Screwfix) blokuje automaty
i nie została zmierzona. Z USA obejrzano ręcznie tylko United Rentals: karta z numerem katalogowym,
nazwą i przyciskiem, bez parametrów, a cena dopiero po podaniu lokalizacji. Próba jest dobrana, nie losowa.

| Temat | Pomiar | Zasada dla karty |
|---|---|---|
| Długie nazwy | Ramirent, Festool, Galaxus i Bosch rozdzielają rodzaj i model; Grover i Speedy ucinają | rodzaj małym pismem, model grubo, **bez ucinania** |
| Rząd | 16/18 list ma karty równej wysokości | wspólne linie nazwy, parametrów, ceny i przycisku (CSS `subgrid`), bez sztywnej rezerwy na linie |
| Odstępy | między kartami 0–33 px, 16 z 18 list w zakresie 16–33 px | 24 px między kartami, 12–18 px między grupami, 2–6 px w grupie |
| Zdjęcie | zwykle 40–55% wysokości karty | stały kadr; zdjęcie na białym tle: `contain` + `mix-blend-mode: multiply` na szarej podkładce; pozostałe: `cover` |
| Parametry | 0–3 na karcie; Baymard zaleca 1–3, te same na sąsiednich kartach | 2–3; nic nie jest ucinane, długa etykieta przechodzi do drugiej linii |
| Rogi | proste 10/18, 8–15 px 6/18, od 16 px 2/18 | styl do wyboru |
| Przycisk | 38–56 px | co najmniej 44 px |
| Najechanie | na 7/18 list automat nie wykrył reakcji karty | reaguje cała karta; nic ważnego nie zależy od najechania |

**Podział nazwy działa bez nowych danych:** `services.brand` jest wypełnione na 50/50 produktach i marka
występuje w każdej nazwie po rodzaju maszyny. Rodzaj = tekst przed marką (do 36 znaków), model = marka
i reszta (do 45). Gdy marki brak albo nie ma jej w nazwie, karta pokazuje całą nazwę jako model.

| Kandydat | Kształt | Przycisk | Najechanie |
|---|---|---|---|
| A Miękka | 20 px, cień, parametry na szarym panelu | tonalny, pełna szerokość | uniesienie 4 px, cień, zbliżenie zdjęcia |
| B Techniczna | 0 px, wspólne linie zamiast odstępów, tabela z kaucją | kwadrat ze strzałką | ramka 2 px, strzałka na kolorze marki |
| C Katalog | bez ramki, kadr 1:1, 8 px | tekst ze strzałką | podkreślenie nazwy, ciemniejsza podkładka |
| D Cennik | 12 px, linia | obrys | ramka i wypełnienie przycisku |
| E Budowlana | 4 px, ciemny panel | pas na całą szerokość | pas wypełnia się kolorem marki |
| F Pozioma | 16 px, zdjęcie z lewej, cena i przycisk pod linią, 2 w rzędzie | pełny | tło karty, ciemniejszy przycisk |

D pokazuje obok siebie cenę za dobę i stawkę od 14 dni (wzór: Loxam). Cena wszędzie z dopiskiem
„brutto". Każdy kandydat ma wersję jasną, ciemną i telefon; w jasnej są też karty bez zdjęcia, bez
parametrów i z ceną na zapytanie. Osobna tablica pozwala mieszać rogi, obwódkę, przycisk, najechanie, kadr i kolor marki.

**Do rozstrzygnięcia w 5.2:**
- układ telefonu przez container queries (na makiecie to osobna klasa), najechanie tylko w `@media (hover:hover)`;
- sprawdzenie w Safari i Firefoksie: `subgrid` i `mix-blend-mode` obejrzano tylko w Chrome;
- rozpoznanie zdjęcia na białym tle (propozycja: jasność krawędzi liczona przy wgrywaniu, z ręczną zmianą);
- kandydat B ma samą strzałkę zamiast przycisku „Zobacz szczegóły" — jego wybór wymaga wyjątku od decyzji 2
  z 2026-10-15;
- kolor przycisku z koloru marki: `#6366f1` z bielą ma 4,47:1, poniżej wymaganych 4,5:1, więc potrzebny jest
  przyciemniony wariant, a dla jasnych marek ciemny tekst;
- kandydaci nie pokazują dostępności, bo bez wybranych dat jest ona tylko orientacyjna.

## Usterka obecnej karty naprawiona przed przeprojektowaniem

- **5.0 „Styl kart: jasny” był ignorowany** (zgłoszone przez właściciela 2026-12-21, naprawione
  2026-12-22). Karta wymuszała ciemny wygląd, gdy produkt miał zdjęcie, a blok Siatka treści
  przekazywał dla „Jasny” tę samą wartość `default`, którą karta dostaje, gdy nikt nic nie wybrał.
  Na tenancie `firma` wszystkie produkty mają zdjęcia, więc „jasny” nigdy nie działał.
  Od poprawki zapisana w bloku wartość `default` trafia do karty jako `variant="light"` (wartości
  opcji i dane bez zmian). `light` wygrywa nad zdjęciem: biała karta, zdjęcie jako `<img>` 4:3 z
  `alt` i `loading="lazy"` w miejscu ikony, odznaka „Polecane” na zdjęciu, bez tła i nakładki.
  „Automatyczny”, miejsca bez wariantu (`/wypozyczalnia`, strona kategorii) i `dark` działają jak
  przed poprawką — karta ze zdjęciem jest ciemna. W nowej karcie motyw jest osobnym wariantem (5.2).
  Pliki: `components/ios/service-card.blade.php`, `components/content-blocks/content-grid.blade.php`,
  `app/Filament/Support/BuilderBlocks.php` (podpowiedź pola). Testy:
  `tests/Feature/Storefront/ServiceCardLightStyleTest.php`.

## Testy (minimum)
Render z ALT i ceną brutto dla obu typów; brak przycisku koszyka i telefonu na karcie;
motyw jasny przy produkcie ze zdjęciem; produkt bez zdjęcia — placeholder z ALT nazwy; „na zapytanie";
brak zagnieżdżonych `<a>`; snapshot HTML kluczowych wariantów.

## Poza zakresem
Strona szczegółu produktu (osobny projekt).
