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

`Group` bez `statePath` z dwoma rzeczywistymi polami na tym samym poziomie: `Select` `X_ref` (opcje pogrupowane: Katalog,
Strony, Kategorie, Produkty, Promocje; 10 na grupę; `preload()` — lista otwiera się z podpowiedziami, pobieranymi leniwie
przy otwarciu) i `TextInput` `X` (adres; `readOnly` gdy wskazanie ustawione, z akcją „Wpisz własny adres"). Szczegóły i
pułapki: `.claude/rules/filament.md` (StateCast, walidacja pól niezapisywanych).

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

`menu_items` (migracja `2026_12_21_100000_create_menu_items_table`): `organization_id` (cascade), `location` (`MenuLocation`,
z `both`), `label`, `url`, `url_ref`, `sort` (0–999, ta sama skala co `pages.menu_order`), `is_active`. Zasób „Menu"
(`App\Filament\Resources\MenuItems\MenuItemResource`, moduł `website`, admin/super-admin); podtytuł listy pokazuje wynik
scalenia i pominięte pozycje.

`NavigationService::compose($location, $tenant)`: strony (`published`, `show_in_menu`) + pozycje menu (jawny
`organization_id`, aktywne; cel niedostępny lub brak adresu = pominięte z powodem) → duplikat adresu: wygrywa pozycja menu →
sort `(sort, strona przed linkiem, id)`. Bez tenanta pozycje menu nie są czytane wcale. Cache `navigation.menu.v2.{location}.{tenant|none}`
trzyma `{label, href}` (względne); „aktywna" liczy `NavigationService::isActive()` per żądanie. Unieważnianie: `MenuItem`
(saved/deleted), `Page` (jak dotąd), `LinkTargetObserver` na `RentalCategory`/`Service`/`Promotion` (tylko gdy zmienił się
`slug`, `is_active`, `active`, `published_at`, `valid_from`, `valid_until`, `service_type` albo rekord usunięto). Granica: wygaśnięcie
promocji bez zdarzenia modelu i zmiana `booking_type` ujawniają się najpóźniej po TTL 30 min.

Seeder (`SeedTenantWebsite`): `MenuItem` „Wypożyczalnia" zamiast strony-zaślepki, przyciski z `url_ref` na katalog,
`purge()` kasuje pozycje menu. Strony-zaślepki istniejących tenantów zostają (dedup po adresie).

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
`tests/Feature/Filament/{BuilderLinkPickerTest,LinkTargetSearchTest,MenuItemResourceTest,PageLinkWarningTest}.php`,
`tests/Feature/Navigation/{NavigationMenuItemsTest,NavigationInvalidationTest}.php`,
`tests/Feature/NavigationCacheTenantIsolationTest.php` (rozszerzony), `tests/Feature/Onboarding/SeedWebsiteMenuItemTest.php`,
`tests/Feature/Console/RelativizeCmsLinksCommandTest.php`. Asercje izolacji tenantów i autoryzacji zweryfikowane mutacją
(zdjęcie filtra / reguły / obserwatora → czerwone). Sprawdzone też na MySQL 8.0 (zob. odstępstwa w
[faza-2-linki-i-menu.md](faza-2-linki-i-menu.md)).
