# Obszar 4: Katalog i strona produktu

**Poziom ryzyka:** średni ([progi](../organizacja-agentow/progi-ryzyka.md)). **Stan karty na:** 30.12.2026.

To, co klient wypożyczalni widzi w ofercie: lista produktów i usług, kategorie, wyszukiwanie,
sortowanie i filtr, kafelek produktu, strona produktu (zdjęcia, opis, ceny, progi cenowe, „cena
na zapytanie", podpowiedź dostępności) aż do formularza „dodaj do koszyka", a także dane
o produktach dla wyszukiwarek.

## Granice

**Należy:** `/uslugi`, `/uslugi/{slug}`, `/wypozyczalnia`, `/wypozyczalnia/{kategoria}`, strony
produktu do wypożyczenia (`routes/web.php`), kafelki produktów i kategorii, okruszki, dane
strukturalne produktu, wpisy produktów w mapie strony.

| Sąsiad | Gdzie się stykają |
|---|---|
| 1. Koszyk i zamówienie | formularz w `resources/views/services/show.blade.php` wysyła do `cart.add`; `Service::isOrderableOnline()` |
| 2. Dostępność i stany | `app/Support/Rental/TileAvailability.php`, `RentalAvailabilityService`, trasy `rental.calendar` i `rental.availability` |
| 5. Formularz produktu i import | `app/Filament/Resources/ServiceResource.php`, `RentalCategoryResource.php`, `app/Actions/Catalog/ImportCatalog.php` |
| 6. CMS | bloki `components/content-blocks/content-grid.blade.php`, `product-tabs.blade.php`, `category-tiles.blade.php`; `app/Support/ContentGrid/` |
| 10. Zapytania | przycisk zapytania na stronie produktu, `ServiceInquiryController.php` |
| 14. Wygląd | `components/ui`, `components/layout`, `resources/css/design-tokens.css` |

## Kluczowe pliki

| Plik | Rola |
|---|---|
| `routes/web.php` | kolejność tras (dosłowna przed parametryczną), limity żądań |
| `app/Http/Controllers/ServiceController.php` | `/uslugi`, wszystkie strony produktu, dane strukturalne produktu |
| `app/Http/Controllers/RentalController.php` | katalog, kategoria, dane strukturalne kategorii, robots i adres kanoniczny |
| `app/Models/Service.php` **(gorący, karta 5)** | `visibleOnSite`, `publicUrl()`, `isOrderableOnline()`, stawki |
| `app/Models/RentalCategory.php` | wiązanie po adresie, zastrzeżony adres `produkt` |
| `app/Traits/BelongsToOrganization.php` | zakres firmy na każdym zapytaniu |
| `app/Support/ContentGrid/ServiceGridQuery.php` | baza list, sortowania, cena w SQL |
| `app/Support/Storefront/RentalListingPage.php` | wyszukiwanie, sortowanie, „wolne dziś", stronicowanie |
| `app/Support/Storefront/CategoryListing.php` | parametry adresu, 24 na stronę |
| `app/Support/Storefront/ProductCardData.php` | wszystko, co drukuje kafelek |
| `app/Support/Storefront/Money.php`, `RentalLinePrice.php` | zapis kwoty; słowa wyliczenia ceny dla skryptu strony produktu |
| `app/Support/Storefront/ContactChrome.php` | telefon i kontakt na stronie produktu |
| `app/Models/Concerns/SyncsRentalPriceWithDailyRate.php`, `HasRentalBehavior.php` | kopia stawki dziennej w `price`; „na zapytanie" tylko dla wypożyczenia |
| `app/Observers/SitemapCacheObserver.php` | czyści mapę strony po zmianie |
| `app/Support/Storefront/CategoryTiles.php` | kafelki kategorii, liczniki, cena minimalna |
| `app/Support/Rental/TileAvailability.php` | „wolne dziś" hurtem dla listy |
| `app/Support/Seo/ServiceBreadcrumbs.php`, `MetaTagBuilder.php`, `SitemapBuilder.php` | okruszki, meta, mapa strony |
| `resources/views/services/show.blade.php` **(gorący)** | strona produktu; kalendarz i wyliczenie ceny w Alpine |
| `resources/views/services/index.blade.php`, `rentals/index.blade.php`, `rentals/category.blade.php` | listy |
| `resources/views/components/product-grid.blade.php`, `product-card.blade.php`, `category-grid.blade.php`, `category-card.blade.php` | kafelki |
| `resources/views/components/storefront/price.blade.php`, `card-action.blade.php`, `search-field.blade.php`, `pagination.blade.php` | części kafelka i listy |
| `resources/views/components/rental/category-toolbar.blade.php` | wyszukiwanie, sortowanie, filtr |
| `resources/css/product-card.css`, `category-card.css`; `resources/css/app.css` **(gorący, karta 14)** | wygląd |

Rolę modelu widoku pełnią `ProductCardData` i `CategoryTileData`. Kafelek nie robi zapytań; strona
produktu czyta w widoku ustawienia, kontakt i dane firmy.

## Niezmienniki

| # | Co nigdy nie może się zepsuć | Skąd | Test |
|---|---|---|---|
| 1 | Klient widzi tylko produkty i kategorie tej firmy, także przez adres wpisany ręcznie | `BelongsToOrganization`, `ServiceGridQuery`, kolejność w `bootstrap/app.php` | `RentalProductUrlTest`, `RentalCategoryPageTest`, `RentalCategoryTenantGuardTest`, `RentalCatalogueSearchTest`, `CategoryTilesTest`, `SitemapTest` |
| 2 | Ukryte znaczy ukryte: nieaktywny produkt nie ma listy, strony ani wpisu w mapie | `Service::scopeVisibleOnSite` | `ServiceGridQueryTest`, `RentalProductUrlTest`, `ServiceShowRelatedProductsTest` |
| 3 | O tym, czy da się zamówić, decyduje tylko `isOrderableOnline()`; ukryty przycisk niczego nie chroni | `Service.php`, `models.md` | `Cart/AddToCartTest` (serwer), `ProductPageOrderabilityTest` (przycisk) |
| 4 | „Cena na zapytanie" nie zdradza ceny: ani kwotą, ani kolejnością, ani filtrem, ani danymi dla wyszukiwarek | `blade-components.md`, `ProductCardData`, `ServiceGridQuery` | `ProductPageOrderabilityTest`, `ProductCardRenderTest`, `ProductCardDataTest`, `ServiceGridQueryTest`, `CategoryTilesTest` |
| 5 | Cena 0 oznacza brak ceny | [zasady produktu](../organizacja-agentow/zasady-produktu.md) nr 8 | `ProductCardDataTest`, `ZeroRentalRateTest`, `ProductPageOrderabilityTest` |
| 6 | Ceny są dokładnie takie, jak wpisała firma: dzień, stawka długa od N dni, godzina, tydzień, kaucja | zasady produktu nr 1 | `ProductCardDataTest`, `ZeroRentalRateTest` |
| 7 | Etykiety po polsku i angielsku; treść wpisana przez firmę ma jedną wersję | zasady produktu nr 7, `localisation.md` | `tests/Feature/Localisation/` |
| 8 | Zdjęcia idą przez dysk publiczny | `CLAUDE.md` | `ProductCardDataTest`, `ProductCardRenderTest`, `TenantScopedStorageUrlTest` |

## Testy obszaru

```bash
docker compose exec -T app php artisan test --parallel tests/Feature/Storefront tests/Feature/Rental tests/Feature/Seo tests/Feature/Services tests/Feature/Cms/ServiceGridQueryTest.php tests/Feature/Cart/AddToCartTest.php tests/Feature/ServiceControllerPaginationTest.php tests/Feature/Inquiries/ProductInquiryButtonTest.php tests/Feature/TenantScopedStorageUrlTest.php tests/Feature/Localisation tests/Unit/Support/Storefront tests/Unit/Models/ServiceTest.php tests/Unit/Models/ServiceTilePointsTest.php
```

Ponad 540 metod; polecenie obejmuje też kilka testów sąsiadów. Żaden z tych plików nie jest
w grupie `slow`. Zmiana w `app/Models/Service.php` i tak oznacza pełny zestaw (lista ścieżek
bramki).

Testy nie widzą strony: po zmianie widoku obejrzyj listę, kafelek i stronę produktu
w przeglądarce, na telefonie i na szerokim ekranie.

## Kto dostarcza treść

| Co widzi klient | Skąd |
|---|---|
| Nazwa, marka, opis, parametry, wyróżniki, zdjęcia | pracownik wypożyczalni w formularzu produktu albo import katalogu (obszar 5) |
| Stawki, kaucja, „cena na zapytanie" | jak wyżej |
| Widoczność, plakietka „Polecane", kolejność | pola `is_active`, `published_at`, `is_popular`, `sort_order` w formularzu |
| Nazwa, opis, treść strony, meta, ikona i zdjęcie kategorii | pracownik w kategoriach (`RentalCategoryResource`) |
| Telefon i przycisk zapytania na stronie produktu | ustawienia kontaktu i zapytań firmy |
| Styl kafelka, układ kafelków kategorii | ustawienia firmy |
| Cena netto obok brutto | ustawienie stawki VAT firmy |
| Liczba wolnych sztuk, nazwy oddziałów | stany i oddziały (obszary 2 i 8) |
| Etykiety interfejsu | `lang/pl` i `lang/en`: `services.php`, `rentals.php`, `storefront.php`, `common.php` |

## Reguły do przeczytania

- `.claude/rules/blade-components.md`: „cena na zapytanie" jest obsłużona wszędzie, gdzie pokazuje się cenę; jeden komponent kafelka, bez zapytań w środku.
- `.claude/rules/controllers.md`: trasa dosłowna przed parametryczną; adresy tylko z `publicUrl()`.
- `.claude/rules/rental-availability.md`: dostępność liczy wyłącznie `RentalAvailabilityService`.
- `.claude/rules/models.md`: `isOrderableOnline()` to jedyna reguła zamawialności.
- `.claude/rules/services.md`: klucz pamięci podręcznej zawiera firmę.
- `.claude/rules/localisation.md`, `frontend-quality.md`, `dark-theme.md`, `animations.md`.

## Dokumentacja do aktualizacji przy zmianie

`app/docs/features/rental-catalogue.md`, `seo-meta-tags.md`, `content-grid-visibility.md`,
`app/docs/features/oferta-na-stronie/` (README i fazy 3–5);
`docs/business/` z bliźniakami `.en.md`: `oferta-na-stronie`, `customer-journey-rental`,
`customer-journey-inquiry`, `purchase-process`, `guest-vs-authenticated`.

## Jak to działa: rzeczy nieoczywiste

- **Zakres firmy nie działa w konsoli,** a gdy ustalenie firmy się nie powiodło, zapytanie nie zwraca nic.
- **Logika ceny żyje w kilku miejscach,** które muszą mówić to samo: `ProductCardData` (kafelek), `DAILY_RATE_SQL` i `EFFECTIVE_PRICE_SQL` w `ServiceGridQuery` (sortowanie i filtr) oraz skrypt Alpine na stronie produktu, który odtwarza wyliczenie z serwera. Zmiana jednego wymaga sprawdzenia pozostałych.
- **„Wolne dziś" liczone jest dwiema drogami:** osobno dla `/uslugi` (`ServiceController`) i dla pozostałych list (`TileAvailability`); strona produktu ma własne wywołanie.
- **Dla wypożyczenia `price` jest kopią stawki dziennej;** zapisuje ją model.
- **Strona produktu ma dwie gałęzie** (wypożyczenie i usługa na godziny), które rysują różne zestawy bloków.
- **„Podobne produkty" mają własny znacznik i własny zapis ceny,** nie korzystają z komponentu kafelka.
- **Kwota z bazy to tekst.** `"0.00"` w warunku jest prawdą; brak ceny sprawdza się porównaniem liczby z zerem.
- **`x-product-grid` jest wspólny** z kreatorem rezerwacji i blokami CMS; kafelki kategorii używają stylów kafelka produktu.
- **Wyszukiwanie szuka po nazwie produktu.** Pasek narzędzi pojawia się od 9 produktów albo przy aktywnym filtrze; widoki filtrowane mają `noindex`.
- **`/uslugi` pokazuje oba typy,** ale produkt do wypożyczenia ma stronę pod `/wypozyczalnia/...`, nie pod `/uslugi/{slug}`.
- **Mapa strony jest w pamięci podręcznej per firma;** czyści ją `SitemapCacheObserver`.
- **`isOrderableOnline()` nie sprawdza stanów.** Przycisk zamówienia wymaga jeszcze włączonego modułu, zalogowania i wybranych dat.
- **Nieaktywna kategoria ma 404 na własnej stronie,** ale jej produkty pozostają dostępne pod swoimi adresami.
