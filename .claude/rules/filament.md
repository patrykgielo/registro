---
paths:
  - "app/Filament/**"
  - "**/Filament/**"
---

# Filament v4 Rules

## Critical: Form Method Signature (BREAKING!)

```php
// ❌ v3 — NIE DZIAŁA w v4!
use Filament\Forms\Form;
public static function form(Form $form): Form { ... }

// ✅ v4 — wymagane
use Filament\Schemas\Schema;
public static function form(Schema $schema): Schema { ... }
```

Property types (BREAKING):
```php
// ❌ WRONG                                      // ✅ CORRECT
?string $navigationIcon                          string|\BackedEnum|null $navigationIcon
?string $navigationGroup                         string|\UnitEnum|null $navigationGroup
```

## Critical: Actions Namespace (BREAKING!)

```php
// ❌ WRONG — v3 namespace nie istnieje w v4!
use Filament\Tables\Actions\EditAction;

// ✅ CORRECT — wszystkie Actions w jednym namespace
use Filament\Actions;
Actions\EditAction::make()
Actions\DeleteBulkAction::make()
Actions\BulkActionGroup::make([...])
```

## Critical: Container vs Field Namespace

- **CONTAINER** (Section, Grid, Tabs, Fieldset, Flex, Wizard) → `Filament\Schemas\Components\*`
- **DATA ENTRY** (TextInput, Select, Textarea, Toggle, DatePicker, FileUpload) → `Filament\Forms\Components\*`
- **DISPLAY** (TextEntry, IconEntry, ImageEntry) → `Filament\Infolists\Components\*`

```php
// ❌ WRONG — nie istnieje!
Forms\Components\Section::make()
Forms\Components\Grid::make(2)

// ✅ CORRECT
Filament\Schemas\Components\Section::make()
Filament\Schemas\Components\Grid::make(2)
```

## Critical: Set/Get Type-Hints (Bug 2026-07-02)

`Set`/`Get` moved namespaces in v4 too. `Forms\Set`/`Forms\Get` shorthand compiles fine but resolves
to the removed v3 class — TypeError only when the closure fires (`afterStateUpdated`, `->visible()`).

```php
// ❌ WRONG — v3, TypeError only when closure actually runs
use Filament\Forms;
fn (Forms\Set $set) => ...
use Filament\Forms\Get;
fn (Get $get) => ...

// ✅ CORRECT
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\Utilities\Get;
fn (Set $set) => ...
fn (Get $get) => ...
```

## Critical: Widget Properties — Static vs Instance (Bug 2026-05-10)

```php
// ❌ WRONG — FatalError (ChartWidget/StatsOverviewWidget)
protected static ?string $heading = '...';
protected static ?string $pollingInterval = null;

// ✅ CORRECT — instance properties (no static)
protected ?string $heading = '...';
protected ?string $pollingInterval = null;

// ✅ CORRECT — $sort IS static
protected static ?int $sort = 2;
```

## Dependent Fields Reset (Bug 2026-01-21)

`->live()` odświeża opcje ale NIE resetuje wartości zależnego pola:

```php
// ❌ BUG: content_items zachowa stare ID
Select::make('content_type')->live()

// ✅ FIX: explicite reset
Select::make('content_type')
    ->live()
    ->afterStateUpdated(fn ($set) => $set('content_items', []))
```

## DatePicker — minDate w Edit Context (Bug 2026-02-16)

```php
// ❌ Blokuje edycję rekordów z datą w przeszłości
->minDate(now())

// ✅ minDate tylko przy tworzeniu
->minDate(fn (?Appointment $record) => $record ? null : now()->toDateString())
```

## Array Column + formatStateUsing TypeError (Bug 2026-02-16)

```php
// ❌ TypeError — Filament array_map-uje na array cast
->formatStateUsing(fn ($state) => Str::limit((string) $state, 40))

// ✅ Użyj getStateUsing() dla array-cast kolumn
->getStateUsing(fn ($record) => json_encode($record->old_values))->limit(100)
```

## Ikony Heroicon — jedna klasa `App\Support\Heroicons`

Lista dla pickerów: `Heroicons::options('s'|'o')`. Zdejmuje tylko WIODĄCY prefiks nazwy pliku;
`str_replace('s-', …)` psuł 29 nazw (`arrows-pointing-in` → `arrowpointing-in`), a zła nazwa w
`<x-dynamic-component>` to `ViewException`, czyli **500 na stronie publicznej**.

- Widok publiczny: `Heroicons::component($record->icon, 'm'|'o')`, nigdy sklejanie `'heroicon-m-'.$icon`
  z wartością z bazy. Nieznana nazwa daje `archive-box`.
- Picker z zapisaną wartością: `->afterStateHydrated()` z `Heroicons::repair()` — inaczej reguła `in`
  Selecta blokuje zapis całego rekordu (także całej strony z blokami).

## Action Modal z Infolist (v4 Pattern)

```php
// ❌ BŁĄD: Infolist::make() nie istnieje w v4
use Filament\Infolists\Infolist;
use Filament\Infolists\Components\Section;

// ✅ POPRAWNIE
use Filament\Schemas\Components\Section;
use Filament\Infolists\Components\TextEntry;
Actions\Action::make('details')
    ->schema([
        Section::make()->schema([TextEntry::make('field')])->columns(2),
    ]);
```

## SVG w Placeholder — Sizing (Bug 2026-02-16)

Filament CSS wymusza `width: 100%` na SVG. Dodaj HTML atrybuty:
```php
// ❌ SVG będzie ogromne
new HtmlString('<svg class="w-4 h-4">...</svg>')

// ✅ HTML atrybuty + flex-shrink-0
new HtmlString('<svg class="w-4 h-4 flex-shrink-0" width="16" height="16">...</svg>')
```

## Custom CSS/JS via renderHook (Pattern z Phase 11b)

```php
// ❌ WRONG — zastępuje CSS Filament (łamie layout)
->viteTheme('resources/css/filament/admin.css')

// ✅ CORRECT — additive (dodaje obok Filament)
->renderHook(PanelsRenderHook::HEAD_END, fn () => new HtmlString(
    '<link rel="stylesheet" href="' . Vite::asset('resources/css/filament/admin.css') . '">'
    . '<script type="module" src="' . Vite::asset('resources/js/filament-admin.js') . '"></script>'
))
```

Tailwind v4 w Filament: używaj `@theme { }` (nie `:root { }`) — tylko `@theme` generuje utility classes.

Alpine.js w filament-admin.js: rejestruj przez `alpine:init`, BEZ `Alpine.start()`.

## Transakcje zapisu — per strona, NIGDY `->databaseTransactions()` na panelu (2026-11-25, ADR-016)

Bez transakcji `begin/commit/rollBack` w `create()`/`save()`/`saveFormComponentOnly()` to no-opy: wyjątek w
`afterSave`/`afterCreate` albo w hooku `saved` zostawia już zapisane wiersze. Flaga PANELU włącza też transakcję
w **każdej akcji** (`Panel::register` → `Action::configureUsing`), a akcje offboardingu, zamówień, `CreateUser` i ról
wysyłają joby/powiadomienia do kolejki PRZED commitem (`after_commit=false`) albo czyszczą cache Spatie — lista
blokerów i warunek przejścia na flagę panelu: `app/docs/decisions/ADR-016-filament-save-transactions.md`.

```php
// ✅ na stronie Create/Edit, PO audycie jej efektów ubocznych (joby, maile, cache, HTTP, pliki)
protected ?bool $hasDatabaseTransactions = true;
```

Dziś: `EditService` (pełny zapis + `saveTab()`), `CreateService`, `CreateEmployee`, `CreateCustomer`. Lista jest
przypięta testem `FilamentSaveTransactionsTest` — nowa strona albo akcja z `->databaseTransaction()` = audyt + wpis
w teście i w ADR. `Halt` domyślnie COMMITUJE (rollback: `halt(true)`). Pliki z FileUpload nie są cofane (sieroty).
Test rollbacku: wyjątek wstrzyknięty po `UPDATE` (np. `ServiceLocationStock::saving` rzuca) + test kontrolny z flagą
`false` na instancji — bez niego test rollbacku przechodzi też wtedy, gdy scenariusz w ogóle nie dochodzi do zapisu.

## Livewire Assets (gdy `->live()` nie działa)

```bash
php artisan livewire:publish --assets && php artisan filament:assets && php artisan optimize:clear
```

## Module System

`protected static ?string $module = 'services';` na Resource → auto-gating przez `BaseResource::shouldRegisterNavigation()`.

## maxContentWidth() — Enum to `Width`, NIE `MaxWidth` (Platform Redesign)

```php
// ❌ Nie istnieje
use Filament\Support\Enums\MaxWidth;

// ✅ v4.5
use Filament\Support\Enums\Width;
$panel->maxContentWidth(Width::ScreenTwoExtraLarge); // 'screen-2xl'
```

## Section/Tabs/Grid/Fieldset → `->headerActions()` działa też w Form Schema

`HasHeaderActions` jest w bazowym `Schemas\Components\Component` — nie tylko w Infolist Section.
`$record` jest auto-resolvowany z bound modelu schematu (jak w table actions). Guard `->visible()`
na `?Model $record` (Create page nie ma jeszcze rekordu). Pełny przykład: `app/docs/guides/filament-v4-component-architecture.md`.

## Version Check

Wersję czytaj z `composer.lock` (`"name": "filament/filament"` → `version`), nie z tego pliku —
wpisana tu liczba (4.5.2) rozjechała się z instalacją (4.11.5 w 2026-11) i dwa razy wprowadziła
w błąd. Kod vendora jest tylko w drzewie WSL (`/var/www/projects/registro/app/vendor`).
Przed nowymi metodami: https://filamentphp.com/docs/4.x/

## Aktualizacja 4.11.5 → 4.17.0 (2026-11-22) — co z 4.12–4.17 dotyka tego repo

Ta sama wersja główna (Livewire zostaje na 3.x: 3.8.0 → 3.8.12, wymuszone przez `filament/support ^4.17`
→ `livewire ^3.8.12`; `composer update filament/filament livewire/livewire --with-dependencies`,
samo `filament/filament` zatrzymuje się na 4.13.4, bo Livewire to root requirement i bez wskazania nie rusza).
Zmiany, które realnie dotykają kodu/testów:

- **Repeater, Builder, Text, Fieldset, Flex… renderują się z PHP (`toEmbeddedHtml()`), nie z Blade.**
  `Repeater::getDefaultView()` zwraca `null` — nazwa widoku to teraz tylko `getPublishedViewOverrideCheckPath()`.
  Markup liczników/tabów się zmienił: `x-on:expand="revealTab('<klucz>::data::tab')"` (było `tab = …`), item Buildera ma
  `x-data="item(JSON.parse('{"isCollapsed":true,…}'))"` (było `isCollapsed: true,`). Testy `->html()` pinują
  markup — trzy z nich (`ServiceFormContentAndSpecLayoutTest` ×2, `ServiceFormTabsTest` ×1) zaktualizowano za zgodą
  właściciela do nowego markupu, logika asercji bez zmian. Przy kolejnym bumpie zmiany markupu będą się objawiać
  właśnie tam: czytaj diff markupu, nie „naprawiaj" logiki.
- **Pusty/„disabled" root schema nic nie zwraca (4.17, #21076/#21070).** `getState()` na schemacie rootowym z
  `->disabled()` (np. `EditAction::disabledSchema()`) waliduje i zwraca `[]`; relacje, `FileUpload` i `RichEditor`
  w wyłączonym schemacie/komponencie nie zapisują się same. Pole z `->disabled()->dehydrated()` w AKTYWNYM schemacie
  działa jak dotąd (grep po `app/Filament/**`: ani jeden wyłączony root, ani wyłączony kontener Section/Group/Fieldset —
  wszystkie `->disabled(` stoją na polach). Wzorzec „wyłącz pole, ale zapisz jego wartość" zostaje
  `->disabled()->dehydrated()`; NIE „wyłączaj cały formularz i licz na zapis". Uwaga: `->disabled()` ustawia
  `saved(false)` (`CanBeDisabled`, 4.11 i 4.17), więc wyłączone pole BEZ `->dehydrated()` NIE jest zapisywane.
- **Deploy: otwarte strony przestają działać do przeładowania.** Livewire 3.8.12 zapisuje w snapshocie `memo.origin` i
  `memo.route` i zwraca 404 dla snapshotu bez nich lub z inną domeną/trasą — każda strona `/admin` i `/platform`
  otwarta w trakcie wdrożenia zawiedzie przy następnej akcji, aż do odświeżenia (Livewire: „Refresh already-open
  pages"). To zewnętrzna warstwa PRZED naszym `ResolveTenant`/`RequireTenant`, nie ich zamiennik — patrz
  `app/docs/security/patterns/livewire-tenant-isolation.md`, test `LivewireTenantReplaySameOriginTest`.
- **Powiadomienia Filamenta nie leżą już w sesji (4.17, `NotificationMailbox`).** `Notification::send()` odkłada je w
  pamięci; middleware `PublishNotifications` zapisuje je do cache (klucz zależny od sesji), a komponent
  `Notifications` odbiera je przy `GET` z nagłówkiem `Sec-Fetch-Dest: document` (przeglądarka go wysyła, klient testowy
  NIE) albo przez Livewire. `session('filament.notifications')` to teraz tylko znacznik skrzynki, nie lista. Test, który
  woła metodę strony poza kernelem, czyta `app(NotificationMailbox::class)` → `flush()` + `pull()`; test, który
  sprawdza treść strony po redirecie, musi wysłać `Sec-Fetch-Dest: document`. Dotyczy:
  `ClosureRequestRecipientTest` (helper `flashed()`), `SuperAdminPasswordResetTest`,
  `SuperAdminPasswordResetPinnedStackTest` — poprawki zweryfikowane na kopiach (47 zielonych), do zatwierdzenia przez
  właściciela.
- **`composer audit` po bumpie: 14 ostrzeżeń, wszystkie istniały wcześniej (żadne nie pochodzi z tego bumpu); bump
  naprawił 15 innych** (m.in. omijanie MFA w Filamencie, XSS w Livewire, DoS w tiptap). Pozostałe, w tym krytyczny
  `laravel/framework <12.68` (TokenGuard), wymagają OSOBNEGO bumpu frameworka.
- **`Repeater`/`Builder::partiallyRenderAfterActionsCalled()` ma teraz domyślnie `! isLive()`** (było `true`). Dotyka
  tylko repeaterów `->live()` (pełny rerender po dodaniu/usunięciu wiersza — tańsze dla nas niż błąd, wolniejsze o
  rerender). Nasz Builder ma `false` jawnie.
- **Livewire (#20812, 4.16):** metody zwracające komponent Filamenta są niedostępne z frontu, a „server-managed"
  właściwości `#[Locked]`. Własne `wire:click`/`$wire.set()` w `resources/views/filament/**` (metody `void`, `data.*`)
  nie są dotknięte; nowa własna integracja wołająca metodę zwracającą `Component` wymaga `#[Exposed]`.
- Inline kolumny (`TextInputColumn`/`ToggleColumn`): 4.17 dodaje opt-in `authorize()` — domyślnie nadal NIE sprawdzają
  polityki (komentarz w `LocationStocksRelationManager` pozostaje prawdziwy).
- `->reactive()` (`MaintenanceSettings`) jest oznaczone `@deprecated` na rzecz `->live()` — działa, tylko metadane.
- Dla porządku: wbudowanego licznika znaków `Textarea`/`TextInput` w 4.17 nadal NIE ma (`grep` po `packages/forms`).
- Assety: `public/{css,js,fonts}/filament/**` i `public/vendor/livewire/**` są w gicie — po każdym bumpie
  `php artisan filament:assets && php artisan livewire:publish --assets`; `filament:assets` NIE kasuje starych czcionek
  `inter-*.woff2` (hash w nazwie), więc osierocone pliki trzeba usunąć ręcznie (zostają tylko te z `index.css`).

## Pole linku: nie `->url()` (2026-12-20)

**Problem.** Przyciski bloków (Hero, CTA, CTA Banner) odrzucały `/wypozyczalnia`, a strona główna
z `SeedTenantWebsite` (zapisuje ścieżki względne) nie przechodziła walidacji przy pierwszym zapisie.
**Przyczyna.** `TextInput::url()` to dwie rzeczy naraz: reguła `url` po stronie serwera i
`type="url"` w HTML — przeglądarka odrzuca ścieżkę względną, zanim żądanie wyjdzie.
**Rozwiązanie.** `BuilderBlocks::linkField()` = zwykły tekst + reguła `App\Rules\SafeLinkTarget`
(dozwolone: `/ścieżka` bez `//`, `http(s)://`, `#kotwica`, `mailto:`, `tel:`); przy renderze
zawsze `App\Support\Cms\LinkTarget::href()` — JSON bloku da się zmienić z pominięciem formularza.
**Zapobieganie.** Nowe pole linku w bloku = `LinkPicker::make('url', 'Etykieta')` (od Fazy 2 oferty; goły
`linkField()` został tylko jako pole adresu w środku pickera), nigdy `->url()` (wyjątek: pola, które z definicji są
zewnętrzne, np. adres filmu) — i wpis w `App\Support\Cms\LinkFields::MAP` (test porównuje mapę z użyciami w
`BuilderBlocks`). Testy: `SeededHomepageIsSavableTest`, `BuilderLinkFieldsTest`, `BuilderLinkPickerTest`,
`CmsLinkRenderGuardTest`, `LinkRenderTest`.

### `Select` na kolumnie/kluczu JSON z tablicą: własny StateCast (2026-12-20)

**Problem.** `LinkPicker` trzyma wskazanie jako `{type, id}` (tablica), a Select jako `type:id` (tekst). Domyślny
`OptionStateCast` Filamenta zamienia **każdą niescalarną** zapisaną wartość na `null` przy hydratacji — wskazanie znikało
przy pierwszym otwarciu formularza i było kasowane przy pierwszym zapisie (to samo „kształt komponentu ≠ kształt w bazie").
**Rozwiązanie.** `->stateCast(new LinkRefStateCast)` (`set` = tablica → `type:id`, `get` zostawia tekst), tablicę buduje
`->dehydrateStateUsing()`. Własny cast **zastępuje** domyślne (`Select::getDefaultStateCasts()`), więc nie dziedziczysz
konwersji na int.
**Zapobieganie.** Każdy Select/`ToggleButtons` nad tablicowym polem JSON = test „otwórz i zapisz bez zmian" z porównaniem
danych, nie samo „brak błędów walidacji".

### `LinkPicker` poza Builderem = kolumna: pusty Select trzeba zapisać jako NULL (2026-12-20)

W Builderze nieobecny klucz `url_ref` jest zapisem „nic" (cały JSON bloku piszemy od nowa). Na **kolumnie** (zasób „Menu")
`update($data)` bez klucza zostawia stary `url_ref`, który przy renderze wygrywa z nowym adresem. Każdy zasób z `LinkPicker`
na kolumnie: `mutateFormDataBeforeSave/Create()` z `$data['url_ref'] ??= null` + test „zmień ze wskazania na własny adres".
Koszt w edytorze: zamykane w `LinkPicker::warm()` — nie dodawaj zapytań do wskazań w nowych closure'ach bez niego
(`LinkPickerQueryCountTest`).

### Walidacja pól wirtualnych i ukrytych (zweryfikowane w vendorze, 2026-12-20)

`dehydrated(false)` **nie wyłącza walidacji**: `HasState::$isValidatedWhenNotDehydrated = true` (domyślnie), pole
wirtualne waliduje się jak każde. Wyłącza ją dopiero `->validatedWhenNotDehydrated(false)`. Natomiast pole ukryte
(`visible(false)`) nie jest ani walidowane, ani dehydratowane (`isHiddenAndNotDehydratedWhenHidden`). `->dehydrated(Closure)`
dostaje `$state` — użyte do niezapisywania pustego klucza (`url_ref`), żeby otwarcie i zapis starego bloku nie zmieniły
danych.

### Własna kontrolka pola + strona-edytor w Livewire: cztery pułapki (2026-12-21)

**Problem / Przyczyna / Zapobieganie** (`LinkTargetField`, `MenuEditor`):

1. **Zapis stanu pola z wyeksponowanej metody.** `#[Exposed]` metoda pola zmienia stan przez `data_set($livewire, $statePath, $v)`, a `data_set` bierze cel **przez referencję** — `data_set($this->getLivewire(), …)` kończy się „Only variables should be passed by reference". Najpierw `$livewire = $this->getLivewire();`. Ścieżkę sąsiedniego pola wylicz ze ścieżki własnej (`LinkTargetField::urlStatePath()`), nigdy z `Get` (w metodzie nie ma kontekstu).
2. **Test własnej kontrolki.** `callSchemaComponentMethod` wołaj jak przeglądarka (`$component->call('callSchemaComponentMethod', $key, $method, $args)`, odpowiedź w `$component->effects['returns'][0]`); klucz wyczytaj z `componentKey` w HTML-u. UUID-y elementów Buildera są **losowe przy każdym otwarciu** — po `open()` policz ścieżkę od nowa, inaczej `assertSet` czyta pustą ścieżkę i „null" wygląda jak błąd logiki.
3. **Modale akcji nie są w `html()`.** Okno akcji strony renderuje się częściowo (`wire:partial="action-modals"`); po `mountAction()` jego treści nie ma w `html()`. Sprawdzaj `$component->instance()->getMountedAction()->getModalHeading()/getModalDescription()`, a wywołanie akcji z poprawnymi danymi: `callAction()`. Po `callAction()` z błędami walidacji akcja zostaje zamontowana — kolejne `callAction()` na tym samym komponencie próbuje ją zagnieździć („Action […] was not found"); poprawny przypadek testuj na nowym komponencie.
4. **Style panelu.** `resources/css/filament/admin.css` nie ma domyślnego motywu Tailwinda: `rounded-lg`, `md:*`, `sm:*` w widokach Filamenta nie istnieją. Nowy, złożony ekran = zwykłe CSS dopisane do tego pliku na zmiennych Filamenta (`--gray-*`, `--primary-*`, `--warning-*`, wariant `.dark`) — albo komponenty `x-filament::*`.

### Treść pod polem i przyklejony blok w formularzu (2026-12-21, defekt 1.11)

**Problem / Przyczyna / Zapobieganie:**

1. **Dołożenie treści pod polem, które ma `helperText()`.** `helperText()` i `belowContent()` zapisują do TEGO SAMEGO slotu
   (`BELOW_CONTENT_SCHEMA_KEY`, ostatnie wywołanie wygrywa), a `Field::getHelperTextId()` (→ `aria-describedby`) zwraca id
   tylko, gdy slot to dokładnie closure z `helperText()`. Dlatego treść doklejaj PRZEZ `helperText(fn () => HtmlString)` (zostaje
   w komórce siatki i w opisie pola); `belowContent()` tylko dla pola bez własnego helperTextu (np. `LinkPicker`).
2. **`position: sticky` w schemacie Filamenta.** `.fi-sc` to siatka, a element siatki jest ograniczony do SWOJEGO pola siatki
   (wiersz = wysokość elementu) — nic się nie przykleja. Sticky element musi być dzieckiem rodzica wyższego od niego i to
   `.fi-sc` tego rodzica trzeba przestawić na `display: flex; flex-direction: column` (klasa na wrapperze Grupy przez
   `extraAttributes`, reguła w `resources/css/filament/admin.css`). Komórka siatki nie ma własnej klasy → `:has()`.
   Offset: `var(--topbar-height)` (definiowane na `.fi-body`); `z-index: 1` — pod listami Filamenta (10) i dymkami.
3. **Każdy widok Blade kosztuje globalny view composer** (`AppServiceProvider::shareFeatureFlags`: ustawienia, a w testach
   także zapytanie o organizację). Closure pola Filament woła kilka razy na render, więc 8 pól × `view()->render()` =
   setki zapytań w teście. Wiele fragmentów jednej diagnozy renderuj w JEDNYM widoku jako `@section` i zbieraj
   `view(...)->renderSections()` (`BuilderBlocks::renderedDiagnosis()`).
4. **`@section` w zagnieżdżonym renderze zachowuje PIERWSZĄ treść.** Render w trakcie renderu strony (Livewire) nie czyści
   fabryki widoków (`flushStateIfDoneRendering` działa dopiero na poziomie 0), a `extendSection` nie nadpisuje istniejącej
   nazwy. Druga diagnoza na tej samej stronie dostałaby sekcje pierwszej — nazwy sekcji muszą mieć prefiks unikalny dla
   KAŻDEGO renderu (licznik, nie `spl_object_id`), a odczyt iść tymi samymi kluczami. Nie wołaj `flushState()` w środku
   renderu strony. Test: dwa takie bloki z różnymi kryteriami na jednej stronie (`ContentGridDiagnosisPlacementTest`).
5. **Render poza `try/catch` łamie obietnicę „błąd = nic".** Blade z `@section`/komponentami może rzucić (np. zły kształt
   podpowiedzi) — łap w miejscu renderu, loguj raz i zapamiętaj wynik pusty. Wyjątek w zagnieżdżonym renderze i tak
   woła `flushState()` (`View::render()` w swoim `catch`) — dlatego to tylko ścieżka awaryjna, nie sposób sterowania.
6. **Pole z własnym widokiem (`LinkTargetField`) dostaje treść w `belowContent`, ale nie w `aria-describedby`** — jego
   kontrolka (pole wyszukiwania) nie ma opisu, a karta/wyszukiwarka przełączają się w Alpine. Nie obiecuj czytnikom opisu,
   którego nie ma.

## Sekcje (Builder z biblioteką): `SectionBuilder`

Pięć edytorów treści używa `App\Filament\Forms\Components\SectionBuilder`, nie gołego `Builder`.
Pełny opis i „jak dodać kartę": `app/docs/features/section-library.md`.

- **Blok ukryty przez `->visible()` zostaje w stanie, a akcje Buildera Filamenta pracują na surowym stanie**:
  przyjmują jego uuid (usunięcie, przesunięcie), a ruch innych sekcji spycha go na koniec. `SectionBuilder`
  nadpisuje `moveUp`/`moveDown`/`reorder`/`delete` (tylko renderowane, ukryte trzymają swoje miejsce). Dziś
  ukrywany jest tylko `custom_html`, świadomie.
- **`->visible()` na bloku Buildera NIE jest kontrolą dostępu.** Filament waliduje, dehydratuje i czyści tylko
  elementy, których blok renderuje; reszta przesłanego stanu trafia do bazy bez zmian. Pilnuje tego reguła
  `App\Filament\Sections\SectionGuard` na `SectionBuilder`: elementy nierenderowane muszą być identyczne
  z zapisanymi w bazie. Reguła jest `implicit`, inaczej `null` zamiast listy omija ją i kasuje sekcje. Goły
  `Builder` z ukrytym blokiem tej ochrony nie ma.
- **Kopiowanie elementu z niezapisanym plikiem wymaga własnego pliku tymczasowego** — `TemporaryUploadedFile`
  znika po pierwszym zapisie i drugi element dostaje `null` mimo `required()`.
- **Nowy blok = te miejsca:** formularz (`BlockShell`), jedna gałąź w
  `components/cms/partials/builder-blocks.blade.php` (strony, wpisy, promocje, realizacje), `SectionEditor`,
  karta w `SectionLibrary` z rysunkiem, `BuilderBlockSummary`. Strona produktu ma własne pętle i nie
  drukuje wszystkiego; `SectionRenderedTypesTest` porównuje listy z prawdziwym renderem.
- **Własny układ `ToggleButtons` musi przebić specyficzność Filamenta**: `.fi-inline` to `flex` przez selektor
  z trzema klasami, a `.fi-btn` to `inline-grid` z przepływem kolumnowym (samo `flex-direction` nic nie robi).
- **`Toggle` przy braku klucza w danych to `false`, zanim zadziała `afterStateHydrated`** (rzutowanie pola).
  „Włączone, dopóki ktoś nie wyłączy” czytaj w klasie danych bloku, nie licz na `->default(true)`.
- **Akcja z `extraAttributes()` scala atrybuty z `escape: false`** — tekst użytkownika w `aria-label`
  musi przejść przez `e()`.
- **Stan karty:** najpierw `fill()` (domyślne bloku), potem `rawState([...raw, ...$state])`; `fill($dane)`
  pomija domyślne.
- **HTML modala akcji nie trafia do HTML testu Livewire** — asercje na `getMountedAction()`.

## Wbudowane 2FA Filamenta: czego nie robi (2027-01-02)

- Pyta o kod tylko na ekranie logowania swojego panelu. Jego middleware sprawdza „skonfigurowane", nie „podane
  w tej sesji". Uzupełnia to `RequireSecondFactor` (`password-reset-flow.md`).
- Sprawdza kod i kod odzyskiwania razem: dobry kod odzyskiwania wpisany po błędnym kodzie przepada.
  `PlatformAppAuthentication` pokazuje jedno pole naraz.
- „Odśwież kody odzyskiwania" wymaga samego hasła; u nas wyłączone.
- Licznik prób najpierw pyta, potem liczy, więc próby wysłane razem przechodzą; `SecondFactorLimiter` liczy od razu.
