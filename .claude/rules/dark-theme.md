---
paths:
  - "resources/css/**"
  - "resources/views/**"
  - "resources/js/**"
---

# Dark Theme Rules - CRITICAL

## KLUCZOWE ROZRÓŻNIENIE

**"Dark mode" w tym projekcie = ciemne tło sekcji, NIE systemowy dark mode!**

| Termin | Znaczenie |
|--------|-----------|
| **Dark theme/mode** | Sekcje z ciemnym tłem (tokeny `--color-dark-bg`, `--color-dark-bg-raised`) |
| **NIE** `prefers-color-scheme: dark` | Strona publiczna nie ma przełącznika dark/light |
| **NIE** systemowy dark mode | Nie reagujemy na ustawienia systemu |

Panele Filament mają własny tryb ciemny (`->darkMode(true)`, klasa `.dark` na `<html>`). To osobny
temat: ten plik dotyczy strony publicznej.

---

## Kolory ciemnych sekcji — STAN FAKTYCZNY

Wszystko poniżej odczytane z `resources/css/design-tokens.css` (blok „Dark sections”). **Nie wpisuj tu
wartości, której nie da się znaleźć `grep`em w `resources/`.**

| Element | Token | Wartość | sRGB |
|---------|-------|---------|------|
| Tło sekcji | `--color-dark-bg` | `oklch(15% 0.01 250)` | ~rgb(10, 13, 16) |
| Tło kafelka/karty | `--color-dark-bg-raised` | `oklch(20% 0.01 250)` | **rgb(19, 22, 26)** |
| Tekst | `--color-dark-text` | `oklch(100% 0 0)` | `#FFFFFF` |
| Tekst przyciszony | `--color-dark-text-muted` | `oklch(70% 0.01 250)` | ~rgb(163, 167, 172) |
| Akcent (dziś nieczytany) | `--color-dark-accent` | `oklch(65% 0.2 250)` | ~rgb(0, 145, 255) po przycięciu do sRGB |

**`--color-dark-accent` to nie jest `#0AB1EA`.** Token daje nasycony niebieski, a `#0AB1EA` to cyjan
(po przeliczeniu `oklch(71% 0.14 231)`). Tokenu nie czyta dziś żaden widok ani arkusz. Linki w treści na ciemnym tle
biorą literał `#0AB1EA` z `prose-typography.css`, a kilka widoków wpisuje go wprost (`text-[#0AB1EA]`).
Zanim użyjesz „akcentu”, sprawdź `grep`em, który z tych dwóch kolorów ma sąsiedni element.

### PUŁAPKA: tło ciemnej karty NIE jest czernią

Licząc kontrast warstw półprzezroczystych (`text-white/80`, `bg-white/10`, `bg-black/60`)
**spłaszcz je nad realnym tłem z tabeli wyżej**, nie nad `#000000`. Przyjęcie czerni daje
wynik zawyżony i fałszywie zielony.

Zmierzone 2026-08-29 na badge'u `code` w `x-ios.location-card`: licząc na `#000000` wychodzi
11,39:1, licząc na `rgb(19,22,26)` — **9,40:1**. Obie przechodzą AA, ale różnica rośnie
przy ciemniejszym tekście i potrafi przenieść wynik przez próg.

Metoda, która daje poprawny wynik: oklch → linear sRGB → spłaszczenie alfy → WCAG.
Nie wyprowadzaj sRGB tokena oklch z pamięci — policz.

**Zwaliduj swój skrypt, zanim mu uwierzysz.** 2026-09-10 dwa niezależne pomiary tej samej
pary kolorów dały 4,25 i 4,66 — jeden z nich przepuściłby wariant poniżej progu jako zgodny.
Rozstrzygnęło dopiero sprawdzenie implementacji na wartościach, których wynik jest znany:

| para | oczekiwane |
|---|---|
| `#FF0000` na bieli | 4,00 |
| `#767676` na bieli | 4,54 (kanoniczna szarość progowa) |
| `#000000` na bieli | 21,00 |
| `#0000FF` na bieli | 8,59 |

Skrypt, który nie odtwarza tych czterech, nie nadaje się do rozstrzygania niczego.

**Przyczyna tamtej rozbieżności, warta zapamiętania:** przezroczystość **tła** mieszana jest
w przestrzeni **gamma**, nie liniowej. Przeglądarka maluje warstwę `bg-{kolor}/10` na
nieprzezroczystym rodzicu w wartościach zakodowanych gamma — spłaszczanie w świetle liniowym
zawyża kontrast. To inna operacja niż spłaszczanie półprzezroczystego **tekstu** opisane wyżej,
i właśnie ta różnica dała 4,66 zamiast 4,25.

Rozstrzygnięcie ostateczne: odczytaj **rzeczywisty piksel** z przeglądarki (Playwright jest
w obrazie dla `tests/Browser`) i porównaj z przeliczeniem. Gdy obie drogi dają ten sam hex,
wynik jest pewny; gdy się rozjeżdżają, myli się przeliczenie.

**Ciemna karta to `--color-dark-bg-raised` (`#13161a`), nie `--color-dark-bg`.** Klasa
`.service-card-dark` (w `app.css`) używa właśnie tego tokenu. Pomiar na ciemniejszym
z tych dwóch zawyża wynik — na tym potknąłem się 2026-09-10 przy plakietkach statusu.

**Jasność tekstu spełniająca próg na jasnym i ciemnym tle to zbiory ROZŁĄCZNE.** Dla
plakietek statusu (tekst na tle `bg-{kolor}/10`): jasne tło wymaga L ≤ 0,50–0,54, ciemne
L ≥ 0,58–0,62. Jeden token nie obsłuży obu powierzchni. Tokeny `--color-badge-*` są **tylko na jasne tło**
(`x-ui.badge` nie ma wariantu ciemnego); na zdjęciu lub ciemnej karcie plakietka dostaje własne białe tło,
jak `.product-card__stock`.

**Nasycona czerwień na ciemnym tle nie osiągnie 4,5:1 przy żadnej jasności** — kanały
zielony i niebieski są bliskie zeru, a luminancja waży zielony na 0,7152. Trzeba obniżyć
nasycenie i podnieść jasność, czyli przejść w koral. To ograniczenie fizyczne, nie obejście.

### Zmienne i kolory, których NIE MA

`--color-dark-section`, `--color-dark-tile`, `.text-dark-primary`, `.text-dark-muted`
oraz literały `#00323B` / `#000000` jako wartości tła **nie występują w `resources/`**.
`#00323B` żyje wyłącznie w komentarzach (`prose-typography.css:12,77`,
`text-block.blade.php:24`) jako historyczna notatka o życzeniu klienta z 2025-12.

`text-dark-primary` i `text-dark-muted` są mimo to **użyte w 8 liniach
`components/ios/footer.blade.php`** — to martwe klasy w komponencie, którego nie wywołuje żaden
widok. Nie powielaj ich i nie bierz tej stopki za wzór.

---

## Kiedy włącza się "dark mode"

### 1. Kafelki produktów z `theme="dark"`

```blade
<x-product-grid :services="$services" theme="dark" />
```

Motyw kafelków to klasa na siatce (`product-grid--dark` w `resources/css/product-card.css`), nie `.dark`
(ta należy do panelu). W bloku CMS wybiera go `ProductGridStyle::themeForBlock()`; zdjęcie nie przełącza
już karty na ciemną. Styl `industrial` jest ciemny w obu motywach. Kolory marki na kafelku tylko przez
`--brand-fill` / `--brand-on-fill` / `--brand-ink(-dark)` (`BrandContrast`, ≥ 4,5:1), nigdy `bg-brand` + biały tekst:
domyślne `#6366f1` z bielą ma 4,47:1.

Karty wpisów (`x-cms.card`) i oddziałów (`x-ios.location-card`) nadal używają `.service-card-dark`.

### 2. Block Tekstowy z ciemnym tłem

W Filament CMS:
- `background_type: solid`
- `background_color: #00323B` (lub inny ciemny kolor)

Automatyczna detekcja w `text-block.blade.php`:
```php
// Kalkulacja luminance (jasności) koloru
$isColorDark = function (string $hex): bool {
    $hex = ltrim($hex, '#');
    $r = hexdec(substr($hex, 0, 2));
    $g = hexdec(substr($hex, 2, 2));
    $b = hexdec(substr($hex, 4, 2));
    $luminance = (0.299 * $r + 0.587 * $g + 0.114 * $b) / 255;
    return $luminance < 0.5;
};

$isDark = ($data['background_type'] ?? 'none') === 'solid'
    && isset($data['background_color'])
    && $isColorDark($data['background_color']);

// Jeśli ciemne tło → dodaj prose-invert
$proseClasses = $isDark ? 'prose-invert' : '';
```

To jasność ważona na wartościach gamma (wagi 0,299 / 0,587 / 0,114), **nie luminancja WCAG**, choć
komentarz w widoku tak ją nazywa. Do decyzji „jasne czy ciemne” wystarcza; kontrastu nią nie licz.

Ten sam wzór stoi w trzech miejscach: `text-block.blade.php`, `cta-banner.blade.php` i
`SectionTone::isColorDark()`, z którego wynika `isDark`, kolor nagłówków i motyw kafelków w sekcji.
Prawdziwą luminancję WCAG `SectionTone` liczy osobno (`luminanceOf()`) i bierze z niej tylko
`lightText`, `textSurface` i `cardSurface`. Nie dopisuj czwartej kopii.

### 3. Sekcja z klasą `.bg-section-dark`

```blade
<section class="bg-section-dark">
    {{-- Treść na ciemnym tle --}}
</section>
```

---

## Istniejące klasy CSS

Zdefiniowane w `resources/css/app.css`. Tło i tekst idą przez tokeny; cienie `.shadow-dark-glow`
i `.shadow-dark-glow-hover` mają wpisany literał `oklch`:

```css
.bg-section-dark  { background-color: var(--color-dark-bg); color: var(--color-dark-text); }
.bg-section-dark .text-muted { color: var(--color-dark-text-muted); }
.service-card-dark { background-color: var(--color-dark-bg-raised); border: none; }
.shadow-dark-glow  { box-shadow: 0 0 20px oklch(65% 0.2 250 / 15%), 0 4px 20px oklch(0% 0 0 / 40%); }
```

`.service-card-dark` jest oznaczona w `app.css` jako **legacy**, do usunięcia po
przepisaniu komponentów w Fazie 3 — nie buduj na niej nowych rzeczy.

Z tokenów kolorów firma nadpisuje dziś tylko kolory marki (`--color-brand*`, `--brand-*` w `layouts/app.blade.php`).
Tokenów `--color-dark-*` nikt nie nadpisuje, choć komentarze w CSS to zapowiadają. Token daje jedno
miejsce zmiany: literał wpisany obok rozjedzie się z nim przy pierwszej zmianie.

---

## Typografia na ciemnym tle

Klasa `.prose-registro.prose-invert` używa kolorów klienta:

```css
.prose-registro.prose-invert {
  --tw-prose-body: #FFFFFF;           /* Klient */
  --tw-prose-headings: #FFFFFF;       /* Klient */
  --tw-prose-links: #0AB1EA;          /* Klient */
  --tw-prose-quote-borders: #0AB1EA;  /* Klient */
}
```

Zdefiniowane w `resources/css/prose-typography.css`.

---

## ZAKAZANE

1. **NIGDY nie używaj `@media (prefers-color-scheme: dark)`** dla głównych stylów
2. **NIGDY nie zmieniaj kolorów klienta** bez jego zgody
3. **NIGDY nie używaj odcieni szarości** (#D1D5DB, #F3F4F6) zamiast `--color-dark-text` na ciemnym tle
4. **NIGDY nie dodawaj trzeciego koloru linków na ciemnym tle** — treść ma `#0AB1EA` z `.prose-invert`
   (patrz „`--color-dark-accent` to nie jest `#0AB1EA`”)
5. **NIGDY nie wpisuj literału koloru** tam, gdzie istnieje token — literał rozjedzie się
   z tokenem przy pierwszej zmianie
6. **NIGDY nie deklaruj kontrastu bez policzenia go** — patrz pułapka wyżej

---

## Historia incydentów

### 2026-08-29: Reguła podawała kolory, których nie ma w kodzie

**Problem:** ten plik wymieniał `--color-dark-section`, `--color-dark-tile` oraz tła
`#00323B`/`#000000` jako obowiązujące. Żadna z tych wartości nie istniała w `resources/`
— realne tokeny to `oklch(...)`. Ponieważ reguła jest oznaczona jako BEZWZGLĘDNA i ładuje
się przy każdej edycji `resources/**`, była stosowana w dobrej wierze.

**Koszt:** kontrast badge'a policzony na czerni z tej tabeli → 11,39:1 zamiast 9,40:1.
Błąd prostowany dwa razy, zanim ktokolwiek policzył konwersję oklch w kodzie.

**Zapobieganie:** każda wartość w tym pliku musi dać się znaleźć `grep`em w `resources/`.
ClickUp `123k99ct3zb`.

### 2026-01-24: Bug detekcji ciemnego tła

**Problem:** `text-block.blade.php` używał string matching:
```php
// BŁĘDNE - nie wykrywa kolorów klienta!
str_contains($data['background_color'], '1f') || str_contains($data['background_color'], '111')
```

Kolory klienta (#00323B, #000000) nie zawierają `1f` ani `111` → nie były wykrywane jako ciemne.

**Rozwiązanie:** próg jasności ważonej (patrz „Block Tekstowy z ciemnym tłem”; to nie jest luminancja WCAG).

---

## Pliki kluczowe

| Plik | Zawartość |
|------|-----------|
| `resources/css/app.css` | Klasy .service-card-dark, .shadow-dark-glow, .bg-section-dark |
| `resources/css/prose-typography.css` | .prose-registro.prose-invert |
| `resources/css/design-tokens.css` | Zmienne --color-dark-* |
| `design-system.json` | Sekcja "dark" z kolorami klienta |
| `resources/css/product-card.css` | Kafelki produktów: 4 style × 2 motywy |
| `components/content-blocks/text-block.blade.php` | Detekcja ciemnego tła |
