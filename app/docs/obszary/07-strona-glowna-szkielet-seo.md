# Obszar 7: Strona główna, szkielet witryny, SEO

**Poziom ryzyka:** średni ([progi](../organizacja-agentow/progi-ryzyka.md)). **Stan karty na:** 30.12.2026.

Wszystko, co wspólne dla stron witryny wypożyczalni: strona główna, nagłówek, menu, pasek kontaktu,
przyciski na telefonie, stopka. Do tego to, co widzi wyszukiwarka: tytuły, opisy, mapa strony, dane
strukturalne.

## Granice

**Należy:** trasa `/` i zaślepka strony głównej, układ `resources/views/layouts/app.blade.php`
(nagłówek dokumentu, nagłówek, stopka, komunikaty, GTM), wyświetlanie menu, pasek kontaktu i przyciski
na telefonie, przełącznik oddziału w nagłówku, tytuły i opisy meta, `/sitemap.xml`,
`public/robots.txt`, strony przerwy technicznej.

| Sąsiad | Gdzie się stykają |
|---|---|
| 4. Katalog i strona produktu | adres kanoniczny, `robots` i dane strukturalne katalogu i produktu: `app/Http/Controllers/RentalController.php`, `app/Http/Controllers/ServiceController.php`, `app/Support/Seo/ServiceBreadcrumbs.php`; `SitemapBuilder`, `MetaTagBuilder` i `SitemapCacheObserver` są też na karcie 4 |
| 6. CMS | treść strony głównej i bloki; edytor menu `app/Filament/Pages/MenuEditor.php`, `app/Support/Cms/MenuTree.php`, `PageMenuSync.php`; catch-all `/{slug}` |
| 8. Oddziały i godziny | `app/Support/LocationContext.php`, `app/Http/Controllers/LocationSelectionController.php`, `app/Support/Storefront/BranchHours.php`, `app/Support/Seo/LocalBusinessSchema.php` |
| 10. Zapytania | okno „Zapytaj" (`resources/views/components/inquiry/modal.blade.php`), trasy `service.inquiry` (strona produktu) i `inquiry.store` (przyciski na telefonie, blok zapytania) |
| 13. Ustawienia panelu | `app/Support/Settings/SettingsManager.php` (gorący, karta 13), `app/Filament/Pages/SystemSettings.php` (gorący, karta 13), `app/Filament/Pages/ContactBarSettings.php`, `app/Filament/Pages/DesignHub.php`, `app/Filament/Pages/MaintenanceSettings.php` |
| 14. Wygląd | `resources/css/app.css` (gorący, karta 14): wysokości paska, nagłówka i przycisków; kolory marki i font |
| 15. Firmy i platforma | `app/Http/Middleware/ResolveTenant.php`; strony firmy zawieszonej i zamkniętej (tylko stack współdzielony; dedykowany odpowiada 404) |
| 16. Analityka | `data-page-type` na `<body>`, `resources/js/tracker/` |

## Kluczowe pliki

| Plik | Rola |
|---|---|
| `routes/web.php` | trasa `home` (domknięcie), `sitemap`, catch-all na końcu pliku |
| `resources/views/layouts/app.blade.php` | `<title>`, opis meta, zmienne koloru i fontu, `@stack('head')`, nagłówek, stopka |
| `resources/views/home-fallback.blade.php` | zaślepka, gdy nie ma strony głównej do pokazania |
| `resources/views/pages/show.blade.php`, `resources/views/components/cms/layouts/home.blade.php` | strona CMS i układ `home` |
| `resources/views/components/nav/header.blade.php`, `footer.blade.php` (w `resources/views/components/nav/`) | nagłówek z szufladą mobilną; stopka |
| `resources/views/components/nav/contact-bar.blade.php`, `contact-panel.blade.php`, `contact-dock.blade.php`, `branch-switcher.blade.php` (w `resources/views/components/nav/`) | pasek kontaktu, panel godzin, przyciski na telefonie, lista oddziałów |
| `resources/views/components/navigation/` | jedno drzewo menu dla nagłówka, szuflady, stopki i podglądu w edytorze |
| `resources/views/components/gtm-head.blade.php`, `gtm-body.blade.php` | Google Tag Manager |
| `app/Services/NavigationService.php` | drzewo menu, jego pamięć podręczna, kolumny stopki |
| `app/Observers/LinkTargetObserver.php` | czyści menu po zmianie adresu lub widoczności kategorii wypożyczalni, produktu lub promocji i po ich usunięciu |
| `app/Support/Storefront/ContactChrome.php`, `ContactDetails.php`, `ContactBarColours.php` | co i z jakimi danymi pokazują pasek i przyciski |
| `app/Support/Cms/LegalLinks.php` | linki do polityki prywatności i regulaminu w stopce |
| `app/Support/Seo/MetaTagBuilder.php` | tytuł i opis stron treści |
| `app/Support/Seo/SitemapBuilder.php`, `app/Http/Controllers/SitemapController.php`, `app/Observers/SitemapCacheObserver.php` | mapa strony i jej pamięć podręczna |
| `app/View/Composers/PageTypeComposer.php` | typ strony dla analityki |
| `app/Providers/AppServiceProvider.php` (gorący, karta 17) | zmienne wspólne widoków, rejestracja obserwatorów |
| `app/Http/Middleware/CheckMaintenanceMode.php`, `resources/views/errors/` | przerwa techniczna i samodzielne strony błędów |
| `resources/js/contact-bar.js`, `resources/js/contact-dock.js` | zachowanie paska i przycisków |

Gorące także: `lang/pl/**`, `lang/en/**` (zmiana istniejącego klucza).

## Niezmienniki

| # | Co nigdy nie może się zepsuć | Skąd | Test |
|---|---|---|---|
| 1 | Domena bez firmy (stack współdzielony) pokazuje zaślepkę, bez strony głównej i menu firmy z wcześniejszej wizyty | komentarz trasy `home`, `NavigationService::cacheKey()` | `HomeRouteRootDomainTest::test_poisoned_session_does_not_leak_tenant_homepage_on_root_domain`, `NavigationCacheTenantIsolationTest::test_root_domain_navigation_renders_without_a_tenant_and_does_not_mix_tenant_menus`, `::test_menu_items_do_not_leak_between_tenants_or_onto_the_root_domain` |
| 2 | Menu jednej firmy nie trafia do drugiej przez pamięć podręczną | `NavigationService` | `NavigationCacheTenantIsolationTest::test_navigation_menu_does_not_leak_between_tenants_on_shared_cache` |
| 3 | Mapa strony zawiera tylko adresy własnej firmy; bez firmy odpowiada 404 | `SitemapBuilder`, `RequireTenant` | `SitemapTest::test_sitemaps_do_not_leak_urls_between_tenants`, `::test_the_new_entries_do_not_leak_between_tenants`, `::test_sitemap_returns_404_on_root_domain`, `SitemapRentalProductUrlTest::test_a_category_of_another_tenant_never_leaks_into_an_address` |
| 4 | Mapa strony zawiera tylko to, co odwiedzający może otworzyć | warunki widoczności w `SitemapBuilder` | promocje: `SitemapTest::test_sitemap_lists_only_active_and_currently_valid_promotions`; puste i wyłączone kategorie wypożyczalni: `SitemapTest::test_sitemap_lists_the_catalogue_indexes_categories_and_promotions_of_a_rental_tenant`; pusty katalog: `::test_sitemap_omits_the_indexes_when_the_catalogue_is_empty`; adresy szkiców stron, wpisów, realizacji i niewidocznych produktów: brak testu |
| 5 | Witryna firmy pokazuje jej nazwę i logo, nie cudze ani platformy | `SettingsManager::brandName()`, `tenant-branding.md` | `TenantBrandNameRegressionTest::test_tenant_without_logo_shows_own_name_not_registro`, `::test_two_tenants_do_not_leak_each_others_brand_name`, `NoForeignBrandingRegressionTest::test_public_page_never_links_a_bundled_logo_asset_when_none_configured`; cudze logo między firmami: brak testu |
| 6 | Pasek i przyciski nie pokazują kontaktu ani ustawień innej firmy | `ContactChrome` | `ContactChromeTest::test_one_company_never_sees_anothers_contact_or_settings` |
| 7 | Linki prawne w stopce prowadzą tylko do wybranych przez firmę, własnych, publicznie dostępnych stron | `LegalLinks` | `FooterLegalLinksTest::test_a_draft_a_deleted_or_a_foreign_page_gives_no_link`, `::test_a_global_row_is_not_inherited_by_a_tenant_that_never_chose`, `::test_one_tenants_choice_does_not_show_for_another` |
| 8 | Menu nie pokazuje pozycji, której cel wybrany z listy jest niedostępny (ręcznie wpisanego adresu nie sprawdza) | `NavigationService::resolveNodes()` | `NavigationTreeTest::test_unavailable_children_are_hidden_and_an_empty_parent_disappears`, `NavigationInvalidationTest::test_deactivating_the_target_hides_the_entry_and_reactivating_brings_it_back` |
| 9 | Przyciski na telefonie nie pojawiają się w koszyku, zamówieniu, koncie, rezerwacji i logowaniu | `ContactChrome::DOCK_ROUTES` | `ContactChromeTest::test_the_buttons_show_on_the_content_and_offer_routes_only`, `ContactBarRenderTest::test_the_cart_has_no_dock` |
| 10 | Tekst wpisany przez firmę nie wychodzi poza HTML ani blok JSON-LD | escapowanie Blade, flagi JSON | pasek: `ContactBarRenderTest::test_branch_texts_are_escaped`; oddział: `LocalBusinessSchemaTest::test_tenant_text_cannot_close_the_script_tag`; menu i nazwa marki: brak osobnego testu |
| 11 | Przy jednym albo żadnym aktywnym oddziale nie ma przełącznika | `LocationContext::selectionRequired()` | `LocationSwitcherTest::test_single_location_tenant_gets_no_trace_of_the_switcher`, `::test_zero_location_tenant_gets_no_trace_of_the_switcher` |
| 12 | Strona główna pokazuje tylko opublikowaną stronę | trasa `home` | brak testu |
| 13 | W trybie konserwacji odwiedzający bez obejścia dostaje na `/` stronę przerwy (503), a z innych stron przekierowanie na `/`; panel, Livewire, logowanie i reset hasła przechodzą | `CheckMaintenanceMode` | brak testu |
| 14 | Teksty witryny są po polsku i angielsku | zasady produktu nr 7 | `tests/Feature/Localisation/` |

## Testy obszaru

```bash
docker compose exec -T app php artisan test --parallel --filter='Seo|Navigation|RootDomain|HomeRoute|HomepageRegression|TenantBrandName|NoForeignBranding|Footer|ContactChrome|ContactBar|LocationSwitcher|LocalBusinessSchema|LocationCardComponent|ResolveTenant|MenuTree|PageMenuSync|MenuEditor|Localisation'
```

- Zmiana w układzie dotyka wszystkich stron na `layouts.app` (logowanie, rejestracja i hasło mają własny dokument: `resources/views/components/ios/auth-card.blade.php`): przed PR-em pełny zestaw testów i sprawdzenie
  w przeglądarce na komputerze i telefonie.

## Kto dostarcza treść

„Administrator" to rola `admin` albo `super-admin`. Zakładki „CMS" i „Integrations", edytor menu
i strona paska kontaktu są widoczne dla firmy z modułem `website`.

| Co | Skąd |
|---|---|
| Która strona jest główną, strony polityki i regulaminu | administrator, ustawienia, zakładka „CMS" |
| Treść strony głównej | administrator w edytorze stron (obszar 6); startową tworzy operator ręcznie poleceniem `onboarding:seed-website` (`app/Console/Commands/SeedWebsiteCommand.php`) |
| Menu w nagłówku i stopce | administrator w edytorze menu; przełącznik „Pokaż w menu" na stronie |
| Tytuł kolumny luźnych linków w stopce | klucz `storefront.footer.navigation` |
| Nazwa w tytułach, nagłówku i stopce | `design.brand_name_override`, inaczej nazwa firmy |
| Logo, kolor marki, font | logo: administrator w ustawieniach (zakładka „Wygląd") albo na stronie „Wygląd marki"; kolor marki, font i `design.brand_name_override`: strona „Wygląd marki", tylko firma z modułem `design` (obszar 14) |
| Telefon i adres na pasku | telefon: oddział wybrany, potem główny, potem dane firmy (zakładka „Contact"); adres: z oddziału, a dane firmy tylko gdy nie ma żadnego aktywnego oddziału |
| Kontakt w stopce | zakładka „Contact" |
| Włączenie paska, jego kolor, przyciski na telefonie | administrator na stronie paska kontaktu |
| Tytuł i opis meta | pola `meta_title` i `meta_description` stron, wpisów, realizacji, kategorii i produktów (lista `/wypozyczalnia` bierze tytuł i opis z tłumaczeń); bez nich nazwa lub tytuł i marka, opis zależnie od typu |
| Mapa strony, dane strukturalne | system, z katalogu, treści i oddziałów |
| `robots.txt` | plik w repozytorium, jeden dla wszystkich firm, niczego nie blokuje |
| GTM i baner zgody na ciasteczka | włącznik i identyfikator kontenera w zakładce „Integrations"; baner konfiguruje się w GTM |
| Stałe napisy | `lang/{pl,en}/storefront.php`, `errors.php` |

## Reguły do przeczytania

- `.claude/rules/architecture-models.md`: firma z hosta albo przypięta; linki poza żądaniem.
- `.claude/rules/middleware.md`: kolejność rozpoznania firmy, konserwacji i oddziału.
- `.claude/rules/services.md`: klucz pamięci podręcznej niesie firmę, czyszczenie nadąża za kluczem.
- `.claude/rules/blade-components.md`, `frontend-quality.md`, `animations.md`, `dark-theme.md`: każda zmiana w układzie i nawigacji.
- `.claude/rules/controllers.md`: kontroler mapy strony.
- `.claude/rules/localisation.md`.

## Dokumentacja do aktualizacji przy zmianie

`app/docs/features/seo-meta-tags.md`, `cms-page-menu.md`, `tenant-branding.md`
(w `app/docs/features/`), `app/docs/features/oferta-na-stronie/linki-i-menu.md`,
`faza-6-zaufanie-i-zapytania.md`, `app/docs/analytics/technical-reference.md`,
`docs/business/oferta-na-stronie.md`, `customer-journey-locations.md`, `admin-business-overview.md`
(i ich `.en.md`).

## Jak to działa: rzeczy nieoczywiste

- **Strona główna ma własną ścieżkę.** Domknięcie trasy `home` renderuje `pages.show` bez `PageController`; zmianę danych widoku robi się w obu miejscach (`recentPosts` przekazuje tylko kontroler).
- **Stack dedykowany nie ma domeny bez firmy:** firmę wyznacza `TENANT_SLUG`, a host spoza `TENANT_HOSTS` nie dostaje witryny (404 z `ResolveTenant`, a 400, gdy wcześniej odrzuci go `TrustHosts`).
- **Trasa `home`, menu i linki prawne czytają firmę z atrybutu żądania `tenant`,** nie z sesji.
- **Catch-all `/{slug}` musi być ostatni** w `routes/web.php`.
- **Tytuł karty to `metaTitle`, potem `title`, potem marka.** Układ nie ma `@yield('title')`. Ręczny `meta_title` idzie bez dopisanej marki.
- **Canonical, `robots`, Open Graph i JSON-LD dokłada widok** przez `@push('head')`; układ drukuje tytuł i opis. Wyjątek: JSON-LD oddziału drukuje w treści `resources/views/components/ios/location-card.blade.php`.
- **Układ liczy `ContactChrome` po wyrenderowaniu widoku potomnego,** dlatego przyciski wiedzą, czy treść ma własne okno albo blok zapytania (atrybuty żądania `storefront.inquiry_modal`, `storefront.inquiry_block`).
- **Kontakt ma różne drogi:** pasek bierze pierwszy numer z kolejności wybrany oddział, główny, firma; `ContactDetails::current()` bierze w całości jedno źródło (wybrany oddział, główny, firma): pierwsze z telefonem albo e-mailem; stopka czyta `contactInformation()`.
- **Pasek i nagłówek wymieniają się przełącznikiem:** lista w nagłówku pojawia się, gdy pasek jest wyłączony; szuflada mobilna ma własną listę.
- **Na telefonie pasek przewija się z ekranu,** a nagłówek zostaje: `.site-top` ma ujemny `top` równy wysokości paska, więc pasek nie może się zawijać.
- **Menu jest w pamięci podręcznej 30 minut per firma i położenie,** ze względnymi adresami dla celów w witrynie i bez znacznika aktywności. Zmiana kształtu wpisu wymaga podbicia `CACHE_VERSION`.
- **Mapa strony żyje godzinę.** Obserwator czyści ją dla stron, wpisów, realizacji, produktów i kategorii wypożyczalni; dla dwóch ostatnich przy zapisie tylko po zmianie pól decydujących o adresie lub widoczności.
- **Widoczność w mapie strony i w menu to lustro bramek tras publicznych.** Zmiana warunku na trasie oznacza zmianę w obu.
- **`bookingEnabled`, `rentalEnabled`, `registrationEnabled`, `contactPhone`, `contactEmail`** ustawia kompozytor dla każdego widoku; te nazwy są zajęte.
- **Żywa stopka to `resources/views/components/nav/footer.blade.php`;** `resources/views/components/ios/footer.blade.php` nie jest nigdzie wywoływany.
