# Obszar 14: Wygląd i system projektowy

**Poziom ryzyka:** średni ([progi](../organizacja-agentow/progi-ryzyka.md)). **Stan karty na:** 30.12.2026.

Wspólny wygląd witryny i panelu: tokeny kolorów i odstępów, wspólne style, rodziny komponentów,
kolor marki firmy i jego kontrast, ciemne sekcje, style panelu, czcionki, ruch, budowanie zasobów.
Zmiana tutaj jest widoczna na każdej stronie każdej firmy.

## Granice

**Należy:** tokeny, wspólny CSS, wspólne rodziny komponentów, przełożenie koloru marki na zmienne
CSS, wyliczanie kontrastu, ciemne sekcje, CSS panelu i jego tryb ciemny, czcionki, animacje,
budowanie zasobów.

| Sąsiad | Gdzie się stykają |
|---|---|
| 4. Katalog | `resources/css/product-card.css`, `category-card.css`, `components/product-card.blade.php` |
| 6. CMS | `components/content-blocks/`, `app/Filament/Support/BlockStyling.php` (kolory per blok) |
| 7. Strona główna, szkielet | `components/cms/layouts/home.blade.php`, nagłówek dokumentu w `layouts/app.blade.php` |
| 11. Powiadomienia | kolor marki przekazywany do wiadomości w `AppServiceProvider.php` |
| 13. Ustawienia | `app/Filament/Pages/DesignHub.php`, `ContactBarSettings.php`, `SystemSettings.php`, `SettingsManager.php` |

## Kluczowe pliki

| Plik | Rola |
|---|---|
| `resources/css/design-tokens.css` | tokeny witryny (`@theme`): kolory OKLCH, `--color-dark-*`, `--color-badge-*`, ruch, warstwy |
| `resources/css/app.css` **(gorący)** | wejście stylów witryny; kolejność importów ma znaczenie; zmienne wysokości nagłówka, obrys fokusu, ograniczenie ruchu |
| `resources/css/filament/admin.css` | CSS obu paneli; własny `@theme`, **bez tokenów witryny**; skanuje tylko `resources/views/filament/**` |
| `resources/css/filament/section-library.css`, `platform.css` | biblioteka sekcji; zagęszczenie panelu platformy |
| `vite.config.js` | pięć wejść, wynik w `public/build` |
| `resources/js/app.js` | start Alpine, odsłanianie przy przewijaniu, powiadomienia |
| `resources/js/filament-admin.js` | komponenty panelu; nie uruchamia Alpine |
| `resources/views/layouts/app.blade.php` | ładuje zasoby, wstrzykuje zmienne marki, dołącza czcionkę z zewnętrznego serwera, link „przejdź do treści" |
| `resources/views/components/ui/button.blade.php` | główny przycisk witryny |
| `resources/css/contact-bar.css`, `branch-card.css`, `product-tabs.css`, `prose-typography.css` | style części wspólnych |
| `resources/js/contact-bar.js`, `contact-dock.js`, `product-tabs.js`, `sticky-follow.js` | zachowanie części wspólnych |
| `resources/views/components/ios/auth-card.blade.php` | własny dokument dla stron logowania |
| `app/Support/ColorScaleGenerator.php` | z koloru marki robi skalę odcieni; sprawdza wejście |
| `app/Support/Storefront/BrandContrast.php` | pary kolorów marki o wystarczającym kontraście (`--brand-fill`, `--brand-on-fill`, `--brand-ink`, `--brand-tint`) |
| `app/Support/Storefront/ContactBarColours.php` | para kolorów paska kontaktu |
| `app/Support/Cms/SectionTone.php` | jasny albo ciemny tekst na tle bloku |
| `app/Providers/Filament/AdminPanelProvider.php`, `PlatformPanelProvider.php` | paleta i tryb ciemny paneli, czcionka panelu firmy; dołączenie CSS i JS |

**Rodziny komponentów** (`resources/views/components/`):

| Rodzina | Do czego |
|---|---|
| `ui/` | elementy podstawowe: przycisk, pole, alert |
| `layout/` | kontener, siatka, sekcja, stos |
| `interactive/` | okno, szuflada, lista rozwijana, zakładki, powiadomienie, dymek |
| `storefront/` | cena, stronicowanie, wyszukiwanie, akcje kafelka |
| `nav/`, `navigation/` | nagłówek, stopka, pasek kontaktu; drzewa menu |
| `content-blocks/`, `cms/`, `blocks/` | bloki i układy CMS (obszar 6) |
| `booking-wizard/`, `inquiry/`, `media/`, `rental/` | kreator rezerwacji, formularz zapytania, obraz, pasek kategorii |
| `ios/` | starsza rodzina; w użyciu są `alert`, `auth-card`, `button`, `checkbox`, `input`, `location-card`, `nav-item`, `star-rating`. Nowych widoków na niej nie buduj |

## Niezmienniki

| # | Co nigdy nie może się zepsuć | Skąd | Test |
|---|---|---|---|
| 1 | Witryna używa tokenów semantycznych, nie kolorów wpisanych wprost; klasy `*-primary-*` na witrynie nic nie generują | `blade-components.md`, `dark-theme.md`, `frontend-quality.md` | częściowo: `AccountPagesBrandClassesTest`, `LoginPageTest` |
| 2 | Widoki panelu nie używają tokenów witryny | `frontend-quality.md` | brak testu: sprawdza przegląd interfejsu |
| 3 | Pary kolorów marki spełniają kontrast AA dla każdego koloru, jaki firma wybierze | `BrandContrast.php` | `BrandContrastTest`, `ContactBarColoursTest` |
| 4 | Tekst na plakietkach i tle sekcji jest czytelny | `design-tokens.css`, `dark-theme.md` | `BadgeSurfaceContrastTest`, `SectionToneTest` |
| 5 | Nowe animacje ruszają tylko przesunięcie i przezroczystość (globalne przejścia kolorów w `app.css` są wyjątkiem); ograniczenie ruchu w systemie wyłącza animacje | `animations.md` | brak testu: przeglądarka |
| 6 | Fokus jest widoczny; w głównym szkielecie jest link „przejdź do treści" | `frontend-quality.md` | brak testu: przeglądarka |
| 7 | Klasy Tailwind są zapisane w całości, nie składane z kawałków | `frontend-quality.md` | `NoDynamicGridColsInViewsTest` (tylko kolumny siatki) |
| 8 | Po zmianie widoku, CSS albo JS zasoby są przebudowane | `frontend-quality.md`, `CLAUDE.md` | brak testu |
| 9 | `generate:theme` się nie uruchamia: nadpisuje plik tokenów | `frontend-quality.md` | brak testu |
| 10 | Teksty witryny po polsku i angielsku; panel po polsku | `localisation.md` | `tests/Feature/Localisation/` |
| 11 | Panel jest zwarty | [zasady produktu](../organizacja-agentow/zasady-produktu.md) nr 5 | brak testu: przegląd interfejsu |

Większości tego obszaru testy nie widzą. **Dowodem jest przeglądarka,** a przegląd robi
`ui-quality-reviewer`.

## Testy obszaru

```bash
docker compose exec -T app npm run build
docker compose exec -T app php artisan test --parallel --filter='BrandContrast|ContactBarColours|ColorScaleGenerator|SectionTone|BadgeSurfaceContrast|ProductCardRender|ProductCardTheme|NoDynamicGridCols|AccountPagesBrandClasses|LoginPage'
```

**Do obejrzenia w przeglądarce po każdej zmianie:** układ przy szerokościach 320, 375, 768, 1280
i 1440; kolejność fokusu; przyklejone elementy; ciemne sekcje; panel w trybie jasnym i ciemnym;
animacje i ograniczenie ruchu; czcionki; czy klasy naprawdę się wygenerowały.

## Kto dostarcza treść

| Co | Skąd |
|---|---|
| Kolor marki, nazwa, logo nagłówka i stopki | firma w ustawieniach wyglądu (`DesignHub`) |
| Styl kafelka produktu, układ kafelków kategorii | firma w ustawieniach systemu |
| Kolory paska kontaktu | firma: ciemny, jasny, kolor marki albo własny |
| Tło, gradient i nakładka bloku | firma w edytorze sekcji |
| Kolory neutralne, statusów, ciemnych sekcji; palety i czcionka paneli | stałe produktu |

Firma nadpisuje tylko zmienne marki (`--color-brand*`, `--brand-*`, `--primary-*`,
`--color-border-focus`). Reszta tokenów jest wspólna dla wszystkich firm. **Firma wybiera dowolny
kolor,** więc każdy nowy element w kolorze marki bierze parę z `BrandContrast` (`--brand-fill`
z `--brand-on-fill`), a nie zakłada, że kolor jest ciemny albo jasny. Samo `bg-brand` to surowy
kolor firmy, bez gwarancji kontrastu.

## Reguły do przeczytania

- `.claude/rules/frontend-quality.md`: `*-primary-*` nic nie generuje na witrynie; zmienne marki z wartością zapasową; przebudowa zasobów.
- `.claude/rules/animations.md`: ruch tylko przez `transform` i `opacity`; klasy przejść nie działają na linkach i przyciskach.
- `.claude/rules/dark-theme.md`: na witrynie „ciemny" znaczy ciemna sekcja, nie motyw systemowy.
- `.claude/rules/blade-components.md`: listy produktów przez `<x-product-grid>`; bez zapytań w widokach.
- `.claude/rules/filament.md`: style panelu.
- `.claude/rules/localisation.md`.

## Dokumentacja do aktualizacji przy zmianie

`app/docs/features/design-hub.md`, `tenant-branding.md`, `section-library.md`,
`app/docs/guides/cms-layouts.md`.

## Jak to działa: rzeczy nieoczywiste

- **Strony poza głównym szkieletem nie dostają zmiennych marki:** logowanie (`ios/auth-card`), potwierdzenie rezerwacji, strony błędów. `bg-brand` ma tam kolor domyślny. Strony firmy zamkniętej i zawieszonej nie ładują zasobów wcale.
- **Arkusz panelu nie ma wszystkich klas Tailwind:** brak części zaokrągleń i progów szerokości, a paleta `primary` ma tylko kilka odcieni. Klasa, która działa na witrynie, w panelu może nie istnieć.
- **`admin.css` jest wspólny z panelem platformy;** reguły zagęszczenia są ograniczone klasą panelu.
- **Kolejność importów w `app.css` ma znaczenie** (kafelek produktu przed kafelkiem kategorii).
- **`--color-badge-*` są tylko na jasne tło.**
- **Rodzina `ios/` nadal dostarcza** alert, przycisk i pole, choć `ui/` też je ma; kilka jej komponentów nie ma jeszcze następcy.
- **Na witrynie nie ma przełącznika jasny/ciemny;** panele go mają.
- **Style tekstu z edytora** są napisane ręcznie w `prose-typography.css`.
- **Klasa wymieniona tylko w kodzie PHP działa lokalnie, a na serwerze jej nie ma:** obraz produkcyjny buduje style bez katalogu `app/`. Klasa musi stać w całości w pliku Blade albo JS.
- **Klasy przejść Tailwinda nie działają na linkach i przyciskach:** globalna reguła w `app.css` (kolor, tło, obramowanie, cień, przezroczystość; 200 ms) wygrywa z nimi. Ruch przycisku wymaga elementu wewnątrz (`animations.md`).
- **Globalny pierścień fokusu to cień, nie obrys** (`app.css`). Komponent z własnym fokusem pisze regułę poza warstwą, jak `contact-bar.css`.
- **`public/build` i `public/hot` nie są w repozytorium.** Stary `public/hot` sprawia, że strona szuka serwera deweloperskiego i pokazuje stare style.
