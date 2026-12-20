# Oferta na stronie — Faza 2: linki z autosugestią i pozycje menu typu „link"

Status: **zaimplementowane** na gałęzi `feature/offer-phase2-link-autosuggest` (odstępstwa od projektu: sekcja „Stan wdrożenia” na końcu). Stan kodu przy pisaniu projektu: worktree `app-offer`, gałąź `feature/offer-phase2-link-autosuggest` (zawiera fazy 0 i 1), Laravel 12.73, Filament 4.17.
Ścieżki względne do korzenia repo. Zależności: Faza 0 pkt 0.2 (`App\Support\Cms\LinkTarget`, `App\Rules\SafeLinkTarget`, `BuilderBlocks::linkField()`) i Faza 1 pkt 1.5/1.6 (`query.see_all_url`).

## Cel biznesowy

Właściciel nie zna adresów swoich podstron i nie powinien ich przepisywać. W polu „Link" zaczyna pisać nazwę („Wyp…", „Zagęsz…"), panel podpowiada pasujące strony, kategorie, produkty i promocje, a wybrany cel zapisuje się **jako wskazanie, nie jako tekst**: po zmianie adresu kategorii, przeniesieniu strony na inną domenę (UAT → produkcja, subdomena → własna domena) i po zmianie kształtu adresów produktów w Fazie 3 przycisk dalej prowadzi we właściwe miejsce. Menu przyjmuje pozycje, które nie są stronami CMS (katalog, kategoria, adres zewnętrzny), więc znika obejście z pustą stroną-zaślepką `wypozyczalnia`. Istniejące linki zapisane jako pełny adres własnej domeny (pole przed Fazą 0 wymagało adresu bezwzględnego) zamieniają się jednym poleceniem na ścieżki względne.

Kolejność: 2.1 (rdzeń + rendery) → 2.1 (picker w panelu) → 2.2 → 2.3 → 2.4 → 2.5. Jedna migracja schematu: `menu_items`. Dane istniejących bloków **nie wymagają migracji** — nowe pole jest dodatkiem do istniejącego.

## Stan dziś (zmierzony na gałęzi fazy 2)

- **Pola linków**: `BuilderBlocks::linkField()` (`app/Filament/Support/BuilderBlocks.php:1162-1172`) = `TextInput` tekstowy + `SafeLinkTarget` + `maxLength(2048)`. Użycia: cta `button_url` `:289`, hero `cta_buttons[].url` `:483`, cta_banner `cta_buttons[].url` `:781`, content_grid `query.see_all_url` `:1101`. Pole `video.url` zostaje `->url()` (adres zewnętrzny z definicji). `BuilderBlocks::allBlocks()` jest używany przez 5 zasobów: Pages `:112`, Posts `:145`, Promotions `:149`, PortfolioItems `:150`, Service (zakładka treści) `:566` — każde pole linku z poprzednich punktów działa więc w pięciu typach treści, a dane żyją w pięciu kolumnach `content`.
- **Render** wartości linku, zawsze przez `LinkTarget::href()` (Faza 0): `components/content-blocks/hero.blade.php:98`, `…/cta-banner.blade.php:170`, `…/content-grid.blade.php:117` (przez `ServiceGridCriteria::link()` `:190-201`, który wycina wartość niebezpieczną), `partials/content-block.blade.php:89`, `components/cms/partials/builder-blocks.blade.php:65`, `portfolio/show.blade.php:118`, `services/show.blade.php:886`. Puste `url` w cta_banner daje `href="#"` (zachowane świadomie).
- **Adresy publiczne** (`routes/web.php`): strona `/{slug}` (catch-all `:454`, `PageController::show` → `Page::published()`), katalog `/wypozyczalnia` `:143` i `/wypozyczalnia/{category:slug}` `:144` (`RentalController::showCategory` → `abort_unless($category->is_active, 404)`), `/uslugi` `:132` i `/uslugi/{service:slug}` `:133` (produkty, także wypożyczeniowe: `service-card.blade.php:33` linkuje `service.show`), `/promocje/{slug}` `:114` (`Promotion::activeAndValid()`), wpisy `/aktualnosci/{slug}`, portfolio `/portfolio/{slug}`. **Oddziały (`Location`) nie mają żadnej trasy publicznej** — wybór oddziału to POST `/lokalizacja/wybierz` (`:158`). Strona główna: `route('home')`, `Page::getUrlAttribute()` (`Page.php:185-192`) zwraca dla niej `/`.
- **Mapa „co jest publiczne"** już istnieje i jest wzorcem: `app/Support/Seo/SitemapBuilder.php` (strony `published()`, produkty `visibleOnSite()`, kategorie `active()`, promocje `activeAndValid()`, katalog tylko `supportsRentals()`), plus `ContentGridResolver::visibleQuery()`.
- **Menu**: `app/Services/NavigationService.php:47-63` buduje pozycje wyłącznie z `Page` (`show_in_menu`, `menu_location`, `menu_order`, `menu_label`), cache 30 min pod kluczem `navigation.pages.{location}.{tenantId|none}` (`:111-116`), unieważniany z `Page::booted()` `saved`/`deleted` (`Page.php:107-118`, jawne `organization_id`). Widok `components/navigation/menu-items.blade.php` (11 linii) woła serwis i renderuje `<x-ios.nav-item :href :label :active>`; wywołania: `nav/header.blade.php:56` i `:300` (desktop + szuflada mobilna), `nav/footer.blade.php:56`. Seeder `SeedTenantWebsite` tworzy stronę-zaślepkę `wypozyczalnia` (`createRentalMenuPage()`, `:128-150`, `menu_order=10`), działającą tylko dlatego, że trasa `/wypozyczalnia` jest zarejestrowana przed catch-all; `primaryCtaButton()` (`:215-222`) zapisuje `/wypozyczalnia`, `/uslugi`, `/o-nas`.
- **Dwa istniejące błędy w `NavigationService`** (znalezione przy czytaniu, nie zgłoszone; naprawiane tu, bo to ten sam plik i ten sam cache): (1) `fetchMenuItems()` zapisuje w cache `'active' => request()->url() === $page->url` — stan „aktywny" jest więc zamrożony na żądaniu, które rozgrzało cache, i przez 30 min pokazuje zaznaczoną pozycję innej strony; (2) w cache siedzą **adresy bezwzględne** (`$page->url` = `route()` z `URL::forceRootUrl()` hosta żądania rozgrzewającego) — na stacku dedykowanym z dwoma hostami z `TENANT_HOSTS` (subdomena + domena własna) odwiedzający jednego hosta dostaje linki drugiego. Obie rzeczy znikają, gdy cache trzyma ścieżki względne, a `active` liczy się w widoku.
- **Hosty tenanta**: model `Organization` **nie ma** kolumny domeny własnej. Host tenanta to (a) `{slug}.{config('app.domain')}` (`ResolveTenant.php:43-58`, `TenantUrl::url()`), albo (b) na stacku dedykowanym (`TENANT_SLUG` + `TENANT_HOSTS` → `config('app.tenant_hosts')`, `ResolveTenant.php:170-173`; może zawierać domenę własną klienta). Port w adresie lokalnym (`:8444`, podgląd `:8445`) nie należy do tożsamości hosta.
- **Brak** modelu pozycji menu, komponentu wyboru linku, wyszukiwarki celów, komendy czyszczącej adresy.

## Zakres

### 2.1 Pole „Link" z autosugestią — wskazanie `{type, id}` rozwiązywane przy renderze

**Problem.** Pole linku to wolny tekst: właściciel musi znać adres, a zapisany adres jest zamrożony (zmiana sluga kategorii, zmiana kształtu URL produktu w Fazie 3 i przeniesienie na inną domenę psują linki po cichu). Każdy renderer wypisuje to, co jest w JSON.

**Decyzja o formacie zapisu — (b) z kluczem-siostrą `<pole>_ref`, `url` jako cache:**

```json
{ "text": "Wiertarki", "url": "/wypozyczalnia/wiertarki", "url_ref": { "type": "rental_category", "id": 3 }, "style": "primary" }
{ "type": "cta", "data": { "button_url": "/promocje/wiosna", "button_url_ref": { "type": "promotion", "id": 7 } } }
{ "query": { "see_all_url": "/wypozyczalnia", "see_all_url_ref": { "type": "catalogue", "id": "rentals" } } }
```

Konwencja: **każde pole linku `X` może mieć siostrę `X_ref`**. Typy wskazania (jedyne w v1):

| `type` | `id` | ścieżka (jedno źródło: `LinkResolver`) | cel widoczny publicznie, gdy |
|---|---|---|---|
| `page` | `Page.id` (int) | `route('page.show', slug, false)`; strona główna → `/` | `Page::published()` |
| `catalogue` | `'rentals'` albo `'services'` | `/wypozyczalnia`, `/uslugi` | rentals: `Organization::supportsRentals()`; services: istnieje produkt `visibleOnSite()` |
| `rental_category` | `RentalCategory.id` | `route('rental.category', slug, false)` | `is_active` |
| `product` | `Service.id` | `route('service.show', slug, false)` | `Service::visibleOnSite()` |
| `promotion` | `Promotion.id` | `route('promotion.show', slug, false)` | `Promotion::activeAndValid()` |

Warunki widoczności są **lustrem bramek tras publicznych** (te same co `SitemapBuilder`), nie nową definicją. Oddziały nie wchodzą (brak trasy publicznej — decyzja 6); wpisy i portfolio też nie (decyzja 6). Rejestr typów jest jedną klasą — dodanie typu = jeden `case` + jedna ścieżka + jeden warunek, a w Fazie 3 zmiana adresu produktu to **jedno miejsce** (`product`), bez dotykania danych.

**Dlaczego nie „sama ścieżka" (a):** przy zmianie sluga link psuje się cicho, a Faza 3 może zmienić adresy produktów na `/wypozyczalnia/{kategoria}/{produkt}` — wszystkie zapisane ścieżki produktów trzeba by migrować. **Dlaczego nie jeden tekst typu `ref:page:12` w polu `url`:** zmienia kształt istniejącej wartości (konsumenci, którzy czytają `url`, dostają śmieci; brak ścieżki zapasowej przy wycofaniu kodu), a stare dane i tak trzeba by czytać dwoma sposobami. Klucz-siostra jest czystym dodatkiem: **bloki bez `_ref` działają dokładnie jak dziś, bez żadnej migracji danych**.

**Semantyka rozwiązania przy renderze** (`LinkResolver::href(array $data, string $key, ?Organization $org = null): ?string`):

| Stan | Wynik |
|---|---|
| brak `X_ref` albo wartość nie jest poprawnym `{type,id}` (zły kształt, id nie-liczbowe, ujemne) | tak jak dziś: `LinkTarget::href($data[X])` (`#` dla pustego/niebezpiecznego) |
| `X_ref` poprawny, **nieznany `type`** (kod starszy/nowszy, typ usunięty) | `LinkTarget::href($data[X])` — `url` jest siatką bezpieczeństwa |
| `X_ref` poprawny, cel istnieje u tenanta i jest widoczny | świeża **ścieżka względna** z celu; zapisany `url` ignorowany (nawet jeśli został ręcznie zmieniony w bazie albo jest `javascript:`) |
| `X_ref` poprawny, cel **usunięty / ukryty / nieopublikowany / nieaktywny / promocja po terminie / cudzego tenanta** | `null` → element **nie renderuje się wcale** (przycisk, link „Zobacz wszystkie", pozycja menu) |

**Dlaczego ukrycie, a nie „wróć do zapisanego `url`" ani `#`:** zapisany `url` prowadzi do tego samego 404 (cel jest niewidoczny), więc fallback wymieniałby „brak elementu" na „element, który prowadzi donikąd" — pogorszenie dla klienta i dla SEO. `#` to martwy przycisk. Ukrycie jest bezpieczne (Hero/baner bez przycisku to poprawna strona; promocja, która się skończyła, sama zdejmuje swój przycisk), a brak widoczny dla właściciela dzięki sygnałom z 2.5. Wyjątek („nieznany typ → `url`") dotyczy tylko sytuacji, w której cel nie jest *potwierdzony jako niedostępny*, tylko *nierozpoznany*. Nigdy 500: parsowanie `LinkRef::fromMixed()` nie rzuca (zwraca `null`), zapytania to proste `whereIn` po kluczu.

**Izolacja tenantów.** Każde zapytanie resolvera i wyszukiwarki niesie **jawne `where('organization_id', $org->id)`** (nie polega na global scope — pomija go konsola i kolejka, `BelongsToOrganization.php:36`; `models.md`). Tenant na stronie publicznej: `request()->attributes->get('tenant')` (nie `TenantFeature::currentTenant()` — gałąź `session('tenant_id')`, `services.md` „Cache Keys"); brak tenanta → każde wskazanie nierozwiązywalne (fail-closed, ukrycie). Zmanipulowany JSON z `id` cudzego obiektu jest więc **inertny** (ukryty), a nie wyciekający. Wyszukiwarka w panelu pobiera tenanta z kontekstu panelu i też filtruje jawnie.

**Koszt renderu.** Strona ma zwykle 2–6 linków. `LinkResolver` jest rejestrowany `scoped` (jak `LocationContext`, `AppServiceProvider.php:~125`; **nie** singleton) i ma dwa tryby: `warmBlocks(array $blocks)` — jeden przebieg po blokach (ścieżki pól z `LinkFields`, patrz niżej) zbiera wskazania, grupuje po typie i wykonuje **jedno `whereIn` na typ** (≤ 5 zapytań, `select` tylko `id, slug` + kolumny widoczności), wynik memoizowany po `type:id:orgId`; `href()` bez rozgrzania robi leniwy pojedynczy odczyt i też memoizuje. `warmBlocks()` woła się raz w pętli renderującej bloki (wspólny partial pages/posts/portfolio/promotions/services — wskazać przy implementacji; fallback: kontrolery). Liczba zapytań **nie rośnie z liczbą linków** (test).

**`LinkFields` — jedna mapa pól linków.** `App\Support\Cms\LinkFields::forBlock(string $blockType): array` zwraca wzorce ścieżek: `hero → cta_buttons.*.url`, `cta_banner → cta_buttons.*.url`, `cta → button_url`, `content_grid → query.see_all_url`. Korzystają z niej: rozgrzewanie resolvera, komenda z 2.3 i sygnały z 2.5. Test porównuje ją z faktycznymi użyciami `LinkPicker` w `BuilderBlocks::allBlocks()` — nowe pole linku bez wpisu w mapie nie przejdzie CI.

**Edytor w panelu (UX: jedno miejsce, w którym właściciel pisze).** `App\Filament\Forms\Components\LinkPicker` (podklasa `Filament\Schemas\Components\Group` bez `statePath`, więc pola-dzieci leżą na tym samym poziomie co rodzic — wymagane, bo `url` i `url_ref` są kluczami-siostrami w elemencie Repeatera) zastępuje `BuilderBlocks::linkField()` we wszystkich czterech miejscach; `linkField()` zostaje jako prywatny element (pole `url`), bo reszta kodu/testów (`BuilderLinkFieldsTest`) pinuje ścieżkę błędu `…cta_buttons.<uuid>.url`. Składniki:

1. `Select` wirtualny `<pole>_target` (`dehydrated(false)`), etykieta „Wyszukaj stronę, kategorię, produkt lub promocję", `searchable()`, `getSearchResultsUsing()` → `LinkTargetSearch::search($q, $org)` zwraca **opcje pogrupowane po typie** (grupy: „Katalog", „Strony", „Kategorie", „Produkty", „Promocje"), klucz opcji `type:id` (`product:45`, `catalogue:rentals`), **limit 10 na grupę**, `searchDebounce(300)`, `preload()` z domyślną listą (wpisy katalogu + po 5 z grupy), by lista pokazywała się po kliknięciu, zanim cokolwiek wpisano (zweryfikować w teście, że domyślne opcje są zasilone przez `preload`, nie przez puste `search`). Etykieta opcji: nazwa + typ („Wiertarki — kategoria"). Dopasowanie `LIKE %q%` po nazwie/tytule z **ucieczką `%` `_` `\`**; na MySQL (`utf8mb4_unicode_ci`) „zagesz" znajdzie „Zagęszczarka", na SQLite w testach nie (LIKE tylko ASCII) — testy używają tej samej wielkości liter i polskich znaków w danych, a zachowanie bez-diakrytyczne sprawdza test w bramce MySQL (`tests.md`).
2. `TextInput` `<pole>` (**prawdziwe `url`**, widoczne zawsze) — wynik wyboru ląduje tu jako ścieżka, a właściciel może wpisać adres ręcznie (zewnętrzny, `#kotwica`, `mailto:`, `tel:`) — tryb „Własny adres" nie jest osobnym przełącznikiem. Walidacja bez zmian: `SafeLinkTarget`. Gdy wskazanie jest ustawione, pole jest `readOnly` (nadal dehydratowane — nie `disabled`) z akcją sufiksu „Wpisz własny adres", która zeruje `_ref`. Ręczna edycja pola zawsze zeruje `_ref` (`afterStateUpdated`) — to zamyka rozjazd „tekst mówi X, wskazanie Y".
3. `Hidden` `<pole>_ref` (`dehydrated(fn ($state) => filled($state))` — **klucz nie pojawia się w JSON, gdy puste**, więc otwarcie i zapis starego bloku nie zmienia ani bajtu danych; to wymaga testu `fresh()` diff, `filament-resources.md` „Kształt komponentu…").

Wybór w Selectcie (`afterStateUpdated`) ustawia `url` ← `LinkResolver::pathFor()` i `url_ref` ← `{type,id}`; wyczyszczenie Selecta zeruje oba (z `url` zostaje to, co było, jeśli właściciel go nie czyścił). Przy hydratacji (`afterStateHydrated`) Select wylicza klucz z `url_ref`; brak `_ref` → Select pusty, pole `url` pokazuje zapisaną wartość (**stary blok hydratuje się bez zmian**).

**Trzy pułapki Filamenta, na które spec odpowiada z góry** (wszystkie z `filament-resources.md`):
- *Zapisana wartość spoza opcji Selecta blokuje zapis całego formularza.* `getOptionLabelUsing()` zwraca **niepustą etykietę dla każdego wskazania, które istnieje u tego tenanta** — także nieopublikowanego/nieaktywnego (z dopiskiem „— ukryta na stronie") — a dla usuniętego „⚠ Cel już nie istnieje". Nigdy `null`: pusta etykieta = `Rule::in([])` = każdy zapis strony odrzucony (`Select.php:1858-1930`). Cel ukryty/usunięty to **sygnał (2.5), nie błąd walidacji**.
- *Pola `dehydrated(false)` nie są walidowane*, a `Hidden` nie pokazuje błędu. Dlatego reguła „to wskazanie należy do tego tenanta" (`LinkRefBelongsToTenant`: jeśli `{type,id}` istnieje u **innej** organizacji → błąd „Wybierz cel z listy"; jeśli nie istnieje nigdzie albo jest własny → przechodzi) wisi na **`TextInput url`** jako `->rule(fn (Get $get) => …)`, więc błąd pojawia się pod polem adresu. Komunikat bez treści obcego obiektu (brak wycieku istnienia).
- *Wyświetlanie etykiety nie może wyciekać cudzych danych*: `LinkTargetSearch::label()` filtruje po tenancie jawnie; wskazanie cudzego obiektu daje „Cel niedostępny".
- Serwer **przelicza `url` z wskazania przy zapisie** (`dehydrateStateUsing` na `url`: gdy `_ref` poprawny i rozwiązywalny → `pathFor()`, inaczej zachowaj wartość) — payload Livewire z `url` niezgodnym z `_ref` nie zapisze niespójności.

**Jak stare wartości (zwykły tekst) hydratują się do nowego pola.** Bez zmiany: `url` wyświetla się w polu adresu, Select jest pusty, nic nie jest przepisywane. Właściciel może „podnieść" stary link do wskazania, wybierając cel w Selectcie (świadomy gest); hurtowo — komenda z 2.3 (`--references`).

**Miejsca użycia:** hero `cta_buttons[].url`, cta_banner `cta_buttons[].url`, cta `button_url`, content_grid `query.see_all_url` (Faza 1 — `ServiceGridCriteria` dostaje `?LinkRef $seeAllRef`, `link()` zostaje; podpowiedź nr 10 diagnostyki „dodaj link Zobacz wszystkie" liczy `seeAllUrl` **albo** `seeAllRef` jako „ustawiony").

**Pliki.** nowe: `app/Support/Cms/LinkRef.php` (czysta klasa, `fromMixed`, `toArray`, `key`, `fromKey`), `app/Support/Cms/LinkFields.php`, `app/Support/Cms/LinkResolver.php`, `app/Support/Cms/LinkTargetSearch.php`, `app/Rules/LinkRefBelongsToTenant.php`, `app/Filament/Forms/Components/LinkPicker.php`; zmieniane: `app/Filament/Support/BuilderBlocks.php` (4 użycia + `fillGridQueryDefaults` bez zmian — `_ref` nie dostaje wartości domyślnej), `app/Support/ContentGrid/ServiceGridCriteria.php`, `app/Providers/AppServiceProvider.php` (`scoped(LinkResolver)`), 7 widoków z „Stanu dziś" (`LinkTarget::href($x)` → `LinkResolver::href($data,'x')`, `null` → pomiń element: `@continue` w pętlach przycisków, `@if` w pojedynczych), wspólna pętla bloków (`warmBlocks`).

**Dane / migracje.** Brak. (Nowy klucz JSON, opcjonalny.)

**Testy** (dodatkowo `tests/Feature/Filament/BuilderLinkFieldsTest.php`, `SeededHomepageIsSavableTest`, `CmsLinkRenderGuardTest`, `ContentGridQueryModeTest` zostają zielone **bez zmian** — to test zgodności wstecznej):
- `tests/Unit/Support/Cms/LinkRefTest.php` — `fromMixed`: poprawne `{page,12}`, `{catalogue,'rentals'}`; odrzucone: string, lista, brak klucza, `id` ujemne/zero/`'12abc'`/float/tablica/`PHP_INT_MAX+1`, `type` nie-string, nieznany `type` (rozróżnione od złego kształtu: `isKnown()`); `key()`/`fromKey()` w obie strony, `fromKey('page:abc')` → `null`.
- `tests/Feature/Cms/LinkResolverTest.php` — każdy typ → oczekiwana ścieżka względna (bez hosta i portu); **zmiana sluga** strony/kategorii/produktu/promocji → nowa ścieżka bez dotykania bloku; ukryte/nieopublikowane/nieaktywne/usunięte/promocja po `valid_until` → `null`; strona główna → `/`; `catalogue:rentals` dla tenanta `time_slot` → `null`, `catalogue:services` bez widocznych produktów → `null`; **cudze id → `null`**, w dwóch wariantach (zwykły i z `app()->instance('env','production')` odtwarzającym konsolę, żeby scope nie maskował braku jawnego `organization_id` — `models.md`); nieznany typ + poprawny `url` → `url`; brak `_ref` + `javascript:` → `#`; poprawny `_ref` + `javascript:` w `url` → ścieżka z celu; brak tenanta → `null`; liczba zapytań dla 10 wskazań 3 typów = liczbie typów, ponowne `href()` = 0 zapytań; instancja `scoped` nie przecieka między żądaniami (`forgetScopedInstances()`, `tests.md` „Two requests in one test").
- `tests/Feature/Cms/LinkRenderTest.php` — hero/cta_banner/cta/content_grid/CTA na stronie produktu/portfolio renderują `href` ze wskazania; cel ukryty → w HTML brak `<a>` przycisku i brak `href="#"` (a sąsiedni przycisk z poprawnym celem jest); cta_banner z pustym `url` bez `_ref` nadal `#`; link „Zobacz wszystkie" ze wskazaniem na nieaktywną kategorię nie renderuje się, a siatka tak; `strona 200`, nie 500, dla wszystkich śmieciowych kształtów `_ref` w JSON.
- `tests/Feature/Filament/LinkTargetSearchTest.php` — wyniki **tylko bieżącego tenanta** (tytuł strony tenanta B nigdy w wynikach A; test z dwoma tenantami, tym samym slugiem i tym samym id w tabelach), grupy i klucze `type:id`, limit 10/grupę, nieopublikowane/nieaktywne/niewidoczne wykluczone z podpowiedzi, `%`/`_` w zapytaniu traktowane literalnie (zapytanie „%" nie zwraca wszystkiego), lista domyślna (katalog + top), katalog zależny od typu tenanta, `label()` dla własnego ukrytego celu niepuste, dla cudzego „Cel niedostępny".
- `tests/Feature/Filament/BuilderLinkPickerTest.php` (Livewire `EditPage`) — **stary blok bez `_ref` otwiera się i zapisuje bez różnicy w danych** (`fresh()` diff całego `content`, brak klucza `url_ref`); wybór strony zapisuje `url` + `url_ref`; ręczna edycja `url` po wyborze zeruje `url_ref`; payload z cudzym `url_ref` → błąd pod `…url` i nic nie zapisane; payload z fałszywym `url` przy poprawnym `_ref` → zapisany `url` przeliczony z celu; wskazanie nieopublikowanej strony **zapisuje się** (strona nie jest zablokowana) i pokazuje ostrzeżenie; wskazanie usuniętego celu zapisuje się; `javascript:` w trybie własnym → błąd na ścieżce `data.content.<uuid>.data.cta_buttons.<uuid>.url`; to samo dla `cta` i `content_grid.query.see_all_url`.
- `tests/Feature/Filament/LinkFieldsMapTest.php` — `LinkFields` zgodne z użyciami `LinkPicker` w `BuilderBlocks::allBlocks('pages')`.

**Kryteria akceptacji.** W polu linku „Wyp" pokazuje „Wypożyczalnia — katalog" i kategorie z „Wyp…" w nazwie; wybór zapisuje link działający na `firma.registro.local:8444` i na UAT **bez edycji**; po zmianie sluga kategorii w Kategoriach przycisk prowadzi na nowy adres; po dezaktywacji kategorii przycisk znika ze strony, a edytor pokazuje czerwony powód; stary blok z `https://…` lub `/…` otwiera się i zapisuje bez zmian; walidacja w Chrome na tenancie `firma`.

**Ryzyka.** (1) Bez `warmBlocks()` renderery wołają leniwie — N≤10 zapytań po kluczu głównym, akceptowalne, ale test liczby zapytań jest wiążący. (2) Pętla renderująca bloki jest w kilku miejscach (7 widoków) — pominięcie jednego = przycisk z `#`/starym `url` zamiast ukrycia; stąd test per renderer. (3) `Select` z `preload()` ładuje listę początkową przy każdym otwarciu bloku z linkiem — przy 6 blokach × 2 linki to kilkanaście zapytań w edytorze; opcje domyślne tylko dla otwartego Selecta (`Select::preload()` jest leniwe w v4 przy `searchable`, **zweryfikować** pomiarem w edytorze strony głównej, ewentualnie bez preload i z komunikatem „Wpisz, żeby wyszukać"). (4) Wartości `_ref` w skopiowanych treściach (import katalogu `ImportCatalog.php:604` tworzy bloki obrazów, nie linków — bez wpływu) i w eksporcie danych tenanta są inertne poza tenantem.

### 2.2 Pozycje menu typu „link" — model `MenuItem` + scalanie ze stronami

**Problem.** Menu zna wyłącznie strony (`show_in_menu`). Katalog, kategoria czy adres zewnętrzny wymagają pustej strony-zaślepki, która działa przez przypadek kolejności tras.

**Decyzja: nowy model `MenuItem`, rozszerzenie samego `NavigationService` odrzucone.** Samo rozszerzenie serwisu nie ma gdzie trzymać pozycji (inne niż w `Page`) — zostałby zapis w `Setting` (JSON bez integralności, bez factory, bez zasobu CRUD, bez sygnałów o celach). Strony z `show_in_menu` **działają jak dziś** (kompatybilność wsteczna); ich przeniesienie do `MenuItem` to osobny, opcjonalny krok po tej fazie (decyzja 3) — dwukierunkowa synchronizacja flagi strony z pozycjami to ryzyko poza zakresem.

**Tabela `menu_items`** (migracja `2026_12_21_100000_create_menu_items_table.php`, wzorzec: tabela `pages`; `down()` = `dropIfExists`, zgodne z `MigrationRollbackTest`):

| kolumna | typ | uwagi |
|---|---|---|
| `id` | bigint | |
| `organization_id` | FK `organizations`, `cascadeOnDelete` | treść CMS, nie rekord prawny (`migrations.md`, „FK onDelete Policy" — jak `pages`); jawna nazwa FK i indeksu |
| `location` | string(16), domyślnie `header` | `MenuLocation` (**z `BOTH`** — te same trzy wartości co strony, by nie dublować wierszy) |
| `label` | string(100) | wymagana; to, co widzi klient |
| `url` | string(2048) nullable | adres własny (zewnętrzny, `#`, `mailto:`, `tel:`, ścieżka) **albo** cache ścieżki wskazania |
| `url_ref` | json nullable | `{type,id}` — ten sam kształt i **ta sama nazwa klucza** co w blokach (jeden `LinkPicker`, jedno `LinkRef`) |
| `sort` | unsigned smallint, domyślnie 0 | ta sama skala (0–999) i znaczenie co `pages.menu_order` — patrz scalanie |
| `is_active` | boolean, domyślnie true | |
| timestamps | | |

Indeks `menu_items_org_active_location_sort_idx (organization_id, is_active, location, sort)`. Bez unikalności (dwie pozycje o tej samej etykiecie są dozwolone). **Brak `parent_id`** (decyzja 4): renderer jest płaski (`x-ios.nav-item`), a menu rozwijane/mega-menu to poza zakresem — dodanie kolumny później jest trywialne. Brak FK do celu (polimorficzne) — osierocone wskazania obsługuje sygnał z 2.5. `MenuItem`: `use BelongsToOrganization, HasFactory`, casty `location => MenuLocation::class`, `url_ref => array`, `is_active => bool`; `MenuItemFactory` (`header()`, `footer()`, `inactive()`, `toPage()`, `external()`). `organization_id` w `$fillable` jak w `Page` (seeder tworzy przez `withoutGlobalScope` z jawnym id).

**Zasób „Menu"** — `app/Filament/Resources/MenuItems/MenuItemResource.php` (+ `Pages/`), `extends BaseResource`, `$module = 'website'`, grupa nawigacji `content`, `canViewAny()` jak `PageResource` (admin, super-admin; reszta `can*()` z domyślnej postawy `BaseResource`, `filament-resources.md` „BaseResource teraz egzekwuje `can*()`"). Formularz: etykieta, `Select` położenia (`MenuLocation::options()`), `LinkPicker` (wymagany: albo wskazanie, albo adres), kolejność (`TextInput` numeryczny 0–999, helper: „Mniejsza liczba = wyżej w menu. Strony z opcją „Pokaż w menu" i pozycje menu dzielą jedną skalę."), przełącznik „Aktywna". Tabela: etykieta, położenie (badge), **„Cel"** (rozwiązana ścieżka albo czerwony badge „Niedostępny: …"), kolejność, przełącznik aktywności; filtr położenia i „Z niedostępnym celem". Nagłówek listy: widok **„Tak wygląda menu"** — dwie listy (nagłówek, stopka) zbudowane przez **ten sam** `NavigationService::composeItems()` co strona publiczna, z oznaczeniem źródła („strona" / „link") i pominiętymi duplikatami — właściciel widzi efekt scalenia, zanim zajrzy na stronę. Treść widoku po polsku (`resources/views/filament/**` wyłączone z lokalizacji, `localisation.md`).

**Kolejność: drag&drop nie w tej fazie** (decyzja 3). Filament zapisuje przy przeciąganiu `sort = 1..n` dla pozycji **w tabeli** (`CanReorderRecords::makeTableReorderColumnExpression`, `recordIndex + 1`), czyli numeruje wyłącznie `MenuItem`-y od 1, a strony mają `menu_order` np. 10 i 20 (seeder) — przeciągnięcie nie ma punktu odniesienia do stron i pozycje lądowałyby przed stronami. Zamiast tego liczba + podgląd scalonego menu. Drag&drop wraca razem z ewentualnym ujednoliceniem (strony → `MenuItem`).

**Scalanie w `NavigationService`** (`fetchMenuItems()` → `composeItems(string $location, Organization $tenant)`):
1. Źródło A — strony jak dziś (`published()`, `show_in_menu`, położenie albo `both`) → `{label: menu_label ?: title, href: ścieżka względna (route(..., false)), sort: menu_order, source: page}`.
2. Źródło B — `MenuItem` z **jawnym `organization_id = $tenantId`**, `is_active`, położenie albo `both` → `href = LinkResolver::href(['url'=>…,'url_ref'=>…],'url')`; **`null` (cel niedostępny) → pozycja pominięta**, `#`/pusty `url` bez wskazania → pominięta (menu nie ma martwych pozycji).
3. **Duplikaty**: normalizacja `href` (bez końcowego `/` poza korzeniem, bez fragmentu, porównanie bez wielkości liter dla hosta); pozycja `MenuItem` wygrywa ze stroną o tym samym `href` (jawna decyzja właściciela > flaga historyczna), poza tym wygrywa pierwsza. To domyka scenariusz „istniejący tenant ma stronę-zaślepkę `wypozyczalnia` i dodaje pozycję Katalog".
4. Sortowanie: `(sort ASC, source ASC [strona przed linkiem], id ASC)` — deterministyczne (`tests.md` „remisy").
5. **Brak tenanta** (strona główna domeny głównej, trasy bez `RequireTenant`): źródło B nie jest czytane wcale (`tenantId === null` → pusta kolekcja dla `MenuItem`), bo `BelongsToOrganization` bez tenanta nie zawsze zwraca zero wierszy (konsola nie filtruje; `models.md`). Źródło A zostaje bez zmian.
6. **Cache**: kształt wpisu zmienia się (`href` zamiast `url`, bez `active`), więc **nowy klucz** `navigation.menu.v2.{location}.{tenantId|none}` (stary `navigation.pages.*` wygasa sam w 30 min i nie jest czytany — inaczej po wdrożeniu widok czytałby `$item['href']` ze starego kształtu i dawał 500 na każdej publicznej stronie do 30 min). `clearCache()` i **wszystkie** obserwatory muszą nowy klucz znać (`services.md`: „czyszczenie musi nadążyć za zmianą klucza" — test najpierw **napełnia** cache). `active` liczy widok per żądanie: `href` względny porównany ze ścieżką bieżącego żądania (`'/'.ltrim(request()->path(),'/')`), absolutny z `url()->current()`. Wpis w cache zawiera tylko `{label, href}`.
7. **Unieważnianie**: `MenuItem::booted()` `saved`/`deleted` → `clearCache($item->organization_id)` (jawne id); plus nowy `App\Observers\LinkTargetObserver` (rejestrowany w `AppServiceProvider` dla `RentalCategory`, `Service`, `Promotion`; `Page` ma własny hak) czyszczący cache menu **tylko gdy zmieniło się** `slug`, `is_active`/`active`, `published_at`, `valid_from`/`valid_until`, `service_type` albo rekord został usunięty (`wasChanged`/`deleted`). `Cache::forget` ×2 jest tani także przy masowym imporcie katalogu. Granica nieszczelności: wygaśnięcie promocji bez zdarzenia modelu (upływ `valid_until`) i zmiana `booking_type` organizacji ujawniają się najpóźniej po TTL 30 min — akceptowane (opis w docs).

**Seeder (`SeedTenantWebsite`).** `createRentalMenuPage()` → `createRentalMenuItem()`: dla `supportsRentals()` tworzy `MenuItem` („Wypożyczalnia", header, `url_ref {catalogue,rentals}`, `url '/wypozyczalnia'`, `sort 10`), **bez** strony-zaślepki. `primaryCtaButton()` dla tenanta z wypożyczalnią zapisuje także `url_ref {catalogue,rentals}`; dla `/uslugi` — `{catalogue,services}`; `/o-nas` bez zmian (id strony nieznane w chwili budowy bloków). `purge()` usuwa też `MenuItem`-y organizacji (`withoutGlobalScope` + jawny `organization_id`, konsola) — inaczej `--force` kumuluje duplikaty. **Istniejące strony-zaślepki nie są ruszane** (świadoma decyzja; dedup po `href` zapewnia, że ręcznie dodana pozycja „Katalog" nie podwoi menu). `RENTAL_MENU_SLUG` zostaje tylko dla `primaryCtaButton()` albo znika razem z nim (stała prywatna).

**Pliki.** nowe: migracja, `app/Models/MenuItem.php`, `database/factories/MenuItemFactory.php`, `app/Filament/Resources/MenuItems/{MenuItemResource.php,Pages/ListMenuItems.php,Pages/CreateMenuItem.php,Pages/EditMenuItem.php}`, `resources/views/filament/menu/preview.blade.php`, `app/Observers/LinkTargetObserver.php`; zmieniane: `app/Services/NavigationService.php`, `resources/views/components/navigation/menu-items.blade.php` (`href` + `active` per żądanie), `app/Models/Page.php` (hak czyści nowy klucz — przez `clearCache()`), `app/Actions/Onboarding/SeedTenantWebsite.php`, `app/Providers/AppServiceProvider.php`.

**Testy.**
- `tests/Feature/Navigation/NavigationMenuItemsTest.php` — scalanie: strona (`menu_order 20`) + `MenuItem` (`sort 10`) → pozycja linku pierwsza; remis `sort` → strona przed linkiem; duplikat `href` → zostaje `MenuItem`; `BOTH` w obu położeniach; nieaktywne pominięte; **cel niedostępny (kategoria zdezaktywowana, strona nieopublikowana) → pozycja pominięta**; adres zewnętrzny przechodzi przez `LinkTarget`; `javascript:` w `url` pozycji → pominięta; `active` liczone per żądanie z rozgrzanym cache (dwa żądania, różne ścieżki, ten sam wpis cache — dziś błąd); wpis cache nie zawiera hosta (żądanie z hosta A rozgrzewa, B odczytuje — te same `href`).
- `tests/Feature/NavigationCacheTenantIsolationTest.php` (rozszerzenie istniejącego) — dwaj tenanci z `MenuItem`-ami: osobne wiadra; domena główna z sesją tenanta A (`session('tenant_id')`) **nie** widzi pozycji A (wiadro `none` bez źródła B); stary klucz `navigation.pages.*` wypełniony starym kształtem nie psuje renderu.
- `tests/Feature/Navigation/NavigationInvalidationTest.php` — **napełnij cache → zmień → sprawdź**: zapis/usunięcie `MenuItem`; zmiana sluga `RentalCategory`; dezaktywacja `Service`; `Promotion.valid_until` w przeszłość; zmiana tylko `description` kategorii **nie** czyści (obserwator nie szarga cache'u bez powodu); `clearCache($tenantId)` czyści nowy klucz obu położeń.
- `tests/Feature/Filament/MenuItemResourceTest.php` — autoryzacja (admin tak; staff i klient nie; **test zweryfikowany mutacją** `can*()`, `filament-resources.md`), lista tylko tenanta, tworzenie z wskazaniem / adresem zewnętrznym, odrzucenie `javascript:`, odrzucenie cudzego wskazania (błąd, brak zapisu), brak modułu `website` → zasób niewidoczny w nawigacji, kolumna „Cel" i filtr „niedostępny", widok „Tak wygląda menu" zgodny z `composeItems()`.
- `tests/Unit/Models/MenuItemTest.php` — casty, scope tenanta, fabryka; `MigrationRollbackTest` zielony.
- `tests/Feature/Onboarding/SeedWebsiteMenuItemTest.php` — tenant rentals dostaje `MenuItem` „Wypożyczalnia" i **nie** dostaje strony `wypozyczalnia`; tenant tylko-terminowy nie dostaje pozycji katalogu; wygenerowane menu na stronie zawiera „Wypożyczalnia" → `/wypozyczalnia`; `purge()` kasuje `MenuItem`-y tylko tej organizacji; powtórne `--force` nie dubluje; istniejąca strona `wypozyczalnia` nietknięta, a po dodaniu pozycji katalogu w menu jest **jedna** „Wypożyczalnia". `SeedWebsiteCommandTest` (zawiera tworzenie strony o tym slugu na potrzeby guarda `--force`) bez zmian.

**Kryteria akceptacji.** W panelu „Menu" dodaję „Katalog" (wskazanie `catalogue:rentals`) i „Wiertarki" (kategoria) bez tworzenia strony; na `firma.registro.local:8444` obie widoczne w nagłówku i w szufladzie mobilnej, kolejność zgodna z liczbami i z podglądem; dezaktywuję kategorię → pozycja znika ze strony, a w panelu ma czerwony badge „Niedostępny"; zmieniam slug kategorii → pozycja prowadzi na nowy adres natychmiast (po zapisie, bez czekania na TTL); nowy tenant z `onboarding:seed-website` nie ma strony-zaślepki.

**Ryzyka.** (1) Zmiana kształtu cache (opisana wyżej) — bez nowego klucza 500 po wdrożeniu. (2) Wspólna skala `sort` ↔ `menu_order` jest zrozumiała dopiero z podglądu; helper + podgląd to jedyna ochrona (decyzja 3). (3) `LinkTargetObserver` na `Service` odpala się przy imporcie katalogu — warunek `wasChanged` ogranicza koszt; osobny test importu nie jest wymagany, ale `CatalogImport*` muszą pozostać zielone.

### 2.3 Migracja istniejących linków: adresy własnej domeny → ścieżki względne (i opcjonalnie wskazania)

**Problem.** Przed Fazą 0 pole wymagało adresu bezwzględnego, więc właściciele wpisywali `https://moja.domena/wypozyczalnia`. Taki link psuje się na UAT/lokalnie (prowadzi na produkcję) i przy zmianie domeny.

**Decyzja.** Komenda `cms:relativize-links` (`app/Console/Commands/RelativizeCmsLinksCommand.php`, styl jak `SeedWebsiteCommand`): `{--tenant=slug | --all} {--host=* } {--references} {--apply}`. **Dry-run jest domyślny**; zapis tylko z `--apply`.

**Które hosty są „własne" (per tenant, nigdy globalnie):** (1) `{slug}.{config('app.domain')}`; (2) gdy `config('app.tenant_slug') === $slug` (stack dedykowany) — wszystkie z `config('app.tenant_hosts')` (domena własna klienta); (3) hosty podane `--host=` (np. stara domena po migracji). Porównanie: host małymi literami, **bez schematu i bez portu** (`http`/`https`, `:8444`/`:8445` — ten sam serwis), host **równy**, nie „kończący się na": subdomena innego tenanta (`inna.registro.local`), `moja.domena.evil.pl` i `www.` bez jawnego `--host` nie pasują. Brak kolumny „domena własna" w `Organization` — komenda nie zgaduje.

**Co jest przepisywane — tylko pola z `LinkFields`** (hero/cta_banner `cta_buttons[].url`, cta `button_url`, content_grid `query.see_all_url`), w pięciu kolumnach `content` (`pages`, `posts`, `promotions`, `portfolio_items`, `services`), **nie** `video.url` ani żadne inne `url`. `https://own.host/x?a=1#b` → `/x?a=1#b`; `https://own.host` → `/`. **Odrzucane i raportowane jako „pominięte"**: wynik zaczynający się od `//` lub `/\` (`https://own.host//evil.pl` dałoby protocol-relative), wynik niespełniający `LinkTarget::isSafe()`, wartość niebędąca bezpiecznym adresem w ogóle (komenda nie naprawia danych, tylko skraca własne adresy). Nie ruszamy `body` (HTML RichEditora) — raport podaje tylko liczbę stron, w których `body` zawiera własny host (decyzja: osobne zadanie).

**`--references` (drugi przebieg, opt-in):** dla ścieżki (po relatywizacji albo już względnej) `LinkTargetMatcher::match(path, org)` dopasowuje wzorce tras: `/wypozyczalnia` → `catalogue:rentals`, `/uslugi` → `catalogue:services`, `/wypozyczalnia/{slug}` → `rental_category`, `/uslugi/{slug}` → `product`, `/promocje/{slug}` → `promotion`, `/{slug}` → `page` (po slugu u **tego** tenanta; `/` zostaje ścieżką — zawsze znaczy „strona główna"). Dopasowanie wymaga, by cel **istniał i był widoczny** (inaczej zostaje sama ścieżka — komenda nie tworzy wskazań na martwe cele). Pola z istniejącym `_ref` pomijane. Zapis dodaje `X_ref`, `url` zostaje ścieżką.

**Zachowanie.** Raport per tenant: tabela `model | id | ścieżka JSON | było → będzie | akcja (zmiana / pominięte: powód)` + podsumowanie (liczby: przeskanowane rekordy, zmienione pola, pominięte per powód, obce hosty — bez wypisywania ich adresów). **Idempotentna**: po `--apply` kolejny przebieg raportuje 0 zmian. **Konsola bez tenanta w kontekście**: wszystkie zapytania `withoutGlobalScope('organization')` + jawne `where('organization_id', …)` (scope trait pomija konsolę, `models.md`), organizacje wybierane po `slug`; `--all` pętla z hostami liczonymi osobno dla każdej organizacji. Zapis rekordu = `save()` w transakcji per rekord (hak `Page::saved` czyści cache menu; `updated_at` się zmienia — świadomie). Kod wyjścia `FAILURE` przy błędzie zapisu; w trybie dry-run zawsze `SUCCESS`. Runbook (`app/docs/deployment/instalacja-tenanta-od-zera.md`): przed `--apply` na UAT zrzut tabel z `content`; najpierw `--tenant=… ` w dry-run i przegląd raportu.

**Pliki.** nowe: `app/Console/Commands/RelativizeCmsLinksCommand.php`, `app/Support/Cms/OwnHosts.php` (host-set per organizacja — czysta, testowalna), `app/Support/Cms/LinkTargetMatcher.php`; zmieniane: `app/docs/deployment/instalacja-tenanta-od-zera.md` (krótka sekcja), `.claude/rules/console-commands.md` (jedna linia o regule „konsola = jawny `organization_id`").

**Testy** — `tests/Feature/Console/RelativizeCmsLinksCommandTest.php`: dry-run nie zmienia bazy (hash `content` przed/po) i wypisuje zmiany; `--apply` przepisuje; **idempotentność** (drugi przebieg 0); własny host z portem i bez, `http`/`https`, wielkie litery; **nietykane**: `https://inna.registro.local/x` (inny tenant), `https://firma.registro.local.evil.pl/`, `https://firma.registro.local//evil.pl` (pominięte, powód „//"), `https://firma.registro.local@evil.pl/` (zły host), `mailto:`, `tel:`, obcy host; query i fragment zachowane; `video.url` z własnym hostem **nietknięte**; wszystkie pięć kolumn `content`; izolacja: `--tenant=a` nie dotyka rekordów b (ten sam adres w obu); `--all` liczy hosty per organizacja; stack dedykowany (`config(['app.tenant_slug'=>…, 'app.tenant_hosts'=>['wypozyczalnia-klienta.pl']])`) — domena własna przepisana, dla innego tenanta nie; `--host=`; `--references` dodaje `_ref` dla istniejącej kategorii/strony/produktu/promocji i **nie** dla nieistniejącego sluga, ukrytego celu ani `/`; pole z `_ref` pomijane; cache menu wyczyszczony po zapisie strony; test z `app()->instance('env','production')` (konsola realna) — komenda nie opiera się na scope'ie. `tests/Unit/Support/Cms/OwnHostsTest.php`, `LinkTargetMatcherTest.php` (tabela ścieżka → `LinkRef`).

**Kryteria akceptacji.** Na kopii bazy `firma` dry-run raportuje wszystkie linki z `https://firma.registro.local…` i nic nie zapisuje; `--apply` zamienia je na ścieżki; po przeniesieniu bazy na UAT przyciski prowadzą na UAT.

**Ryzyka.** (1) Błędnie rozpoznany „własny" host = link na obcą stronę zamieniony na ścieżkę własną — dlatego równość hosta, brak sufiksów, dry-run domyślny. (2) Domena własna klienta znana tylko z env stacku: uruchomienie komendy z kontenera współdzielonego jej nie zna — runbook każe użyć `--host=` albo uruchomić w stacku klienta. (3) Rekord zmieniony między dry-run a `--apply` — zapis czyta rekord świeżo i przelicza (nie stosuje starego raportu).

### 2.4 Dokumentacja, reguły, weryfikacja

- Dokumentacja: ten dokument (status → zaimplementowane, odstępstwa), `app/docs/features/oferta-na-stronie/README.md` (status fazy, dziennik PR), nowy `app/docs/features/oferta-na-stronie/linki-i-menu.md` (opis stanu kodu: kontrakt `X_ref`, tabela typów, semantyka rozwiązania, `LinkFields`, klucz cache menu v2, pułapki Select/Hidden), dokument biznesowy `docs/business/oferta-na-stronie.md` §2 + `.en.md` (status „WDROŻONE", kroki: jak wybrać link z listy, jak dodać pozycję menu, co się dzieje po usunięciu strony; **bez** identyfikatorów ClickUp i bez języka usterek — „po dodaniu pozycji sprawdź podgląd menu", nie „znany błąd"; para `.md`+`.en.md` już istnieje i jest w `nav`).
- Reguły: `.claude/rules/filament.md` — sekcja „Pole linku: nie `->url()`" uzupełniona o „nowe pole linku = `LinkPicker` + wpis w `LinkFields`; ukryte pole nie jest dehydratowane, `Hidden` nie pokazuje błędu → reguła na widocznym `url`"; `.claude/rules/services.md` — „Cache Keys": zmiana kształtu wpisu = nowy klucz (incydent-profilaktyka 2.2); `.claude/rules/models.md` — `MenuItem` + „konsola = jawny `organization_id`" (komenda 2.3); `.claude/rules/_INDEX.md` bez nowych plików (budżet 12 000 znaków TIER 1 — nie dodawać zawsze-ładowanych reguł).
- Lokalizacja: panel po polsku (wyłączony z `localisation`); widoki publiczne nie dostają nowych tekstów (ukrycie elementu nie dodaje komunikatu) — test `NoHardcodedPolishInViewsTest` nie wymaga zmian; jeśli jakiś widok publiczny dostanie tekst, klucz w `lang/{pl,en}`.
- Walidacja w Chrome (sesja główna), tenant `firma`: (a) pole linku w Hero — „Wyp", wybór katalogu i kategorii, zapis, podgląd; (b) zmiana sluga kategorii, odświeżenie strony głównej; (c) dezaktywacja kategorii — przycisk znika, czerwony powód w edytorze; (d) stary blok z `https://…` — otwarcie i zapis bez zmian; (e) menu: pozycje „Katalog" i kategoria, szuflada mobilna, podgląd scalonego menu; (f) `cms:relativize-links` dry-run na kopii bazy; `npm run build` po zmianie Blade/CSS; Pint + pełny `php artisan test --parallel` (formularze i zasoby Filament — grupa `slow` także) + test na MySQL 8.0 (LIKE/kolacja, `GROUP BY`).
- Obowiązkowa sekwencja: code review → security review (izolacja tenantów w wyszukiwarce i resolverze, cudze `_ref` w payloadzie Livewire i w JSON, `SafeLinkTarget` w `url` pozycji menu, cache menu na domenie głównej, komenda 2.3: host-matching i `//`) → ponowne code review. Proces z README (agent przed kodem, `feature/*`).

### 2.5 Sygnały braków danych w panelu

- **Edytor linku**: pod Selectem wskazanie nierozwiązywalne pokazuje czerwone zdanie z powodem: „Ten link nie wyświetla się teraz na stronie: strona „O nas" jest nieopublikowana." / „…kategoria „Wiertarki" jest nieaktywna." / „…promocja „Wiosna" już się zakończyła." / „…cel został usunięty — wybierz inny." Źródło: `LinkResolver::diagnose(LinkRef, Organization): LinkStatus` (enum `Ok | Missing | Hidden(reason)`; ta sama logika co `href()`, więc panel i strona nie rozjadą się).
- **Edycja strony** (`PageResource`, także Posts/Promotions/PortfolioItems/Service): nad sekcją bloków ostrzeżenie „N linków w tej treści prowadzi do ukrytych lub usuniętych celów" liczone przez przebieg `LinkFields` + `diagnose()` po `$record->content` (≤ 5 zapytań, jedno `whereIn` na typ); niewidoczne, gdy N = 0.
- **Menu**: kolumna „Cel" i filtr z 2.2; w podglądzie scalonego menu pozycje pominięte z powodem („cel niedostępny", „duplikat — jest już na liście").
- **Katalog bez wypożyczeń**: wskazanie `catalogue:rentals` u tenanta bez `supportsRentals()` → „Katalog wypożyczalni jest wyłączony dla Twojej firmy".
- Poza panelem nic nie jest wyświetlane klientowi — pusta pozycja po prostu nie istnieje.

Testy: w `LinkResolverTest` (diagnoza = ta sama klasyfikacja co `href() === null`, wszystkie powody), `BuilderLinkPickerTest` (tekst ostrzeżenia w edytorze), `MenuItemResourceTest` (kolumna i filtr); `tests/Feature/Filament/PageLinkWarningTest.php` (licznik ostrzeżenia, 0 → brak sekcji, ≤ 5 zapytań).

## Poza zakresem

- Mega-menu z kategoriami i zdjęciami, wyszukiwarka w nagłówku, menu rozwijane (`parent_id`) — Faza 4.
- Przeniesienie stron z `show_in_menu` do `MenuItem`, drag&drop kolejności, wygaszenie kolumn `pages.show_in_menu/menu_*` — osobny krok po fazie (decyzja 3).
- Wskazania na wpisy (`Post`), portfolio, oddziały (brak trasy publicznej), strony kategorii wpisów; hurtowy audyt linków całej witryny (osobna komenda/widok); przepisywanie linków w `body` (HTML RichEditora) i w treściach spoza `LinkFields`.
- Automatyczne przekierowania 301 po zmianie sluga/adresu produktu (Faza 3 — wskazania dają działające **linki wewnętrzne**, nie przekierowania adresów już zaindeksowanych).
- Wyprowadzanie linku „Zobacz wszystkie" z wybranej kategorii/filtra siatki (można dodać później na bazie `LinkRef`).
- Czyszczenie istniejących stron-zaślepek u istniejących tenantów; zmiana `primaryCtaButton()` dla `/o-nas`.

## Decyzje

**Przyjęte 2026-12-20** w ramach autonomii nadanej przez właściciela: wszystkie osiem zgodnie z rekomendacją poniżej. Odwracalne — każda zmiana kierunku to osobne zadanie w ClickUp.

1. **Format zapisu.** (b) wskazanie `{type,id}` w kluczu-siostrze `X_ref`, `url` jako cache i siatka bezpieczeństwa (rekomendowane) — vs (a) sama ścieżka, vs jeden tekst `ref:…` w `url`. Powód: odporność na zmiany sluga i adresów z Fazy 3 bez migracji istniejących danych; stare bloki bez zmian.
2. **Cel niedostępny przy renderze.** Rekomendacja: **ukryj element** (przycisk / „Zobacz wszystkie" / pozycję menu) + sygnał w panelu (2.5). Alternatywa: wrócić do zapisanego `url` (kończy 404 — odrzucone) albo `#` (martwy przycisk — odrzucone).
3. **Menu: dodatek i skala liczbowa, nie ujednolicenie.** Rekomendacja: `MenuItem` jako dodatek, wspólna skala `sort`/`menu_order`, podgląd scalonego menu, **bez drag&drop** w tej fazie; ujednolicenie (strony → `MenuItem`, wtedy drag&drop) jako osobna faza „2b" po tym, jak właściciel pozna model. Alternatywa: ujednolicenie teraz (większy zakres, migracja stron wszystkich tenantów, dwukierunkowa synchronizacja flagi strony).
4. **`parent_id` (menu zagnieżdżone).** Rekomendacja: **nie teraz** — renderer płaski, mega-menu to Faza 4.
5. **Komenda 2.3: `--references` domyślnie wyłączone.** Rekomendacja: pierwszy przebieg na UAT tylko relatywizacja (mała, odwracalna zmiana), `--references` po przeglądzie raportu. Alternatywa: oba przebiegi domyślnie.
6. **Typy wskazań w v1.** Rekomendacja: strona, katalog, kategoria wypożyczeń, produkt, promocja (dokładnie lista z briefu); **bez oddziałów** (brak trasy publicznej — wskazanie byłoby zawsze nierozwiązywalne) i bez wpisów/portfolio (rejestr typów pozwala dodać je jednym `case`, gdy ktoś poprosi).
7. **Kształt UI pola linku.** Rekomendacja: Select „Wyszukaj…" + zawsze widoczne pole adresu (readOnly po wyborze, akcja „Wpisz własny adres") zamiast przełącznika trybów — zachowuje ścieżkę błędu `…url`, nie wymaga hydratacji trybu i pokazuje właścicielowi, co faktycznie się zapisało. Układ i ikony do dopracowania przez `frontend-ui-architect` po schemacie. Alternatywa: `ToggleButtons` „Z serwisu / Własny adres" (czyściej wizualnie, ale zmienia ścieżkę błędu i dodaje stan trybu do hydratacji).
8. **Limit podpowiedzi.** Rekomendacja: 10 na grupę (brief proponował 20; przy 5 grupach 100 opcji w liście jest nieczytelne, a wpisanie kolejnych liter zawęża).

## Stan wdrożenia (2026-12-20)

Wdrożone 2.1–2.5 według projektu i decyzji 1–8 (wszystkie zgodnie z rekomendacjami). Opis stanu kodu:
[linki-i-menu.md](linki-i-menu.md). Odstępstwa i doprecyzowania:

- **Select nie jest „wirtualny + Hidden”.** Pole `<pole>_ref` jest prawdziwym, dehydratowanym `Select`em wiązanym wprost z
  kluczem JSON; tablica `{type,id}` ↔ tekst `type:id` przechodzi przez własny `LinkRefStateCast` (domyślny
  `OptionStateCast` Filamenta zamienia niescalarne wartości na `null` — pierwszy zapis kasował wskazanie; wykryte testem
  „otwórz i zapisz”). Skutek: błąd walidacji wskazania pojawia się pod samym Selectem, a nie pod polem adresu.
- **Zweryfikowane w vendorze** (dwa punkty oznaczone w projekcie jako niezweryfikowane): (1) `preload()` jest leniwe —
  przy `hasDynamicOptions` opcje nie są renderowane inline, tylko pobierane przez `getOptionsForJs()` (Renderless) przy
  każdym otwarciu listy (`Select.php`, komentarz w `render`), więc 6 bloków z linkami nie kosztuje nic przy samym otwarciu
  strony; (2) projekt twierdził, że pola `dehydrated(false)` nie są walidowane — **to nieprawda w tej wersji**:
  `isValidatedWhenNotDehydrated` domyślnie `true`. Nie zmienia to projektu (reguła i tak wisi na dehydratowanym polu).
- **API resolvera**: `LinkResolver` ma `resolve()` zwracające `LinkResolution` (status `Ok|Hidden|Missing`, ścieżka także
  dla ukrytego celu, powód po polsku) — z niego korzystają render, picker, menu, audyt i komenda.
- **Komenda 2.3** zapisuje przez `Model::withoutEvents()` + `save()` w transakcji, z ponownym odczytem rekordu pod
  `lockForUpdate` (bez zdarzeń: modele `Service`/`Page` mają ciężkie hooki — cena, mapa strony, cache menu — a zmiana
  dotyczy wyłącznie `content`; cache menu nie zależy od treści bloków). `updated_at` się zmienia. Raport obcych hostów to
  tylko licznik (bez adresów).
- **Ostrzeżenie w edytorze (2.5)** objęło także formularz produktu (`ServiceResource`, zakładka bloków), Pages, Posts,
  Promotions i PortfolioItems — jedna klasa `LinkWarning`.
- **Menu**: „Tak wygląda menu” to podtytuł listy (`getSubheading`), nie widget; kolumna „Cel” liczy każdy wiersz osobno
  (≤ 2 zapytania na wiersz, lista menu ma kilka–kilkanaście pozycji).
- **MySQL**: kolumna JSON zwraca klucze w innej kolejności (`id`, `type`) — testy porównują wskazania przez `assertEquals`.
- **Nie zrobione / do decyzji**: `LinkTargetSearch` dopasowuje po nazwie bez-diakrytycznie tylko na MySQL (kolacja
  `utf8mb4_unicode_ci`); na SQLite w testach — wyłącznie ASCII-wielkość liter. Panelowy podgląd menu nie ma drag&drop
  (decyzja 3). Wpisy `ServiceAreaWaitlist*` (10 testów) padają offline z przyczyn niezależnych od tej fazy.

### Poprawki po code review (2026-12-20)

- **`LinkPicker` na kolumnie (zasób „Menu"):** pusty Select nie trafia do zapisanych danych (to samo, co w Builderze trzyma
  stary blok bez zmian), a na kolumnie brak klucza = zostaje stary `url_ref`, który wygrywa z nowym adresem przy renderze.
  `CreateMenuItem`/`EditMenuItem` jawnie zapisują `url_ref = null`. Reguła ogólna: każde użycie `LinkPicker` poza Builderem
  (kolumna) wymaga `mutateFormDataBefore{Create,Save}()` z `$data['url_ref'] ??= null`.
- **Koszt w edytorze:** `LinkPicker::warm($livewire)` ładuje wszystkie wskazania formularza (`content` albo `url_ref` kolumny)
  jednym przebiegiem — po jednym zapytaniu na TYP, niezależnie od liczby bloków; z niego korzystają etykiety, podpowiedzi,
  reguła i zapis. `LinkRefBelongsToTenant` pyta resolver (`belongsToAnotherTenant()`: zapytanie o właściciela tylko dla
  wskazań „brak", jedno na typ). Test `LinkPickerQueryCountTest` (6 bloków × 2 wskazania: +1 zapytanie na otwarcie, +0 na zapis,
  bez zapytań o `organizations` — te robi fallback sesji w teście jednostkowym Livewire, nie żądanie produkcyjne).
- **Menu:** strona główna (`/`) jest aktywna na ścieżce `/` (`'/'.ltrim(path, '/')`); `RevertCatalogImport` (kasuje przez
  `DB::table`, bez zdarzeń modelu) czyści też cache menu organizacji obok mapy strony.
- **Drobiazgi:** liczba mnoga w ostrzeżeniu (1 / 2–4 / 5+); wskazanie nieznanego typu bez adresu nie renderuje żadnego linku
  „Zobacz wszystkie" (nie `#`); nieużywany `ios/footer.blade.php` czyta `href`; komenda `cms:relativize-links` czyta rekordy
  `lazyById(200)` i po `--apply` czyści cache mapy strony zmienionej organizacji.

### Przegląd bezpieczeństwa (2026-12-20)

Bez uwag krytycznych i wysokich. Naniesione:
- **M1 (średnie):** hero i cta-banner dokładały do zapisanego przycisku klucz `__href` operatorem `+` — w PHP wygrywa wartość
  LEWA, więc `__href` zapisany w JSON-ie (seeder, import, baza) nadpisywał wynik resolvera i trafiał do `href` bez filtra
  (zapisany XSS przez `javascript:`). Teraz adres liczy się obok przycisku (`['button' => …, 'href' => …]`) i zawsze przechodzi
  `LinkTarget::href()`; żaden klucz z danych nie jest czytany jako adres. Test z wrogim `__href` (`javascript:`, `data:`,
  wyjście z atrybutu, tablica, `null`, liczba).
- **L2:** `LinkResolver` rozwiązuje najwyżej `MAX_REFS_PER_REQUEST` = 200 różnych wskazań na żądanie, po 100 identyfikatorów
  w jednym zapytaniu; wskazanie ponad limit traktowane jak niedostępne (nic się nie renderuje).
- **L3:** `cms:relativize-links` odmawia `--host` razem z `--all` i wartości niebędących samą nazwą hosta (schemat, port, ścieżka).
- **L4:** zapis komendy idzie bez zdarzeń modelu, a żaden z pięciu modeli nie używa traitu `Auditable` — dlatego komenda pisze
  **jawny wiersz `audit_logs`** (`App\Models\AuditLog`, `event = updated`, `user_agent = 'artisan cms:relativize-links'`,
  `organization_id` jawnie) na każdy zmieniony rekord, w tej samej transakcji; stare/nowe wartości zawierają wyłącznie zmienione
  pola linków.
- **L5:** wyrażenia w `LinkRef` (i `OwnHosts`) kotwiczone `\A…\z`; `$` przepuszczał końcowy newline (`"page\n"`).
- **L6:** `organization_id` usunięte z `MenuItem::$fillable`; tenant ustawia trait (panel) albo `forceFill`/jawne przypisanie
  (seeder, fabryka).
- **L1 (przyjęte bez zmian):** `LinkRefBelongsToTenant` odróżnia „cudzy obiekt" (błąd) od „usunięty" (przechodzi), więc admin
  tenanta może sondować, czy dany identyfikator istnieje GDZIEKOLWIEK. Ujawnia to wyłącznie fakt istnienia liczby (nie nazwę,
  nie treść), identyfikatory są kolejne i bez tego pytania; komunikat jest ogólny. Akceptowane świadomie.

