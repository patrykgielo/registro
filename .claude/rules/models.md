---
paths:
  - "app/Models/**"
---

# Eloquent Model Rules

## Required Traits

```php
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Notifications\Notifiable;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable
{
    use HasFactory, HasRoles, Notifiable;
}
```

## User Model - CRITICAL Pattern

**UWAGA:** User model używa `first_name` i `last_name`, NIE `name`!

```php
// ✅ PRAWIDŁOWO
$user->first_name  // "Jan"
$user->last_name   // "Kowalski"
$user->name        // "Jan Kowalski" (accessor)

// ❌ ŹLE - kolumna 'name' nie istnieje!
$user->name = "Jan Kowalski"; // ERROR
```

**Accessor w User model:**
```php
public function getNameAttribute(): string
{
    return trim("{$this->first_name} {$this->last_name}");
}
```

### User Model — Checkout Legal Data Fields (dodane 2026-03-28)

```php
$user->customer_type  // 'natural_person' | 'business' | null
$user->pesel          // 11 cyfr (opcjonalny profil) — DANE WRAŻLIWE!
$user->regon          // 9 lub 14 cyfr (opcjonalny profil)
$user->krs            // do 20 znaków (opcjonalny profil)
```

**KRYTYCZNE — PESEL to dane wrażliwe (PII):**
- Nigdy nie loguj PESEL w logach aplikacji
- Nigdy nie zwracaj PESEL w komunikatach błędów
- Nigdy nie eksponuj PESEL w odpowiedziach API (chyba że uwierzytelniony właściciel konta)

Pola te są opcjonalne w profilu — użytkownik może je uzupełnić podczas checkout wybierając "Zapisz dane do profilu". Walidacja: `ValidPolishPESEL`, `ValidPolishREGON` (patrz `.claude/rules/polish-tax-ids.md`).

## Mass Assignment Protection

```php
// ✅ Zawsze definiuj $fillable
protected $fillable = [
    'first_name',
    'last_name',
    'email',
    // ...
];

// ✅ LUB $guarded (rzadziej używane)
protected $guarded = ['id'];

// ❌ NIGDY nie zostawiaj pustego $guarded!
protected $guarded = []; // SECURITY RISK!
```

## Relationships - Return Types

```php
// ✅ Zawsze z return type
public function appointments(): HasMany
{
    return $this->hasMany(Appointment::class);
}

public function address(): HasOne
{
    return $this->hasOne(UserAddress::class);
}

// ❌ Bez return type
public function appointments()  // NIE!
```

## Event Dispatching

```php
// Dla event-driven architecture
protected $dispatchesEvents = [
    'created' => AppointmentCreated::class,
    'cancelled' => AppointmentCancelled::class,
];
```

## Puste kolumny JSON/HTML: `NormalizesEmptyJsonToNull`

Filamentowe `Repeater`, `FileUpload` i `KeyValue` dehydratują **pusty** stan do `[]`, nie do
`null`. Na kolumnie `json NULL` oznacza to, że zapis rekordu **bez żadnej zmiany** nadpisuje
`NULL` pustą tablicą. `RichEditor` ma ten sam problem w innym kształcie: pusty edytor
dehydratuje do `<p></p>` (niepusty, prawdziwy string), nigdy do `null`/`''`.

Samo `[]`/`<p></p>` vs `NULL` jest przy odczycie w tym projekcie w większości nieszkodliwe
(`?? []`). Szkoda jest gdzie indziej: modele z traitem `Auditable` zapisują wtedy do dziennika
audytu zmianę, której nie było, i podbijają `updated_at` (**dziennik raportujący nieistniejące
zmiany traci swoją jedyną funkcję**) — a dla `body` konkretnie: 5 partiali CMS (`components/cms/
layouts/{home,default,full-width,minimal}.blade.php`, `portfolio/show.blade.php`) strzeże
renderu zwykłym `@if($model->body)`, więc `<p></p>` (truthy) renderuje pusty, wypełniony
paddingiem kontener tam, gdzie wcześniej nie było nic (5 zasobów naprawionych 2026-08-30:
Page/Post/PortfolioItem/Promotion/Service — `content`/`gallery`/`features`/`body`).

```php
use App\Traits\NormalizesEmptyJsonToNull;

class Location extends Model
{
    use NormalizesEmptyJsonToNull;

    protected function normalizeEmptyJsonToNullFields(): array
    {
        return ['opening_hours', 'gallery'];
    }
}

class Page extends Model
{
    use NormalizesEmptyJsonToNull;

    protected function normalizeEmptyJsonToNullFields(): array
    {
        return ['content'];
    }

    protected function normalizeEmptyHtmlToNullFields(): array
    {
        return ['body'];
    }
}
```

Trait wisi na `saving`, więc chroni **wszystkie** ścieżki zapisu — API, konsolę, kolejkę —
a nie tylko konkretne pola formularza. Świadomie wybrane zamiast `dehydrateStateUsing()`
per komponent: tamto trzeba kopiować przy każdym nowym polu i nie działa poza Filamentem.

Kryterium pustego HTML-a (`isEmptyHtmlValue()`) NIE jest gołym `trim(strip_tags(...)) === ''`
— to uznałoby `<p><img src="..."></p>` (obraz bez tekstu) za puste i wycięłoby realną treść.
`img`/`iframe`/`video`/`audio`/`source`/`embed` są na białej liście `strip_tags()` i przeżywają.

**Kolejność: najpierw znaczniki, potem encje.** Edytor zapisuje „<100 kg” jako `&lt;100 kg`.
Zamiana encji przed `strip_tags()` robi z tego początek znacznika: `strip_tags()` wycina wszystko
do najbliższego `>`, a bez niego do końca, więc pełne pole uchodzi za puste i zapisuje się jako
`NULL` (2026-12-30, treść znikała przy komunikacie „Zapisano zmiany”). Tę samą kolejność mają
`RentalController::readableHtml()` i `SettingsManager::isBlankText()`; trzymaj ją w każdym nowym
„czy w tym HTML-u jest coś do przeczytania”.

Gołe `<100` (bez encji, np. z zapisu w kodzie) to dla przeglądarki tekst, a dla `strip_tags()`
początek znacznika. Trait koduje więc `<`, po którym nie ma litery, `/`, `!` ani `?`, zanim
wytnie znaczniki. Edytor i import katalogu zawsze zapisują encję.

Dodając kolumnę `json NULL`, dopisz ją do `normalizeEmptyJsonToNullFields()` albo świadomie
zapisz, dlaczego `[]` i `NULL` mają w niej znaczyć co innego. Dodając `RichEditor` na kolumnie
`text NULL`, to samo dla `normalizeEmptyHtmlToNullFields()`.

**Migrując istniejące dane** (rekordy zapisane przed dopisaniem pola do traitu) pamiętaj, że
trait chroni tylko PRZYSZŁE zapisy — istniejące `[]`/`<p></p>` w bazie zostają, dopóki ktoś nie
zapisze rekordu ponownie albo nie napiszesz jednorazowej migracji czyszczącej (wzorzec:
`2026_08_30_150000_normalize_empty_body_html_to_null.php` — `down()` rzuca `RuntimeException`,
bo nie da się odróżnić wiersza wyzerowanego przez `up()` od wiersza, który już był `NULL`).

## Casts

```php
protected function casts(): array
{
    return [
        'email_verified_at' => 'datetime',
        'password' => 'hashed',
        'is_active' => 'boolean',
        'settings' => 'array',
    ];
}
```

## Scopes

```php
// ✅ Nazwane scopes dla reusable queries
public function scopeActive(Builder $query): Builder
{
    return $query->where('is_active', true);
}

public function scopePending(Builder $query): Builder
{
    return $query->where('status', 'pending');
}

// Użycie: User::active()->get()
```

## DocBlock for Relations

```php
/**
 * @return HasMany<Appointment, $this>
 */
public function appointments(): HasMany
{
    return $this->hasMany(Appointment::class);
}
```

## FilamentUser Interface (dla Admin Panel)

```php
class User extends Authenticatable implements FilamentUser, HasName
{
    public function canAccessPanel(Panel $panel): bool
    {
        return $this->hasRole(['admin', 'staff']);
    }

    public function getFilamentName(): string
    {
        return $this->name;
    }
}
```

## Multi-Tenant Models (BelongsToOrganization)

Modele tenant-aware MUSZĄ używać trait `BelongsToOrganization`:

```php
use App\Traits\BelongsToOrganization;

class Service extends Model
{
    use BelongsToOrganization, HasFactory;
}
```

**Trait automatycznie:**
- Dodaje global scope filtrujący po `organization_id`
- Auto-assigns `organization_id` z `TenantFeature::currentTenant()` przy tworzeniu
- **Pomija scope w console (bez testów) — to znaczy DOSŁOWNIE zero filtrowania, nie fail-closed.**
  `app()->runningInConsole() && ! app()->runningUnitTests()` (`BelongsToOrganization.php:36-38`)
  wraca natychmiast, bez żadnego `where`. Prawdziwy `artisan`/kolejka bez ręcznie ustawionego
  kontekstu tenanta widzi WSZYSTKICH tenantów naraz na modelu z tym traitem — inne niż root-domain
  HTTP (fail-closed, 0 wierszy, patrz niżej). Pułapka wykryta w code review 2026-09-09
  (`LocationContext` auto-wybierałby jedyną aktywną lokalizację W CAŁEJ bazie, dowolnego tenanta,
  z prawdziwej konsoli) — każdy przyszły kod czytający model `BelongsToOrganization` z komendy
  artisan lub joba kolejki musi sam filtrować po `organization_id`, tak jak
  `Location::isOnlyLocationForOrganization()`/`LocationContext::activeLocations()` — nie polegać na scope'ie.
  **Test tej pułapki nie złapie domyślnie:** `runningUnitTests()` jest `true` przez cały proces
  PHPUnit (SAPI `cli`, ale `$app['env'] === 'testing'`), więc dopiero jawne
  `$this->app->instance('env', 'production')` (przywrócone w `finally`) odtwarza realne warunki
  konsolowe — zob. `LocationContextConsoleGuardTest`.
- **FAIL-CLOSED (VULN-003 Layer 2, 2026-07-03):** gdy brak tenanta, scope zwraca ZERO wierszy
  (`whereRaw('1 = 0')`) zamiast no-opować — ALE tylko gdy `ResolveTenant` faktycznie przetworzył
  bieżący request i nic nie znalazł (patrz niżej). **NIE cofaj tego do no-op** bez zrozumienia
  dlaczego tu jest — patrz `app/docs/security/vulnerabilities/VULN-003-root-domain-tenant-bypass.md`.

**Aby ominąć scope (np. w seederach):**
```php
Service::withoutGlobalScope('organization')->create([...]);
```

### Globalne wiersze (organization_id NULL) czytane przez tenanta — wzorzec resolveActive()

Model z wierszami *celowo* globalnymi (`organization_id = NULL`, np. `EmailTemplate`,
`SmsTemplate`) jest niedostępny dla KAŻDEGO żądania z rozwiązanym tenantem — standardowy scope
filtruje do `organization_id = tenant->id`, więc wiersz NULL nigdy nie pasuje (bug 2026-08-08:
każdy email zamówienia rzucał „template not found"). Nie łataj tego przez `withoutGlobalScope()`
bez zamiennika — to na powrót otwiera cross-tenant read. Wzorzec:
`EmailTemplate::resolveActive($key, $language)` / `SmsTemplate::resolveActive()` — jawny
`withoutGlobalScope('organization')` + własny warunek `organization_id = tenant->id OR NULL`
(nigdy inny tenant), tenant-override wygrywa przez `orderByRaw('organization_id IS NULL')`. Pełny
opis: `app/docs/features/email-template-tenant-resolution.md`.

### `tenant_resolution_attempted` — jak działa fail-closed (VULN-003 Layer 2)

`ResolveTenant::handle()` (`app/Http/Middleware/ResolveTenant.php`) ustawia
`$request->attributes->set('tenant_resolution_attempted', true)` jako PIERWSZĄ linię, przed
jakimkolwiek branchowaniem — na KAŻDYM requeście który przez nią przechodzi. To marker: "ResolveTenant
faktycznie zadziałał dla TEGO requestu" — inny niż `runningInConsole()`/`runningUnitTests()`, które
NIE odróżniają prawdziwego HTTP/feature-testu od gołego Unit testu (bo `runningUnitTests()` jest
`true` dla całego procesu PHPUnit, niezależnie od tego).

`BelongsToOrganization`'s global scope:
```php
$tenant = TenantFeature::currentTenant();

if ($tenant) {
    $builder->where(...); // normalny branch — istniał od zawsze
    return;
}

// Brak tenanta. Fail-closed TYLKO gdy ResolveTenant faktycznie zadziałał dla tego requestu
// i nadal nic nie znalazł — gołe Unit/Feature testy bez HTTP requestu keep permissive no-op.
if (app()->bound('request') && app('request')->attributes->get('tenant_resolution_attempted') === true) {
    $builder->whereRaw('1 = 0');
}
```

**Konsekwencja dla testów:** każdy test, który tworzy model `BelongsToOrganization` I wykonuje
prawdziwy HTTP request (`$this->get()`/`->post()`) przez trasę z `ResolveTenant::class` (nawet
pośrednio — np. `route()` resolvuje do skonfigurowanej domeny root z `.env.testing`) MUSI albo
symulować tenanta, albo spodziewać się pustych wyników/404. Wzorzec `actingAsTenant()` (bindowanie
test double dla `ResolveTenant::class` w kontenerze, patrz `TenantFeatureTest`,
`CustomerOrdersTest`, `BookingConfirmationSecurityTest`) — **replace'uje CAŁĄ klasę** więc
`tenant_resolution_attempted` NIGDY się nie ustawia dla takich requestów (prawdziwy `handle()`
nie jest wywoływany) — normalny "tenant found" branch scope'a i tak działa poprawnie, bo
`actingAsTenant()` ustawia atrybut `tenant` bezpośrednio.

**Gołe testy bez HTTP requestu** (Unit testy, `Model::factory()->create()` w `setUp()` przed
jakimkolwiek `$this->get()`) pozostają nienaruszone — `app('request')` to wtedy domyślny,
nietknięty przez `ResolveTenant` obiekt bootstrapowy, `tenant_resolution_attempted` nigdy nie jest
`true`, scope zachowuje dotychczasowe permissive no-op.

**Historyczne (VULN-003 Layer 8, 2026-08-31):** do tej daty stale `session('tenant_id')`
powodował podobny błędny-tenant problem także poza Layer 2 — `currentTenant()`'s 3. (session)
gałąź omijała fail-closed check całkowicie, bo zwracała non-null PRZED dotarciem do gałęzi
`tenant_resolution_attempted`. Ta gałąź zniknęła z KAŻDEGO realnego żądania — zostaje wyłącznie
jako wąska furtka test-only (`runningUnitTests()` + brak `tenant_resolution_attempted`, dla
`Livewire::test()`, które nigdy nie przechodzi przez `ResolveTenant`), więc ten check nigdy jej
nie widzi na realnym requeście. Szczegóły: Layer 8 w
`app/docs/security/vulnerabilities/VULN-003-root-domain-tenant-bypass.md`.

### GOTCHA: zapis wiersza GLOBALNEGO (`organization_id = null`) — Incident 2026-06-30 (LC-9)

`withoutGlobalScope` wyłącza tylko scope **odczytu**. Hook `creating` nadal auto-wypełnia `organization_id` z `TenantFeature::currentTenant()` gdy pole jest puste (null jest falsy!). Do VULN-003 Layer 8, w panelu `/platform` stale `session('tenant_id')` (po wcześniejszej wizycie na subdomenie tenanta) sprawiał, że "globalny" `updateOrCreate(['organization_id' => null, ...])` lądował jako **tenant-scoped** — cicha korupcja danych. Ta konkretna gałąź zniknęła z KAŻDEGO realnego żądania (zostaje wyłącznie jako wąska furtka test-only, patrz Layer 8 wyżej), ale wzorzec poniżej zostaje jako obrona przed KAŻDYM ambient-tenant kontekstem (Filament panel, request attribute), nie tylko sesją.

```php
// ❌ ŹLE — creating hook nadpisze null tenant-id ambientnym kontekstem
Setting::withoutGlobalScope('organization')->updateOrCreate(
    ['organization_id' => null, 'group' => $g, 'key' => $k], ['value' => $v]
);

// ✅ DOBRZE — withoutEvents wycisza creating hook → null zostaje null
Setting::withoutEvents(fn () => Setting::withoutGlobalScope('organization')
    ->updateOrCreate(['organization_id' => null, 'group' => $g, 'key' => $k], ['value' => $v]));
```

Dla settingsów: `SettingsManager::getGlobal()`/`setGlobal()` robią to poprawnie — w panelu platformy NIGDY nie używaj `get()`/`set()` (rozwiązują tenanta ambientnie, przez `currentTenant()`).

## Organization Model — kluczowe pola i metody

```php
// Pola
'name', 'slug', 'booking_type', 'industry', 'owner_id', 'is_active', 'settings', 'trial_ends_at'

// Casts
'industry' => Industry::class  // App\Enums\Industry (backed enum, nullable)
'settings' => 'array'          // JSON z features, modules, location, itp.

// Kluczowe metody — FEATURES (boolean toggles)
$org->hasFeature('vehicles')   // Priorytet: override > industry > booking_type
$org->enableFeature('x')       // Zapisuje override w settings.features
$org->disableFeature('x')

// Kluczowe metody — MODULES (Phase 6, feature sets)
$org->hasModule('services')    // Priorytet: override > industry > booking_type
$org->enableModule('staff')    // Zapisuje override w settings.modules
$org->disableModule('staff')

// Inne metody
$org->term('service')          // Terminologia branżowa (np. "przedmiot" dla rental)
$org->supportsRentals()        // booking_type in [item_rental, both]
$org->supportsAppointments()   // booking_type in [time_slot, both]
```

**Industry vs booking_type:**
- `booking_type` = techniczny typ rezerwacji (time_slot, item_rental, both)
- `industry` = branża biznesowa (equipment_rental, auto_detailing, general_services)
- Industry DERIVE'uje booking_type — nie ustawiaj booking_type ręcznie jeśli jest industry

## Module System (Phase 6) — gating widoczności zasobów

**Moduły vs Feature flags — TO SĄ DWA RÓŻNE SYSTEMY:**

| System | Metoda | Cel | Przykłady |
|--------|--------|-----|-----------|
| **Modules** | `hasModule()` | Włączanie/wyłączanie CAŁYCH grup zasobów | services, bookings, rentals, staff, customers, communication, website, service_area, vehicles |
| **Features** | `hasFeature()` | Boolean toggles na POLA w formularzach | vehicles, mobile_service, service_area |

### MODULE_DEFAULTS per booking_type

```php
private const MODULE_DEFAULTS = [
    'time_slot' => ['services', 'bookings'],
    'item_rental' => ['rentals'],
    'both' => ['services', 'bookings', 'rentals'],
];
```

### hasModule() — 3-level priority (identycznie jak hasFeature)

```
1. Explicit override → settings.modules.{module}  (najwyższy priorytet)
2. Industry defaults → $this->industry->defaultModules()
3. booking_type defaults → MODULE_DEFAULTS[booking_type]
```

### Industry::defaultModules()

```php
EquipmentRental  → ['services', 'rentals']
AutoDetailing    → ['services', 'bookings']
GeneralServices  → ['services', 'bookings']
```

**Wszystko poza core jest OFF domyślnie.** Super-admin włącza moduły per tenant w Platform panel.

### BaseResource.$module — gating w Filament

```php
// Każdy Resource ma property $module:
protected static ?string $module = 'services';  // gated
protected static ?string $module = null;          // zawsze widoczny (core)

// BaseResource::shouldRegisterNavigation() automatycznie sprawdza hasModule()
```

### Mapowanie modułów → Resources

| Moduł | Resources |
|-------|-----------|
| `services` | ServiceResource |
| `bookings` | AppointmentResource |
| `rentals` | RentalCategoryResource, RentalResource |
| `staff` | EmployeeResource, StaffScheduleResource, StaffVacationPeriodResource, StaffDateExceptionResource |
| `customers` | CustomerResource |
| `vehicles` | VehicleTypeResource, CarBrandResource, CarModelResource |
| `communication` | EmailTemplateResource, SmsTemplateResource, EmailSendResource, SmsSendResource, ReminderConfigResource |
| `website` | PageResource, PostResource, PortfolioItemResource, PromotionResource, CategoryResource |
| `service_area` | ServiceAreaResource, ServiceAreaWaitlistResource |
| `null` (core) | Dashboard, SystemSettings, MaintenanceSettings |

### Security — tenant isolation (Phase 6)

```php
// EmployeeResource — scoped via organizations pivot
->when($tenant, fn ($q) => $q->whereHas('organizations', fn ($q2) => $q2->where('organizations.id', $tenant->id)))

// CustomerResource — scoped via appointments/rentals
->when($tenant, fn ($q) => $q->where(function ($q2) use ($tenant) {
    $q2->whereHas('customerAppointments', fn ($q3) => $q3->where('organization_id', $tenant->id))
       ->orWhereHas('rentalsAsCustomer', fn ($q3) => $q3->where('organization_id', $tenant->id));
}))

// UserResource — scoped via organizations pivot (2026-08-07), open to admin (view/edit only, no create/delete)
->when($tenant, fn ($q) => $q->whereHas('organizations', fn ($q2) => $q2->where('organizations.id', $tenant->id)))

// AuditLogResource, EmailEventResource, SmsEventResource — BelongsToOrganization, open to admin (2026-08-07)
// EmailEvent/SmsEvent: organization_id copied from EmailSend/SmsSend at creation — NOT auto from ambient tenant context

// RoleResource, MaintenanceEvent, EmailSuppression, SmsSuppression → super-admin only (no safe scoping — see role-escalation-guard.md)
// ServiceAreaWaitlist → BelongsToOrganization since 2026-11-07 (tenant-scoped); resource stays super-admin only for now (opening it to tenant admins = product decision)
// VehicleType/CarBrand/CarModel → read-only dla non-super-admin (subsystem being removed, do not promote)
```

## Industry Enum (`app/Enums/Industry.php`)

```php
Industry::EquipmentRental  // → booking_type: item_rental
Industry::AutoDetailing    // → booking_type: time_slot, features: vehicles+mobile+area
Industry::GeneralServices  // → booking_type: time_slot

// Metody na każdym case:
$industry->bookingType()      // string
$industry->defaultFeatures()  // array<string, bool>
$industry->defaultModules()   // array<int, string> (Phase 6)
$industry->label()            // PL label
$industry->terminology()      // ['service' => 'przedmiot', ...]
$industry->seederClass()      // FQCN vertical seedera
```

## Service — unified model (time_slot + item_rental)

**UWAGA: RentalItem model został usunięty!** Wypożyczenia to teraz Service z `service_type = 'item_rental'`.

```php
// ServiceType enum (app/Enums/ServiceType.php)
ServiceType::TimeSlot     // Klasyczna usługa (detailing, fryzjer)
ServiceType::ItemRental   // Wypożyczenie (sprzęt, narzędzia)

// Helper methods (dodane 2026-03-31)
ServiceType::ItemRental->isRental()   // true
ServiceType::TimeSlot->isTimeSlot()   // true

// Pola rental na Service (nullable, tylko dla item_rental)
'service_type'           // ServiceType enum (default: time_slot)
'rental_category_id'     // FK do rental_categories (nullable)
'quantity_total'         // Ilość w magazynie
'price_per_day'          // Stawka dzienna, > 0 (0 tylko przy price_on_request)
'price_per_hour'         // Stawka godzinowa (nullable)
'price_per_week'         // Stawka tygodniowa (nullable) — czytaj przez weeklyRate()
'price_per_day_long'     // Stawka po przekroczeniu progu (nullable) — czytaj przez longDailyRate()
// NIGDY `if ($service->price_per_week)` ani `price_per_day_long`: cast decimal:2 daje "0.00", a to w PHP prawda (darmowy wynajem, 2026-12)
'price_threshold_days'   // Próg dni dla niższej ceny (nullable)
'price_on_request'       // boolean default false — ukrywa cenę, pokazuje inquiry form
'deposit_amount'         // Kaucja (nullable)
'brand'                  // Marka/producent (nullable)

// Specifications → metadata JSON
'metadata' => ['specs' => ['power_w' => 800, 'weight_kg' => 4.2]]

// Bootable Traits (dodane 2026-03-31)
// Service uses: HasRentalBehavior + HasTimeSlotBehavior
// HasRentalBehavior: zeruje price_on_request=false na creating/updating gdy service_type !== ItemRental
// HasTimeSlotBehavior: marker trait dla time_slot logiki
// Service::isOrderableOnline(): JEDYNA reguła "czy klient może to zamówić" (wypożyczenie, aktywne, bez
// price_on_request, cena > 0). Ukryty przycisk na stronie nie chroni: każde wejście do koszyka i zamówienia musi ją sprawdzić
// (przedłużenia wynajmu jeszcze jej nie używają).

// price_on_request — tylko dla item_rental
// Gdy true: ukrywa cenę i koszyk, pokazuje "Zapytaj o cenę" CTA + modal
// Guard w HasRentalBehavior: TimeSlot service ZAWSZE ma price_on_request=false
// Metoda: $service->isRentalPriceOnRequest(): bool

// Scopes
Service::rentable()     // where service_type = item_rental
Service::bookable()     // where service_type = time_slot

// Availability (item_rental only — throws LogicException on time_slot!)
$service->availableQuantity(Carbon $start, Carbon $end): int
$service->isAvailable(Carbon $start, Carbon $end, int $qty = 1): bool
Service::availableBetween($start, $end, $qty) // auto-filters to item_rental

// Immutability: service_type cannot be changed after creation (model guard)
// Cross-tenant: rental_category_id validated against organization_id on update
// FK: rentals.service_id uses restrictOnDelete (not cascade!)

// Accessors return null safely:
$service->formatted_rental_price  // null when price_per_day is null
$service->formatted_duration      // null when duration_minutes is null

// Factory
Service::factory()->itemRental()->create()
```

## Service — metadata JSON (per-industry)

```php
// Nowe (2026-03-14) — używane przez auto detailing
'metadata' => [
    'prices_by_size' => ['A' => 150, 'B' => 180, 'C' => 220, 'D' => 270],
    'durations_by_size' => ['A' => 60, 'B' => 70, 'C' => 80, 'D' => 90],
    'available_for_mobile' => true,
]
// price = cena bazowa (kat. A), duration_minutes = czas bazowy (kat. A)
```

## Factory Reference

Każdy model powinien mieć factory w `database/factories/`:

```php
// W modelu:
/** @use HasFactory<\Database\Factories\UserFactory> */
use HasFactory;
```

**OrganizationFactory states:**
```php
Organization::factory()->equipmentRental()->create();  // industry + booking_type
Organization::factory()->autoDetailing()->create();
Organization::factory()->generalServices()->create();
Organization::factory()->onTrial()->create();
Organization::factory()->inactive()->create();
```

## Soft Deletes (jeśli potrzebne)

```php
use Illuminate\Database\Eloquent\SoftDeletes;

class Appointment extends Model
{
    use SoftDeletes;
}
```

---

## Order Model — Legal Fields & Deposit Lifecycle (dodane 2026-03-28)

`Order` zawiera kompletne dane prawne wymagane przez polskie przepisy (Art. 659 KC, KPC, RODO).

### Typ klienta

```php
$order->customer_type  // 'natural_person' (B2C) | 'business' (B2B)
```

### B2C — natural_person
```php
$order->customer_first_name
$order->customer_last_name
$order->customer_email
$order->customer_phone
$order->customer_pesel       // 11 cyfr — DANE WRAŻLIWE
$order->customer_street
$order->customer_building
$order->customer_apartment   // nullable
$order->customer_city
$order->customer_postal_code
```

### B2B — business (dodatkowe)
```php
$order->invoice_company_name
$order->invoice_nip          // walidowany NIP
$order->company_regon        // walidowany REGON
$order->company_krs          // nullable
$order->company_contact_name // osoba upoważniona do podpisania umowy
$order->invoice_street
$order->invoice_street_number
$order->invoice_postal_code
$order->invoice_city
```

### Zgody RODO (immutable po ustawieniu — NIGDY nie nadpisuj!)
```php
$order->rodo_accepted_at                      // Carbon|null
$order->rodo_accepted_ip                      // string|null
$order->terms_accepted_at                     // Carbon|null
$order->withdrawal_exclusion_accepted_at      // Carbon|null
```

### Kaucja (security deposit — NIE jest VAT-owalna!)

```
deposit_amount = 0          → deposit_status = 'not_required'
deposit_amount > 0          → deposit_status = 'pending'
                                    ↓ admin: "Pobrano kaucję"
                               'collected' (deposit_collected_at set)
                                    ↓ admin: "Zwrócono" lub "Przepadła"
                        'returned' (deposit_returned_at set) | 'forfeited'
```

```php
$order->deposit_amount        // DECIMAL(10,2) — NIE wliczać do total_amount!
$order->deposit_status        // Enum: not_required|pending|collected|returned|partial_return|forfeited
$order->deposit_collected_at  // Carbon|null
$order->deposit_returned_at   // Carbon|null
$order->deposit_notes         // string|null
```

**KRYTYCZNE:** `deposit_amount` NIE jest częścią `total_amount`. Kaucja to zwrotny depozyt, nie płatność — nie podlega VAT i nie trafia na fakturę.

Zarządzanie kaucją: admin panel → `OrderResource` → akcje row: **Pobrano kaucję** / **Zwrócono kaucję** / **Kaucja przepadła**.

---

## OrderItem Model — Deposit Tracking (dodane 2026-03-28)

```php
$orderItem->deposit_amount  // DECIMAL(10,2) — kaucja za tę pozycję
                            // = service->deposit_amount * quantity (snapshot przy tworzeniu)
```

Suma `order_items.deposit_amount` = `orders.deposit_amount` (obliczone w `CartService::convertToOrder()`).

---

## Organization — Lifecycle State (Faza 5.0+5.1, 2026-06-29)

```php
// Cast → App\Enums\OrganizationLifecycleState
$org->lifecycle_state          // OrganizationLifecycleState enum instance
$org->lifecycle_state->value   // 'active' | 'suspended' | 'closing' | 'closed'

// Helpers
$org->lifecycle_state->allowsPublicSite()   // true tylko dla Active
$org->lifecycle_state->allowsNewBookings()  // true tylko dla Active
$org->lifecycle_state->isTerminal()         // true dla Closed

// Daty lifecycle (set automatically by OrganizationObserver)
$org->closing_initiated_at  // Carbon|null — set when → Closing, cleared when Closing → Active
$org->closed_at             // Carbon|null — set when → Closed
$org->purge_after           // Carbon|null (Faza 5.3) — cleared when Closing → Active
$org->closure_requested_at  // Carbon|null

// Transient flags (not persisted — reset after save)
$org->forceLifecycleTransition = true;  // bypasses obligation check (observer updating()); auto-reset by saved()
$org->bypassDeleteGuard = true;         // bypasses all checks (observer deleting()); auto-reset by deleted()
```

**KRYTYCZNE — lifecycle_state jest autorytatywny; is_active jest fully derived (Faza 5.1 + code-review hardening):**
- `lifecycle_state` NIE JEST w `$fillable` — nie można ustawiać przez mass-assignment!
  - ❌ `Organization::create(['lifecycle_state' => 'closed'])` → ignorowane (MassAssignmentGuard)
  - ✅ Przy tworzeniu: ustaw bezpośrednio przed `save()` lub użyj factory state (`->closed()`)
  - ✅ Przy aktualizacji: `$org->lifecycle_state = State::Foo; $org->save();`
- Nie ustawiaj `is_active` bezpośrednio — NIE jest w `$fillable`, ustawiane WYŁĄCZNIE przez `OrganizationObserver`
- `OrganizationObserver` egzekwuje: state machine + obligacje + is_active sync + timestamps + flag reset
- Flagi transient (nie persystowane): `forceLifecycleTransition` resetowany przez `saved()` (odpala się też na no-op save), `bypassDeleteGuard` przez `deleted()`
- State machine: `app/StateMachines/OrganizationLifecycleStateMachine.php` — `transitions()` jest PRIVATE
- Wyjątki: `InvalidLifecycleTransitionException` (nielegalne przejście), `OrganizationNotClosedException` (delete gdy nie Closed), `OrganizationHasActiveObligationsException` (blokada przez in-flight obligacje)
- `completed` order NIE jest in-flight — nie blokuje zamknięcia org! Tylko: pending_payment/paid/confirmed/in_progress
- Factory states: `->inactive()` (Suspended), `->closing()` (Closing), `->closed()` (Closed) — wszystkie używają `afterMaking`
- `is_active` nadal używane przez ResolveTenant (zmiana w Fazie 5.2)

## Organization — Billing Fields (NIE w fillable!)

`subscription_status`, `monthly_fee`, `subscribed_at`, `subscription_expires_at` są celowo wykluczone z `$fillable`.

```php
// ❌ ZAKAZANE — mass-assignment billing fields
Organization::create(['subscription_status' => 'active']);  // IGNOROWANE
$org->update(['monthly_fee' => 999]);  // IGNOROWANE

// ✅ Tylko bezpośrednie przypisanie (super-admin actions)
$org->subscription_status = 'active';
$org->monthly_fee = 999;
$org->save();
```

## TenantPayment — organization_id i recorded_by NIE w fillable

```php
// ❌ ZAKAZANE
TenantPayment::create(['organization_id' => $org->id, 'recorded_by' => auth()->id()]);

// ✅ Przez relację + bezpośrednie przypisanie
$payment = $org->tenantPayments()->create(['amount' => 599, 'currency' => 'PLN', 'paid_at' => now()]);
$payment->recorded_by = auth()->id();
$payment->save();
```

## Order — Auditable + Immutable Fields (2026-06-29)

Order model używa `App\Traits\Auditable` z explicit `$auditInclude` (PII + status) i `$auditExclude` (p24_*, expires_at, cart_id, ip_address).

### Immutable fields (booted() guard)

Poniższe pola rzucają `\LogicException` przy próbie zmiany przez `update()`:

```
organization_id, order_number, total_amount, subtotal, discount_amount,
tax_amount, deposit_amount, rodo_accepted_at, rodo_accepted_ip,
terms_accepted_at, withdrawal_exclusion_accepted_at
```

```php
// ❌ LogicException!
$order->update(['total_amount' => 999]);

// ✅ Mutable — dozwolone
$order->update(['customer_city' => 'Kraków']);        // dane adresowe
$order->update(['deposit_status' => 'collected']);    // kaucja
$order->update(['notes' => 'Admin note']);             // notatka
$order->status()->transitionTo('confirmed');           // state machine
```

### OrderService::cancel() — allowed statuses

**`confirmed` ≠ zapłacone:** zamówienie z płatnością przy odbiorze firma potwierdza przed wpłatą (`OrderService::confirm()`, nie `transitionTo()` wprost). Pytaj `awaitsOfflinePayment()`, nie status. Etykietę statusu bierz z `displayStatus()`. Zmieniasz znaczenie terminu (`expires_at`)? Przejrzyj też teksty kasy sprzed zamówienia (`lang/*/checkout.php`, `:hours`, `:date`): 2027-01-01 obiecywały starą zasadę.

**Godzinę odbioru i termin firmy liczy tylko `PickupSchedule`** (raz, przy składaniu). Nie licz `now() + offlineReservationHoldHours()` obok ani „otwarcia" z bieżących godzin oddziału: czytaj `expires_at` i `pickup_at` (`null` w starych zamówieniach). W teście zamówienie na jutro ma termin dziś o 20:00 (po 18:00: jutro o zamknięciu); gdy sprawdzasz samo ustawienie godzin, zamów z większym wyprzedzeniem.

Kto anuluje, mówi `$order->cancelledBecause(CancellationReason::X)` przed `OrderService::cancel()`.
Statusy dozwolone dla każdej strony są w `CancellationReason::cancellableStatuses()` i sprawdza je
`cancel()` **po blokadzie wiersza**; nie powtarzaj tej listy obok. Drugi argument `cancel()` to notatka
wewnętrzna: nie trafia do nikogo. Klient czyta zdanie z kodu albo wiadomość z pola „klient zobaczy tę
treść”. `cancel()` oddaje nowy, zablokowany egzemplarz: po wywołaniu odśwież swój (`refresh()`).

### UWAGA: `saveQuietly()` omija immutable guard

`Order::saveQuietly()` suppresses model events → `updating()` hook NIE jest wywoływany → immutable field guard jest pominięty.

```php
// ❌ NIGDY dla pól immutable — guard pominięty, brak LogicException!
$order->saveQuietly();  // gdy dirty: total_amount, order_number itp.

// ✅ saveQuietly() tylko dla pól operacyjnych (events OK to suppress)
$order->p24_token = '...';
$order->saveQuietly();  // OK — p24_* nie jest immutable ani w $auditInclude
```

Pola OK dla `saveQuietly()`: `p24_*`, `deposit_status`, `deposit_collected_at`, `deposit_returned_at`.
Pola ZAKAZANE dla `saveQuietly()`: wszystkie z listy immutable (`total_amount`, `order_number`, `rodo_accepted_at`, itp.).

### `Order::applyFinancialAdjustment()` — sankcjonowany escape hatch (2026-07-06)

`total_amount`/`subtotal` są immutable, ale niektóre flow (np. `RentalExtensionService::approve()`) muszą je legalnie zmienić. Mirror `Organization::$forceLifecycleTransition`:

```php
$order->applyFinancialAdjustment(['subtotal' => $amount, 'total_amount' => $amount], 'rental_extension_approved');
```

- Ustawia transient `$allowFinancialAdjustment = true`, zwalnia oba pola z guarda `updating()` TYLKO na czas jednego `save()`
- `static::saved()` w `Order::booted()` resetuje flagę po KAŻDYM save() (także no-op) — nigdy nie przecieka do kolejnego zapisu
- Woła `save()`, NIE `saveQuietly()` — `Auditable` nadal loguje zmianę (`subtotal`/`total_amount` są w `$auditInclude`)
- NIE twórz osobnego `OrderObserver` dla tego — logika żyje w `Order::booted()` (ten sam plik zarządza już immutable guardem), zgodnie z istniejącym stylem tego modelu

---

## Organization SoftDeletes (Faza 5.3a)

Organization używa `use SoftDeletes` od migracji `2026_06_30_100001_add_soft_deletes_to_organizations.php`.

- `$org->delete()` = soft-delete (UPDATE deleted_at). Nie triggeruje FK RESTRICT.
- `$org->forceDelete()` = hard-delete (zarezerwowane dla Faza 5.4 po upływie retention).
- `Organization::withTrashed()` — do odczytu soft-deleted orgs (np. w purge command).
- `$org->bypassDeleteGuard = true` — pomija guard w ObserverOrganiozacjix; soft-delete nadal działa.

### config/retention.php — centralizacja okresów retencji

**ZAWSZE czytaj okresy z `config('retention.*')`, nie hardcoduj:**

```php
config('retention.purge_grace_days', 30)   // dni od Closed do purge_after
config('retention.legal_records_years', 6) // faktury (Art. 112 VAT)
config('retention.analytics_months', 13)   // analytics_events
config('retention.carts_days', 7)          // carts
```

### Anonimizacja PII vs dane księgowe (RODO + Art. 112 VAT)

`OrganizationAnonymizationService` (`app/Services/Lifecycle/`) — używa wyłącznie `DB::table()` (NIE Eloquent), by ominąć immutable guard na Order.

**Reguła:** PII osoby fizycznej → anonymize. Dane księgowe (NIP, REGON, kwoty, daty, numery zamówień) → zostają przez okres retencji.

`customer_last_name` na `orders` jest NOT NULL → placeholder `'Anonimizowane'`, NIE null.
Anonimizowany email: `"anon_{id}@anonymized.local"` — unikalny per rząd (chunkById).

---

## Tabele GLOBALNE udające tenantowe (incydent 2026-08-07)

Nie każdy model w panelu tenanta ma `organization_id`. **Zapis do tych tabel dotyka wszystkich
tenantów naraz**, nawet jeśli dotarłeś do niego przez zasób poprawnie zakresowany:

| Tabela | Klucz | Skutek zapisu |
|---|---|---|
| `email_suppressions` | adres e-mail | wykluczenie blokuje wysyłkę u **każdego** tenanta dzielącego ten kontakt |
| `sms_suppressions` | numer telefonu | jw. |
| `roles`, `permissions` | nazwa | `'teams' => false` — jeden wiersz `admin` dla wszystkich organizacji |
| `users` | — | brak `organization_id`; przynależność wyłącznie przez pivot `organization_user` |
| `maintenance_events` | — | log operacyjny platformy |

**Incydent:** akcja „Odblokuj" na `EmailEventResource` była widoczna tylko przy własnym,
zakresowanym zdarzeniu — ale `EmailSuppression::unsuppress()` pisze po adresie. Tenant B dzielący
kontakt z tenantem A mógł cofnąć wykluczenie A po bounce dla całej platformy.

**Zasada: widoczność rekordu ≠ własność tego, co zapis zmienia.** Zanim udostępnisz akcję
tenantowi, sprawdź, czy tabela, do której ona pisze, ma `organization_id`. Jeśli nie ma —
zakres zasobu Cię nie chroni.

### Kolumna `organization_id`, której nikt nie zapisuje

`email_events` i `sms_events` miały tę kolumnę od marca 2026 i **żadna ścieżka tworzenia nigdy jej
nie wypełniła** — NULL na każdym wierszu. Samo dodanie traitu `BelongsToOrganization` zostawiłoby
ten stan i uczyniło całą historię niewidoczną dla wszystkich (fail-closed, nie wyciek — ale ciche
obcięcie danych).

**Dodając trait do istniejącego modelu:** sprawdź `SELECT COUNT(*) WHERE organization_id IS NULL`,
znajdź wszystkie miejsca `::create()`, i dopisz migrację backfill. Kolumna w migracji ≠ kolumna
wypełniana.

## Surowe podzapytania nie dziedziczą scope'u tenanta (Faza 1 oferty, 2026-12-20)

`DB::table('orders')` / `leftJoinSub(DB::table(...))` / `whereRaw('EXISTS (SELECT … FROM tabela …)')` **omijają**
`BelongsToOrganization` — a poza HTTP (konsola, kolejka) nie działa on także na modelach. Każde takie
podzapytanie niesie własne `organization_id = :org`. Wzorzec: `ServiceGridQuery::joinPopularity()` (zamówienia
i rezerwacje), `ContentGridDiagnostics::promotionHints()`. Tabela pośrednia bez `organization_id`
(`promotion_service`) jest bezpieczna tylko dzięki warunkom po obu stronach (`promotions.organization_id` ORAZ
`services.organization_id`) i walidacji formularza; test integralności wstawia cross-tenant wiersz surowym SQL.

## `MenuItem` i wskazanie `LinkRef` (Faza 2 oferty, 2026-12-20)

`MenuItem` (`menu_items`: `location` = `header` | `footer` (drzewo na miejsce; `MenuLocation::BOTH` tylko dla `pages.menu_location`),
`parent_id` (maks. 2 poziomy), `kind` = `MenuItemKind`, `label`, `url`, `url_ref`, `position`, `is_active`) to JEDYNE źródło menu
sklepu (od 2026-12-21: strony nie są już scalane). Pisze do niego wyłącznie `App\Support\Cms\MenuTree` (zapis wsadowy, jedna
transakcja, rewizja przeciw nadpisaniu cudzej zmiany) i `PageMenuSync` (flaga `Page.show_in_menu` dopisuje/zdejmuje pozycję strony;
po zapisie drzewa flagi stron są wyrównywane do drzewa). `location`/`parent_id`/`position`/`organization_id` wynikają z miejsca w
szkicu, nigdy z danych węzła. Hak `Page` rozróżnia `created` od `saved` (`wasRecentlyCreated` zostaje `true` na instancji przy
kolejnych zapisach). `url_ref` = `{type, id}` (`App\Support\Cms\LinkRef`: `page`, `catalogue`,
`rental_category`, `product`, `promotion`) rozwiązywane przy renderze przez `LinkResolver` — cel usunięty/ukryty/obcy =
element NIE renderuje się, nigdy `#` i nigdy 500. Brak FK do celu (polimorficzny). Zapytania `LinkResolver`,
`LinkTargetSearch`, `NavigationService` (pozycje menu) i komendy `cms:relativize-links` mają **jawny
`organization_id` + `withoutGlobalScope('organization')`** — scope modelu nie działa w konsoli/kolejce. Na MySQL kolumna
JSON zwraca klucze w innej kolejności niż zapisano (`id` przed `type`): asercje na tablicy ze wskazaniem = `assertEquals`.
Opis: `app/docs/features/oferta-na-stronie/linki-i-menu.md`.

## `Service::publicUrl()` — jedyny budowniczy adresu pozycji (oferta, faza 3, 2026-12-22)

**Problem:** adres produktu budowany `route('service.show', …)` w 9 miejscach; po zmianie adresu produktów wypożyczalni (zawiera
slug kategorii) każde z nich trzeba było znaleźć ręcznie. **Rozwiązanie:** `$service->publicUrl($absolute = true)` decyduje po
`service_type` pozycji (nie po `booking_type` tenanta). **Zapobieganie:** nowy link do produktu = `publicUrl()`; lista kafelków/linków
= `->with('category')` (poza `LinkResolver`/mapą strony, gdzie scope tenanta jest wyłączony jawnie — i wtedy **z jawnym**
`->where('rental_categories.organization_id', $org->id)`: `with(['category' => fn ($q) => $q->withoutGlobalScope('organization')->where(...)])`).
Kategoria obcej organizacji nigdy nie trafia do adresu: `Service` odrzuca ją przy zapisie (`creating` i `updating`), a przy odczycie
`publicCategory()` traktuje ją jak brak kategorii (wiersz sprzed strażnika). Mapa strony jest cache'owana per tenant — `SitemapCacheObserver`
na `Service`/`RentalCategory` czyści ją przy zmianie sluga / `is_active` / `published_at` / `rental_category_id`. Zmiana `rental_category_id` albo sluga kategorii zmienia
adres → `LinkTargetObserver` czyści cache menu (obie kolumny są obserwowane). Slug kategorii `produkt` jest zarezerwowany
(`RentalCategory::storableSlug()`, bez rozróżniania wielkości liter, przy tworzeniu i przy zmianie sluga; istniejących wierszy nie migruje).
