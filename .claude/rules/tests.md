---
paths:
  - "tests/**"
---

# Testing Rules

## Test Organization

```
tests/
├── Unit/           # Isolated unit tests (no database)
├── Feature/        # Integration tests (with database)
└── Browser/        # Dusk browser tests (if used)
```

## Poziomy: `#[Group('slow')]` i `--parallel` (od 2026-11-22)

**Problem:** pełny Unit+Feature = ~608 s sekwencyjnie (~306 s z `--parallel`), a bramka SubagentStop
ma limit 600 s — mieściła się tylko przypadkiem. **Rozwiązanie:** klasy, które dotyczą wąskiego
obszaru i kosztują dużo (dziś: `ServiceForm*`, `PanelWalkthroughTest`, `CatalogImportFormParityTest`)
dostają atrybut `#[Group('slow')]`; reszta biegnie zawsze.

| Co | Komenda (w kontenerze `app`) |
|---|---|
| Codziennie, szybko | `php artisan test --parallel --exclude-group=slow` |
| Pełny zestaw (CI na PR robi to zawsze) | `php artisan test --parallel` |
| Tylko wolne | `php artisan test --parallel --group=slow` |

- **Kiedy tagować:** klasa jest zmierzenie wolna (`--profile`) **i** jej sens kończy się na jednym obszarze kodu (formularz
  produktu, import katalogu). Test, który ochrania coś szeroko (autoryzacja, tenant-scoping,
  dostępność/oversell), **nie jest** `slow` — krótszy czas nie jest warty dziury w siatce.
- **Zakres wybiera bramka** (`.claude/hooks/subagent-quality-gate.sh`): pełny, gdy zmieniona ścieżka
  pasuje do `SLOW_TRIGGERS_RE` (Filament, cały `app/Models/`, Policies, katalog, Inventory/Onboarding,
  widoki `components/ios` i `filament`, migracje, fabryki, ich testy); „zmieniona" liczy też commity
  gałęzi od `origin/develop`. `REGISTRO_TESTS=full|fast` wymusza. Nowa klasa `slow` obejmująca nowy
  obszar → dopisz ścieżkę do `SLOW_TRIGGERS_RE`, inaczej bramka nigdy jej nie uruchomi (zostaje tylko
  CI na PR). Bramka ma własny budżet 540 s na Pint+testy; po jego przekroczeniu mówi `NOT VERIFIED`
  (to nie pass) — szczegóły i test: `claude-code-config.md`, case `52`.
- **Zielone „fast" ≠ zielone „full".** Bramka drukuje, który zakres przeszedł. Przed merge'em ufaj CI
  (`test.yml`, zawsze pełny — poza PR-ami wyłącznie z dokumentacją, które job pomija: `ci-cd-troubleshooting.md`), nie bramce.
- **CI dzieli zestaw na shardy** (od 2026-12-22): `scripts/ci/test-shards.sh` + wagi `scripts/ci/test-shard-weights.tsv`,
  każdy shard = osobny runner z własnym MySQL 8.0 i `--parallel`; bramka `PHPUnit Tests` wymaga wszystkich. Plik testu
  porównywalny z całym shardem to **podłoga czasu CI** — rozbij go (wzór: `ServiceFormPerTabSaveTest` → trzy klasy wg zachowania + abstrakcyjna
  `ServiceFormPerTabSaveTestCase` z fixturami, 2026-12-22; metoda z data providerem jest niepodzielna, więc dziel po metodach), nie dokładaj shardów (`test-shards.sh summary N` +
  wagi pokażą, który). Nowy plik `*Test.php` nie wymaga rejestracji (dostaje średnią wagę) — **ale pomocników (abstrakcyjna
  baza, trait) nie nazywaj `*Test.php`**: taki plik zaczerwieni CI w `lint` (`vs-phpunit`) i w shardzie (`verify`).
  Zmiana N / odświeżenie wag: `ci-cd-troubleshooting.md` (2026-12-22).
- `--parallel` z SQLite `:memory:` nie wymaga niczego; z MySQL (CI) każdy proces dostaje bazę
  `<DB_DATABASE>_test_<N>`, tworzoną przez `CREATE DATABASE` — użytkownik DB musi mieć to uprawnienie.
- **Wspólny dysk = wyścig między procesami** (baza jest per proces, `storage_path()` nie): patrz
  sekcja „Real disk under `--parallel`" niżej.

## Naming Conventions

```php
// Test classes
class UserControllerTest extends TestCase

// Test methods - descriptive names
public function test_user_can_book_appointment(): void
public function test_guest_cannot_access_admin_panel(): void
```

## Database Strategy

### Feature Tests
```php
use RefreshDatabase;

public function test_user_can_create_appointment(): void
{
    $user = User::factory()->create();

    $response = $this->actingAs($user)
        ->post('/appointments', $appointmentData);

    $response->assertCreated();
}
```

### Unit Tests
- No database access
- Use mocks for dependencies
- Fast execution

## Reference data seeding (once per test process, not once per test)

RBAC roles/permissions, transactional email templates, and vehicle types are reference/lookup
data every `RefreshDatabase` test needs, but no test should be re-creating from scratch. They live
in `database/seeders/TestReferenceDataSeeder.php`, wired as `Tests\TestCase::$seeder`:

```php
abstract class TestCase extends BaseTestCase
{
    use CreatesApplication;

    protected $seeder = \Database\Seeders\TestReferenceDataSeeder::class;
}
```

**Why this works, mechanically:** `RefreshDatabase`'s `migrateFreshUsing()` (from
`CanConfigureMigrationCommands`) reads the `$seeder` property and passes `--seeder=...` to
`migrate:fresh`. `migrate:fresh --seeder=X` runs `db:seed --class=X` as part of the SAME command —
i.e. still inside `migrateDatabases()`, which only executes once per process (guarded by
`RefreshDatabaseState::$migrated`) and strictly BEFORE the first test's `beginDatabaseTransaction()`.
Every later test's per-test transaction therefore starts from — and rolls back to — an
already-seeded baseline, instead of re-inserting ~185 rows (34 permissions, 4 roles, ~46 email
templates, 5 vehicle types) from scratch on every single test. This is the officially documented
Laravel mechanism for exactly this use case, not a workaround — see `vendor/laravel/framework/
src/Illuminate/Foundation/Testing/Traits/CanConfigureMigrationCommands.php`. No special-casing is
needed for tests that don't use `RefreshDatabase`: `migrateFreshUsing()`/`$seeder` is only ever
consulted from inside `RefreshDatabase::migrateDatabases()`, so a test class that never triggers
`refreshDatabase()` never triggers this either.

**Measured effect (2026-08-16, ephemeral `mysql:8.0`, isolated Docker network, never dev-MySQL,
one run each before/after):** `--testsuite=Feature`, 833 passed / 5 skipped / 0 failed identically
both times — **214.32s → 80.32s** (~62% reduction). SQLite locally: unaffected within noise (already
fast; the per-row cost that dominates on MySQL's real network/disk I/O barely registers in-memory).

**What was checked before trusting this** (do this again before touching this mechanism):
- **Tenant-context safety:** `EmailTemplate` uses `BelongsToOrganization`, whose `creating()` hook
  auto-assigns `organization_id` from `TenantFeature::currentTenant()` when unset. Seeding now runs
  at absolute process bootstrap — before any HTTP request, Filament tenant, or session exists — so
  `currentTenant()` deterministically returns `null` and every seeded template stays global
  (`organization_id = NULL`), identical to today's per-test behavior. `RolePermissionSeeder` and
  `VehicleTypeSeeder` have no tenant dependency at all (no `BelongsToOrganization`).
- **Idempotency:** all three seeders use `firstOrCreate`/`updateOrCreate` keyed on natural identity
  (permission name, role name, template key+language+organization_id, vehicle type slug) — required
  for a seeder invoked via `--seeder` to be safe to interact with migrations that seed the same
  rows (`2025_12_02_224732_seed_email_templates.php` and friends run first, as part of the same
  `migrate:fresh`; `EmailTemplateSeeder` then `updateOrCreate`s the same keys — same order as
  before, unaffected by running once instead of 833 times).
- **Tests that need a truly empty table** (fresh-install simulation) delete the reference rows
  themselves, inside their own per-test transaction — this still works unchanged, because the
  delete is scoped to that one test's transaction and rolls back afterward:
  `CreateOwnerCommandTest::test_it_seeds_roles_when_the_database_has_none()` explicitly
  `Role::query()->delete()` etc. before asserting `Role::count() === 0`. **Do not "fix" a test like
  this by weakening its assertion — the delete-inside-the-test pattern is the correct answer, not
  a workaround.**
- **Migration-pin tests** that assert exact row counts for a specific migration's rows
  (`OrderHandoverReturnEmailTemplateMigrationTest`, `RentalReturnReminderEmailTemplateMigrationTest`)
  are self-contained — they either compare against the already-migrated baseline (unaffected either
  way) or `DB::table(...)->delete()` and reseed inside their own transaction before asserting.
- **Non-`RefreshDatabase` test classes** (Unit tests, mostly) never seeded this data before and
  still don't — unaffected by construction (see mechanism above).

**Adding a new reference/lookup seeder:** add it to `TestReferenceDataSeeder::run()`'s `$this->call([...])`
list, keep it idempotent (`firstOrCreate`/`updateOrCreate`, never raw `insert()`), and confirm it
has no tenant-context dependency that would produce different rows at process-bootstrap time than
per-request time. **Do not** revert to seeding it from `Tests\TestCase::setUp()` via
`$this->artisan('db:seed', ...)` — that reintroduces the O(number of tests) reseed cost this
pattern exists to remove.

## Assertions

### Common Patterns
```php
$response->assertOk();              // 200
$response->assertCreated();         // 201
$response->assertNotFound();        // 404
$response->assertForbidden();       // 403
$response->assertUnauthorized();    // 401

$this->assertDatabaseHas('appointments', [
    'user_id' => $user->id,
    'status' => 'pending',
]);
```

## Factories

### Always Use Factories
```php
// GOOD
$user = User::factory()->create();

// BAD
$user = User::create(['name' => 'Test', ...]);
```

### States
```php
User::factory()->admin()->create();
User::factory()->unverified()->create();
```

## Test Coverage

- Aim for 80%+ coverage on critical paths
- Always test: Authentication, Authorization, Validation
- Run: `composer run test` before commits

### Never Weaken a Test to Pass It

Jedyna rzecz gorsza niż niezaliczony test to redukcja pokrycia testami.
NIGDY nie usuwaj/pomijaj/osłabiaj testu żeby uzyskać zielone CI — napraw kod
pod test, nie test pod kod. Jeśli test wydaje się błędny — zatrzymaj się i
zapytaj, nie modyfikuj go samodzielnie w ramach tego samego zadania.

## CI/CD Environment Rules

### CRITICAL: .env.testing chroni dev MySQL (NIGDY nie usuwaj!)

**Incident 2026-03-17:** `php artisan test` w Docker użył dev MySQL zamiast SQLite. `RefreshDatabase` zrobiło `migrate:fresh` na żywej bazie — utrata WSZYSTKICH danych.

**Przyczyna:** Docker OS-level env vars (priorytet 3) nadpisują phpunit.xml `<env>` tagi (priorytet 4).

**Rozwiązanie:** `.env.testing` — Laravel ładuje go ZAMIAST `.env` gdy `APP_ENV=testing`.

```
Priorytet env variables (od najwyższego):
1. config()->set() w kodzie testu
2. <server> tagi w phpunit.xml
3. Docker/OS environment variables  ← TU JEST DB_HOST=mysql
4. <env> tagi w phpunit.xml         ← TU JEST DB_CONNECTION=sqlite (PRZEGRYWA!)
5. .env.testing                     ← ZASTĘPUJE CAŁY .env (WYGRYWA!)
6. .env                             ← dev config (MySQL)
```

**NIGDY nie usuwaj `.env.testing`!** Bez niego testy ZNISZCZĄ bazę dev.

### CRITICAL: Tests MUST pass in CI environment

**CI Environment Differences:**
- Uses SQLite in-memory database (`.env.testing` + `phpunit.xml`) for `docker compose exec app php artisan test`
- The RELEASE GATE (`deploy-production.yml`'s "PHPUnit Tests" job) runs the SAME Feature suite
  against a real ephemeral **`mysql:8.0`** service, matching production's engine — see the
  "MySQL 8.0 gate" section below. A change that only passes on SQLite is NOT done.
- Uses `APP_LOCALE=pl` (configured in phpunit.xml)
- No Docker services (Redis may use `array` driver)
- `.env.testing` is committed to repo — provides safe test defaults

### Database Compatibility
```php
// GOOD: Use factories (works with any DB)
$service = Service::factory()->create();

// BAD: Use seeders in tests (may have DB-specific issues)
$this->artisan('db:seed', ['--class' => 'SomeSeeder']);
```

**When seeders are required:**
- Ensure they work with both MySQL AND SQLite
- Avoid MySQL-specific SQL (JSON columns, spatial types)

### Locale/Translations in Tests
```php
// GOOD: Check translation key or use app()->setLocale()
app()->setLocale('pl');
$this->assertStringContainsString('lokalizacja', $errorMessage);

// BAD: Assume locale without setting it
$this->assertStringContainsString('lokalizacja', $errorMessage);

// BETTER: Use translation helper
$expected = __('service_area.validation.outside_area', [...]);
$this->assertEquals($expected, $errorMessage);
```

### Before Pushing Feature Tests
1. Run `./vendor/bin/pint --test` - code style check
2. Run `docker compose exec app php artisan test` - tests in Docker
3. OR run tests with SQLite: `php artisan test` (requires pdo_sqlite)

## „Brak nowych migracji" NIE znaczy „niezależne od silnika" (2026-09-10, rc34)

Wdrożenie `rc34` padło na bramce przez **jeden** test, który asertował treść zapytania:

```php
str_contains($q['query'], 'from "locations"')   // ❌ tylko SQLite
preg_match('/from [`"]locations[`"]/', $q['query'])  // ✅ oba silniki
```

SQLite i Postgres cytują identyfikatory `"`, MySQL — `` ` ``. Filtr zaszyty na cudzysłowie nie
dopasował na bramce **niczego**, więc asercja „dokładnie jedno zapytanie" dostała **zero**.
Test nie tyle padł, co **przestał cokolwiek sprawdzać** na tym silniku — gorszy wariant, bo na
SQLite nadal świecił na zielono.

Autor świadomie pominął sprawdzenie na MySQL, uzasadniając to tym, że **nie dodał migracji**.
To prawda i to **nieistotne**. Właściwe kryterium nie brzmi „czy zmieniam schemat", tylko:

> **czy kod albo test dotyka czegokolwiek, co silnik może wyrazić inaczej.**

Znane w tym repo: cytowanie identyfikatorów, kolejność kluczy JSON, typ wyniku `SUM()`
(MySQL oddaje string), wiele `NULL` w UNIQUE, `ONLY_FULL_GROUP_BY`, niejawny COMMIT przy DDL,
brak egzekwowania FK przy `DROP TABLE` na SQLite, **kolejność wierszy bez `ORDER BY`**
(SQLite: kolejność wstawienia; MySQL: kolejność indeksu użytego przez `whereIn`). Cztery z nich
kosztowały już wdrożenie.

**2026-12-22, PR #331:** oba naraz — test z `'from "services"'` i lista wskazówek kategorii w
kolejności zwróconej przez silnik. Lokalnie zielono na SQLite, w CI (MySQL) 2 czerwone po 11 min.
Gdy kolejność wyniku widzi użytkownik, ustal ją w kodzie (tu: kolejność wyboru), nie w teście.
Przed pushem: `--filter` zmienionych testów na jednorazowym `mysql:8.0` w izolowanej sieci.

**Kolejność kluczy JSON:** MySQL oddaje kolumnę JSON z kluczami posortowanymi (krótszy klucz pierwszy,
potem bajtowo) i ze spacją po `:`/`,`; SQLite oddaje tekst bez zmian. Asercję na tablicy asocjacyjnej
z kolumny JSON pisz przez `assertSameJson()` (`Tests\TestCase`: sortuje klucze obiektów, zachowuje
kolejność list, typy porównuje ściśle - NIE `assertEquals`); surowy string JSON najpierw `json_decode`.

**Listowanie tabel:** na MySQL `Schema::getTables()` / `getTableListing()` / `getViews()` BEZ schematu
wymieniają tabele KAŻDEJ bazy na serwerze, nie tylko bieżącej. Pod `--parallel` to także bazy innych
workerów (`registro_test_test_N`) - tabela, która istnieje tylko tam (np. `service_availabilities`
odtworzona przez test rollbacku), trafia na listę i `select` na własnej bazie rzuca `42S02`.
Zawsze `Schema::getTableListing(Schema::getCurrentSchemaName(), schemaQualified: false)`.
Incydent: CI run 51019826770, `CatalogImportRevertTest::dumpAll()`. `Schema::hasTable()` jest bezpieczne.

**Praktycznie:** każda asercja na `DB::getQueryLog()`, każdy surowy SQL i każde porównanie
wyniku agregatu wymaga przebiegu na `mysql:8.0`, choćby zmiana nie tknęła bazy.

---

## MySQL 8.0 gate (`deploy-production.yml`) — what SQLite hides

The Feature suite ran against real `mysql:8.0` for the first time on 2026-08-15 (v0.13.0-rc11,
after PR #187 fixed the gate's DB image from `mariadb:10.11`) and immediately surfaced **27
failures that were invisible on SQLite** — 0 on `docker compose exec app php artisan test`, same
commit. Three genuinely independent mechanisms, none of them a MySQL "flakiness" issue:

**1. Raw `PRAGMA foreign_keys = OFF/ON` is SQLite-only syntax** — 1064 syntax error on MySQL.
Use `Schema::disableForeignKeyConstraints()` / `Schema::enableForeignKeyConstraints()` instead —
Laravel compiles the right statement per driver (`PRAGMA` on SQLite, `SET FOREIGN_KEY_CHECKS` on
MySQL). Grep for `PRAGMA` in `tests/**` before adding a new one.

**2. SQLite never enforces `ENUM`.** A fixture inserting a string outside a column's real enum
(`payments.status = 'verified'` when the migration declares `pending|success|failed|refunded`)
silently "works" on SQLite (stored as plain text, no constraint) and throws
`1265 Data truncated for column` on MySQL. Any `DB::table(...)->insert([...])` fixture bypassing a
factory must be checked against the column's REAL enum in its migration, not assumed correct
because it didn't crash — the codebase's real orders/order_items status columns are plain
`string()`, not enum, so this only bites the columns that genuinely are enums (grep
`$table->enum(` in `database/migrations/**` for the current list).

**3. `tearDown() { Mockery::close(); parent::tearDown(); }` inverts Laravel's own safe cleanup
order and can leak the per-test transaction on MySQL.** `Illuminate\Foundation\Testing\TestCase`'s
own `tearDown()` already calls `Mockery::close()` — but only AFTER
`callBeforeApplicationDestroyedCallbacks()` (which runs `RefreshDatabase`'s rollback), and inside a
try/catch that still lets `InvalidCountException` surface without skipping cleanup. A test file
that manually calls `Mockery::close()` FIRST, before `parent::tearDown()`, bypasses that ordering:
if a `shouldReceive(...)->once()` expectation goes unmet, `Mockery::close()` throws right there and
`parent::tearDown()` — the rollback — never runs. On SQLite this is harmless (no InnoDB-style
cross-connection row/gap locking). On MySQL the whole per-test transaction is left open on an
abandoned connection, holding locks on whatever rows that test's own body touched, until PHP's GC
eventually reclaims the leaked Application container — which can take longer than one MySQL
`innodb_lock_wait_timeout` (default 50s). Every OTHER RefreshDatabase test that needs one of those
same rows in the meantime — any class, unrelated to the one that leaked — blocks for the full 50s
before itself throwing `SQLSTATE[HY000]: 1205 Lock wait timeout exceeded`, cascading for several
tests in a row. At the time this was found (2026-08-15), `RolePermissionSeeder`'s ~150 rows were
reseeded inside every single test's own transaction via `TestCase::setUp()`, which made
`permissions.name = 'settings.manage'` — the first row that seeding wrote — a guaranteed universal
collision point, so a leak anywhere cascaded to nearly the whole suite. PR #192 (2026-08-16) moved
that seeding to run exactly once per process, before any test's transaction begins (see "Reference
data seeding" above) — a leaked transaction today only blocks tests that happen to touch the same
rows the leaking test's body did, not automatically every RefreshDatabase test in the run. The
underlying rule is unchanged either way. **Never write a custom `tearDown()` that calls
`Mockery::close()` yourself** — the base class already does it, correctly ordered; if you need
extra teardown logic, put it in a method Laravel calls via `setUpTraits()`'s `tearDown{TraitName}`
convention, not a raw override that runs before `parent::tearDown()`.

The actual TRIGGER for #3 in this incident was unrelated to MySQL itself: `deploy-production.yml`'s
"Run PHPUnit tests" step set `QUEUE_CONNECTION: redis` / `CACHE_DRIVER: redis` / `CACHE_STORE:
redis` (inherited unvalidated from the workflow's very first commit — this job had literally never
run before), overriding `.env.testing`'s deliberate `sync`/`array` defaults that hundreds of
existing tests are written against (see e.g. `ProcessRentalReturnRemindersJobTest`'s own docblock).
Under `redis`, every `ShouldQueueAfterCommit` notification dispatch just sits unprocessed in Redis
instead of running synchronously inside the test — `EmailSend::where(...)->firstOrFail()` throws
`ModelNotFoundException`, a `Mockery::mock(EmailService::class)->shouldReceive('sendFromTemplate')
->once()` sees 0 calls, etc. Fixed by making that step's queue/cache vars match `.env.testing`
(`sync`/`array`) — this job only legitimately needs to override `DB_*`, to point at the ephemeral
MySQL 8.0 service instead of SQLite. Test suites should be deterministic; if a real Redis-queue
integration test is ever wanted, it should be a small, explicitly-scoped test, not the default
queue driver for the entire Feature suite.

**Two more failures were pre-existing SQLite-vs-MySQL environment-parity gaps in the tests
themselves, not the mechanisms above** — `OrganizationSingletonLockMigrationTest` hardcoded
`assertSame('sqlite', DB::connection()->getDriverName())` when the actual invariant under test
("column absent when `TENANT_SLUG` is unset") holds on any driver; and
`TenantProvisioningGuardsTest::test_assert_passes_when_slug_and_database_agree` set `TENANT_SLUG`
via `config()->set()` at runtime, which can never retroactively trigger the singleton-lock
migration's own `shouldLockSingleton()` guard (mysql + tenant_slug already set at **migrate** time)
in a harness that migrates once, before any test runs — fixed by adding the column directly in the
test, matching what the real migration would have built.

**Full incident + fix**: `.claude/rules/ci-cd-troubleshooting.md` → "Incydent 2026-08-15" and the
one directly above it (DB engine). Before adding a NEW raw `DB::statement()`/fixture-with-a-status/
custom `tearDown()` to any Feature test: check this list first.

## Walkthrough tests — the layer that catches what hypothesis tests miss

Every other test in this repo verifies a **hypothesis about new code**. Nothing walked the existing
system asking "does the ordinary thing still work". In one session four blockers shipped past
**1589 green tests** and were found by clicking: two unscoped `unique` slug rules that made records
unsavable, a save that inflated stock on every click, and an FK that made services undeletable.

All four would have been caught by two generic assertions, neither of which needs a browser:

- open an **existing** record and save it with **zero changes** → no validation errors, and the
  record is **byte-identical** afterwards
- create a fresh record and **delete** it → succeeds

`PanelWalkthroughTest` (~9 s) and `StorefrontWalkthroughTest` (~2 s) live in the default suite.

### Non-negotiables — remove any of these and the layer stops working

**Enumerate, never list.** `Filament::getPanel('admin')->getResources()` returns 35 resources; the
panel walkthrough iterates them. A resource added in a future phase is covered without anyone
writing a test. The moment someone converts this to a hand-written list, it starts rotting.

**Two tenants seeded IDENTICALLY, through the real onboarding path** —
`ProvisionTenantOrganization` + `SeedEquipmentRental`, not factories with random data. The seeder
gives every tenant the same catalogue, so slugs **collide across tenants by construction** (measured:
13 services, 7 rental categories). That collision is what made the slug bugs blocking. A test tenant
built from `Organization::factory()` with faker data reproduces none of it and proves nothing.

**Compare attributes before and after, not just "no exception".** The `metadata.specs` data-loss bug
(seeder writes a dict, the form's Repeater expects a list of rows, a no-op save destroys 24 services'
technical specs) is invisible to any test that only asserts the save succeeded.

**Assert content, not status.** A CMS page returning 200 while rendering nothing is a false green.

**Every walkthrough must be falsifiable, and the proof belongs in the report.** Break the thing on
purpose, watch it go red, revert, confirm a clean `git diff`. `StorefrontWalkthroughTest` was proven
by dropping the tenant scope in `ServiceController::index()` (violations 2 → 4, listing count
13 → 26). A walkthrough that has never been seen to fail is decoration.

**Exemptions are explicit and justified, one reason per entry.** A resource that legitimately cannot
be deleted (legal record, `restrictOnDelete`, a Phase-1 guard like "never delete the last location")
is skipped with the reason written down. Better: a runtime self-check that raises a violation if the
exemption's precondition stops holding — e.g. `canViewAny()` starting to return true for a tenant
admin — so a stale exemption fails loudly instead of silently skipping a resource forever.

### Storefront layer: use the real middleware, not a bind override

`TenantBrandNameRegressionTest`'s pattern (binding a fake `ResolveTenant`) **cannot be used here**.
Swapping the class out means the request never travels the real middleware ordering — and that
ordering is exactly where the cross-tenant leak lives: `SubstituteBindings` is in Laravel's default
`web` group, which always runs **before** route middleware, so `{service:slug}` binds a record
**before** `ResolveTenant` has set either `request->attributes('tenant')` or the
`tenant_resolution_attempted` marker that `BelongsToOrganization`'s fail-closed branch depends on
(`app/Traits/BelongsToOrganization.php:56`, `ResolveTenant.php:34`). Drive real `Host` headers
through the real stack, or the leak stays invisible.

### Scope boundary that keeps this honest

The delete step creates its record through Eloquent, not by filling ~21 structurally different
Filament create forms. Hand-mapping valid data for nested repeaters and conditionally-required
fields multiplies the file and introduces the worst noise class there is — "the harness's own
guessed data was invalid" masquerading as a bug. The create step's only job is handing delete
something to work with; the blocker class this layer targets is entirely an edit-time concern.

## tests/Browser (Pest v4 real-browser E2E)

> **Status 2026-08-29: the suite runs but FAILS.** `SmokeTest` reaches the login form in ~8 s and
> then stays on `/admin/login`; the in-process server throws a message-less `HttpException` — the
> signature of `RequireTenant`'s `abort_unless(..., 404)`, i.e. the tenant does not resolve for the
> login request. Ruled out by measurement: missing Playwright binaries (Chromium **is** in the image
> at `/opt/playwright-browsers`, see below) and a non-`active` `lifecycle_state` on the fixture
> (the column defaults to `active`). Prime suspect is the pest#1734 host workaround, since it is
> exactly about Host resolution. Tracked separately — until it is fixed, these seven files protect
> nothing while looking like they do, which is worse than not having them.


- In-process server (`LaravelHttpServer`) — Playwright/Chromium hit the app in the SAME PHP process, no `artisan serve`.
- `SESSION_SECURE_COOKIE=false` in `.env.testing` — plugin forces `http://`; `true` silently drops cookies.
- Filament login rate-limits at 5/min per IP, array cache is per-process → leftover hit 429s next test's login — `Cache::flush()` first.
- Only `grent`/`qatest` slugs resolve to `127.0.0.1` in `/etc/hosts` — other slugs fail at DNS, not app logic.
- Selector gotcha: Filament ids are the dotted statePath (`id="form.email"`). Bare `"form.email"` parses as CSS `tag.class` and hangs — always `fill('[id="form.email"]', ...)`.
- **Cross-subdomain tests must set `session.domain` explicitly.** `.env.testing` leaves it unset, so Laravel issues a host-only cookie that never travels to another tenant's subdomain — a "tenant A's admin is rejected on tenant B" test would then pass because the browser sent no credentials at all, not because anything defended. Real deployments use a wildcard (`.env.staging.example`), which is the precondition VULN-003 is about. `TenantIsolationTest` forces `session.domain` in `beforeEach` for exactly this reason.
- **One browser context per test.** Opening a second while the first is alive deadlocks the process — no exception, no timeout, no output, just a hang, because the AmpHttp server and the Playwright client share one PHP process and cooperate on fibers. To switch users, drive the real logout form and log in again (see `EmployeeCreationTest`). Note this is NOT needed for multi-tenant assertions: the tenants live in the database, one session sees them all.
- Chromium is baked into the image at `/opt/playwright-browsers` (`PLAYWRIGHT_BROWSERS_PATH`), NOT `~/.cache` — `.:/var/www` would shadow anything under the project dir, and a container-local install dies on the next `build`. The version is derived from `package.json` at build time, so **bumping `playwright` there requires `docker compose build app`** — skip it and you get a misleading "Executable doesn't exist", not a version warning.
- **pest#1734 workaround (open upstream, no vendor patch):** `LaravelHttpServer` builds every request from a hardcoded `127.0.0.1` URL — the SERVER bag never gets the real tenant Host, only the HEADERS bag does. Livewire's `PersistentMiddleware::makeFakeRequest()` rebuilds headers FROM the server bag on every `/livewire/update`, so `ResolveTenant` sees `127.0.0.1` and redirects to root. Fixed by `App\Http\Middleware\Testing\PestBrowserHostBugWorkaround`, prepended to the GLOBAL stack ONLY under `APP_ENV=testing` (`bootstrap/app.php`) — dead everywhere else. Mechanism in the class docblock. Delete both once pest/pest#1734 ships upstream.

## tests/Concurrency (two-connection oversell race, MySQL only)

`kontrakt-dostepnosci.md` Zasada 6 ("dowód, nie deklaracja"): every other oversell test in this repo
(`tests/Unit`, `tests/Feature`) is sequential and runs on SQLite — it would still pass with the lock
discipline in `CartService::convertToOrder()` completely removed, because SQLite has no InnoDB-style
row locking to defeat. The test files in `tests/Concurrency/` (cart checkout, location change, branch switched off, first unit, unit move, branch delete, branch close) are the
only tests in the repo that
actually prove the locks do something, using two real OS processes (two real InnoDB sessions) against
a throwaway `mysql:8.0` container — never `registro-mysql`, the dev database.
Create the second process's data BEFORE the first one starts: an INSERT with a foreign key to a locked
product waits too, so the race never happens. Assert that the two overlapped (`started_at` of B before
`finished_at` of A), or a green result proves nothing.

**Run it:**

```bash
bash scripts/test-concurrency.sh
```

Provisions a uniquely-named `mysql:8.0` container on `app_registro`, points `php artisan test
--testsuite=Concurrency` at it via explicit `-e DB_*` overrides, and destroys the container
afterward (`trap cleanup EXIT`, survives a failing run). Excluded from `phpunit.xml`'s
`defaultTestSuite` (same precedent as `tests/Browser`) — a plain `php artisan test` or a manual
`--testsuite=Concurrency` without the script skips every test immediately, with a message pointing
back here, rather than silently passing on SQLite or (worse) resolving to the dev connection.

**A deadlock test stops one side BETWEEN its two locks.** Holding a whole finished operation open
only proves waiting: the lock-order cycle never forms and the test stays green on broken code. Prove
each race test on a deliberately broken copy (lock removed, order reversed), as
`OrderCancelRaceTest` was.

**Mechanism:** `tests/Concurrency/Support/probe.php` is a standalone bootstrap script (same two
lines as `artisan`), spawned via `proc_open()` — a single synchronous PHP process cannot hold one
transaction's lock while a second transaction blocks on it, so true concurrency needs two real OS
processes, not two named connections in one process. Coordination is by FILE SIGNAL + injected
delay, never a guessed sleep: a `DB::listen()` hook in the probe fires the instant its own
transaction issues the `Service::lockForUpdate()` query CartService always issues first, touches a
`--ready-file`, then holds the transaction open for `--delay-ms` before letting the query return.
The orchestrating test waits for that file before starting the second probe — deterministic, not a
timing race (`feedback_verify_the_right_axis` / `feedback_no_machine_thrashing`: no `for` loop
running this N times and hoping).

**Measured result (2026-08-27, throwaway `mysql:8.0`, same scenario — two checkouts racing the last
unit of an overlapping-dates rental — each broken variant applied for one run then reverted, `git
diff` on `app/` clean afterward):**

| Variant (`CartService.php` ~213-229) | Result |
|---|---|
| unmodified (both `Service::lockForUpdate()` **and** `forUpdate: true`) | no oversell — exactly one order created, confirmed twice |
| `forUpdate: true` → `forUpdate: false`, lock kept | **oversell** — both checkouts succeeded, two orders for one unit |
| `Service::lockForUpdate()` → plain `findOrFail()`, `forUpdate: true` kept | no oversell — one order created, confirmed twice (deterministic, not luck) |

**Since 2027-01-01** `convertToOrder()` locks all products of the cart first, before the branch. To repeat the
third row, remove that query AND the one in `judgeLines()`; removing one leaves the products locked. Putting the
products after the branch again gives `1213 Deadlock found` in `BranchSwitchedOffRaceTest` (measured twice).

**Verdict — narrower than the docblock's "both required" framing:** for this exact scenario,
`forUpdate: true` (the locking read on `rentals`/`order_items`) is the layer that actually closes
the race; removing it reproduces the oversell every time. `Service::lockForUpdate()` measured as
**not** the closing mechanism here — most likely because MySQL's own next-key/gap locking on the
`FOR UPDATE` range scan over `order_items`/`rentals` already serialises concurrent inserts into the
same overlapping date range, independent of any lock on the `services` row. This does not mean
`Service::lockForUpdate()` is provably useless in general — it wasn't re-tested against the
multi-item/deadlock-ordering scenarios kontrakt-dostepnosci.md Zasada 4 also cites as its
justification — only that THIS harness's two scenarios don't depend on it. Zasada 4's own text
already frames it as a deliberate over-serialisation trade paid for "zero ryzyka regresji", so this
finding doesn't call for removing it — it calls for not citing it as THE thing this specific harness
proves.

**Fixtures need `customer_first_name`/`customer_last_name`** — `orders.customer_first_name` is
`NOT NULL` on MySQL; the existing SQLite suite never caught this because SQLite doesn't enforce it,
same class of gap as the "MySQL 8.0 gate" section above.

**Scope note:** no per-location scenario — locations don't exist yet (Faza 4 of the multi-location
plan), so `getAvailableQuantity()` has no `$locationId` to race on today. Add one alongside that work.

## Shell tests (`scripts/server/**`)

`scripts/server/*.sh` (apply/deploy/sync-certificate/tenant-check/tenant-backup)
have their own suite, separate from PHPUnit — plain bash, no bats (not
installed, and this project forbids adding a new package-manager dependency
for it). Run with:

```bash
bash tests/shell/run.sh
```

Runs in ~17 s. Most of it is offline; four cases start real containers because
the property they guard is not decidable by inspecting the file alone:
`19_nginx_*` (`nginx:1.25-alpine`, `--network none`, `nginx -t` — nginx still
starts when no upstream container exists; its regex predecessor missed a
trailing-space variant and an `upstream {}` block, the latter unfixable by
the recommended fix), `30_deploy_production_db_engine_matches_prod.sh`
(`mysql:8.0` + a `mariadb:10.11` negative control — the CI test gate's DB
engine must actually accept the JSON-operator syntax production's migrations
use, not just be *named* the same as production's compose file),
`31_redis_hardening_survives_existing_appendonlydir.sh` (`redis:7.2-alpine`
against a volume with a REAL, organically-created `appendonlydir` — a
hand-written directory inherits the shell's own umask and never reproduces
the 0700 permission bits `v0.13.0-rc12` actually crashed on; extracts the
compose file's real `cap_add` list rather than hardcoding it, with the old
SETUID+SETGID-only spec as a negative control that must reproduce `find:
./appendonlydir: Permission denied` verbatim), and
`37_horizon_storage_public_mount.sh` (`alpine:3`, a real named volume seeded
the way `app` actually writes it — a text match on "storage-app-public"
would pass the instant the string appeared in a comment, without proving a
container mounted at that exact path can see a file `app` wrote there;
negative control is a container with no mount at all, reproducing the exact
silent-failure symptom — ClickUp 123k99ct3za, `ci-cd-troubleshooting.md`).

Every other case is offline and instant, with no real Docker daemon/server/network —
every `docker`/`certbot`/`su`/`git`/`restic` call is a fake executable on
`PATH` that records its own invocation to a call log the test then asserts
on (see `tests/shell/lib/harness.sh`'s own header for the full reasoning,
including why extraction-from-the-real-file is used for functions that live
inside a script with top-level `set -euo pipefail` and cannot run standalone).

**A fixed shell bug in `scripts/server/**` gets a test in `tests/shell/cases/`
in the same change** — same rule as a PHP bug getting a regression test.
Assert on observable behavior (which command ran, with which arguments, what
was written to disk, what exit code) — never grep the script for a string; a
grep passes even when the behavior is broken and breaks on innocent
refactors. Full catalog of what's pinned today:
`app/docs/deployment/tenant-apply.md` → "Permanent regression suite".

`scripts/ci/pr-docs-only.sh` (decides whether `test.yml` may skip PHPUnit for a docs-only PR) is
pinned by case `53` the same way: the real script against a throwaway merge commit.

The PHPUnit shard splitter (`scripts/ci/test-shards.sh`) is pinned by case `54` (real tree, disjoint + union == suite,
mutants) and the `test.yml` gate / `if:` / matrix wiring by case `55` (executes the real gate script over its truth table).

## Laravel Pint (Code Style)

**CRITICAL:** All code MUST pass Pint before commit.

```bash
# Check code style (used in CI)
./vendor/bin/pint --test

# Auto-fix code style
./vendor/bin/pint
```

**CI runs `./vendor/bin/pint --test` in its own job (`lint`), alongside the PHPUnit shards.**
If Pint fails, the `PHPUnit Tests` gate is red even when every test passed.

---

## Naprawa przez unieważnienie cache'u — test musi ten cache NAPEŁNIĆ

Gdy poprawka polega na wyczyszczeniu jakiegoś cache'u (`Storage::forgetDisk()`,
`Cache::forget()`, `app()->forgetInstance()`), przypadek testowy, który tego cache'u
nie napełni, **przechodzi także po wycięciu poprawki** — czyli nie pilnuje niczego.

Konkret: `tests/Feature/TenantScopedStorageUrlTest.php`. Trzy z czterech testów przechodzą
również z usuniętym `Storage::forgetDisk('public')`. Dopiero czwarty
(`test_storage_url_uses_the_tenants_own_host_even_when_the_disk_was_resolved_before_the_request`)
resolwuje dysk **przed** wysłaniem żądania i dzięki temu czerwienieje.

Zasada ogólna: ustaw stan, który poprawka ma unieważnić, **zanim** wykonasz operację
pod testem. Potem zweryfikuj falsyfikowalność — wytnij poprawkę, test musi paść.

## Fabryka musi produkować dane zgodne ze SCHEMATEM, nie tylko z typem PHP

SQLite (`.env.testing`) **nie waliduje typów kolumn** — zapisuje dosłownie to, co dostanie,
także do kolumny zadeklarowanej jako `date` czy `time`. MySQL by to obciął albo odrzucił.
Fabryka niezgodna ze schematem produkuje więc w testach dane, **których produkcja nigdy
by nie zobaczyła** — i generuje fałszywe alarmy w każdym teście porównującym stan przed/po.

Zmierzone przypadki (2026-08-29, wszystkie naprawione):

| Fabryka | Generowało | Kolumna | Skutek |
|---|---|---|---|
| `RentalFactory` | `fake()->dateTimeBetween()` | `date` | test „pusty zapis zmienił rekord" — czas obcinany do `00:00:00` |
| `AppointmentFactory` | `fake()->time('H:i:s')` | `time`, cast `datetime:H:i` | normalizacja sekund przy każdym zapisie → fałszywe „przełożenie wizyty" |
| `LocationFactory` | `fake()->phoneNumber()` (`en_US`) | pole walidowane `->tel()` | losowe `data.phone`, bo locale dokleja rozszerzenie `x1234` |

**Zasada:** zanim uznasz, że test wykrył błąd produkcyjny, sprawdź `SHOW COLUMNS` na MySQL.
Wynik testu na SQLite jest przesłanką, nie werdyktem — **pierwszy** wiersz tej tabeli był przez
chwilę raportowany jako „cicha utrata danych na produkcji na module żyjącym na UAT",
a okazał się wadą fabryki. Rozstrzygnął to dopiero odczyt `SHOW COLUMNS`.

**Zasada druga:** fabryka generująca losowość w polu, które ma walidację, musi generować
w granicach tej walidacji. Losowy flake w teście niezwiązanym z edytowanym kodem to prawie
zawsze ten wzorzec — i prawie zawsze zostaje przypisany niewłaściwemu plikowi.

Konkret, wart zapamiętania: 2026-08-29 losowe `data.phone` (`LocationFactory`) zostało
**błędnie przypisane** zmianie w `ResolveTenant.php` — „zniknęło po `git stash` tego pliku".
Pojedynczy przebieg nie rozstrzyga przyczyny przy teście flaky. Zanim obwinisz jakikolwiek
plik: przeczytaj **treść asercji** (`data.phone` nie miało żadnego prawdopodobnego związku
ze `Storage::forgetDisk()`) i powtórz test na niezmienionym drzewie.

---

## Asercje, które psuje MySQL, a SQLite przepuszcza

Pierwsze dwie klasy kosztowały po jednym nieudanym wdrożeniu (rc26, rc27); trzecia i czwarta wyszły na bramce rc40 (run 42406133949):

**1. Kolejność kluczy w kolumnie `json`.** MySQL **normalizuje i przestawia** klucze obiektu
JSON przy zapisie; SQLite trzyma tekst dosłownie. `assertSame()` na zdekodowanej tablicy
asocjacyjnej jest wrażliwe na kolejność, więc test przechodzi lokalnie i pada na bramce
z diffem, w którym **wszystkie wartości są identyczne**, a różni się wyłącznie układ:

```
+  'unit' => 'W',        <- oczekiwane
   'label' => 'Moc',
-  'unit' => 'W',        <- otrzymane
```

Kolejność kluczy w obiekcie JSON **nie niesie znaczenia** i aplikacja czyta po kluczu.
Porównuj po rekurencyjnym `ksort()` obu stron (`assertSpecsMatch()` w
`NormalizeServiceSpecsMetadataShapeMigrationTest`; w testach katalogu wspólny
`assertSameJsonData()` w `Tests\Feature\Catalog\CatalogTestHelpers`), nie przez `assertSame()`
na surowym kształcie. To dotyczy także asercji „bajt w bajt" na surowym stringu `metadata` — na MySQL
taka asercja nie sprawdza tego, co deklaruje.

**2. `migrate:rollback --path` widzi wyłącznie OSTATNI batch.** Jeśli wcześniej w teście
cofnąłeś i ponownie zmigrowałeś jakąkolwiek migrację, wylądowała ona w nowym batchu — i każde
kolejne `--path` na innej migracji **po cichu nie robi nic**. Tabela zostaje razem ze swoim
kluczem obcym, a późniejszy `DROP` rodzica pada na MySQL z błędem 3730. SQLite tego nie
zauważy, bo nie egzekwuje FK przy `DROP TABLE`.

Jeśli test sprawdza `down()` konkretnej migracji, a nie kolejność rollbacku całego łańcucha,
otocz łańcuch `Schema::disableForeignKeyConstraints()` / `enableForeignKeyConstraints()`
i asertuj to, o co naprawdę chodzi.

**Realna kolejność rollbacku jest bezpieczna z innego powodu:** Laravel cofa
`batch desc, migration desc` (`DatabaseMigrationRepository.php:65-67`), więc migracja dziecka
z FK, mając późniejszą nazwę pliku, zawsze spada przed rodzicem. Tego **nie** trzeba
zabezpieczać w migracjach — ale `migrate:rollback --path` wycelowany w pojedynczą migrację
rodzica na MySQL padnie. Używaj `--step`.

**3. `select ... from sqlite_master` nie istnieje na MySQL** (rc40). Listę tabel bierz z
`Schema::getTableListing(schemaQualified: false)` (driver sam wie, skąd ją czytać).

**4. DDL w teście pod `RefreshDatabase` robi niejawny COMMIT** (rc40; `ALTER TABLE ... AUTO_INCREMENT`
w `catalog:import-revert --reset-auto-increment`). Zmierzone: organizacja, lokalizacja, user i
paczka tego testu zostały w bazie dla wszystkich kolejnych. Na MySQL podmień sam `executeAlter()`
seamem. `bindRevert()` to prywatny seam jednej klasy,
`tests/Feature/Catalog/CatalogImportRevertPostCommitTest.php` (anonimowa podklasa
`RevertCatalogImport`), nie wspólny helper; zapisz w stubie wywołania `[$table, $to]` i je
zasertuj, bo sam komunikat „cofnięty" pojawia się też, gdy ALTER nigdy nie poszedł.
Prawdziwy ALTER zostaw w `CatalogImportAutoIncrementMysqlTest` (`DatabaseTruncation`, baza `catalog_test_*`; poza CI, odpalany ręcznie na jednorazowym MySQL).

## Real disk under `--parallel`: one directory per test, never a shared `storage_path()`

`php artisan test --parallel` runs 8 ParaTest workers against the SAME `storage/`. `Storage::fake()` isolates a disk
per worker; a hardcoded `storage_path('app/tmp/...')` does not. Code that sweeps, lists or cleans a directory then
deletes or sees another worker's fixtures — a test that is green alone and red in the suite.
Incident 2026-11-24: `catalog:import`'s stale-scratch sweep (every run) deleted `CatalogImportRound3Test`'s
back-dated dir, and `CatalogImportHardeningTest`'s "scratch cleaned up" saw other workers' dirs. Fix: path from
config (`catalog_import.scratch_dir`, default unchanged), test sets `sys_get_temp_dir().'/x-'.bin2hex(random_bytes(6))`
in setUp and deletes it in `beforeApplicationDestroyed()`. Per TEST, not per worker (`ParallelTesting::token()`), so
nothing leaks from test to test either. Green alone + red in the suite = look for a shared directory first.

The reverse (red alone, green in the suite) after switching to a branch with another **framework version**: stale
compiled Blade views. `storage/framework/views` is not invalidated by a `composer install`; views compiled by 12.73
call `DynamicComponent::withBoundAttributes()`, which 12.66 lacks → 500 in every page using `<x-dynamic-component>`.
ParaTest workers compile into per-token dirs (`TestViews`), so the serial run sees it first. `php artisan view:clear` after every
branch switch that changes `composer.lock` (deploy scripts already run `optimize:clear`).

## Two requests in one test: `forgetScopedInstances()`

php-fpm builds a fresh container per request; the test app is reused. A `scoped` binding (`LocationContext`, which the
header reads) therefore serves the FIRST request's data again on the second — a deactivated branch kept showing in the
header while the page under test was right. Call `$this->app->forgetScopedInstances()` before each extra `$this->get()`
that follows a data change.

## Statyczne widoki paginacji przeciekają między testami (2026-12-27)

**Objaw:** testy linków paginacji (`RentalCatalogueSearchTest`, `RentalCategoryPageTest`) zielone same,
czerwone po `ServiceAreaWaitlistResourceTest` w tym samym procesie: zamiast linków `?page=2` jest
paginacja Livewire (przyciski `wire:click`).

**Przyczyna:** `SupportPagination` z Livewire przy `boot()` komponentu z `WithPagination` podmienia
statyczne `Paginator::$defaultView` / `$defaultSimpleView`, a przywraca je dopiero w `destroy()`.
Żądanie przerwane po drodze (403) zostawia `livewire::tailwind` do końca procesu. Resolvery ścieżki,
strony i query Laravel rejestruje od nowa z każdą aplikacją (`PaginationServiceProvider::register`),
tych dwóch statyków nie resetuje nikt. Produkcja bez wpływu (statyki w PHP-FPM żyją jedno żądanie).

**Zapobieganie:** `Tests\TestCase::setUp()` woła `Paginator::useTailwind()` (pilnuje
`PaginationViewsIsolationTest`) — nie powtarzaj tego w klasach; nadpisując `setUp()`, wołaj
`parent::setUp()`. Inny statyk biblioteki, który test może zostawić brudny, resetuj w tym samym miejscu.

**Uwaga na różnicę przebiegów:** `deploy-production.yml` puszcza `php artisan test --testsuite=Feature`
w JEDNYM procesie, a CI na PR dzieli pliki na shardy i procesy `--parallel`. Zielone CI nie dowodzi
braku przecieku stanu statycznego — może wyjść dopiero na bramce wdrożenia.

**Asercje „tego NIE ma na stronie” a Faker `pl_PL`:** krótki ciąg trafia w losowe dane („zł” w „Kozłowski”,
także z `company()`). Ustal wszystko, co strona drukuje (`StorefrontLocaleHttpTest` ustala też token CSRF).

## Okno akcji w Filament: nie `assertSee`

Treści okna (`modalHeading`, `modalDescription`) nie ma w HTML-u komponentu: `assertSee` pada, a `assertDontSee`
przechodzi zawsze. Po `mountAction()` / `mountTableAction()` używaj `assertMountedActionModalSee()` i
`assertMountedActionModalDontSee()`; przy „nie widać” dodaj jedno sprawdzenie, że okno w ogóle się otworzyło (2027-01-02).
