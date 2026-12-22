# Linki z autosugestią i menu typu „link" — opis techniczny (Faza 2)

Plan, decyzje i odstępstwa: [faza-2-linki-i-menu.md](faza-2-linki-i-menu.md). Ten dokument opisuje **stan kodu**:
kontrakt danych, rozwiązywanie wskazań, scalanie menu, komendę i pułapki.

## Kontrakt danych

Każde pole linku `X` w bloku (lista: `App\Support\Cms\LinkFields::MAP` — hero i cta_banner `cta_buttons[].url`, cta
`button_url`, content_grid `query.see_all_url`) może mieć obok klucz-siostrę `X_ref` ze wskazaniem:

```json
{ "text": "Wiertarki", "url": "/wypozyczalnia/wiertarki", "url_ref": { "type": "rental_category", "id": 3 }, "style": "primary" }
```

- `url` = adres wpisany ręcznie **albo** zapisana ścieżka wskazania (cache; ostatnia znana wartość). Zawsze przechodzi
  `SafeLinkTarget` — także gdy `_ref` istnieje.
- `url_ref` = `App\Support\Cms\LinkRef` (`type`, `id`). Typy: `page` (id strony), `catalogue` (`rentals` | `services`),
  `rental_category`, `product`, `promotion`. Nieznany, ale poprawnie zbudowany typ jest zachowywany (`isKnown() === false`).
- **Bloki bez `_ref` działają tak jak przed fazą 2** — nie ma migracji danych. Klucza nie ma w JSON, dopóki pole jest puste
  (otwarcie i zapis starego bloku nie zmienia ani bajtu).
- Te same dwie kolumny ma `menu_items` (`url`, `url_ref`).

## Rozwiązywanie przy renderze (`App\Support\Cms\LinkResolver`)

`LinkResolver::href(array $data, string $key)` / `hrefFor(?string $url, mixed $ref)`:

| Stan | Wynik |
|---|---|
| brak `_ref`, zły kształt, nieznany `type` | tekst z `url` jak dawniej (`LinkTarget::href()`: `#` dla pustego/niebezpiecznego) |
| poprawny `_ref`, cel istnieje u tenanta i jest publicznie osiągalny | świeża ścieżka **względna** z celu; `url` ignorowany (także podmieniony ręcznie w bazie) |
| poprawny `_ref`, cel usunięty / ukryty / nieaktywny / po terminie / cudzego tenanta, albo brak tenanta | `null` → **element się nie renderuje** (przycisk, „Zobacz wszystkie", pozycja menu) |

Widoczność jest lustrem bramek tras publicznych (jak `SitemapBuilder`): strona `published()`, katalog `rentals` =
`supportsRentals()`, katalog `services` = istnieje produkt `visibleOnSite()`, kategoria `is_active`, produkt
`visibleOnSite()`, promocja `activeAndValid()`. Ścieżki: `route(..., false)` — bez hosta, więc link działa na każdej domenie;
strona ustawiona jako główna → `/`. **Jedyne miejsce, które zna kształt adresów** — w Fazie 3 zmiana adresu produktu to
`LinkResolver::loadProducts()`.

- Każde zapytanie ma jawny `organization_id` i `withoutGlobalScope('organization')`. Tenant na stronie publicznej =
  `request()->attributes->get('tenant')` (nie `TenantFeature::currentTenant()`); brak tenanta → wskazanie nierozwiązywalne.
- Rejestracja `scoped` (jedna instancja na żądanie; w testach między „żądaniami" `app()->forgetScopedInstances()`).
- `warm()` / `warmBlocks()`: jedno zapytanie na typ (produkt i promocja: dwa, drugie wybiera widoczne id przez prawdziwy scope);
  `warmBlocks()` wołają widoki pętli bloków (`cms/layouts/home`, `cms/partials/builder-blocks`, `portfolio/show`,
  `services/show`). Liczba zapytań nie rośnie z liczbą linków (`LinkResolverTest`, `LinkRenderTest`).
- `resolve()` zwraca `LinkResolution` (`status` `Ok|Hidden|Missing`, `path` także dla ukrytego celu, `name`, `reason` po
  polsku). Z niego korzystają picker, menu, audyt (`LinkAudit`) i komenda.

Siedem miejsc renderu zastąpiło `LinkTarget::href($x)`: hero, cta-banner, content-grid (`ServiceGridCriteria::$seeAllRef`),
`partials/content-block`, `cms/partials/builder-blocks`, `portfolio/show`, `services/show`. Przyciski bez poprawnego celu są
odfiltrowywane przed pętlą (hero, cta-banner), więc nie zostaje pusty kontener.

## Pole w panelu (`App\Filament\Forms\Components\LinkPicker`)

`Group` bez `statePath` z dwoma rzeczywistymi polami na tym samym poziomie: `LinkTargetField` `X_ref` (jedna widoczna
kontrolka „Dokąd prowadzi …": szukanie pogrupowane — Katalog, Strony, Kategorie, Produkty, Promocje; 10 na grupę — karta z
nazwą celu po wyborze, „Użyj własnego adresu") i `Hidden` `X` (adres). Od 2.7 to jedno pole dla użytkownika; format zapisu
i ścieżki błędów bez zmian. Opis działania i pułapek: sekcja „Stan wdrożenia — interfejs edytora menu i pola linku" w
`faza-2-linki-i-menu.md` oraz `.claude/rules/filament.md` (StateCast, walidacja pól niezapisywanych, własna kontrolka).

- `LinkRefStateCast`: tablica `{type,id}` ↔ tekst `type:id`; tablicę buduje `dehydrateStateUsing`; pusty klucz nie jest zapisywany.
- Reguły: `SafeLinkTarget` na adresie; `LinkRefBelongsToTenant` na wskazaniu (cudzy obiekt → błąd „Wybierz cel z listy
  podpowiedzi."; usunięty/ukryty → przechodzi — to sygnał, nie błąd).
- `getOptionLabelUsing` zwraca **zawsze niepustą** etykietę (puste = `Rule::in([])` = zapis całej strony odrzucony).
- Serwer przelicza `url` z wskazania przy zapisie (payload z niezgodnym `url` nie zapisze rozjazdu).
- Wyszukiwarka: `LinkTargetSearch` — tylko osiągalne cele bieżącego tenanta; `LIKE ... ESCAPE '!'` (`%`, `_`, `!` literalnie;
  backslash miałby inne literały w MySQL i SQLite).
- Sygnały: czerwony powód pod Selectem, ostrzeżenie nad blokami (`LinkWarning` + `LinkAudit`; Pages, Posts, Promotions,
  PortfolioItems, formularz produktu), kolumna „Cel" i filtr w „Menu".

## Menu

> **Od 2026-12-21 (2.6) menu to drzewo — opis niżej zastępuje płaskie scalanie stron i pozycji.** Szczegóły i kontrakt:
> [faza-2-linki-i-menu.md](faza-2-linki-i-menu.md), sekcja 2.6.

`menu_items` (migracje `2026_12_21_100000_create_menu_items_table`, `2026_12_21_110000_add_tree_columns_to_menu_items`,
`2026_12_21_110100_move_menu_pages_and_both_items_into_menu_tree`): `organization_id` (cascade), `parent_id` (FK do siebie),
`location` (`header` | `footer`; `MenuLocation::BOTH` istnieje tylko dla `pages.menu_location`), `kind` (`MenuItemKind`: `link` |
`heading`), `label`, `url`, `url_ref`, `position` (indeks wśród rodzeństwa), `is_active`. Maks. 2 poziomy, wymuszane w
`App\Support\Cms\MenuTree` (jedyny pisarz). Strona z `show_in_menu` jest pozycją drzewa wskazującą na stronę; flagę na stronie
synchronizuje `PageMenuSync` w obie strony.

`NavigationService` renderuje WYŁĄCZNIE z drzewa: `getMenuTree($location)` (cache `navigation.menu.v3.{location}.{tenant|none}`,
`list<{label, href|null, children[{label, href}]}>`, niedostępne pominięte; bez tenanta pusto), `resolveNodes()` (reguły, jeden kod dla
sklepu i podglądu edytora), `footerColumns()`, `flatten()`. „Aktywna" liczy `isActive()` per żądanie. Unieważnianie: `MenuItem`
(saved/deleted), `Page` (jak dotąd), `LinkTargetObserver` na `RentalCategory`/`Service`/`Promotion` (tylko gdy zmienił się
`slug`, `is_active`, `active`, `published_at`, `valid_from`, `valid_until`, `service_type`, `rental_category_id` albo rekord usunięto), `MenuTree::save()` po commicie.
Granica: wygaśnięcie promocji bez zdarzenia modelu i zmiana `booking_type` ujawniają się najpóźniej po TTL 30 min.

Seeder (`SeedTenantWebsite`): pozycja „Wypożyczalnia" (position 0) zamiast strony-zaślepki, potem strona „O nas" (dopisuje się na koniec
przez flagę), przyciski z `url_ref` na katalog, `purge()` kasuje pozycje menu.

## Komenda `cms:relativize-links`

`cms:relativize-links {--tenant=slug | --all} {--host=*} {--references} {--apply}`. Domyślnie raport. Pola z `LinkFields` w
kolumnach `content` pięciu modeli (Page, Post, Promotion, PortfolioItem, Service); `video.url` i `body` nietknięte. Host
własny = `{slug}.{APP_DOMAIN}` + (stack dedykowany tego tenanta) `TENANT_HOSTS` + `--host=`; równość hosta, bez portu i schematu;
wynik zaczynający się od `//` odrzucony. `--references`: `LinkTargetMatcher` dopisuje `url_ref` tylko dla istniejącego,
widocznego celu o tej samej ścieżce po przejściu w obie strony (nie dla `/`, nie dla ścieżki z query/fragmentem, nie nadpisuje
istniejącego wskazania). Zapis: transakcja per rekord, `Model::withoutEvents()`, rekord czytany ponownie pod `lockForUpdate`.

**Runbook (UAT):** zrzut tabel z `content` → `php artisan cms:relativize-links --tenant=<slug>` → przegląd raportu →
`--apply` → (opcjonalnie) ponownie z `--references`. Domena własna klienta jest znana tylko ze stacku dedykowanego —
uruchom komendę w jego kontenerze albo podaj `--host=`.

## Testy

`tests/Unit/Support/Cms/{LinkRefTest,LinkFieldsTest}.php`, `tests/Unit/Models/MenuItemTest.php`,
`tests/Feature/Cms/{LinkResolverTest,LinkRenderTest}.php`,
`tests/Feature/Filament/{BuilderLinkPickerTest,LinkTargetSearchTest,MenuEditorTest,PageLinkWarningTest}.php`,
`tests/Feature/Navigation/{NavigationMenuItemsTest,NavigationInvalidationTest}.php`,
`tests/Feature/NavigationCacheTenantIsolationTest.php` (rozszerzony), `tests/Feature/Onboarding/SeedWebsiteMenuItemTest.php`,
`tests/Feature/Console/RelativizeCmsLinksCommandTest.php`. Asercje izolacji tenantów i autoryzacji zweryfikowane mutacją
(zdjęcie filtra / reguły / obserwatora → czerwone). Sprawdzone też na MySQL 8.0 (zob. odstępstwa w
[faza-2-linki-i-menu.md](faza-2-linki-i-menu.md)).
