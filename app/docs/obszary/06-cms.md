# Obszar 6: CMS: strony, bloki, sekcje, menu

**Poziom ryzyka:** wysoki ([progi](../organizacja-agentow/progi-ryzyka.md)). **Stan karty na:** 30.12.2026.

Strony firmy składane z sekcji, edytory sekcji w panelu i ich biblioteka, rysowanie sekcji na
witrynie, menu nawigacji, wewnętrzne odnośniki, aktualności, promocje i realizacje jako treść,
trasa „łap wszystko" dla stron.

## Granice

**Należy:** treść `Page`, `Post`, `Promotion`, `PortfolioItem`; bloki `{type, data}` i ich
edytory; biblioteka sekcji; dyspozytor bloków i widoki bloków; drzewa menu; wskaźniki odnośników;
trasa `/{slug}`.

| Sąsiad | Gdzie się stykają |
|---|---|
| 4. Katalog | bloki `content-grid`, `category-tiles`, `product-tabs`; `app/Support/ContentGrid/`; `LinkResolver` ładujący produkty i kategorie; `LinkTargetObserver` |
| 5. Formularz produktu | `ServiceResource` używa `SectionBuilder`; `SectionEditor::Product`; strona produktu drukuje własną, krótszą listę bloków |
| 7. Strona główna, szkielet, SEO | trasa `/`, `components/cms/layouts/home.blade.php`, `MetaTagBuilder`, `SitemapController` |
| 8. Oddziały | blok `content_grid` z `content_type=locations` |
| 14. Wygląd | `resources/css/app.css`, `components/blocks/partials`, `app/Filament/Support/BlockStyling.php` |

## Kluczowe pliki

| Plik | Rola |
|---|---|
| `app/Filament/Support/BuilderBlocks.php` **(gorący)** | rejestr bloków i ich edytory |
| `app/Filament/Support/BlockShell.php`, `CategoryBlocks.php`, `BlockStyling.php`, `BuilderBlockSummary.php` | rama bloku, bloki kategorii, pola wyglądu, nagłówki na liście sekcji |
| `app/Filament/Forms/Components/SectionBuilder.php` | edytor sekcji używany w formularzach |
| `app/Filament/Sections/SectionLibrary.php`, `SectionEditor.php`, `SectionGuard.php`, `SectionPreset.php` | karty biblioteki; które typy drukuje która strona; ochrona sekcji, których użytkownik nie widzi; gotowe zestawy |
| `resources/views/components/cms/partials/builder-blocks.blade.php` | dyspozytor bloków stron, aktualności, promocji i realizacji; strona produktu ma własne dwie pętle w `resources/views/services/show.blade.php` |
| `resources/views/components/content-blocks/*` | widoki bloków (`content-grid.blade.php` jest **gorący**) |
| `resources/views/components/cms/layouts/*`, `layout-wrapper`, `columns-grid`, `card`; `resources/views/pages/show.blade.php` | układy stron |
| `app/Http/Controllers/PageController.php`, `PostController.php`, `PromotionController.php`, `PortfolioController.php` | strony publiczne |
| `routes/web.php` | `/`, przedrostki treści, przekierowanie `/strona/{slug}`, `/{slug}` na samym końcu |
| `app/Models/Page.php`, `MenuItem.php`, `Post.php`, `Promotion.php`, `PortfolioItem.php` | modele treści |
| `app/Support/Cms/MenuTree.php` | jedyny piszący całe menu |
| `app/Support/Cms/PageMenuSync.php` | dwustronna synchronizacja flag strony i drzewa menu |
| `app/Services/NavigationService.php` | menu witryny z pamięci podręcznej, kolumny stopki |
| `app/Filament/Pages/MenuEditor.php`; `resources/views/components/navigation/*` | edytor i widok menu |
| `app/Support/Cms/LinkRef.php`, `LinkResolver.php`, `LinkFields.php`, `LinkTargetSearch.php` | wskaźnik odnośnika, jego rozwiązanie, lista pól-odnośników, wyszukiwanie celu |
| `app/Support/Cms/PlainText.php`, `app/Support/ContentGridResolver.php` | tekst z edytora jako zwykły tekst; które elementy siatki wolno pokazać |
| `app/Filament/Forms/Components/LinkPicker.php`, `LinkTargetField.php`, `app/Filament/Forms/StateCasts/LinkRefStateCast.php` | pole wyboru odnośnika |
| `app/Observers/PageObserver.php`, `LinkTargetObserver.php` | reakcja na zmianę strony i celu odnośnika; rejestracja w `app/Providers/AppServiceProvider.php` **(gorący, karta 17)** |
| `app/Filament/Resources/Pages/`, `Posts/`, `Promotions/`, `PortfolioItems/` | zasoby panelu, moduł `website` |
| `app/Console/Commands/RelativizeCmsLinksCommand.php`, `SeedWebsiteCommand.php` | `cms:relativize-links` (na sucho bez `--apply`), zasianie witryny |

## Niezmienniki

| # | Co nigdy nie może się zepsuć | Skąd | Test |
|---|---|---|---|
| 1 | Każdy typ bloku, który edytor oferuje, strona potrafi narysować | `SectionEditor.php` | `tests/Feature/Cms/SectionRenderedTypesTest`, `SectionLibraryTest` |
| 2 | Uszkodzone albo nieznane dane bloku nie psują strony rysowanej przez dyspozytor | nagłówek dyspozytora | `Cms/BuilderBlocksDispatcherTest` |
| 3 | Nic nie ginie przy zapisie; stara treść zachowuje każdą wartość | [zasady produktu](../organizacja-agentow/zasady-produktu.md) nr 3 | `PageFormBlocksFirstTest`, `SectionLibraryTest`, `ContentGridHiddenItemSaveTest`, `SeededHomepageIsSavableTest` |
| 4 | Zapisane sekcje, których użytkownik nie może edytować (własny HTML poza super-adminem), przechodzą przez zapis bez zmian; dostępność per firma ogranicza się na kartach biblioteki | `SectionGuard.php`, `SectionLibrary.php` | `SectionGuardTest` |
| 5 | Każde pole-odnośnik jest na liście `LinkFields::MAP` | `LinkFields.php` | `tests/Unit/Support/Cms/LinkFieldsTest` |
| 6 | Odnośnik przeżywa zmianę adresu celu; cel niedostępny albo z innej firmy nie rysuje nic | `LinkRef.php`, `LinkResolver.php` | `Cms/LinkRenderTest`, `LinkResolverTest` |
| 7 | Menu to jedno drzewo na położenie, dwa poziomy, zapis w jednej transakcji ze sprawdzeniem wersji | `MenuItem.php`, `MenuTree.php` | `Cms/MenuTreeTest`, `PageMenuSyncTest`, `MenuEditorTest` |
| 8 | Strony, menu, pamięć podręczna i trasa `/{slug}` są osobne dla każdej firmy | `BelongsToOrganization`, `services.md` | `RootDomainTenantIsolationTest`, `NavigationCacheTenantIsolationTest`, `MenuTreeTest`, `StorefrontWalkthroughTest` |
| 9 | Polecenia konsoli i zadania w kolejce podają firmę wprost (zakres firmy tam nie działa) | `LinkResolver.php`, `PageMenuSync.php` | `RelativizeCmsLinksCommandTest` |
| 10 | Treść nieopublikowana, wygasła albo nieaktywna jest ukryta w siatkach i odnośnikach | zakresy modeli, `content-grid-visibility.md` | `Cms/ContentGridVisibilityTest`, `LinkRenderTest` |
| 11 | Adres strony jest unikalny w firmie; adresy zastrzeżone są odrzucane | `Page::RESERVED_SLUGS`, `migrations.md` | testy `*ResourceSlugUniqueScopeTest`, `PageReservedSlugWypozyczalniaTest`, `Cms/PageReservedSlugRouteTest`, `Cms/PageReservedSlugFormTest` |
| 12 | Tekst z edytora użyty jako zwykły tekst przechodzi przez `PlainText::fromHtml` | `blade-components.md` | `Cms/ContentCardTextTest`, `PlainTextTest` |
| 13 | Etykiety interfejsu po polsku i angielsku; treść i menu firmy mają jedną wersję | `localisation.md` | `tests/Feature/Localisation/` |

## Testy obszaru

```bash
docker compose exec -T app php artisan test --parallel tests/Feature/Cms tests/Feature/Navigation tests/Unit/Support/Cms tests/Unit/Support/ContentGrid
docker compose exec -T app php artisan test --parallel --filter='Section|Menu|Link|ContentGrid|Page|Post|Promotion|Portfolio|CategoryBlocks|Navigation'
```

Drugie polecenie jest szerokie i łapie też kilka testów spoza obszaru. `SectionLibraryTest`
i `PanelWalkthroughTest` są w grupie `slow`: **zmiana edytora sekcji oznacza pełny zestaw testów.**
MySQL zmienia kolejność kluczy JSON, więc treść porównuje się przez `assertSameJson()`.

## Kto dostarcza treść

| Co | Skąd |
|---|---|
| Strony, aktualności, promocje, realizacje, teksty i zdjęcia sekcji, pozycje menu | pisze i wgrywa wypożyczalnia |
| Strona główna z sekcjami, strona „O nas", pozycja menu do oferty | zasiewane przy wdrożeniu (`app/Actions/Onboarding/SeedTenantWebsite.php`) |
| Która strona jest główną, tytuł kolumny stopki, strony regulaminu i polityki prywatności | ustawienia firmy |
| Siatki produktów w trybie automatycznym, kafelki kategorii | system bierze z katalogu |
| Stałe napisy bloków | klucze w `lang/pl` i `lang/en` |

**Zasada produktu nr 2:** sekcja, która zostaje pusta, dopóki firma nie napisze tekstu, nie
powstaje. Wypożyczalnie nie mają czasu pisać. Nowy blok musi mieć źródło treści, które już
istnieje, albo sensowną treść domyślną.

## Reguły do przeczytania

- `.claude/rules/filament.md`: przestrzenie nazw v4; lista wyboru zapisująca tablicę potrzebuje rzutowania stanu.
- `.claude/rules/filament-resources.md`: po zmianie formularza sprawdź skutek na witrynie.
- `.claude/rules/blade-components.md`: ręcznie wybrane elementy siatki są filtrowane przy rysowaniu.
- `.claude/rules/frontend-quality.md`: żadnych klas składanych z kawałków; kolumny tylko przez `x-cms.columns-grid`.
- `.claude/rules/models.md`: nowa kolumna JSON trafia na listę normalizacji pustych wartości.
- `.claude/rules/tests.md`, `services.md`, `migrations.md`, `localisation.md`.

## Dokumentacja do aktualizacji przy zmianie

`app/docs/features/section-library.md`, `cms-page-menu.md`, `content-grid-visibility.md`,
`tenant-website-seeder.md`, `app/docs/features/oferta-na-stronie/` (linki i menu, sekcje
algorytmiczne); `docs/business/page-sections.md` i `oferta-na-stronie.md` z bliźniakami `.en.md`;
`docs/features/cms-system/`, `docs/features/navigation-system/README.md`.

## Jak to działa: rzeczy nieoczywiste

- **Dodanie bloku to siedem miejsc naraz** (tabela „Adding a block" w `section-library.md`): definicja w `BuilderBlocks`, gałąź w dyspozytorze, widok `content-blocks/{typ}.blade.php`, `SectionEditor`, karta w `SectionLibrary` z obrazkiem, `BuilderBlockSummary`, a dla odnośników `LinkFields::MAP`.
- **Dyspozytor odrzuca wartości nieskalarne** dla części kluczy; nowe pole-tablica w wąskim bloku musi przejść ten filtr.
- **Blok, który nic nie drukuje, nie dostaje opakowania.**
- **Liczbowe klucze listy wyboru zapisują się jako liczby** (`4`, nie `'4'`): używaj `GridColumns::normalize()`.
- **Stare bloki nie mają nowszych kluczy.** Uzupełnia je `afterStateHydrated`, a nieznany wybór obsługuje `BlockShell::fallBackTo()`.
- **Pole odnośnika to dwa pola obok siebie:** `<nazwa>_ref` (wskaźnik) i ukryta `<nazwa>` (ścieżka). Bez `LinkRefStateCast` stan-tablica znika przy wczytaniu.
- **`SectionGuard` porównuje ukryte wpisy bez względu na kolejność kluczy JSON.**
- **Pusta treść `[]` i puste `<p></p>` zapisują się jako NULL.**
- **`PageMenuSync` pisze flagi strony przez konstruktor zapytań,** żeby zdarzenie modelu nie wróciło pętlą; działa tylko przy zmianie `show_in_menu` albo `menu_location`.
- **Pamięć podręczna menu** ma klucz z wersją, położeniem i firmą, 30 minut; zmiana kształtu danych wymaga podbicia wersji.
- **`LinkResolver` żyje jedno żądanie** i ma limit 200 wskaźników.
- **Adresy zastrzeżone mają jedno źródło w `Page`, dwie stałe.** `SYSTEM_PATH_SEGMENTS` to słowa systemu: trasa `/{slug}` (`Page::slugRoutePattern()`) nie obsługuje ich jako całego pierwszego członu (`admin`, `admin/x`), a sam początek (`administracja`) to zwykła strona. `RESERVED_SLUGS` to te same słowa plus własne słowa witryny (`kontakt`, `login`, ...): formularz (`Page::isReservedSlug()`, bez względu na wielkość liter) odrzuca każde z nich jako cały adres oraz wszystko pod słowem systemu. Słów witryny trasa nie odrzuca (`kontakt/mapa` to zwykła strona). Trasa pakietu zarejestrowana po tej trasie pod nowym przedrostkiem wywraca `Cms/PageReservedSlugRouteTest`: dopisz wtedy słowo do `SYSTEM_PATH_SEGMENTS`. Ścieżki systemu rozpoznają też, każde z własną listą, powrót po logowaniu (`IntendedDestination::DENYLISTED_PATH_PREFIXES`, obszar 9) i kontrola dostępu pracownika do panelu (`ResolveTenant::staffCanAccessTenant()`, obszar 15): zmieniasz słowa systemu, przejrzyj wszystkie trzy miejsca.
- **Blok „Własny HTML” widzi tylko super-admin.** Na stosie jednej firmy takiej roli nie ma, więc blok jest tam niedostępny.
- **Pozycja menu do oferty** jest zasiewana tylko firmom z włączonym wypożyczaniem.
- **Klasa zwracana z PHP musi wystąpić też w pliku Blade.** Obraz produkcyjny buduje style bez katalogu `app/`: lokalnie taka klasa działa, na serwerze jej nie ma (`frontend-quality.md`).
- **Treść z edytora tekstu jest drukowana jako HTML.** Każde nowe miejsce, które wypisuje treść firmy, wymaga przeglądu bezpieczeństwa.
