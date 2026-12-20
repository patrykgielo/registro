# Faza 2 — Linki z autosugestią i pozycje menu typu „link"

**Status:** 🔵 zaplanowana. Zależy od Fazy 0 (reguła `SafeLinkTarget`, ścieżki względne).

## Cel biznesowy

Właściciel nie zna adresów swoich podstron i nie powinien ich przepisywać. W polu „Link"
zaczyna pisać nazwę, wybiera stronę, kategorię, produkt albo promocję z listy — a zapisuje się
ścieżka względna niezależna od domeny. Menu przyjmuje pozycje, które nie są stronami CMS
(katalog, kategoria, adres zewnętrzny), więc znika obejście z pustą stroną `wypozyczalnia`.

## Stan dziś (zmierzony na `develop` @ 1554ca4)

- Pola linków z `->url()`: `BuilderBlocks.php` cta `button_url` :278-280, hero `cta_buttons[].url`
  :474-477, cta_banner `cta_buttons[].url` :730-733. Brak jakiegokolwiek pickera stron.
- Menu: `app/Services/NavigationService.php:47-63` buduje pozycje wyłącznie z `Page`
  (`show_in_menu`, `menu_location`, `menu_order`, `menu_label`); URL to zawsze `$page->url`.
  Brak modelu pozycji menu. Seeder tworzy stronę-zaślepkę `wypozyczalnia`
  (`SeedTenantWebsite.php:128-150`), a trafienie w `RentalController` zawdzięcza kolejności tras
  (`routes/web.php:143` przed catch-all :454).

## Zakres

### 2.1 Komponent „Link" z autosugestią
- Jeden reużywalny komponent formularza (np. `App\Filament\Forms\Components\LinkPicker` albo
  makro budujące `Select` + `TextInput`), stosowany we wszystkich polach linków bloków.
- Tryby: **Wybierz z serwisu** (wyszukiwanie po nazwie) i **Własny adres** (zewnętrzny URL,
  `#kotwica`, `tel:`, `mailto:` — walidowany regułą `SafeLinkTarget` z Fazy 0).
- Źródła podpowiedzi (wyłącznie bieżąca organizacja, przez globalny scope): strony CMS
  (opublikowane), katalog (`/wypozyczalnia`, `/uslugi` zależnie od modułów tenanta), kategorie
  wypożyczalni, produkty/usługi `visibleOnSite()`, promocje aktywne, oddziały.
- **Format zapisu — decyzja do podjęcia w projekcie:** (a) zapis ścieżki względnej (prosto,
  kompatybilne z treścią seedera; po zmianie sluga link się psuje) albo (b) zapis referencji
  `{type, id}` rozwiązywanej przy renderze (odporne na zmianę sluga; wymaga migracji danych
  istniejących bloków i fallbacku). Rekomendacja: (b) z `url` jako cache/fallback.
- Wyszukiwanie: `getSearchResultsUsing` z limitem 20 na źródło, grupowanie po typie.

### 2.2 Pozycje menu typu „link"
- Nowy model `MenuItem` (organization_id, location: header/footer, label, target_type:
  page/catalogue/category/service/url, target_id, url, sort, parent_id nullable, is_active) albo
  rozszerzenie `NavigationService` o drugie źródło. Strony z `show_in_menu` działają jak dziś
  (kompatybilność wsteczna) — migracja do `MenuItem` opcjonalna, w osobnym kroku.
- Zasób w panelu „Menu" z drag&drop kolejności, wyborem celu przez komponent z 2.1.
- Usunięcie potrzeby strony-zaślepki w seederze (seeder tworzy pozycję menu „Wypożyczalnia").

### 2.3 Migracja istniejących linków
- Komenda jednorazowa przepisująca pełne adresy wskazujące na własną domenę tenanta na ścieżki
  względne (dry-run domyślnie, raport zmian).

## Testy (minimum)
- Autosugestia zwraca tylko rekordy bieżącej organizacji (test izolacji tenanta).
- Link referencyjny po zmianie sluga strony prowadzi na nowy adres.
- `NavigationService` łączy pozycje `MenuItem` i strony `show_in_menu` w jednej kolejności.
- Render: niebezpieczny schemat nie trafia do `href` nawet przy zmanipulowanym JSON.

## Kryteria akceptacji
- W polu linku wpisanie „Wyp" pokazuje katalog wypożyczalni i kategorie; wybór zapisuje link
  działający na `firma.registro.local` i na UAT bez edycji.
- Katalog i dowolna kategoria dodane do menu bez tworzenia strony.

## Poza zakresem
Mega-menu z kategoriami i zdjęciami, wyszukiwarka w nagłówku (Faza 4).
