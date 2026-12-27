# Oferta na stronie — Faza 0: poprawki z przeglądu

Status: projekt (nie wdrożone). Stan kodu: worktree `app-offer` na `origin/develop` (1554ca4), Laravel 12.73, Filament 4.17.0, Tailwind 4.
Ścieżki są względne do korzenia repo.

## Cel biznesowy

Strona publiczna klienta ma przestać psuć się w drobiazgach, które widzi pierwszy odwiedzający albo pierwszy zapis w panelu: czwarta kolumna zamieniająca się w trzecią, przyciski, których nie da się zapisać z poprawnym adresem, strona główna ukryta pod zwiniętą sekcją, sitemap bez katalogu produktów i „polecane produkty" niezwiązane z kategorią. Drugi cel jest prawny: strona nie może pokazywać liczb (oceny, „zarezerwowano N razy"), których nikt nie zmierzył — to ryzyko UOKiK, a właściciel sklepu i tak wpisywał je ręcznie. Faza 0 jest warunkiem Fazy 1 (sekcje algorytmiczne): reguła linków jest używana przez pole „Zobacz wszystkie", a układ formularza strony — przez edytor bloków.

Kolejność wdrożenia: 0.2 → 0.1 → 0.3 → 0.7 → 0.6 → 0.4 → 0.5 (0.5 na końcu, bo dotyka najwięcej testów charakterystycznych). Wszystko w jednej gałęzi `feature/oferta-faza-0`, bez migracji schematu.

## Zakres

### 0.1 Liczba kolumn: jedna definicja, zawsze responsywna

**Problem.**
- `resources/views/components/content-blocks/feature-list.blade.php:8` bierze `$data['columns'] ?? '3'` bez rzutowania, a `match` w `:28` porównuje ze stringami `'2'`/`'4'`. Select w `BuilderBlocks.php:657` ma klucze `'2','3','4'`, które PHP zamienia na `int`, więc zapisane `4` (int) wpada w `default` i daje 3 kolumny. Na pytanie właściciela „czy to łamaniec": tak, dla „Lista funkcji" wybór 4 kolumn jest po cichu ignorowany.
- `content-grid.blade.php:8` rzutuje `(string)` i działa poprawnie — to wzorzec.
- Galeria: `grid-cols-{{ n }}` w `components/cms/partials/builder-blocks.blade.php:35`, `partials/content-block.blade.php:51`, `portfolio/show.blade.php:88`. Klasa jest składana dynamicznie, bez wariantów `md:`/`lg:` — „4 kolumny" to 4 kolumny także na telefonie (zdjęcia po ~80 px). Działa tylko dlatego, że `grid-cols-2/3/4` występują gdzieś indziej w widokach (Tailwind 4 skanuje `@source '../**/*.blade.php'`, nie ma safelisty — `resources/css/app.css:13-15`).

**Decyzja.** Jedno miejsce, w którym normalizuje się wartość i mapuje ją na klasy, i to miejsce jest plikiem Blade (żeby Tailwind widział literalne klasy):
- `App\Support\Cms\GridColumns::normalize(mixed $value): string` — `'2'|'3'|'4'`, wszystko inne (`null`, `7`, tablica, `'abc'`) → `'3'`; obsługuje `int`.
- Komponent Blade `resources/views/components/cms/columns-grid.blade.php` (`<x-cms.columns-grid :columns="…" gap="8">…</x-cms.columns-grid>`) z `match` na literalnych klasach: `2` → `grid-cols-1 md:grid-cols-2`, `3` → `grid-cols-1 md:grid-cols-2 lg:grid-cols-3`, `4` → `grid-cols-1 md:grid-cols-2 lg:grid-cols-4`. Klasy `gap-*` przekazywane jako prop-whitelist (`4|6|8`), nie interpolowane.
- Użyty w: `feature-list`, `content-grid`, trzech miejscach galerii. Mapa w feature-list i content-grid jest dziś zduplikowana — znika.
- Panel: helper text pod Selectem „Na telefonie zawsze 1 kolumna, na tablecie 2" (galeria `BuilderBlocks.php:142`, feature_list `:657`, content_grid `:551`), żeby wybór nie sugerował sztywnej siatki.

**Pliki.** nowe: `app/Support/Cms/GridColumns.php`, `resources/views/components/cms/columns-grid.blade.php`; zmieniane: 5 widoków wyżej, `app/Filament/Support/BuilderBlocks.php` (helper texty).

**Dane / migracje.** Brak. Zapisane `columns` w dowolnym kształcie (`4`, `'4'`, brak) czytane tolerancyjnie.

**Testy.**
- `tests/Unit/Support/Cms/GridColumnsTest.php` — dataset: `'2'`, `2`, `'4'`, `4`, `null`, `''`, `'7'`, `[]`, `'3 '` → oczekiwane `'2'/'2'/'4'/'4'/'3'/'3'/'3'/'3'/'3'`.
- `tests/Feature/Cms/ColumnsGridRenderTest.php` — render `feature-list` z `columns => 4` (int) zawiera `lg:grid-cols-4` (dziś czerwony; to test regresji błędu); galeria z `columns => '4'` zawiera `grid-cols-1` i `md:grid-cols-2`, a NIE zawiera gołego `grid-cols-4` bez wariantu; wszystkie trzy widoki galerii.
- `tests/Feature/Cms/NoDynamicGridColsInViewsTest.php` — lint jak `NoHardcodedPolishInViewsTest`: żaden plik w `resources/views` nie zawiera `grid-cols-{{` (nazwa pliku i linia w komunikacie).

**Kryteria akceptacji.** Lista funkcji z 4 kolumnami pokazuje 4 kolumny od `lg`; galeria 4-kolumnowa na 375 px ma jedną kolumnę; `npm run build` po zmianie, klasy `lg:grid-cols-4` i `md:grid-cols-2` obecne w `public/build` CSS; walidacja w Chrome na stronie głównej tenanta `firma`.

**Ryzyka.** Wizualna zmiana galerii na telefonach (1 kolumna zamiast N) — zamierzona, ale to zmiana widoczna dla istniejących stron; zanotować w opisie PR. Pominięty `npm run build` = stare style (incydent 2026-03-26).

### 0.2 Reguła `SafeLinkTarget` dla pól linków

**Problem.** Pola `->url()` w `BuilderBlocks.php`: `cta.button_url` `:278-280`, `hero.cta_buttons[].url` `:474-477`, `cta_banner.cta_buttons[].url` `:730-733`. Filament `TextInput::url()` robi dwie rzeczy: dodaje regułę `url` (tylko absolutne) i **zmienia `type` pola na `url`** (`vendor/filament/forms/src/Components/TextInput.php:265-266`) — przeglądarka odrzuca `/wypozyczalnia` jeszcze przed wysłaniem. `SeedTenantWebsite::primaryCtaButton()` (`app/Actions/Onboarding/SeedTenantWebsite.php:215-222`) zapisuje właśnie ścieżki względne (`/wypozyczalnia`, `/uslugi`, `/o-nas`), więc świeżo wygenerowana strona główna **nie da się zapisać przy pierwszej edycji**. Renderery wypisują wartość bez filtra: `hero.blade.php:98`, `cta-banner.blade.php:170`, `partials/content-block.blade.php:87-89`, `components/cms/partials/builder-blocks.blade.php:64`, `portfolio/show.blade.php:117-118` (`{{ }}` chroni przed wyjściem z atrybutu, ale nie przed schematem `javascript:`).

**Decyzja.** Jedna definicja „bezpiecznego celu linku", dwa użycia:
- `App\Support\Cms\LinkTarget` (czysta klasa, bez frameworka): `isSafe(?string): bool` i `href(?string): string` (zwraca wartość albo `'#'`).
- `App\Rules\SafeLinkTarget implements ValidationRule` — deleguje do `LinkTarget::isSafe()`, komunikat po polsku (panel jest po polsku z decyzji właściciela; precedens `ValidOrganizationSlug`).

Gramatyka (po `trim`, długość ≤ 2048, **żaden** znak sterujący ani biały znak w środku — to zamyka `java\tscript:` i `java\nscript:`, które przeglądarki normalizują):
1. ścieżka względna: zaczyna się od `/`, drugi znak nie jest `/` ani `\` (`//host` i `/\host` to protocol-relative);
2. absolutny `http://` / `https://` (schemat bez względu na wielkość liter), host niepusty, `filter_var(FILTER_VALIDATE_URL)`, **bez** `user@` w części autorytetu (`https://dobra.pl@zla.pl`);
3. kotwica `#id` (`^#[A-Za-z0-9_\-:.]+$`);
4. `mailto:` + poprawny e-mail (opcjonalnie `?subject=`), `tel:` (`^tel:\+?[0-9][0-9().\-]{2,29}$`, bez spacji — komunikat to mówi);
5. wszystko inne odrzucone, w tym `javascript:`, `data:`, `vbscript:`, `file:`, gołe `example.com` i `wypozyczalnia` (bez `/` — niejednoznaczne względem bieżącej strony).

Pola: zamiast `->url()` → `->type('text')->inputMode('url')->rule(new SafeLinkTarget)->maxLength(2048)->placeholder('/wypozyczalnia lub https://…')->helperText('Adres strony (https://…), ścieżka (/wypozyczalnia), #kotwica, mailto: lub tel:')`. Pole `video.url` (`:180`) zostaje `->url()` — tam absolutny adres YouTube/Vimeo jest wymagany.

Render-time guard: pięć widoków woła `LinkTarget::href($url)` zamiast gołej wartości (dane starsze niż walidacja, import, edycja ręczna w bazie). Pusta wartość w `cta-banner` dziś daje `'#'` — zachowane.

Picker stron/produktów z podpowiedziami (autosuggest po nazwie) — **Faza 2**, nie tu; tu tylko poprawna walidacja i przykład w placeholderze.

**Pliki.** nowe: `app/Support/Cms/LinkTarget.php`, `app/Rules/SafeLinkTarget.php`; zmieniane: `app/Filament/Support/BuilderBlocks.php` (3 pola), 5 widoków renderujących.

**Dane / migracje.** Brak. Wartości dziś poprawne wg `url` (absolutne http/https) pozostają poprawne. Jedyna klasa regresji: zapisane `ftp://…` lub inny absolutny schemat — nie występuje w seederach ani imporcie (zweryfikować `SELECT … WHERE content LIKE '%"url":"ftp%'` na UAT przed wdrożeniem).

**Testy.**
- `tests/Unit/Rules/SafeLinkTargetTest.php` — dataset ważnych: `/wypozyczalnia`, `/o-nas?x=1#a`, `https://a.pl/b`, `HTTPS://A.PL`, `#oferta`, `mailto:a@b.pl`, `tel:+48123456789`; nieważnych: `javascript:alert(1)`, `JaVaScRiPt:alert(1)`, `" javascript:…"` (spacja z przodu przed trim → po trim nadal zły), `java\tscript:`, `data:text/html,x`, `//evil.pl`, `/\evil.pl`, `https://dobra.pl@zla.pl`, `https://` (brak hosta), `wypozyczalnia`, `example.com`, `tel:12 34`, 2049 znaków.
- `tests/Unit/Support/Cms/LinkTargetTest.php` — `href()`: dobre przechodzą bez zmian, złe → `'#'`, `null`/`''` → `'#'`.
- `tests/Feature/Filament/BuilderLinkFieldsTest.php` — Livewire `EditPage`: blok `hero` z `url = '/wypozyczalnia'` zapisuje się bez błędów; z `javascript:alert(1)` błąd formularza na właściwej ścieżce `data.content.<uuid>.data.cta_buttons.<uuid>.url`; to samo dla `cta_banner` i `cta`; asercja, że pole renderuje `type="text"` (nie `url`).
- `tests/Feature/Onboarding/SeededHomepageIsSavableTest.php` — **test błędu zgłoszonego przez właściciela**: `SeedTenantWebsite` dla tenanta rentals / appointments / neutralnego → otwórz stronę główną w `EditPage`, `save()` bez zmian → `assertHasNoFormErrors()` (dziś czerwony dla pierwszych dwóch).
- `tests/Feature/Cms/CmsLinkRenderGuardTest.php` — strona główna z zapisanym w bazie `javascript:alert(1)` w hero/cta_banner/cta renderuje `href="#"`, a `/wypozyczalnia` renderuje się bez zmian; analogicznie `portfolio/show`.

**Kryteria akceptacji.** Świeżo zaseedowana strona główna zapisuje się bez edycji pól; w przeglądarce wpisanie `/wypozyczalnia` nie wywołuje natywnego błędu „Wpisz adres URL"; `javascript:` jest odrzucany w panelu i neutralizowany w renderze.

**Ryzyka.** Wzorzec `->url()` jest używany tylko w tych czterech miejscach (`grep` po `->url()` w `app/Filament`; reszta to akcje URL) — nowe pola linków w innych blokach muszą użyć reguły (dopisać do `filament-resources.md`, patrz 0.8). Błędny regex w kotwicy zablokuje `#id` z polskimi znakami — świadomie ASCII (identyfikatory w `css_id` bloku też są ASCII).

### 0.3 Strona: bloki pierwsze i widoczne

**Problem.** `app/Filament/Resources/Pages/PageResource.php:119-148`: sekcja „Główna treść" (pusty RichEditor, `min-height: 20rem`) leży PRZED sekcją „Zaawansowane bloki (opcjonalnie)", która ma `->collapsed()` (`:148`). Na stronie głównej bloki są całą treścią (`layouts/home.blade.php` renderuje `content` jako sekcje, `body` tylko jako dodatek pod spodem), a admin widzi wielki pusty edytor i zwiniętą sekcję „opcjonalną". Ten sam wzorzec mają `PostResource` i `PromotionResource` (`PromotionResource.php:123-137`), ale tam `body` jest treścią główną (`required` w promocji), więc zostają bez zmian.

**Decyzja (tylko `PageResource`).**
- Kolejność: Podstawowe → **„Sekcje strony"** → „Tekst strony" → Zdjęcie wyróżniające → SEO → Menu. (Zdjęcie wyróżniające schodzi niżej: nie jest treścią.)
- „Sekcje strony" (dawniej „Zaawansowane bloki (opcjonalnie)"): bez „opcjonalnie", `->collapsible()`, opis „Z tych bloków składa się strona: nagłówek, siatka produktów, wezwanie do działania…". Domyślnie rozwinięta; zwinięta tylko gdy strona ma wypełnione `body` i pusty `content` (klasyczna strona tekstowa typu „Regulamin"): `->collapsed(fn (?Page $record) => $record !== null && blank($record->content) && filled($record->body))`.
- „Tekst strony": zwinięta, gdy strona ma bloki i puste `body`: `->collapsed(fn (?Page $record) => $record !== null && filled($record->content) && blank($record->body))`. Nowa strona: obie rozwinięte. Helper text przy RichEditorze mówi, gdzie tekst się wyświetli (`layouts/default` renderuje body PRZED blokami, `layouts/home` PO blokach — to istniejąca niespójność renderu, nie ruszana tutaj).
- Etykieta Buildera „Dodatkowe bloki" → „Bloki"; `addActionLabel` „Dodaj blok" zostaje. `->key('page-blocks-section', isInheritable: false)` na sekcji — wniosek z `ServiceResource` (klucz sekcji wchodzi w klucze pól potomnych i psuje `getFlatFields()`/testy; `filament-resources.md`, Etap 3). Ścieżka stanu zostaje `data.content`.
- UI-polish (odstępy, ikony, tekst opisu) → `frontend-ui-architect` po wdrożeniu schematu.

**Pliki.** `app/Filament/Resources/Pages/PageResource.php`.

**Dane / migracje.** Brak.

**Testy.** `tests/Feature/Filament/PageFormBlocksFirstTest.php` (Livewire `EditPage`/`CreatePage`):
- kolejność sekcji (nagłówki z `getComponents()`): „Sekcje strony" przed „Tekst strony";
- strona główna z blokami i bez body: „Sekcje strony" `isCollapsed() === false`, „Tekst strony" `isCollapsed() === true`;
- strona z samym body: odwrotnie; nowa strona: obie rozwinięte;
- zapis bez zmian dla strony z blokami zachowuje `content` bajt w bajt (`assertSame` na JSON) — Section/klucz nie zmienił ścieżki stanu;
- istniejące: `PageResourceSlugUniqueScopeTest`, `ContentGridHiddenItemSaveTest`, `PanelWalkthroughTest` zielone.

**Kryteria akceptacji.** Po otwarciu strony głównej tenanta bloki są widoczne bez klikania; edycja jednego pola i zapis nie zmienia pozostałych bloków (uwaga na pułapki zapisu Buildera z `filament-resources.md`: FileUpload z nieistniejącą ścieżką, Select spoza opcji).

**Ryzyka.** `collapsed(Closure)` jest wyliczane przy renderze, nie reaktywnie — ok, bo dotyczy tylko stanu początkowego. Zmiana nazw sekcji nie psuje testów produktowych (inny zasób), ale sprawdzić `grep -rn "Zaawansowane bloki" tests` — w testach `Service*` to inna sekcja.

### 0.4 Sitemap: katalog, kategorie, promocje

**Problem.** `app/Support/Seo/SitemapBuilder.php:34-37` dodaje strony, wpisy+kategorie, portfolio+kategorie i produkty (`/uslugi/{slug}`), ale nie dodaje: indeksu `/uslugi` (`routes/web.php:134`), indeksu `/wypozyczalnia` (`:143`), kategorii wypożyczalni (`:144`, `rental.category`) ani promocji (`/promocje/{slug}`, `:114`). Oddziałów (`Location`) nie ma co dodawać — **nie mają publicznej trasy** (`ContentGridResolver` komentuje: „has no detail route"). Cache 1 h (`SitemapController`).

**Decyzja.** Dopisać cztery metody w `SitemapBuilder`, każda z jawnym `organization_id` (defense in depth, jak reszta):
- `addServicesIndex`: `route('services.index')` gdy istnieje choć jeden `visibleOnSite()` produkt; `lastmod` = max `updated_at` tych produktów.
- `addRentalIndex`: `route('rental.index')` gdy `$tenant->supportsRentals()` i istnieje choć jeden aktywny produkt `rentable()`.
- `addRentalCategories`: `RentalCategory::active()` z co najmniej jednym aktywnym produktem (`showCategory` zwraca 404 dla nieaktywnej; pusta kategoria to cienka strona) → `route('rental.category', $slug)`.
- `addPromotions`: `Promotion::activeAndValid()` → `route('promotion.show', $slug)`.

**Pliki.** `app/Support/Seo/SitemapBuilder.php`. Jedno zapytanie na typ; kategorie z `withExists`/`whereHas` zamiast N+1.

**Dane / migracje.** Brak. Cache `sitemap:{id}` wygasa po godzinie — nowe wpisy pojawią się po najwyżej 60 min (bez zmian; unieważnianie cache'u to osobny temat).

**Testy (rozszerzenie `tests/Feature/Seo/SitemapTest.php`).** `/uslugi` i `/wypozyczalnia` obecne przy produktach, nieobecne przy pustym katalogu i dla tenanta `time_slot` (`/wypozyczalnia`); kategoria nieaktywna / bez produktów pominięta; promocja wygasła/przyszła/nieaktywna pominięta; **izolacja**: kategoria i promocja innego tenanta nie występuje; XML pozostaje poprawny (`simplexml_load_string`). Cache: `Cache::flush()` w `setUp`, bo test używa `Cache::remember`.

**Kryteria akceptacji.** `/sitemap.xml` tenanta wypożyczalni zawiera `/wypozyczalnia`, aktywne kategorie z produktami i aktywne promocje; walidacja przeciw schematowi sitemaps.org.

**Ryzyka.** Brak publicznych stron oddziałów — dokumentacja biznesowa nie powinna obiecywać oddziałów w sitemap.

### 0.5 Ręczne liczby „konwersyjne": przestajemy pokazywać

**Problem.** `ServiceResource.php:641-677` pozwala wpisać ręcznie `average_rating`, `total_reviews`, `is_popular`, `booking_count_week`. Co faktycznie renderuje kafelek (`resources/views/components/ios/service-card.blade.php`): gwiazdki/liczba opinii są już **zakomentowane** („hidden for now per user request", `:136-145`) — czyli ich nie widać, ale pole w panelu nadal zachęca do wpisywania; badge `is_popular` jest widoczny (`:122-127`); stopka „Zarezerwowano N razy w tym tygodniu" jest widoczna dla usług terminowych z `booking_count_week > 0` (`:229-233`, tekst na sztywno po polsku, nieprzetłumaczony). `BookingStatsService::incrementBookingCount` nie ma wywołań, nie ma modelu opinii — liczby są wyłącznie wpisane ręcznie, więc „Zarezerwowano 24 razy" może być zmyślone. `database/seeders/ServiceSeeder.php` zaszywa fikcyjne oceny (4.7/89 opinii).

**Decyzja (kolumny zostają, brak destrukcyjnej migracji).**
1. **Stopka „Zarezerwowano…" usunięta z kafelka** razem ze zmiennymi `$bookingCountWeek`, `$urgency*Classes`. To jedyne miejsce renderu tej liczby.
2. **Gwiazdki/oceny:** zostaje zakomentowany blok → usunąć martwy kod (`$averageRating`, `$totalReviews`, komentarz z `x-ios.star-rating`); komponent `ios/star-rating.blade.php` zostaje (przyda się przy prawdziwych opiniach).
3. **`is_popular` → „Polecane" (wybór sprzedawcy)** — uczciwa etykieta zamiast sugestii pomiaru: toggle „Polecane" w panelu, plakietka `storefront.card.popular` → klucz `storefront.card.featured` („Polecane" / „Featured") w `lang/{pl,en}/storefront.php`; ten sam toggle zasila filtr „tylko polecane" w Fazie 1. Klucz `popular` usunąć z obu plików w tej samej zmianie (test parytetu).
4. **Formularz:** usunąć pola `average_rating`, `total_reviews`, `booking_count_week`; sekcja „Optymalizacja konwersji" → „Wyróżnienie na liście" z samym `is_popular` (etykieta „Polecane", helper „Pokaż plakietkę „Polecane" na kafelku i pozwól wybrać produkt w sekcjach „tylko polecane""). Edycja nie nadpisuje istniejących wartości w bazie (Filament zapisuje tylko ścieżki formularza), create zapisuje domyślne `0` z DB (`->default(0)` w migracji `2025_12_09_224312`).
5. **Seeder:** `ServiceSeeder` bez `average_rating/total_reviews/booking_count_week` (is_popular zostaje).
6. Opinie i „zarezerwowano" wracają dopiero z prawdziwych danych (model opinii / liczniki z zamówień) — osobny temat, nie ta faza.

**Pliki.** `app/Filament/Resources/ServiceResource.php`, `resources/views/components/ios/service-card.blade.php`, `lang/pl/storefront.php`, `lang/en/storefront.php`, `database/seeders/ServiceSeeder.php`. Model `Service` bez zmian (`$fillable`/casty zostają, bo kolumny istnieją).

**Dane / migracje.** Brak. Istniejące wartości `is_popular = true` zmieniają znaczenie z „popularne" na „polecane" — dla tenantów, którzy je ustawili, to nadal ich ręczny wybór; zmienia się tylko napis.

**Testy.** To jest ten sam obszar co siatka bezpieczeństwa formularza produktu (`filament-resources.md`, „siatka bezpieczeństwa"). Muszą pozostać zielone, z jawnie zmienionymi oczekiwaniami: `ServiceFormFieldMovesTest.php:363-366` (zakładka SEO: nagłówki sekcji i lista pól bez trzech usuniętych), `ServiceFormEditCharacterizationTest.php:53` i `ServiceFormCreateCharacterizationTest.php` (fixtury i klasyfikacja E7 — guard pól czyta `getFlatFields`), `ServiceFormTabsTest`, `ServiceFormPerTabSave{Ownership,AccessAndFeedback,DataIntegrity}Test` (do 2026-12-22 jeden `ServiceFormPerTabSaveTest`). Nowe:
- `tests/Feature/Filament/ServiceFormNoManualSocialProofTest.php` — formularz nie zawiera pól `average_rating|total_reviews|booking_count_week`; zapis edycji nie zmienia ich wartości w bazie (`booking_count_week = 7` przed i po); create daje `0`.
- `tests/Feature/Storefront/ServiceCardHonestyTest.php` — kafelek usługi z `booking_count_week = 24` NIE zawiera „Zarezerwowano"; `is_popular = true` renderuje „Polecane"; brak „Najpopularniejsze". Pozostałe testy kafelka (`ServiceCardNoImagePlaceholderTest`, `BadgeSurfaceContrastTest`, `RentalCatalogueLocationAvailabilityTest`) bez zmian.
- Testy Localisation (parytet kluczy) zielone po zamianie klucza.

**Kryteria akceptacji.** W panelu nie ma pól ocen i liczników rezerwacji; na żadnym kafelku nie ma liczb, których nie da się zmierzyć; badge to „Polecane".

**Ryzyka.** Największa liczba testów charakterystycznych do dostosowania w całej fazie — wykonać jako ostatni krok, w osobnym commicie. Zmiana semantyki `is_popular` bez usuwania kolumny jest odwracalna.

### 0.6 JSON-LD: nazwa firmy i obszar obsługi z danych tenanta

**Problem.** `ServiceController::buildServiceSchema` (`app/Http/Controllers/ServiceController.php:218-232`): `provider.name = config('app.name')` (każdy tenant jest „Registro" dla Google) i `areaServed = $service->area_served ?? 'Poznań'`. Formularz też wstawia domyślne „Poznań" (`ServiceResource.php:626-630`), a widok `components/ios/service-details.blade.php:14` używa `__('storefront.details.default_area')` = „Poznań" (`lang/pl/storefront.php:68`) — ta sama błędna założona lokalizacja w trzech miejscach.

**Decyzja.**
- `provider.name` = `SettingsManager::brandName()` (łańcuch: nadpisanie marki → nazwa organizacji → `app.name`; ten sam, co `MetaTagBuilder`). `SettingsManager` wstrzyknięty konstruktorem do `ServiceController` (`services.md`: DI, nie `app()`).
- `areaServed`: `area_served` produktu → inaczej miasta aktywnych oddziałów tenanta (`$this->locations->activeLocations()->pluck('city')->filter()->unique()`, `LocationContext` już jest w kontrolerze i cache'uje w obrębie żądania) jako lista węzłów `City` → inaczej **brak węzła** (nie zgadujemy).
- Formularz: usunąć `->default('Poznań')` z `area_served`; helper „Miasto/region; zostaw puste, aby użyć miast Twoich oddziałów".
- Widok `service-details`: ta sama kolejność (pole → miasta oddziałów → ukryj kartę „Obszar obsługi"); klucz `storefront.details.default_area` do usunięcia z obu języków. Wizualna korekta siatki (2 zamiast 3 kart, gdy brak obszaru) → `frontend-ui-architect`.

**Pliki.** `app/Http/Controllers/ServiceController.php`, `app/Filament/Resources/ServiceResource.php` (default), `resources/views/components/ios/service-details.blade.php`, `lang/{pl,en}/storefront.php`. Wartość `area_served` dla importu katalogu jest już `null` (`CatalogProductValidator`), więc import zyskuje.

**Dane / migracje.** Brak migracji. Usługi utworzone dotąd przez formularz mają zapisane „Poznań" także u tenantów spoza Poznania — nie da się odróżnić świadomego wyboru od domyślnego; zostawiamy, odnotowane w „Otwarte pytania".

**Testy.** `tests/Feature/Services/ServiceJsonLdTest.php` (odczyt `viewData('schemaService')`): `provider.name` = nazwa organizacji; z `design.brand_name_override` = nadpisanie; `areaServed` = pole produktu; brak pola + oddziały w Gdańsku i Sopocie → dwa węzły `City`; brak pola i brak oddziałów → brak klucza `areaServed`; nigdy `Registro`/`Poznań` dla tenanta, który ich nie ma. Zmiana pinów: `ServiceFormCreateCharacterizationTest.php:328` (`assertSet('data.area_served', 'Poznań')` → `null`) oraz dane w `:380`, `:459` — to **jedna świadoma zmiana** zgodna z regułą „poprawka zmienia dokładnie jeden test".

**Kryteria akceptacji.** Źródło strony produktu tenanta „Wypożyczalnia X" w Gdańsku zawiera `"name": "Wypożyczalnia X"` i `"Gdańsk"`, nie „Registro"/„Poznań"; Rich Results Test bez nowych ostrzeżeń.

**Ryzyka.** Brak `areaServed` obniża „kompletność" lokalnego SEO u tenantów bez oddziałów — lepsze niż fałsz.

### 0.7 „Podobne produkty": ta sama kategoria najpierw

**Problem.** `ServiceController::show` (`:89-99`): ten sam `service_type`, aktywne, `ordered()`, `limit(3)` — ignoruje `rental_category_id`, więc przy 50 produktach w 9 kategoriach „podobne" to trzy pierwsze z katalogu. Renderowane w `services/show.blade.php:159` (produkty) i `:897` (usługi).

**Decyzja.** Zapytanie oparte o `Service::visibleOnSite()` (jedna definicja widoczności; obecny warunek `active + published dla time_slot` jest jej odpowiednikiem) z `where service_type`, `where id != current`, kolejność `CASE WHEN rental_category_id = ? THEN 0 ELSE 1 END, sort_order, id` (tylko gdy produkt ma kategorię) i `limit(3)` — rodzeństwo z kategorii najpierw, reszta uzupełnia do trzech z tego samego typu. Bez drugiego zapytania. To jest rozwiązanie przejściowe: prawdziwy silnik rekomendacji (powiązania ręczne + historia zamówień) to osobna faza.

**Pliki.** `app/Http/Controllers/ServiceController.php`; widok bez zmian.

**Dane / migracje.** Brak.

**Testy.** `tests/Feature/Services/ServiceShowRelatedProductsTest.php`: 4 produkty w kategorii A + 2 w B → strona produktu z A pokazuje trzy z A, nie z B; kategoria z jednym rodzeństwem → rodzeństwo pierwsze, reszta uzupełniona; produkt bez kategorii → kolejność `sort_order`; nigdy sam produkt, nigdy nieaktywny, nigdy z innego tenanta; time_slot → tylko opublikowane; liczba zapytań nie rośnie względem stanu sprzed zmiany (pomiar przez `DB::enableQueryLog()` przed i po zmianie).

**Kryteria akceptacji.** Strona młota udarowego w „Elektronarzędzia" pokazuje elektronarzędzia.

**Ryzyka.** `CASE` w `ORDER BY` z wiązaniem — przetestowane na SQLite w testach i MySQL w bramce CI (`tests.md`, „MySQL 8.0 gate").

### 0.8 Dokumentacja i reguły (po implementacji, wymuszone przez hook)

- `.claude/rules/filament-resources.md`: nowa sekcja „Pole linku: nie `->url()`" (Problem/Przyczyna/Rozwiązanie/Zapobieganie — `type=url` odrzuca ścieżki względne w przeglądarce; użyj `SafeLinkTarget`).
- `.claude/rules/frontend-quality.md`: dopisek, że nowe siatki kolumn idą przez `x-cms.columns-grid`, nie `grid-cols-{{ }}`.
- `app/docs/features/oferta-na-stronie/README.md` (indeks faz) i ten dokument po wdrożeniu przesunięty do statusu „wdrożone".
- Dokumentacja biznesowa (osobno od technicznej, wg `CLAUDE.md`): `docs/business/` — jak ustawić linki w przyciskach i układ strony głównej, para `.md` + `.en.md`, wpisy w `docs/business/README.md`, `README.en.md` i `nav` w `docs-site/mkdocs.yml`; bez numerów zgłoszeń i bez języka „błąd".

## Stan wdrożenia (2026-12-20)

Wdrożone 0.1–0.7 zgodnie ze specyfikacją. Odstępstwa i doprecyzowania:

- **0.1** — galerie pokazują teraz 1 kolumnę na telefonie i 2 na tablecie (wcześniej N kolumn
  na każdym ekranie). Opis pola „Kolumny" mówi to wprost.
- **0.2** — walidacja adresu bezwzględnego jest odporna na Unicode (domeny IDN, polskie znaki
  w ścieżce, podkreślnik w hoście — tak jak dawna reguła `url`). `tel:` bez spacji (opis pola);
  `mailto:` wymaga adresata. Test strony z seedera używa tenanta `both`, bo `booking_type` ma
  ograniczenie CHECK i tenant „neutralny" nie istnieje. Osłona `LinkTarget::href()` objęła też
  blok CTA na stronie usługi (`services/show.blade.php`), znaleziony w code review.
- **0.5** — przełącznik w produkcie: zakładka SEO i konwersja → sekcja „Wyróżnienie na liście" →
  „Polecane". Kolumny z licznikami zostają w bazie (bez migracji niszczącej).
- **0.6** — `areaServed` z pola produktu, inaczej z miast aktywnych oddziałów, inaczej pominięte.
  **Dane:** migracja z 2025-12-08 wpisała `area_served = 'Poznań'` wszystkim istniejącym
  produktom; ta wartość nadal trafia do JSON-LD, dopóki właściciel nie zdecyduje o korekcie
  (osobne zadanie w ClickUp).

Weryfikacja w przeglądarce (podgląd gałęzi na tenancie `firma`): lista funkcji 4 kolumny w jednym
rzędzie (1920 px); „Podobne produkty" pod nagrzewnicą olejową = trzy nagrzewnice olejowe; JSON-LD
`provider.name` = nazwa firmy, `areaServed` pominięte (oddział bez miasta — uzupełnij adres
oddziału); edytor strony: „Sekcje strony" zaraz pod podstawowymi informacjami, rozwinięte; pola
URL przycisków jako tekst (przeglądarka nie blokuje ścieżki względnej). Mapa strony zawiera
`/uslugi`, `/wypozyczalnia` i 9 kategorii.

## Poza zakresem

- Podpowiadanie stron/produktów po nazwie w polach linków (Faza 2).
- Terminologia per typ tenanta („Produkty" zamiast „Usługi" w panelu i na stronie, Faza 3), w tym adresy URL `/uslugi` vs `/wypozyczalnia` — wymaga analizy routingu.
- Przeprojektowanie kafelka produktu (ios/service-card) i ukrytych danych na nim; tu tylko usuwamy nieprawdziwe liczby.
- Ikony Heroicons w blokach: wybór po nazwie zostaje (legenda dla klienta jest wystarczająca).
- Układ body vs bloki w `layouts/default` i `layouts/home` (różna kolejność renderu).
- Usunięcie martwego `BookingStatsService`, komend `Reset*BookingStats` i kolumn — osobne sprzątanie po decyzji o prawdziwych opiniach.
- Strony publiczne oddziałów (brak trasy) i ich obecność w sitemap.
- Unieważnianie cache'u sitemap po zmianie treści.
- Naprawa `@if($blockData['style'] ?? 'default' === 'primary')` w `partials/content-block.blade.php:82,90` (priorytet operatorów: warunek jest zawsze prawdziwy dla ustawionego stylu) — zauważone przy okazji, osobne zgłoszenie.

## Decyzje (2026-12-20, w ramach autonomii nadanej przez właściciela — odwracalne)

1. Plakietka z `is_popular` → **wariant A**: przemianowana na „Polecane" (ręczny wybór sprzedawcy,
   uczciwa etykieta, zasila filtr „Tylko polecane" w Fazie 1). Wariant B (ukrycie) odrzucony, bo
   zabiera sprzedawcy narzędzie wyróżniania, a sama etykieta „Polecane" niczego nie mierzy.
2. Istniejące `area_served = 'Poznań'` z dawnej wartości domyślnej formularza: w tej fazie tylko
   usunięcie wartości domyślnej i JSON-LD z danych tenanta. Korekta zapisanych danych per tenant
   wymaga przeglądu danych UAT i zgody właściciela — osobne zadanie w ClickUp, nie w tym PR.
