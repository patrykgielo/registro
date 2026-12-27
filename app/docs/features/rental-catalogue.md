# Publiczny Katalog Wypożyczalni (Phase 7)

## Cel

Umożliwia klientom przeglądanie oferty wypożyczalni per tenant przez kategorię,
bez potrzeby znajomości bezpośredniego URL usługi.

## Trasy

| Route name | URL | Opis |
|------------|-----|------|
| `rental.index` | `/wypozyczalnia` | Kafle kategorii i wyszukiwanie po całym katalogu |
| `rental.category` | `/wypozyczalnia/{category:slug}` | Usługi w danej kategorii |

Kategorie są zarządzane z panelu admina (`/admin` → RentalCategory). Binding po `slug`.

## Kontroler

`app/Http/Controllers/RentalController.php` — cienki kontroler, bez logiki biznesowej.

- `index()`: `abort_unless` na firmie, potem jeden z trzech trybów (niżej)
- `showCategory(RentalCategory)`: `abort_unless(is_active)` + lista produktów z wyszukiwaniem, sortowaniem, filtrem „dostępne dziś" i paginacją (24) + aktywne kategorie do sidebara. Parametry, reguły SEO i powody decyzji: [faza 4 oferty](oferta-na-stronie/faza-4-kategorie.md)

## Widoki

| Plik | Opis |
|------|------|
| `resources/views/rentals/index.blade.php` | Wyszukiwarka, kafle kategorii, „Pozostałe produkty” |
| `resources/views/components/category-grid.blade.php`, `category-card.blade.php` | Kafle (style z `resources/css/category-card.css`) |
| `resources/views/rentals/category.blade.php` | 2-kolumnowy: sticky sidebar kategorii + grid usług, treść kategorii pod listą |
| `resources/views/components/rental/category-toolbar.blade.php` | Wyszukiwanie, sortowanie, „dostępne dziś” (formularz GET) |

Reużywa: `x-product-grid` / `x-product-card` (styl z Ustawienia → Wygląd, `oferta-na-stronie/faza-5-karta-produktu.md`), `x-ui.card`, `x-layout.section`, `x-layout.grid`.

## Strona katalogu i kafle (faza 4B)

**Tryby `index()`:**

| Warunek | `$services` | `$otherProducts` |
|---|---|---|
| szukanie (`q`) lub „dostępne dziś” (`available=1`) | paginator po całym katalogu | `null` |
| `all=1` | paginator wszystkich produktów, z paskiem sortowania i „dostępne dziś” | `null` |
| są kafle (samo `sort` ich nie zmienia) | `null` | do 24 produktów bez kategorii |
| brak kafli (firma bez kategorii) | paginator wszystkich produktów | `null` |

Przy wynikach wyszukiwania kafle nie są budowane (`$tiles` puste) — powstają tylko, gdy wynik jest
pusty; liczbę kategorii do nagłówka daje `CategoryTiles::count()` jednym zapytaniem. Parametry `q`, `sort`,
`available`, `page` i reguły przekierowania/404 są te same co na stronie kategorii — wspólny potok to
`App\Support\Storefront\RentalListingPage`. W trybie kafli `page` większe niż 1 to 404.
`CategoryListing` bierze pod uwagę najwyżej 8 słów zapytania.

**`?all=1`** (link „Zobacz wszystkie produkty (N)” pod kaflami) istnieje po to, żeby każdy policzony
produkt dało się otworzyć: ponad 24 produkty bez kategorii i produkty z wyłączonej kategorii (ich strona
produktu działa, strona kategorii nie). `noindex, follow`, canonical bez parametrów, bez JSON-LD; reguły
stron jak na liście (za końcem: 404, a przy filtrze 302 na początek). Wartość inna niż `1` jest
ignorowana; na stronie kategorii parametr nie działa.

**Dane kafla:** `App\Support\Storefront\CategoryTiles::forTenant()` zwraca `CategoryTileData`.
Trzy zapytania niezależnie od liczby kategorii (dwa przy układzie „Ikona”, który nie pyta o zdjęcia);
zapytanie o zdjęcia zwraca jeden wiersz na kategorię (`ROW_NUMBER()`).

- Liczba i cena dotyczą tego samego zbioru co siatki produktów (`ServiceGridQuery::base`), z jawnym
  filtrem firmy. Kategoria bez widocznego produktu nie ma kafla. Kategoria z pustym `slug` (nazwa z samych
  znaków specjalnych) też nie: nie da się do niej zbudować adresu, więc `Service::publicCategory()` traktuje jej
  produkty jak produkty bez kategorii.
- Cena „od” to najniższa stawka dobowa pokazywana na karcie produktu. Reguła istnieje dwa razy:
  w PHP (`ProductCardData`) i w SQL (`ProductCardData::DAILY_RATE_SQL`) — **zmieniaj obie naraz**.
  Cena na zapytanie, zero i brak ceny nie liczą się; gdy nie zostaje nic, `minPrice` to `null`.
- Zdjęcie: własne kategorii (`rental_categories.image`) → zdjęcie pierwszego widocznego produktu
  (`sort_order`, `id`) → ikona. `image_is_cutout` liczy ten sam `CutoutDetector` co dla produktu.
- Ikona: `App\Support\Heroicons::component()` — nazwa zniekształcona przez dawną listę wyboru pokazuje
  właściwą ikonę, nieznana daje `archive-box`.

**Bloki na stronach:** „Kategorie” i „Produkty w zakładkach” korzystają z tych samych danych;
`forTenant(..., $onlyIds)` zwraca tylko wskazane kategorie, w podanej kolejności (patrz
`section-library.md`). Układ kafli w bloku jest polem bloku, niezależnym od ustawienia strony.

**Układ kafli:** ustawienie `appearance.category_tile_layout` (`App\Enums\CategoryTileLayout`:
`photo` domyślnie, `overlay`, `icon`), edytowane w Ustawienia systemowe → Wygląd.

**SEO:** canonical bez parametrów filtrowania (strony listy zachowują `?page=N`), `noindex, follow`
dla wyników filtrowania i pustego katalogu, `BreadcrumbList` poza wynikami filtrowania.

**Panel:** zdjęcie kategorii przyjmuje JPEG, PNG i WEBP (bez SVG — może nieść skrypt), do 6 MB
i 8000 px na bok (sprawdzane na serwerze); ścieżka inna niż zdjęcie rekordu jest odrzucana
(`preventFilePathTampering()`);
kolejność kategorii zmienia się przeciąganiem w tabeli i nie rusza `updated_at` (cofnięcie importu
katalogu nie uzna kategorii za edytowane). Sekcja „Kafle kategorii” jest widoczna tylko dla firm z
wypożyczalnią.

## Co NIE zostało zmienione

- Strona produktu (kalendarze, koszyk, pricing) — treść bez zmian; adres od fazy 3 oferty: `/wypozyczalnia/{kategoria}/{produkt}` (`Service::publicUrl()`), stary `/uslugi/{slug}` dla produktu wypożyczalni = 404
- API dostępności `/api/rental/*` — bez zmian
- Cart/Checkout/Przelewy24 — bez zmian
- `/uslugi` index — nadal miesza time_slot i item_rental (celowo)

## Deprecacja

Stare trasy `wypozyczalnia/{service}/*` (Sprint 4, zwracały 410) zostały usunięte
z `routes/web.php`. `RentalBookingController` legacy metody (createHold, confirmHold)
pozostają w kodzie jako fallback — będą usunięte w oddzielnej inicjatywie cleanup.

## Nawigacja

Link "Wypożyczalnia" w menu jest zarządzany przez CMS (tabela `pages`, pole
`show_in_menu`). Aby dodać link, stwórz stronę w panelu admina z URL `/wypozyczalnia`
i włącz `Pokaż w menu`.
