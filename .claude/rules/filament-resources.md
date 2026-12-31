---
paths:
  - "app/Filament/Resources/**"
---

# Filament Resources - Save Behavior

## ServiceResource (formularz produktu) — siatka bezpieczeństwa (2026-11-21)

Każda zmiana `ServiceResource::form()`, `CreateService`, `EditService` lub ich relation managerów
musi zostawić zielone `tests/Feature/Filament/ServiceForm{Edit,Create}CharacterizationTest.php`.
Testy `*_known_gap_*` pinują ZNANE wady — świadoma poprawka zmienia dokładnie jeden z nich (i wtedy
się go zmienia, nie osłabia innych). Guard pól czyta formularz (`getFlatFields`), więc nowe pole
bez fixture'a i klasyfikacji w E7 = czerwono.

**Etap 2 (2026-11-21) — zakładki.** Formularz to jeden `Tabs` (Podstawowe · Cena i magazyn · Specyfikacja · Treść ·
SEO i konwersja), `persistTabInQueryString()`; układ przypięty w `ServiceFormTabsTest`. Zakładki „Cena i magazyn" i
„Specyfikacja" mają to samo `visible()` co ich sekcje (`isRentalType`) — ukryta zakładka jest ukryta jak ukryta sekcja:
jej pola nie są walidowane ani zapisywane (Filament je pomija, NIE zeruje), więc zapis time_slotu jest bajt w bajt ten sam
co przed zakładkami (E2/E7). Nowe pole = do istniejącej zakładki; warunek zakładki musi zostać równy warunkowi jej sekcji
(test „hides exactly what its sections hide"). Błąd walidacji w nieaktywnej zakładce przełącza ją sam Filament (zweryfikowane na 4.11.5 i 4.17.0)
(`form-validation-error` → `expand` na rodzicach pola → `x-on:expand` panelu) — nie dodawaj własnego mechanizmu.

**Etap 3 (2026-11-21) — Specyfikacja i Treść, tylko prezentacja** (`ServiceFormContentAndSpecLayoutTest`). `metadata.specs` to
`Repeater->table([TableColumn…])->compact()` (kolumny: Parametr · Wartość · Jednostka, bez `collapsible()`/`itemLabel()`; drag zostaje).
Sekcja „Zaawansowane bloki (N)" NIE jest zwinięta, a nagłówek liczy bloki z `$get('content')` — Section wylicza domyślny klucz KOMPONENTU
(ten od `wire:key` i renderu częściowego) Z NAGŁÓWKA, więc z licznikiem klucz zmieniałby się z każdym dodanym blokiem — dlatego
`->key('advanced-blocks-section', isInheritable: false)`. Ścieżka stanu zostaje `data.content` tak czy tak; `isInheritable: false`
chroni co innego: bez niego klucz sekcji wchodzi w klucze pól potomnych (`getFlatFields()` zwraca `advanced-blocks-section.content`
zamiast `content`, a guard pól i testy czytają właśnie to). Builder: `reorderableWithButtons()` obok dragu, `blockPickerColumns()`,
`partiallyRenderAfterActionsCalled(false)` (inaczej licznik w nagłówku sekcji nie odświeża się po dodaniu/usunięciu bloku).
Etykiety „typ — streszczenie" dokłada `App\Filament\Support\BuilderBlockSummary::apply()` (tylko ServiceResource; `BuilderBlocks`
bez zmian, Pages/Posts zostają przy samych nazwach typów); picker pyta o etykietę bez stanu i dostaje samą nazwę typu.

**Etap A (2026-11-21) — przenosiny pól.** Nowa zakładka „Cena i czas trwania" (tylko time_slot; `! isRentalType`, ten sam warunek na zakładce, sekcji i polach) trzyma `price`, `price_from` i wejścia czasu. `Hidden::make('duration_minutes')` MUSI zostać w „Podstawowe": dehydruje się dla KAŻDEGO typu (rental create zapisuje 60, `c3_known_gap`), a pole w ukrytej zakładce jest pomijane — przeniesienie zmieniłoby dane wypożyczeń; `$set('duration_minutes')` z zakładki czasu trafia w ten sam `data.duration_minutes`. `price` jest ukryte dla rentala (formularz go nie czyta ani nie nadpisuje; od etapu B ustawia go model — patrz niżej); `excerpt` i `features` mieszkają w „Treść" (obie zawsze widoczne = dehydracja bez zmian). Licznik „N / 500" to `Text::make('…')->js()` w `belowContent()` czytający `$wire.$get('data.excerpt')` — bez `->live()`, zero round-tripów (Filament 4.17.0 nadal nie ma wbudowanego licznika dla Textarea — zweryfikowane grepem po `packages/forms`). Przed przeniesieniem pola do warunkowej zakładki sprawdź, czy dziś dehydruje się dla obu typów (`getState()` rentala/time_slotu przed i po).

**Etap B (2026-11-21) — cena wypożyczenia i c8.** `price` rentala = `price_per_day` na KAŻDYM zapisie: hook `saving` w traicie
`SyncsRentalPriceWithDailyRate` na modelu `Service` (nie w `CreateService`/`EditService`), bo obejmuje wszystkie ścieżki zapisu
(panel, import, seedery, konsola); `price_per_day` null → `price` nietknięte (stała wartość na edycji, `0.00` na create);
time_slot nigdy; typ ocenia po ZAPISANYM `service_type` (jest niezmienny, a `saving` odpala przed `updating`, który go cofa).
Konsekwencja dla testów: stale `price` nie powstanie przez fabrykę/`create()`/`save()` — trzeba zapisu z pominięciem zdarzeń
modelu (`DB::table()`, `Service::query()->update()`, `saveQuietly()`; tych ścieżek hook nie obejmuje). Istniejące
wiersze naprawia migracja `2026_11_21_100000_backfill_rental_price_from_price_per_day` (`down()` = świadomy no-op z `Log::info`,
bo `MigrationRollbackTest` odrzuca pusty body). `price` time_slota jest `->required()` (warunek: nie-rental), więc opróżnione pole
to błąd walidacji zamiast `QueryException` (c8 przemianowane z `known_gap`). JSON-LD: `price_on_request` LUB `price` = 0 → brak całego węzła
`offers` (Google czyta `price: 0` jako „za darmo", a Offer bez `price` jest nieprawidłowy; decyzja właściciela 2026-11-22:
0 = „brak ceny", nie „za darmo", oba typy). Warunek to `(float) $service->price > 0` — `decimal:2` zwraca string `'0.00'`,
który jest truthy, więc goły `if ($service->price)` przepuszczał zero. Tracker `data-service-price`
(`$service->price ?? $service->price_per_day ?? 0`) zostaje — po synchronizacji czyta już poprawną wartość.

**Etap C (2026-11-22) — gwiazdki na kafelku.** Wiersz `metadata.specs` ma opcjonalne `highlight`: `{label, value, unit, highlight: true}`.
Wiersz NIEwyróżniony **nie ma klucza w ogóle** (nie `false`, nie `null`) — inaczej pierwszy zapis nietkniętego produktu dopisałby
`highlight: false` do każdego wiersza i żaden zapis nie byłby no-opem (`ServiceResourceSpecsUnitNoopSaveTest`). Toggle w wierszu odsyła
`false` dla każdego niewłączonego wiersza, więc klucz zdejmuje **model**, nie formularz: `NormalizesSpecsShape` (hook `saving`,
`normalizeSpecHighlights()`) — wszystko, co `filter_var(FILTER_VALIDATE_BOOLEAN)` czyta jako prawdę (`true`/`1`/`"1"`/`"true"`/`"on"`/`"yes"`) → prawdziwe `true`, wszystko inne → klucz znika. Warstwa modelu, bo obejmuje też
import (`ImportCatalog` i tak pomija klucz), seedery i konsolę; formularz nie ma jak usunąć klucza z jednego pola wiersza. Czytnik
(`ProductCardData`) może więc ufać „klucz = gwiazdka" (`=== true`). Limit: `Service::TILE_POINTS_LIMIT` (4) — jedna liczba dla
kafelka, `features`, kapu gwiazdek i walidatora importu; egzekwuje go WYŁĄCZNIE `->rules([fn (): Closure => …])` na repeaterze
(zdisablowane toggle'e to UI, `live()` + `->disabled()` liczące wiersze z `$get('../')` = stan samego repeatera; `isAbsolute: true` to pełna ścieżka Livewire `data.metadata.specs`, nie `metadata.specs`). Licznik „Na kafelku: N z 4”
to `Text::make(js)->js()` w `Section::afterHeader()` czytający `$wire.$get('data.metadata.specs')` — zero round-tripów, jak „N / 500”.
Gwiazdka to `Toggle` z `onIcon(Heroicon::Star)`/`offIcon(OutlinedStar)` (Filament nie ma pojedynczej kontrolki-gwiazdki); `TableColumn` nie ma
tooltipa, więc objaśnienie siedzi na `hintIcon(..., tooltip:)` repeatera. `features` (ta sama kolumna) mieszka teraz w DWÓCH miejscach
zależnie od typu: rental → „Specyfikacja” / „Dodatkowe punkty na kafelku”, time_slot → „Treść” / „Co zawiera usługa”; dwie sekcje z jednym
`featuresRepeater()`, wzajemnie wykluczające się `visible()` (dokładnie jedna dehydratuje). **Pułapka dwóch komponentów z jednym
`statePath`:** hydratują się OBA (także ukryty), a hook Repeatera opakowuje każdy zapisany string w wiersz — drugi opakowałby wiersze pierwszego
(`[['feature' => ['feature' => 'x']]]`) i nietknięty zapis wpisałby do bazy wiersze zamiast stringów. Dlatego `featuresRepeater()` nadpisuje
`afterStateHydrated`: stan niepusty, którego KAŻDA wartość jest tablicą (wiersze), to stan już zahydratowany, więc pomija `hydrateItems()` (NIE „nie-lista”: zapisany słownik z dziurami `{"0":"a","2":"b"}` też nie jest listą, a jest jeszcze nieopakowany). Test, który tylko ustawia
`features` przez `fillForm()`, tego NIE wykryje — trzeba zapisu bez zmian i porównania z bazą (`test_features_round_trip_unchanged_for_both_types`). Kafelek (`x-product-card`) bierze
gwiazdki i punkty z `ProductCardData` (`tests/Unit/Support/Storefront/ProductCardDataTest.php`); strona produktu (tabela specyfikacji) ignoruje gwiazdki. Importer tylko tworzy (nigdy nie aktualizuje istniejącego
produktu — `catalog-json-importer.md`), więc ponowny import nie zetrze gwiazdek ustawionych w panelu.

**Etap 1 (2026-11-21) naprawił trzy luki** (testy przemianowane z `known_gap`): **e1 — `metadata`**,
**c6 — slug** i **etykiety typu**.
- `metadata`: `EditService::mutateFormDataBeforeSave()` scala klucze formularza NA zapisane
  (`array_replace` na najwyższym poziomie, nie rekurencyjnie — `specs` to lista, rekurencja
  wskrzeszałaby usunięte wiersze). Klucze formularza wygrywają, więc `specs => []` nadal czyści.
  Stan czytany z DB (`$record->fresh()`), nie ze starej kopii formularza; kopia z pamięci tylko gdy
  wiersza już nie ma — NULL w DB jest realną wartością i nie wskrzesza starych kluczy. Brak `metadata` w `$data`
  (time_slot) → bez zmian, NULL zostaje NULL. Dotyczy tylko edycji; NULL→`{"specs": []}` (e11/c3) bez zmian.
- Slug: `name->afterStateUpdated()` przepisuje slug tylko gdy `$record === null` (create); na edycji
  slug zmienia się wyłącznie ręcznie (helper text rozróżnia oba tryby).
- Etykiety: `ServiceType implements Filament\Support\Contracts\HasLabel` (`getLabel()` → `label()`),
  więc `->options(ServiceType::class)` w formularzu i filtrze tabeli pokazuje polskie nazwy.

**Etap 5a (2026-11-24) — silnik zapisu per zakładka** (`App\Filament\Traits\SavesFormPerTab`, użyty w `EditService`; testy
`ServiceFormPerTabSave{Ownership,AccessAndFeedback,DataIntegrity}Test`, fixtury w `ServiceFormPerTabSaveTestCase`; bez UI — pasek to 5b). `saveTab('<klucz>')` woła `EditRecord::saveFormComponentOnly($tab)`: walidowane i
zapisywane są TYLKO pola tej zakładki, reszta wierszy/kluczy JSON zostaje bajt w bajt (dla wierszy już znormalizowanych — patrz „Hooki
`saving`" niżej), a niezapisane edycje innych zakładek zostają w `$this->data` (nie w bazie). Pełne `save()` bez zmian poza przypięciem
`service_type` (testy charakterystyczne bez zmian).
- **Klucz zakładki** = ten z `?tab=`: względny `cena-i-magazyn::data::tab` (klucze `getTabSaveMap()`; UI 5b ma słać ten), też pełny
  `form.cena-i-magazyn::data::tab` i sam slug `cena-i-magazyn`. Nieznany lub aktualnie UKRYTY klucz = `abort(403)` przed zapisem. Zakładki
  bierze `getFormTabs()`, które NIE schodzi w pola: Builder ma własne `Tab`y w blokach (`tresc::data.content.<uuid>.data::tab`), a
  `getFlatComponents()` je wylicza — slug `tresc` pasowałby do bloku, a pełny klucz z uuid (znany klientowi) do zakładki bloku.
- **Dostęp z przeglądarki**: `saveTab()` ma `#[Exposed]`, `saveFormComponentOnly()` zostaje `#[Unexposed]` (403), `getTabSaveMap()` też.
  W teście Livewire po przerwanym żądaniu (403) komponent nie ma już ważnego snapshotu — KOLEJNE `call()` na nim da 404, nie 403; jeden
  komponent na jedno wywołanie.
- **Pułapki `saveFormComponentOnly()`**: kolejność hooków `afterValidate` → `mutateFormDataBeforeSave` → `beforeSave` (inna niż w `save()`);
  brak `RecordUpdated/RecordSaved` i brak powiadomienia (trait wysyła własne „Zapisano: {zakładka}” i zdarzenie przeglądarki
  `service-form-tab-saved` z `{tab, savedAt}`); `Halt` to CICHE wyjście — sukces wykrywa flaga z hooka `afterSave` (`afterSaveSavesFormPerTab`,
  nazwa = `after`+hook+nazwa traita, woła ją `callHook`); relacje (`saveRelationships`) zapisują się PRZED odwodnieniem stanu; wyjątek
  nie odtwarza kontenera zakładki (trait robi to w `finally`); `rememberData()` hashuje CAŁY `$this->data`, więc `savedDataHash`
  nie mówi nic o tym, która zakładka jest zapisana — **etap 6 (kropki, ostrzeżenie przy wyjściu) NIE może się na nim opierać**;
  udana walidacja robi `resetErrorBag()` dla całej strony, więc czerwone pole innej, niezapisanej zakładki gaśnie (wartość nadal zła i
  niezapisana: brak znacznika błędu ≠ poprawne; przypięte testem `test_known_behaviour_...`).
- **Własność ścieżek** (`tabPathOwnershipOverrides()`): ścieżka zapisywana przez INNĄ zakładkę niż ta, w której leży jej pole. Naprawa 1
  (`duration_minutes`): Hidden mieszka w „Podstawowe” (musi dehydrować dla każdego typu), a wejścia godz./min w „Cena i czas trwania” są
  `dehydrated(false)`. Override `['duration_minutes' => 'cena-i-czas-trwania']`: zapis tej zakładki wstrzykuje wartość ze stanu
  formularza, zapis każdej innej ją wycina (rental: duration nie zapisuje żadna zakładka — nie jest edytowalna). Pełne `save()` bez
  override'u. Zmiana etykiety zakładki zmienia jej slug i cicho wyłącza override — pilnuje tego
  `test_the_duration_is_saved_with_cena_i_czas_trwania_and_not_with_podstawowe`. `getTabSaveMap()` uwzględnia override'y (nie wylicza wierszy
  repeatera/buildera, tylko ścieżkę pola).
- **Naprawa 2 (stan magazynowy)**: `EditService::afterSave()` routuje `quantity_total` do wiersza stanu (reaktywuje go, tworzy brakujący)
  przy KAŻDYM zapisie; zapis pojedynczej zakładki robi to tylko gdy zakładka wysłała `quantity_total` (`tabSaveSentKey()` czyta finalne `$data`
  z `handleRecordUpdate`, po override'ach i scaleniu metadanych). Bez tego zapis „Treść” zmieniałby `is_active` nieaktywnego wiersza stanu.
- **Naprawa 3 (wyjątek po zapisie)**: po `Throwable` innym niż `ValidationException` trait przeładowuje rekord z bazy (`refresh()`,
  fallback: surowe oryginały + `unsetRelations()`). Zasada: po KAŻDEJ awarii prawdą jest baza, niezależnie od tego, czy `UPDATE` już
  poszedł. Livewire i tak pobiera model od nowa w każdym żądaniu (`ModelSynth::hydrate`), więc rozjazd pamięci z bazą istnieje tylko
  WEWNĄTRZ jednego żądania (dwa zapisy z rzędu na tym samym obiekcie strony) — dlatego testy wołają `$component->instance()->saveTab()` dwa
  razy, a nie dwa `call()`. Dwa testy: wyjątek PRZED `UPDATE` (`updating`: pamięć brudna) i PO `UPDATE` (`saved`: wiersz już zapisany,
  `original` jeszcze niezsynchronizowany) — drugi wymaga pamięci równej bazie, czego sam reset do surowych oryginałów nie da.
- **Transakcje (2026-11-25, ADR-016):** `EditService`/`CreateService` mają `$hasDatabaseTransactions = true` — awaria PO `UPDATE` (hook
  `afterSave`, routing stanu, `saved` modelu) cofa cały zapis, pełny i zakładki. Panel NADAL bez flagi — patrz `filament.md` „Transakcje zapisu”.
- **Hooki `saving` modelu działają na CAŁYM modelu** (`NormalizesEmptyJsonToNull`, `SyncsRentalPriceWithDailyRate`, `NormalizesSpecsShape`),
  tak samo przy zapisie zakładki i pełnym: „bajt w bajt" dotyczy wierszy już znormalizowanych. Wiersz historyczny (`features='[]'`,
  `body='<p></p>'`, rental z `price != price_per_day`) zostanie znormalizowany przez KAŻDY zapis, także cudzej zakładki
  (`test_a_tab_save_normalises_a_legacy_row_exactly_like_a_full_save`).
- **Spoof `data.service_type`**: widoczność zakładek czyta zapisywalny przez klienta `data.service_type`. `EditService` przypina go do
  `$this->record->service_type` na początku `saveTab()` (hook `beforeSavingTab()`) i `save()`; bez tego rental z `time_slot` w stanie
  zapisywał pola zakładki czasu. Create bez zmian.
- **Napis „Zapisano: …"** jest po polsku na sztywno (jak `StaysOnPageAfterSave`) — nie przechodzi przez `lang/`.
- Trait zakłada, że strona NIE nadpisuje `handleRecordUpdate()` (trait go opakowuje: override'y, zapis kluczy). Nieistniejący slug
  właściciela w `tabPathOwnershipOverrides()` rzuca `LogicException` (przy `saveTab()` i `getTabSaveMap()`).
- Bezpieczne (przypięte testami): `metadata` (scalenie z bazą działa dla samego `metadata.specs`; zakładka bez `metadata` go nie rusza, nawet NULL),
  `features` (dwie kopie, dokładnie jedna dehydruje), slug/`service_type`, upload (plik zapisuje dopiero zakładka „Podstawowe”), Builder
  (zapis przez zakładkę = zapis pełny), kategoria (zmiana i czyszczenie; cudzy tenant = błąd walidacji pola, nic nie zapisane, następna
  zakładka nie dopisuje kategorii), cena rentala (`price` = zapisane `price_per_day`; edycja stawki w formularzu przesuwa `price` dopiero
  przy zapisie „Cena i magazyn”).
- `services.name` ma w bazie `UNIQUE(organization_id, name)` bez żadnej reguły w formularzu — bliźniacze fixtury testowe muszą mieć różne nazwy.
- Nowy zasób z zakładkami: `use SavesFormPerTab` + (opcjonalnie) `tabPathOwnershipOverrides()` / `tabSavedEventName()`; zakładki MUSZĄ mieć
  unikalne etykiety (slug etykiety jest ich krótkim kluczem).

Co ta siatka pokazała o zapisie w Filament 4 (dotyczy KAŻDEGO formularza):
- `getState()` zwraca tylko ścieżki powiązane z polami → kolumna JSON z polem na `metadata.specs`
  traci pozostałe klucze `metadata` przy każdym zapisie (naprawione na `ServiceResource` — patrz wyżej;
  każdy inny formularz z polem na podścieżkę JSON potrzebuje własnego scalenia).
- FileUpload z hydratowaną ścieżką, której nie ma na dysku: `featured_image` → NULL, galeria gubi
  element po cichu, pojedynczy blok `image` blokuje zapis całej strony.
- Zapisana wartość spoza opcji Selecta (`in`) blokuje zapis CAŁEGO rekordu.
- Formularz otwarty dawno nadpisuje wartości zmienione w międzyczasie (stan magazynu z relation
  managera, liczniki) — zapis wysyła wszystko, co ma w `$data`.

## ZASADA: Pozostań na stronie po zapisie (Content Resources)

Resources z kategorii Content Management (Pages, Posts, Promotions, Portfolio) powinny używać traitów:

### EditRecord - StaysOnPageAfterSave

```php
use App\Filament\Traits\StaysOnPageAfterSave;

class EditPage extends EditRecord
{
    use StaysOnPageAfterSave;

    // Trait zapewnia:
    // - getRedirectUrl() -> null (pozostań na stronie)
    // - getSavedNotification() -> "Zapisano pomyślnie"
    // - getFormActions() -> "Zapisz" + "Zapisz i zamknij"
}
```

### CreateRecord - CreatesAndRedirectsToEdit

```php
use App\Filament\Traits\CreatesAndRedirectsToEdit;

class CreatePage extends CreateRecord
{
    use CreatesAndRedirectsToEdit;

    // Trait zapewnia:
    // - getRedirectUrl() -> edit page nowego rekordu
    // - getCreatedNotification() -> "Utworzono pomyślnie"
}
```

## NIE UŻYWAJ getRedirectUrl() do listy

```php
// ❌ ŹLE: Przekierowanie do listy (frustrujące UX)
protected function getRedirectUrl(): string
{
    return $this->getResource()::getUrl('index');
}

// ✅ DOBRZE: Użyj trait
use StaysOnPageAfterSave;  // dla EditRecord
use CreatesAndRedirectsToEdit;  // dla CreateRecord
```

## Resources z traitami (Content Management)

| Resource | EditRecord | CreateRecord |
|----------|------------|--------------|
| Pages | StaysOnPageAfterSave | CreatesAndRedirectsToEdit |
| Posts | StaysOnPageAfterSave | CreatesAndRedirectsToEdit |
| Promotions | StaysOnPageAfterSave | CreatesAndRedirectsToEdit |
| PortfolioItems | StaysOnPageAfterSave | CreatesAndRedirectsToEdit |

## Traity - lokalizacja

- `app/Filament/Traits/StaysOnPageAfterSave.php` - dla EditRecord
- `app/Filament/Traits/CreatesAndRedirectsToEdit.php` - dla CreateRecord

## Kiedy NIE używać traitów

Traity są przeznaczone dla Content Management. Inne Resources (np. Customer, Employee, Appointment) mogą mieć inne wymagania biznesowe i mogą potrzebować własnej logiki przekierowań.

## Zachowanie przycisków

### EditRecord z StaysOnPageAfterSave:
- **Zapisz** - zapisuje i pozostaje na stronie
- **Zapisz i zamknij** - zapisuje i wraca do listy
- **Anuluj** - wraca do listy bez zapisu

### CreateRecord z CreatesAndRedirectsToEdit:
- **Utwórz** - tworzy i przekierowuje do edycji nowego rekordu

---

## Module Visibility Gating (Phase 6)

**BaseResource auto-gatuje widoczność Resources na podstawie modułów organizacji.**

### Pattern: `$module` property

```php
// Resource z modułem — widoczny tylko gdy moduł aktywny
protected static ?string $module = 'services';

// Core resource — zawsze widoczny
protected static ?string $module = null;
```

### `shouldRegisterNavigation()` w BaseResource

```php
public static function shouldRegisterNavigation(): bool
{
    if (static::$module === null) return true;        // core = always
    $tenant = TenantFeature::currentTenant();
    if ($tenant === null) return true;                // platform/CLI = show all
    return $tenant->hasModule(static::$module);       // tenant = check module
}
```

### NIGDY nie override'uj `shouldRegisterNavigation()` na Resource

```php
// ❌ ŹLE — stary pattern (Phase 2-5), USUNIĘTY w Phase 6
public static function shouldRegisterNavigation(): bool
{
    return TenantFeature::active('vehicles');
}

// ✅ DOBRZE — Phase 6: użyj $module property
protected static ?string $module = 'vehicles';
```

### Incident 2026-07-01: `$shouldRegisterNavigation = false` ignorowane przez BaseResource

**Problem:** `BaseResource::shouldRegisterNavigation()` całkowicie nadpisywał metodę z Filament core (`HasNavigation` trait, która zwraca `static::$shouldRegisterNavigation`) bez w ogóle sprawdzania tej właściwości. Skutek: `StaffDateExceptionResource` (`$shouldRegisterNavigation = false` — celowo dostępny WYŁĄCZNIE przez header actions w `StaffScheduleResource`, nie przez sidebar) i tak pojawiał się w nawigacji grupy "Personel".

**Przyczyna:** Moduł-gating override (Phase 6) zastąpił metodę bazową zamiast ją rozszerzyć — zgubił krótkie spięcie na `static::$shouldRegisterNavigation`.

**Rozwiązanie:** `shouldRegisterNavigation()` w `BaseResource` najpierw sprawdza `! static::$shouldRegisterNavigation → return false`, dopiero potem stosuje `$module` gating. `shouldRegisterNavigation()` wpływa TYLKO na widoczność w sidebarze — trasy (`route:list`) rejestrują się niezależnie.

**Zapobieganie:** Gdy nadpisujesz metodę z Filament core (`shouldRegisterNavigation`, `shouldRegisterNavigationItem` itp.) w bazowej klasie — ZAWSZE zachowaj oryginalny short-circuit z core PRZED dodaniem własnej logiki, nie zastępuj go całkowicie.

### Moduły vs Features (WAŻNE ROZRÓŻNIENIE)

| System | Gating | Użycie |
|--------|--------|--------|
| `$module` | Widoczność CAŁEGO Resource w nawigacji | `protected static ?string $module = 'staff';` |
| `TenantFeature::active()` | Widoczność POLA w formularzu | `->visible(fn () => TenantFeature::active('vehicles'))` |

Moduły nie zastępują feature flags — oba systemy współistnieją.

---

## Warunkowa Walidacja: Create vs Edit (Bug z 2026-02-16)

**Filament waliduje WSZYSTKIE pola formularza przy zapisie, nie tylko zmienione!**

Jeśli DatePicker ma `->minDate(now())`, to edycja rekordu z przeszłą datą ZAWSZE fail — nawet gdy zmienisz tylko status.

```php
// ❌ BŁĄD: blokuje edycję starych rekordów
Forms\Components\DatePicker::make('appointment_date')
    ->minDate(now())  // 2026-02-16

// Appointment #6: appointment_date = 2026-01-30
// Zmiana status → "completed" → WALIDACJA ODRZUCA!
// "The data wizyty field must be a date after or equal to 2026-02-16"

// ✅ POPRAWNIE: walidacja warunkowa
Forms\Components\DatePicker::make('appointment_date')
    ->minDate(fn (?Model $record): ?string => $record ? null : now()->toDateString())
```

**Pattern ogólny:**
```php
->rule(fn (?Model $record) => $record ? null : 'required_validation')
->minDate(fn (?Model $record) => $record ? null : now())
->maxDate(fn (?Model $record) => $record ? null : now()->addYear())
```

`$record === null` → create mode, `$record !== null` → edit mode.

### Wariant: pole wirtualne + `->default()` (ClickUp 123k99ct40d, 2026-08-30)

Ten sam bug, inny mechanizm — `->default()` też działa TYLKO na create, ale tu ofiarą jest pole
**bez kolumny w tabeli** (checkbox `send_setup_email` na `UserResource`, sterujący czy wysłać link
zamiast zapisać hasło ręcznie). Na edycji formularz hydratuje się z rekordu, kolumny nie ma →
stan pola to `null`, więc `->required(fn ($get) => ! $get('send_setup_email'))` na sąsiednich
polach hasła zawsze wychodzi `true` — **każdy** zapis istniejącego użytkownika bez żadnej zmiany
wymagał wypełnienia dwóch pól, które i tak były `->disabled()`.

Naprawa nie polegała na warunkowaniu `required()` po `$record` (jak wyżej) — cała sekcja nie ma
sensu na edycji, więc `->visibleOn('create')` na `Section::make('Hasło')`. Filament pomija
walidację niewidocznych komponentów całkowicie (ten sam mechanizm, na którym opiera się wzorzec
wyżej), więc `required()`/`disabled()` na dzieciach przestają być w ogóle ewaluowane na edycji —
nie trzeba było ich dotykać. Realna droga pomocy adminowi ("zresetuj hasło temu, kto je ma, ale
zapomniał") przeniesiona do istniejącej akcji wierszowej `resend_password_setup`, rozszerzonej
z `->visible(fn ($record) => $record->password === null)` na wszystkich — patrz
`User::initiatePasswordSetup()` w `models.md`: generuje tylko token, nigdy nie zeruje/nadpisuje
`password`, więc bieżące hasło działa aż do faktycznego dokończenia setupu przez link.

**Zasada:** pole bez kolumny w tabeli, którego `->default()` steruje walidacją sąsiednich pól,
jest tą samą pułapką co `DatePicker::minDate(now())` — ale checklistę „$record ? null : ..." nie
da się tu zastosować sensownie (nie ma co warunkować per rekord — pole nie istnieje na edycji
koncepcyjnie). Warunkuj widoczność całej sekcji, nie required() jej pól.

---

## ZASADA: Admin → Frontend Impact Check (CRITICAL)

**Każda zmiana w Filament Resource MUSI być zweryfikowana na frontendzie!**

### Reguła

Gdy zmieniasz formularz w panelu admina (nowe pola, zmiana formatu danych, Repeater, KeyValue):

1. **ZNAJDŹ WSZYSTKIE widoki** które renderują te dane na frontendzie
2. **SPRAWDŹ edge cases**: puste wartości, null, zmiana formatu (object→array)
3. **PRZETESTUJ** stronę publiczną z danymi które admin może wpisać

### Incident 2026-03-22: htmlspecialchars() crash na stronie produktowej

**Problem:** Zmiana specs z KeyValue `{key: value}` na Repeater `[{label, value, unit}]` spowodowała crash `htmlspecialchars(): Argument #1 must be string, array given` gdy admin dodał puste wpisy repeatera (label=null, value=null).

**Przyczyna:** Frontend (`show.blade.php`) nie filtrował pustych wpisów ani nie castował null na string. Admin dodał puste wiersze repeatera → frontend crash.

**Zapobieganie:**
- **ZAWSZE** filtruj puste wpisy z Repeater/KeyValue przed renderowaniem
- **ZAWSZE** castuj do `(string)` wartości z JSON które mogą być null
- **ZAWSZE** sprawdź `empty()` przed wyświetleniem sekcji
- Przy zmianie formatu danych → BACKWARD COMPATIBLE rendering (obsługa starego i nowego formatu)

### Checklist przy zmianach admin form:

```
[ ] Zidentyfikowano WSZYSTKIE Blade views renderujące zmienione dane
[ ] Przetestowano z pustymi/null danymi
[ ] Przetestowano z danymi w starym formacie (backward compat)
[ ] Przetestowano stronę publiczną po zapisie z admin panelu
```

---

## Role Escalation Guard (feature/user-role-escalation-guard, 2026-08-07)

**`->options()` na relationship Select is UI-only — for `multiple()` fields it's the only thing
enforcing the list, because the field itself is `dehydrated(false)` and never reaches
`mutateFormDataBeforeSave()`.** Real enforcement must be a `->rule()` on the field, since that's
the only hook that sees the submitted value regardless of client input. Pattern + full "why"
(including the `canViewAny()`-gates-every-page Livewire testing gotcha) documented in
`app/docs/security/patterns/role-escalation-guard.md`. Reusable guard: `App\Support\RoleAssignmentGuard`
+ `App\Rules\AssignableRole` (UserResource) / `App\Rules\ProtectedRoleName` (RoleResource).

---

## Select pojedynczy broni się sam — i tą samą linijką potrafi zablokować edycję (2026-09-08)

Dokładna **odwrotność** sekcji wyżej, więc nie przenoś stamtąd wniosku na oślep.

`Select::relationship()` **bez `multiple()`** re-rozwiązuje przesłaną wartość przez to samo,
przeskopowane zapytanie, którym renderuje listę (`getInValidationRuleValues()` →
`getSelectedRecordUsing()`). Brak dopasowania → `Rule::in([])` → odrzucone **każde** id.
Global scope tenanta działa w tym zapytaniu, więc **cudzy rekord jest odrzucany serwerowo
bez własnej reguły `exists`**. Mechanizm jest bezwarunkowy: nie zależy od `searchable()`,
`preload()` ani `disabled()`. Wymaga tylko, żeby pole było dehydrated i żeby nikt nie nadpisał
`getOptionLabelUsing()`.

**Pułapka:** `modifyQueryUsing` filtruje też re-rozwiązanie **bieżącej** wartości. Filtr typu
`where('is_active', true)` sprawia, że rekord przypisany do pozycji, która później została
dezaktywowana, przestaje być rozwiązywalny — i wtedy **nie da się zapisać żadnego pola
formularza**, nie tylko tego Selecta (Filament waliduje cały formularz). Objaw: błąd na polu,
którego użytkownik w ogóle nie ruszał.

```php
// ✅ aktualna wartość zawsze rozwiązywalna, lista nadal tylko aktywne
modifyQueryUsing: fn (Builder $q, ?Model $record) => $q->where(
    fn (Builder $inner) => $inner->where('is_active', true)
        ->when($record, fn (Builder $w) => $w->orWhere('id', $record->location_id))
),
```
Domknięcie wokół `orWhere` jest **load-bearing** — bez niego `orWhere` wychodzi poza pozostałe
warunki. Precedens: `UnitsRelationManager` (Faza 3 lokalizacji), test
`test_editing_a_unit_on_a_deactivated_location_still_succeeds` (sfalsyfikowany: na wersji
jednolinijkowej pada na `location_id`, choć payload niesie sam `status`).

Ta sama mechanika działa dla zwykłego `->options()`: wartość spoza listy jest odrzucana
serwerowo. Ukrycie opcji w Selekcie pojedynczym **jest** więc walidacją — ale udowodnij to
testem, zamiast wnioskować z lektury frameworka.

---

## Autoryzacja: `can*()` NIE jest punktem egzekwowania (incydent 2026-08-07)

**`app/Policies/` w tym projekcie NIE ISTNIEJE. Zero polityk.** Filament bez polityki i bez strict
mode zwraca `Response::allow()` — czyli **domyślnie zezwala**. Autoryzacja to 33 ręcznie skopiowane
`hasRole()` w poszczególnych zasobach, bez jednego punktu.

### Które metody Filament faktycznie pyta

| Piszesz | Filament pyta | Skutek |
|---|---|---|
| `canViewAny()` | `canViewAny()` | działa — gatuje też **mount każdej strony** zasobu, nie tylko listę |
| `canDelete()` | **`getDeleteAuthorizationResponse()`** | `canDelete()` **nie jest wołane** przez `DeleteAction` |
| `canDeleteAny()` | **`getDeleteAnyAuthorizationResponse()`** | to samo dla `DeleteBulkAction` |

**Incydent:** agent napisał `canDelete()` zwracające `false` dla admina tenanta i uznał sprawę za
zamkniętą. Recenzent **faktycznie usunął współadmina** przez `callAction('delete')`. Guard czytał
się poprawnie i nie robił nic.

### Jak to zrobić poprawnie

```php
// ❌ ZA MAŁO — czyta się jak zabezpieczenie, nie egzekwuje niczego
public static function canDelete($record): bool { return $user->hasRole('super-admin'); }

// ✅ Egzekwowanie + ukrycie przycisku
public static function getDeleteAuthorizationResponse(Model $record): Response
{
    return static::canDelete($record) ? Response::allow() : Response::deny();
}
Actions\DeleteAction::make()->visible(fn ($record) => static::canDelete($record))
```

Samo `->visible()` nie wystarcza — akcję da się wywołać bez wyrenderowania.

### Masowe akcje NIE sprawdzają rekordów pojedynczo (incydent 2026-08-08)

`DeleteBulkAction` pyta `canDeleteAny()` **raz** i kasuje całe zaznaczenie.
`CanBeAuthorized::shouldAuthorizeIndividualRecords()` zwraca `false`, dopóki nie dopniesz
`->authorizeIndividualRecords()`, a `getIndividuallyAuthorizedSelectedRecords()` oddaje wtedy
zaznaczenie **nieprzefiltrowane**.

```php
// ❌ reguła per-rekord z canDelete() nigdy nie zostanie sprawdzona
Actions\DeleteBulkAction::make()

// ✅ dopiero to woła getDeleteAuthorizationResponse() dla każdego rekordu
Actions\DeleteBulkAction::make()->authorizeIndividualRecords()
```

**Zasada: jeśli `canDelete($record)` jest ostrzejsze niż `canDeleteAny()`, akcja masowa MUSI mieć
`->authorizeIndividualRecords()`.** Inaczej masz zabezpieczenie na akcji wiersza i otwartą furtkę
obok.

Incydent: agent napisał w docblocku i dokumentacji, że Filament „zawsze" sprawdza rekordy
pojedynczo. Nieprawda. Pracownik mógł masowo usunąć **własny zatwierdzony urlop**, którego akcja
wiersza słusznie broniła. Wyszło dopiero, gdy recenzent faktycznie skasował rekord.

**Test akcji masowej to osobny test.** `callTableAction()` nie pokrywa `callTableBulkAction()` —
to dwie różne ścieżki autoryzacji.

### Zasada

**Otwierasz `canViewAny()` dla szerszej roli → przejrzyj WSZYSTKIE akcje tego zasobu.** To, co było
nieszkodliwe przy zamkniętym zasobie, staje się osiągalne w tej samej minucie. Dotyczy też
`getNavigationBadge()` — `getModel()::count()` policzy wszystkich tenantów (patrz `models.md`).

**Test musi być zweryfikowany mutacją.** Odwróć guard, sprawdź że test pada. Test na autoryzację,
który przechodzi z konstrukcji, jest gorszy niż jego brak — daje fałszywą pewność.

### Naprawione: `BaseResource` teraz egzekwuje `can*()` (2026-08-08)

Incydent wyżej opisuje dziurę per-zasób. **Zamknięta w jednym miejscu** —
`App\Filament\Resources\BaseResource` nadpisuje wszystkie `get*AuthorizationResponse()` tak, by
wołały odpowiadające `can*()` (`getDeleteAuthorizationResponse()` → `canDelete()`, itd.), zamiast
schodzić do Gate/policy. **`canDelete()` w zasobie znowu robi to, na co wygląda.** Pełny writeup
(uzasadnienie domyślnej postawy, rekurencja, decyzje per-zasób): `app/docs/security/patterns/resource-authorization.md`.

**Domyślna postawa BaseResource:** `canViewAny()` = deny-by-default (żaden z 34 zasobów tego nie
potrzebował — wszystkie już nadpisywały; `ServiceAreaResource` był jedynym wyjątkiem, dostał własne
nadpisanie). Mutujące `can*()` (create/edit/delete/deleteAny/...) = `hasAnyRole(['admin', 'super-admin'])`
— to samo, czego już używa niemal każde istniejące `canViewAny()`.

**Rekurencja:** domyślne `can*()` w `BaseResource` NIGDY nie wołają `get*AuthorizationResponse()` —
to gwarantowana pętla (domyślne `getDeleteAuthorizationResponse()` woła `canDelete()`, więc
`canDelete()` nie może wołać z powrotem).

**Zasób z tylko `canViewAny()` nadpisanym** (większość z 34) dziedziczy domyślne mutujące `can*()` z
`BaseResource` — jeśli Twój `canViewAny()` używa innego zestawu ról niż `admin`/`super-admin` (np.
dopuszcza `staff`, jak `AppointmentResource`), **musisz jawnie nadpisać też `canCreate()`/`canEdit()`/
`canDelete()`/`canDeleteAny()`/`canView()`** — inaczej domyślna, węższa postawa cicho zabierze
uprawnienia roli, która ich realnie używa. `StaffVacationPeriodResource` (już miał pełny per-rekordowy
`can*()`) potrzebował tylko brakującego `canDeleteAny()` — indywidualny rekord i tak jest sprawdzany
przez Filamentowy `DeleteBulkAction` resolver niezależnie od tego, co zwraca `canDeleteAny()`.

**RelationManager to ta sama klasa dziury, osobna hierarchia klas** (`Filament\Resources\RelationManagers\RelationManager`,
nie dziedziczy po `BaseResource`) — metody instancyjne, nie statyczne. `OrderItemsRelationManager`
naprawiony lokalnie (jedyny przypadek w repo z realną logiką `can*()`; nie ma jeszcze wspólnej bazy).

**Panel `platform` — celowo NIE objęty.** `canAccessPanel()` (`app/Models/User.php`) gatuje CAŁY panel
`/platform` do `super-admin` na wejściu, przed dotarciem do jakiegokolwiek zasobu — to jedyna rola,
jaka tam w ogóle występuje. Per-akcja `can*()` na `Platform\RoleResource` autoryzowałoby super-admina
przeciwko super-adminowi, więc nie dodaje żadnej realnej granicy. Rewizja: jeśli kiedyś powstanie
druga rola z dostępem do `/platform` (np. read-only auditor), ta decyzja przestaje być aktualna.

**Strict mode (`$panel->strictAuthorization()`) — nadal NIE do włączenia.** `Platform\RoleResource` nie
ma żadnego `can*()` i dziedziczy wprost po `Filament\Resources\Resource` — bez polityki w
`app/Policies/` (nadal nie istnieje) strict rzuciłby `LogicException` na każdej akcji tego zasobu przy
pierwszym mouncie. Warunek do rewizji: dopiero po tym, jak platform dostanie tę samą warstwę co

---

## `->unique(ignoreRecord: true)` bez `organization_id` — walidacja ostrzejsza niż schemat (2026-08-27)

**`Rule::unique()` (to, co `->unique()` buduje pod spodem) czyta surowe zapytanie DB, NIE respektuje
globalnego scope'a `BelongsToOrganization`.** Jeśli tabela ma `UNIQUE(organization_id, slug)`, a pole
formularza ma gołe `->unique(ignoreRecord: true)`, walidacja Filamenta jest de facto GLOBALNA — dwóch
tenantów nie może mieć tego samego sluga, mimo że baza by na to pozwoliła. Incydent: backfill dał
każdemu tenantowi ten sam slug `siedziba-glowna` dla głównej lokalizacji — żaden z nich (poza
pierwszym) nie mógł potem zapisać ŻADNEJ edycji tego rekordu, bo walidacja odrzucała slug, którego
nawet nie zmieniali. Fix (wzorzec do powielania): `App\Filament\Resources\Locations\Schemas\
LocationForm.php`:

```php
->unique(
    ignoreRecord: true,
    modifyRuleUsing: fn (Illuminate\Validation\Rules\Unique $rule) => $rule->where(
        'organization_id',
        TenantFeature::currentTenant()?->id ?? -1, // brak tenanta → reguła nigdy nie trafia, nie wywala wyjątku, DB constraint zostaje backstopem
    ),
)
```

**Ten sam wzorzec (composite `unique(organization_id, X)` w migracji + gołe `->unique(ignoreRecord:
true)` w Resource) potwierdzony i NAPRAWIONY 2026-08-28** (branch `fix/tenant-scoped-slug-validation`,
zadanie ClickUp `86cbb2ft5`) w: `ServiceResource`, `Categories\CategoryResource`,
`Pages\PageResource`, `Posts\PostResource`, `PortfolioItems\PortfolioItemResource`,
`Promotions\PromotionResource`, `RentalCategoryResource` — 13 kolizji slugów w `services` i 7 w
`rental_categories` na dev-bazie w dniu naprawy, obie systematyczne (seeder daje każdej wypożyczalni
ten sam katalog), nie przypadkowe. Wspólny helper zamiast siedmiu kopii closure:
`App\Filament\Support\TenantScopedUniqueRule::forCurrentTenant()` — identyczny `where('organization_id',
TenantFeature::currentTenant()?->id ?? -1)` co `LocationForm.php` (`LocationForm.php` samo NIE zostało
zrefaktoryzowane na ten helper — poza zakresem zadania, wielooddziałowość celowo nietknięta):

```php
->unique(
    ignoreRecord: true,
    modifyRuleUsing: TenantScopedUniqueRule::forCurrentTenant(),
)
```

Każdy dostał test `tests/Feature/Filament/{Resource}SlugUniqueScopeTest.php` (czerwony przed poprawką,
zweryfikowany przez `git stash` na siedmiu plikach Resource — potwierdzone 2 z 3 scenariuszy na test
padają bez fixa: edycja bez zmiany sluga i tworzenie sluga zajętego tylko przez innego tenanta;
scenariusz "duplikat w obrębie tego samego tenanta nadal odrzucony" zostaje zielony w obu wariantach,
bo to nie jest to, co fix zmienia). `CategoryResource` nie ma dedykowanych stron Create/Edit (jedna
`ManageCategories`, akcje w modalu) — test steruje przez `callTableAction`/`callAction`, nie
`Livewire::test(EditRecord::class)`.

`CarBrandResource`/`VehicleTypeResource` (tabela globalna, bez `organization_id`),
`CustomerResource`/`EmployeeResource`/`UserResource` (`users.email` jest CELOWO globalnie unikalny —
jedno konto na e-mail w całej apce), `RoleResource` (Spatie `teams => false` w `config/permission.php`
→ `roles` ma globalny `unique(name, guard_name)`), `EmailSuppressionResource` (`email_suppressions`
nie ma w ogóle kolumny `organization_id` — globalna lista wykluczeń), `OrganizationResource`
(`organizations.slug` to tożsamość organizacji, nie ma `organization_id` samo w sobie) — **NIE mają
tego błędu**, sprawdzone przez migrację/config, nie przez zgadywanie.

**Zasada:** przed dodaniem `->unique()` do pola formularza sprawdź migrację tabeli — jeśli unique jest
`['organization_id', kolumna]`, reguła Filamenta MUSI dostać `modifyRuleUsing` z tym samym `where`.
`/admin`, albo własną politykę.

---

## Podgląd pliku wiszący na „Pobieranie rozmiaru" (2026-08-29)

`FileUpload`/FilePond, który w nieskończoność pokazuje „Wczytywanie / Pobieranie rozmiaru"
na subdomenie tenanta, to **nie** bug Filamenta, nie limit uploadu i nie za duży plik.

FilePond robi `fetch()` po URL zwrócony przez `Storage::url()`. Jeśli ten URL ma inny host
niż panel — a na stacku współdzielonym ma, bo adres dysku `public` jest budowany z `APP_URL`
— przeglądarka blokuje żądanie przez CORS i komponent czeka w nieskończoność.

Mylące: zwykły `<img src>` na storefroncie z tym samym złym adresem **działa**, bo obrazki
nie podlegają CORS. Objaw jest więc panel-only i wygląda na problem Filamenta.

Mechanizm i trzy niezależne pułapki (w tym `Storage::forgetDisk()`): `architecture-models.md`,
sekcja „Adres dysku `public` to TRZECI, osobny adres".

---

## Kształt komponentu MUSI odpowiadać kształtowi w bazie (2026-08-30)

`Repeater` czyta i pisze **listę wierszy**. Wskazany na kolumnę JSON trzymającą **słownik**
nie zgłasza błędu — po cichu przepisuje ją na listę pustych wierszy i **dane przepadają**.

Zdarzone: `ServiceResource.php:321` to `Repeater::make('metadata.specs')` o schemacie
`label`/`value`/`unit`, a seeder onboardingu zapisywał `['power_w' => 800]`. Otwarcie usługi
i zapis **bez żadnej zmiany** dawał `[{"label":null,"value":null,"unit":null}, ...]`.
Dotknięte 24 z 26 usług; każdy nowy tenant dostawał wadliwy kształt, bo produkował go seeder.

**Dlaczego nikt tego nie zauważył przez miesiące:** błąd był maskowany przez walidację sluga.
`save()` przerywał się na walidacji, zanim dotarł do zapisu `metadata`. Naprawa slugów
(PR #232) zamieniłaby „nie da się zapisać" na „zapis po cichu niszczy dane" — to jest wzorzec
wart zapamiętania: **poprawka jednej walidacji potrafi odsłonić utratę danych, którą tamta
walidacja przypadkiem blokowała.** Przed naprawą walidacji sprawdź, co się stanie, gdy zapis
faktycznie dojdzie do końca.

**Czego nie wykryje test sprawdzający tylko brak błędów walidacji.** Wykrywa to wyłącznie
porównanie atrybutów **przed i po zapisie bez zmian** (`fresh()` diff) — patrz
`PanelWalkthroughTest`.

**Zasada:** dokładając komponent formularza nad polem JSON, sprawdź kształt, który realnie
leży w bazie (`JSON_TYPE(JSON_EXTRACT(kolumna,'$.klucz'))`), a nie ten, który zakładasz.
Jeśli mogą występować oba, znormalizuj na modelu (`NormalizesSpecsShape` na `Service`),
nie w komponencie — model chroni też API, konsolę i seedery.

## `Select::relationship()->multiple()` przepuszcza cudze identyfikatory — dodaj własną regułę (2026-12-20)

`PromotionResource` „Produkty objęte promocją": po usunięciu własnej reguły `ownProductsRule()` test z cudzym
`service_id` **przeszedł walidację** i dotarł do zapisu pivotu — w przeciwieństwie do pojedynczego Selecta
(sekcja wyżej) relacja `BelongsToMany` nie broni się sama. Pole wielokrotne wskazujące na zasób tenanta zawsze
dostaje regułę liczącą identyfikatory przez model ze scope'em (`count(whereIn) === count(ids)`) i test z cudzym id.

## Nowe pole `mode` w istniejących blokach Buildera (2026-12-20)

Blok zapisany przed dodaniem pola nie ma klucza. `required()`/`visible()` zależne od niego (`$get('mode')`) bez
`afterStateHydrated` → domyślna wartość, dają stronę, której nie da się zapisać. Zasada: brak klucza = tryb
dotychczasowy, hydratacja ustawia go jawnie, test otwiera i zapisuje STARY blok bez klucza
(`ContentGridModeEditorTest`). `->default()` nie działa przy hydratacji zapisanych danych. Ta sama klasa błędu co
`ContentGridHiddenItemSaveTest`.

## Ukryty filtr tabeli jest pomijany, także gdy adres niesie jego wartość (2026-12-31)

**Problem:** zapisany odnośnik `?filters[oddzial][value]=5` otworzył listę całej firmy, bez etykiety filtra.

**Przyczyna:** `getFilters()` odrzuca filtry z `visible(false)` z formularza **i z zapytania**.

**Rozwiązanie:** warunek widoczności dopuszcza też wartość z adresu
(`filled(data_get($livewire, 'tableFilters.<filtr>.value'))`), a nieznana wartość daje pustą listę
**z etykietą**. Wzór: `app/Filament/Support/PanelBranches.php`, test `OrderListFiltersTest`.

`SelectFilter->multiple()` czyta `values`, nie `value`: stary adres z `value` jest po cichu pomijany.

## Pole obok sekcji na stronie edycji/podglądu: `columnSpanFull()` (2026-12-31)

`EditRecord` i `ViewRecord` mają od `lg` dwie kolumny. Samo pole lub wpis dodany w korzeniu schematu zajmuje jedną
z nich i przesuwa wszystkie następne sekcje. `Entry` (infolista) w formularzu jest bezpiecznym polem tylko do
odczytu: nigdy nie trafia do zapisu.
