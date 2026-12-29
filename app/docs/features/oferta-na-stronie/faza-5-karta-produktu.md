# Faza 5 — Karta produktu w siatkach: analiza UI i przeprojektowanie

**Status:** ✅ zmergowana 2026-12-23 (PR #336–#338). Właściciel wybrał cztery style: **A Miękki,
B Techniczny, C Katalogowy, E Budowlany** (D i F odpadają); opis w sekcji „Cztery style: analiza
i kontrakt". Decyzja o fazie: 2026-12-20.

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
- **5.2 Komponenty** `x-product-grid` i `x-product-card` w czterech stylach, wybór stylu dla całej strony
  i osobno w bloku — sekcja „Cztery style: analiza i kontrakt".
- **5.3 Migracja** wszystkich list produktów (blok Siatka treści, `/uslugi`, `/wypozyczalnia`, strona
  kategorii, krok 1 kreatora rezerwacji); `x-ios.service-card` usunięty.
- **5.4 Dostępność i jakość:** WCAG 2.2 AA (kontrast, fokus, cała karta jako jeden link bez zagnieżdżonych
  linków), stałe proporcje zdjęcia (brak skoku układu), sprawdzenie na telefonie, tablecie i komputerze.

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

## Cztery style: analiza i kontrakt (2026-12-23)

**Co zmienił wybór czterech stylów zamiast jednego:**

| Plan wcześniej | Problem | Teraz |
|---|---|---|
| Jeden komponent karty, siatka bez zmian | Styl decyduje też o odstępach: Techniczny ma wspólne linie i odstęp 0, Katalogowy 2 kolumny na telefonie. Wspólne linie w rzędzie (`subgrid`) wymagają współpracy siatki z kartą | Para `x-product-grid` + `x-product-card`; siatka zna styl, motyw i liczbę kolumn |
| Układy siatka / rząd / kompakt | Kandydat poziomy (F) odpadł | Tylko siatka; kompakt powstanie w fazie 4, jeśli rzędy kategorii będą go potrzebować |
| Wygląd wybierany w bloku | `/wypozyczalnia` i `/uslugi` nie mają bloku, a mieszanie stylów na jednej stronie wygląda jak błąd | Styl domyślny w Ustawieniach → Wygląd; blok domyślnie „Jak na całej stronie", można go zmienić |
| Ustawienie w „Wygląd marki" | Strona wymaga modułu `design`, którego część firm (też `firma`) nie ma | Zakładka „Wygląd" w Ustawieniach systemu, dostępna dla wszystkich |
| Motyw = „Styl kart" | Styl i kolorystyka to dwie różne rzeczy | `service_card_variant` zostaje kolorystyką (bez zmiany danych), styl to nowe pole `product_card_style` |
| Przycisk „Zobacz szczegóły" zawsze | Techniczny ma tylko strzałkę | Wyjątek od decyzji 2 z 2026-10-15 przyjęty z wyborem stylu; nazwą linku jest nazwa produktu |

Faza 4 (rzędy kategorii), 6 i 8 korzystają z tej samej pary komponentów, więc wybór stylu nie zmienia ich planu.

### Nazwy

| Panel (pl) | Kod (`App\Enums\ProductCardStyle`) | Kandydat |
|---|---|---|
| Miękki (domyślny) | `soft` | A |
| Techniczny | `technical` | B |
| Katalogowy | `catalog` | C |
| Budowlany | `industrial` | E |

Nieznana lub pusta wartość = `soft`. Klasy CSS: `product-card`, `product-card--soft` itd.

### Kolejność rozstrzygania

- **Styl:** `product_card_style` w bloku → `appearance.product_card_style` → `soft`.
- **Kolorystyka:** „Jasny" / „Ciemny" z bloku → z tła sekcji. Zdjęcie **nie** przełącza już karty na ciemną.
  Budowlany jest ciemny w obu kolorystykach; na ciemnym tle ma jaśniejszy panel i obwódkę.

### Treść karty

| Element | Wypożyczenie | Usługa z terminem |
|---|---|---|
| Nazwa | rodzaj (tekst przed marką, do 36 znaków) + model (marka i reszta, do 45); bez marki cała nazwa jako model | cała nazwa |
| Parametry | 1. wybór sprzedawcy: oznaczone parametry + dodatkowe punkty, które nie powtarzają wypełnionego parametru z tabeli (razem do 4); 2. gdy nic nie wybrano: pierwsze 2 (Miękki, Katalogowy) lub 3 (Techniczny, Budowlany); 3. gdy nie ma nic: krótki opis | czas trwania + punkty; bez nich krótki opis |
| Kaucja | tylko Techniczny | — |
| Cena | „130 zł brutto / doba", niżej „od 14 dni: 56 zł / doba", gdy obie wartości są i stawka jest niższa (próg 1 dzień: od razu niższa stawka); grosze tylko gdy nie są zerowe; „na zapytanie" bez kwoty | „od 200 zł" lub „200 zł" |
| Odznaka | „Polecane" | „Polecane" |
| Dostępność | 0 dziś: „Obecnie niedostępne". Firma ma co najmniej dwa oddziały i klient jeden wybrał: „Dostępne: N szt." w tym oddziale. W pozostałych przypadkach nic | — |

Liczba sztuk bez wybranego oddziału nie jest pokazywana: jest orientacyjna i nie było jej na wybranych
projektach. Po wyborze oddziału zostaje, bo na niej opiera się ścieżka klienta z wieloma oddziałami
(`docs/business/customer-journey-locations.md`). Zbiorcze liczenie (`TileAvailability`, kontrolery) bez zmian.
Odznaki „Nowość" i „Promocja" — faza 8 (zasady promocji); zapytanie per karta jest zabronione (N+1).

### Kontrakt w kodzie

- `App\Support\Storefront\ProductCardData::fromService(Service, ProductCardStyle): self` — obiekt tylko do odczytu,
  bez zapytań do bazy: `url`, `kind` (?rodzaj), `model`, `photoUrl` (?), `photoIsCutout`, `rows`
  (`list<array{label:?string,value:string}>`), `excerpt` (?), `priceAmount` (?), `priceUnit` (?), `pricePrefix` (?),
  `longRate` (?gotowy tekst: `prefix`, `amount`, `suffix`), `onRequest`, `isFeatured`.
  Kaucja jest zwykłym wierszem na końcu `rows`.
- `App\Support\Storefront\BrandContrast::cssVariables(string $hex): string` — kolory z marki z kontrastem co najmniej
  4,5:1: `--brand-fill`, `--brand-on-fill`, `--brand-ink` (tekst na jasnym), `--brand-ink-dark` (tekst na ciemnym),
  `--brand-tint`, `--brand-tint-dark`. Wstrzykiwane w `layouts/app.blade.php` obok obecnych.
- `services.featured_image_is_cutout` (nullable) — zdjęcie na białym tle. Liczone z jasności krawędzi przy zmianie
  zdjęcia (panel i import), `null` = nieznane = kadr wypełniony. Zdjęcia powyżej ok. 12 mln pikseli i WebP dają `null`
  (pierwsze: pamięć przy zapisie, drugie: GD w obrazie Dockera nie ma obsługi WebP). Dla istniejących zdjęć:
  `php artisan products:detect-cutouts` — uruchomić raz po wdrożeniu. Czytanie pliku przy renderowaniu jest zabronione.
- `<x-product-grid :style :theme :columns>` → `<x-product-card :service :available-quantity>`; karta dziedziczy
  styl i motyw z siatki (`@aware`). `:linked="false"` w kreatorze rezerwacji, gdzie kafelek jest etykietą pola wyboru.
- Kolumny liczą się z szerokości siatki (`auto-fill`), nie okna — strona kategorii ma panel boczny. Katalogowy: 2 na telefonie.
- Najechanie tylko w `@media (hover: hover)`; `prefers-reduced-motion` wyłącza ruch. `subgrid` w `@supports`,
  bez niego karta układa się w kolumnę z przyciskiem na dole.

**Świadomie poza tą fazą:** `srcset` i miniatury (projekt nie ma przetwarzania zdjęć; pliki mają 170–1100 kB),
ręczna zmiana kadru zdjęcia w formularzu, dodatkowe układy.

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
  dziś w `tests/Feature/Storefront/ProductCardThemeTest.php` (stary kafelek usunięty w 5.2).

## Karta z ceną na stronie produktu (2026-12-29)

Od szerokości `lg` karta z ceną, koszykiem i kalendarzem zostaje na ekranie przy przewijaniu. Bywa wyższa niż ekran, więc podąża za
kierunkiem: w dół zatrzymuje się dolną krawędzią nad dołem okna, w górę górną krawędzią pod nagłówkiem.

- Element ma `data-sticky-follow` (`resources/js/sticky-follow.js`) i zwykłe `sticky` jako działanie bez skryptu.
- Jego rodzic musi mieć `lg:self-stretch`. Siatka ma `items-start`, a bez rozciągnięcia rodzic jest tak wysoki jak karta i `sticky`
  nie ma się gdzie przesunąć. Tak było do 2026-12-29: karta odjeżdżała razem z treścią.
- Rozmiary skrypt czyta przy zmianie rozmiaru, nie przy każdym przewinięciu.

## Testy (minimum)
Każdy styl × kolorystyka: nazwa, cena, jeden link, `alt`, brak koszyka i telefonu. Kolejność wyboru stylu (blok →
ustawienie → domyślny, nieznana wartość). Podział nazwy, wiersze parametrów, cena z groszami i „na zapytanie".
Kontrast wyliczony dla jasnych, ciemnych i skrajnych kolorów marki. Zdjęcie na białym tle i zdjęcie z tłem.
Brak dodatkowych zapytań na kartę. Dostępność w wybranym oddziale: te same liczby co dotąd w danych widoku.

## Poza zakresem
Strona szczegółu produktu (osobny projekt).
