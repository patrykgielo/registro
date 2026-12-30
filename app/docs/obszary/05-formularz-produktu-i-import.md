# Obszar 5: Formularz produktu i import katalogu

**Poziom ryzyka:** wysoki ([progi](../organizacja-agentow/progi-ryzyka.md)). **Stan karty na:** 30.12.2026.

Jak pracownik wypożyczalni dodaje i zmienia produkt w panelu (zakładki, zapis jednej zakładki,
ceny i progi, specyfikacja, wyróżniki, zdjęcia, kategoria, pole ilości) oraz jak wgrywa się cały
katalog z pliku.

## Granice

**Należy:** tworzenie i edycja produktu (`Service`, oba typy), usuwanie (pojedyncze i zbiorcze),
zapis per zakładka, polecenia
importu katalogu: wgranie, status, odblokowanie, cofnięcie (`app/Console/Commands/CatalogImport*.php`).
Import uruchamia się z wiersza poleceń; ekranu wgrywania w panelu nie ma.

| Sąsiad | Gdzie się stykają |
|---|---|
| 2. Dostępność i stany | `app/Actions/Inventory/RouteQuantityFieldToPrimaryLocationStock.php`, `SyncServiceLocationStock` (wołane z `CreateService.php`), `ServiceResource/RelationManagers/LocationStocksRelationManager.php`, `UnitsRelationManager.php` |
| 4. Katalog i strona produktu | `app/Models/Service.php`: `publicUrl()`, `TILE_POINTS_LIMIT`, `isOrderableOnline()` |
| 6. CMS | `app/Filament/Support/BuilderBlocks.php`, `app/Filament/Forms/Components/SectionBuilder.php`, `app/Filament/Sections/` (sekcje treści produktu) |
| 13. Role i uprawnienia | `app/Filament/Resources/BaseResource.php` |
| 14. Wygląd | układ formularza w `ServiceResource.php` |

Kategorie edytuje się osobno: `app/Filament/Resources/RentalCategoryResource.php`, model
`app/Models/RentalCategory.php`.

## Kluczowe pliki

| Plik | Rola |
|---|---|
| `app/Filament/Resources/ServiceResource.php` **(gorący)** | cały formularz, tabela i relacje; zakładki: Podstawowe, Cena i czas trwania, Cena i magazyn, Specyfikacja, Treść, SEO i konwersja |
| `app/Filament/Resources/ServiceResource/Pages/EditService.php` | zapis zakładki i całości, przypięcie typu, scalanie `metadata`, kierowanie pola ilości |
| `app/Filament/Resources/ServiceResource/Pages/CreateService.php` | wiersze stanów po utworzeniu |
| `app/Filament/Traits/SavesFormPerTab.php` | `saveTab()`, mapa zakładek, własność ścieżek pól |
| `app/Filament/Traits/StaysOnPageAfterSave.php`, `CreatesAndRedirectsToEdit.php` | przekierowania i powiadomienia |
| `app/Models/Service.php` **(gorący)** | pola, rzutowania, haki `saving`, strażnik kategorii innej firmy, niezmienny typ |
| `app/Models/Concerns/NormalizesSpecsShape.php` | specyfikacja jako lista; `highlight` tylko gdy prawda |
| `app/Models/Concerns/SyncsRentalPriceWithDailyRate.php` | dla wypożyczenia `price` = stawka dzienna |
| `app/Models/Concerns/HasRentalBehavior.php` | „cena na zapytanie" tylko dla wypożyczenia |
| `app/Traits/NormalizesEmptyJsonToNull.php` | `[]` i pusty HTML zapisują się jako NULL |
| `app/Filament/Support/TenantScopedUniqueRule.php` | unikalność adresu produktu w obrębie firmy |
| `app/Support/Catalog/CatalogDocument.php` | odczyt pliku importu |
| `app/Support/Catalog/CatalogProductValidator.php` | normalizacja i reguły importu; powtarzają reguły formularza ręcznie, a zgodności pilnuje `CatalogImportFormParityTest` (świadome różnice są w opisie klasy) |
| `app/Actions/Catalog/ImportCatalog.php` | fazy, blokada, jedna transakcja, mapowanie pól |
| `app/Actions/Catalog/RevertCatalogImport.php` | cofnięcie z rejestru |
| `app/Support/Catalog/SafeImageFetcher.php`, `PublicIpGuard.php`, `LocalImageLoader.php`, `ImageInspector.php`, `FetchBudget.php` | pobieranie i sprawdzanie zdjęć |
| `app/Models/CatalogImportBatch.php`, `CatalogImportItem.php` | rejestr importu |
| `config/catalog_import.php` | limity importu |

Gorące także: `lang/pl/**`, `lang/en/**` (zmiana istniejącego klucza).

## Niezmienniki

| # | Co nigdy nie może się zepsuć | Skąd | Test |
|---|---|---|---|
| 1 | Nic nie ginie; zapis bez zmian nie zmienia danych | [zasady produktu](../organizacja-agentow/zasady-produktu.md) nr 3 | `ServiceFormEditCharacterizationTest`, `ServiceFormPerTabSaveDataIntegrityTest`, `ServiceResourceSpecsUnitNoopSaveTest`, `PanelWalkthroughTest` |
| 2 | Klucze `metadata`, których formularz nie pokazuje, przeżywają zapis | `EditService.php`, `filament-resources.md` | `ServiceFormEditCharacterizationTest` |
| 3 | Zapis zakładki nie rusza danych innych zakładek | `SavesFormPerTab` | `ServiceFormPerTabSaveOwnershipTest` |
| 4 | Zapis strony jest transakcją | `filament.md`, `app/docs/decisions/ADR-016-filament-save-transactions.md` | `FilamentSaveTransactionsTest` |
| 5 | Firma sama ustala ceny: żadnych reguł ograniczających cennik poza spójnością pól | zasady produktu nr 1 | brak osobnego testu |
| 6 | Cena 0 oznacza brak ceny | zasady produktu nr 8; `Service::MIN_RATE`, `isOrderableOnline()` | `ServiceFormRentalPriceTest` |
| 7 | Każde zapytanie w zakresie firmy; kategoria i adres tylko z własnej firmy | `BaseResource`, `Service.php` | `ServiceFormForeignCategoryTest`, `ServiceResourceSlugUniqueScopeTest` |
| 8 | Uprawnienia przez metody `can*()` zasobu | `BaseResource` | `ResourceAuthorizationWiringTest` |
| 9 | Import i formularz tak samo oceniają przypadki z testu zgodności; nowa reguła formularza = nowy przypadek w teście | `CatalogProductValidator` | `tests/Feature/Catalog/CatalogImportFormParityTest` |
| 10 | Najwyżej 4 wyróżnione parametry; niewyróżniony wiersz nie ma klucza `highlight` | `NormalizesSpecsShape` | `ServiceFormTileHighlightsTest`, `CatalogSpecHighlightTest` |
| 11 | Ukryta zakładka i typ podmieniony w przeglądarce niczego nie zapisują | `EditService.php` | `ServiceFormPerTabSaveAccessAndFeedbackTest` |
| 12 | Import jest w całości albo wcale; cofnięcie usuwa tylko swoją paczkę | `ImportCatalog`, dokument importera | `CatalogImportCommandTest`, `CatalogImportHardeningTest`, `CatalogImportRevertTest` |
| 13 | Teksty dla klienta po polsku i angielsku; panel po polsku | zasady produktu nr 7, `localisation.md` | `tests/Feature/Localisation/` |

## Testy obszaru

```bash
docker compose exec -T app php artisan test --parallel --filter='ServiceForm|ServiceResource'
docker compose exec -T app php artisan test --parallel tests/Feature/Catalog
docker compose exec -T app php artisan test --parallel tests/Unit/Catalog
docker compose exec -T app php artisan test --parallel --filter='PanelWalkthrough|FilamentSaveTransactions|ResourceAuthorizationWiring|Localisation'
```

- `tests/Feature/Filament/ServiceForm*Test.php` (ok. 260 metod), `ServiceResource*Test.php`, `tests/Feature/Catalog/` (ok. 160).
- Część klas jest w grupie `slow` (lista: `tests/Unit/SlowGroupIsDeclaredTest.php`). **Zmiana w tym
  obszarze zawsze oznacza pełny zestaw testów**, nie szybki.
- `CatalogImportAutoIncrementMysqlTest` wymaga MySQL i `CATALOG_MYSQL_TESTS=1`.

## Kto dostarcza treść

| Co | Skąd |
|---|---|
| Nazwa, opis, ceny, parametry, wyróżniki, kategoria | wpisuje pracownik wypożyczalni w zakładkach formularza |
| Zdjęcie główne i galeria | wgrywa pracownik (jpeg, png, webp); galeria to sekcje w treści produktu |
| Cały katalog naraz | plik JSON od wypożyczalni albo przygotowany przy wdrożeniu; tylko produkty do wypożyczenia; import **tworzy**, nigdy nie aktualizuje. Pola i reguły: `app/docs/features/catalog-json-importer.md` |
| Wzór parametrów dla branży | ustawienie firmy (`app/Enums/Industry.php`) |
| Słownictwo („wypożycz", „zarezerwuj") | typ rezerwacji firmy (`app/Support/Terminology.php`, `lang/*/terminology.php`) |

Tylko z importu: pole `description` (opis zapasowy). Jednostki i stany per oddział edytuje się
w zakładkach pod formularzem, podpisy zdjęć w sekcjach treści. Tylko z formularza: obszar
działania, nakładka zdjęcia głównego, „popularne", „cena od".

## Reguły do przeczytania

- `.claude/rules/filament-resources.md`: każda zmiana formularza utrzymuje zielone oba testy charakteryzujące; nowe pole trafia do istniejącej zakładki.
- `.claude/rules/filament.md`: transakcje zapisu włącza się per strona; lista wyboru zapisująca tablicę potrzebuje własnego rzutowania stanu.
- `.claude/rules/models.md`: nowa kolumna JSON albo HTML trafia na listy normalizacji.
- `.claude/rules/tests.md`: nowa wolna klasa testów musi być zgłoszona i objęta listą ścieżek bramki.
- `.claude/rules/rental-availability.md`: dotyczy `Service.php`; jedno wejście do stanów.
- `.claude/rules/console-commands.md`: dotyczy poleceń importu.
- `.claude/rules/localisation.md`.

## Dokumentacja do aktualizacji przy zmianie

`app/docs/features/catalog-json-importer.md`, `app/docs/features/section-library.md`,
`app/docs/features/lokalizacje/tryb-jednooddzialowy.md`,
`app/docs/features/oferta-na-stronie/faza-3-terminologia.md`,
`app/docs/decisions/ADR-016-filament-save-transactions.md`,
`docs/features/service-pages/README.md`, `docs/business/oferta-na-stronie.md` i `.en.md`.

## Jak to działa: rzeczy nieoczywiste

- **`features` ma dwa pola-listy na jednej ścieżce stanu.** Oba się wczytują, dlatego formularz ma własne `afterStateHydrated`.
- **Własność pola wyznacza nazwa zakładki.** `duration_minutes` jest ukryte w jednej zakładce i edytowane z innej; przypisanie robi `tabPathOwnershipOverrides()`. Zmiana nazwy zakładki zmienia klucz właściciela.
- **Zapis zakładki ma inną kolejność haków niż zapis całości** (`saveFormComponentOnly()`), a `Halt` kończy go po cichu. Nie nadpisuj `handleRecordUpdate()`.
- **Pole ilości ma kilku piszących:** formularz, zakładki stanów i jednostek, import. Bywa wyłączone (kilka oddziałów, jednostki). Zmiana jednostki odświeża otwarty formularz zdarzeniem.
- **`price` dla wypożyczenia zapisuje model,** nie formularz.
- **`recalculateQuantityTotal()` pisze przez `DB::table()`:** bez zdarzeń modelu i bez `updated_at`.
- **Ukryty blok w edytorze sekcji nie jest zabezpieczeniem.** Elementów nierysowanych pilnuje `SectionGuard`.
- **Nazwa produktu jest unikalna w firmie na poziomie bazy;** formularz nie ma na to reguły.
- **Import zapisuje każdy klucz bloku zdjęcia,** żeby ponowny zapis w panelu dawał identyczne dane.
- **Testy o nazwie `known_gap` w `ServiceFormEditCharacterizationTest`** przypinają obecne wyjątki od zasady „nic nie ginie". Przeczytaj je przed planowaniem zmiany zapisu.
- **Produkt z historią nie usuwa się jak pusty:** zamówienia, koszyki i wypożyczenia blokują usunięcie na poziomie bazy.
