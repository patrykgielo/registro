---
paths:
  - "database/migrations/**"
---

# Database Migration Rules

## Tenant-Scoped Unique Constraints (CRITICAL)

**Any table with `organization_id` MUST use composite unique constraints that include `organization_id`.**
Single-column uniques on tenant-scoped tables break multi-tenant onboarding: vertical seeders inserting
records (e.g., service names, page slugs) fail when a 2nd tenant signs up with the same data.

```php
// ❌ WRONG — breaks multi-tenancy
$table->unique('name');                    // services_name_unique
$table->unique('slug');                    // pages_slug_unique

// ✅ CORRECT — scoped per tenant
$table->unique(['organization_id', 'name'], 'services_org_name_unique');
$table->unique(['organization_id', 'slug'], 'pages_org_slug_unique');
```

**Exception — globally unique by design (no organization_id):** `orders.p24_session_id`,
`payments.p24_session_id`, `email_sends.message_key`, `sms_sends.message_key`.

Incident 2026-06-29: 2nd equipment-rental tenant 500s on `UniqueConstraintViolationException`
at `services.services_name_unique`. Migration `2026_06_29_120000_fix_tenant_scoped_unique_constraints.php`
converted 9 constraints — but deliberately SKIPPED `email_templates`/`sms_templates` (NULL-org
global templates; composite unique would allow duplicate NULL-org rows since NULL is distinct
in unique indexes).

**Update 2026-08-08:** `email_templates`/`sms_templates` DO now use composite
`(organization_id, key, language)` — `2026_08_08_100001_scope_template_uniques_to_organization.php`
reversed the 2026-06-29 skip, because per-tenant template overrides need to coexist with the
global row for the same key+language. Safe only because both seeders (`EmailTemplateSeeder`,
`SmsTemplateSeeder`) were fixed in the same change to match `organization_id IS NULL` explicitly
on re-seed (`->withoutGlobalScope('organization')->updateOrCreate([..., 'organization_id' => null], ...)`)
— an unscoped `updateOrCreate` match on (key, language) alone would otherwise overwrite a
tenant's override or create a duplicate global row. If you add ANOTHER NULL-org-by-design table
with an `updateOrCreate` seeder, copy this pattern, not the old single-column unique.

## `Schema::hasTable()` wokół LISTY nazw tabel cicho pomija literówki (2026-11-07)

**Problem:** `service_area_waitlist` (l.poj.) nie miała `organization_id` — wszyscy tenanci
współdzielili jedną listę zapisów (imię, email, telefon, adres, GPS).
**Przyczyna:** `2026_03_08_000003` (i `…000004`) iterują po tablicy nazw tabel z guardem
`if (Schema::hasTable($t) && ! Schema::hasColumn($t, 'organization_id'))`. Lista miała
`service_area_waitlists` (l.mn.) — tabela nie istnieje, guard przepuścił to bez śladu; migracja
„udała się", a `organization_id` nie powstało. Wyszło dopiero po miesiącach, z ticketu.
**Naprawa:** `2026_11_07_110000` (kolumna + FK `cascadeOnDelete` + unique per-org) i `…110001`
(backfill tylko gdy w bazie jest dokładnie 1 organizacja, inaczej wiersze zostają NULL i kolumna
nullable — nigdy zgadywanie tenanta). Na gałęzi NULL migracja jest już „ran", więc NOT NULL
wymaga ręcznie napisanej migracji następczej po wyczyszczeniu sierot.
**Zapobieganie:** guard „pomiń, jeśli nie ma" wolno dać tylko tam, gdzie brak tabeli jest
LEGALNY (opcjonalny moduł). Dla listy, o której wiesz, że tabele istnieją, **zrób asercję, nie
skip**: `throw_unless(Schema::hasTable($t), new RuntimeException("Unknown table {$t}"))`. Nowa
migracja iterująca po liście nazw = test, który sprawdza każdą nazwę z listy przeciw
`Schema::hasTable()`. Przy review: każdą nazwę z takiej listy zestaw z `Schema::create('…')`
(`grep -ln "Schema::create('nazwa'" database/migrations/*`).

## Nowy `email_templates`/`sms_templates` key = też migracja danych (nie tylko seeder)

`EmailTemplateSeeder`/`SmsTemplateSeeder` biegną **tylko raz**, przy pierwszym provisioningu
tenanta (`ProvisionTenantCommand::runGlobalSeedersOnce()`, gated by `TenantProvisioningState`).
Dodanie nowego `TemplateKey` tylko do seedera nigdy nie dotrze do już-działającego stacku (UAT,
produkcja) — pierwsza wysyłka tym kluczem skończy się cichym „template not found" w
`failed_jobs`. Każdy nowy klucz MUSI dostać też osobną migrację danych:

```php
// Jawne exists(), nie insertOrIgnore(): indeks unikalny przepuszcza drugi wiersz z organization_id NULL,
// a poprawka wpisana w jeden z dwóch może nigdy nie trafić do maila (2027-01-02).
if (DB::table('email_templates')->where('key', 'nowy-klucz')->where('language', 'pl')->whereNull('organization_id')->exists()) {
    continue;                    // w pętli po językach
}
DB::table('email_templates')->insert([
    'organization_id' => null,   // global row only — never a tenant's own override
    'key' => 'nowy-klucz',
    'language' => 'pl',
    // ...
    'created_at' => now(), 'updated_at' => now(),
]);
```

`down()` usuwa WYŁĄCZNIE `WHERE key = 'nowy-klucz' AND organization_id IS NULL` — nigdy tenant
override tego samego klucza. Wzorzec: `2026_12_28_110002_*`. Starsze, jeszcze z `insertOrIgnore`, z testami:
`2026_08_12_120000_seed_order_handover_return_email_templates.php`,
`2026_08_14_160000_seed_rental_return_reminder_email_templates.php`,
`2026_08_16_120002_seed_order_accepted_offline_email_templates.php`.

**Wzbogacenie TREŚCI istniejącego już zasianego klucza** (nie nowy klucz — nowa zmienna w
body istniejącego szablonu) to inny wzorzec: exact-value `WHERE html_body = stary_tekst`,
NIGDY ślepy `UPDATE` — nadpisanie tenanta lub ręcznie zmienionego globalnego wiersza musi
zostać nietknięte. Wzorzec + testy: `2026_08_14_100000_fix_order_paid_pickup_html_separator.php`,
`2026_09_20_100000_enrich_admin_new_order_email_template.php`. **Pułapka wspólna dla obu
wzorców:** klucz zasiany WYŁĄCZNIE przez `EmailTemplateSeeder` (nie przez żadną migrację
bazową) nie istnieje jeszcze, gdy migracja danych biegnie podczas `migrate:fresh` w testach —
`--seeder` uruchamia się DOPIERO po wszystkich migracjach, więc `up()` dopasowuje 0 wierszy
(prawdziwy, niewidoczny z testu no-op) i cichy sukces zależy od tego, że `EmailTemplateSeeder.php`
ma już wpisaną docelową (wzbogaconą) treść wprost — inaczej świeże środowisko/testy dostają
starą treść, a nowy token (`{{payment_note}}` itp.) zostaje dosłownym tekstem w mailu.

## FK onDelete Policy — tenant lifecycle (Faza 5.2)

`organization_id` FK behaviour is **category-driven**, not uniform:

- **Legal records** (`orders`, `payments`, `tenant_payments`, `rentals`) → `restrictOnDelete`. Must
  survive org deletion for ≥5–6 yrs (Art. 112 VAT / Art. 70 Ordynacja). The DB FK is the last-resort
  backstop; `OrganizationObserver::deleting()` throws `OrganizationHasLegalRecordsException` first.
- **Staff link** `appointments.staff_id` → `nullOnDelete` (column made nullable). Preserves historical
  appointments when a staff user is deleted. NEVER `restrict` here — it would conflict with the 5.1
  guard that only blocks *future* appointments.
- **Ephemeral** (`carts`, `statistics_daily_snapshots`, `analytics_events`) → `cascade`/`null`. OK to drop.

Changing an existing FK onDelete = `dropForeign(['col'])` → (optional `->nullable()->change()` guarded by
`DB::getDriverName() !== 'sqlite'`) → re-add `->foreign()...->restrictOnDelete()`. Ref:
`2026_06_30_000001_fix_lifecycle_fk_constraints.php`, `2026_03_20_000001_fix_rental_service_fk_cascade_behavior.php`.
When making a column nullable in `up()`, do NOT blindly restore NOT NULL in `down()` — it fails if null
rows exist; leave nullable (safe superset) or resolve nulls first.

## Security First

### Never in Migrations
- Raw SQL without bindings: `DB::statement("DELETE FROM users WHERE id = $id")`
- Plaintext passwords or secrets
- Default passwords in seeds that might leak to production

### Always Use
- Parameterized queries: `DB::statement("DELETE FROM users WHERE id = ?", [$id])`
- Environment variables for secrets
- Faker for test data, not real data

## Naming Conventions

```
YYYY_MM_DD_HHMMSS_action_table_column.php

Examples:
2025_01_15_100000_create_appointments_table.php
2025_01_15_100001_add_status_to_appointments_table.php
2025_01_15_100002_modify_duration_on_appointments_table.php
```

## Column Best Practices

### Indexes
- Foreign keys: Always add index
- Frequently queried: Add index
- Unique constraints: Use `unique()` not just index

```php
$table->foreignId('user_id')->constrained()->onDelete('cascade');
$table->string('email')->unique();
$table->index(['status', 'created_at']); // Compound index
```

### Soft Deletes
- Use `softDeletes()` for important records (users, appointments)
- Consider retention policies for GDPR compliance

### Timestamps
- Always use `timestamps()` for created_at/updated_at
- Add `deleted_at` with `softDeletes()` if needed

## Lokalne uruchomienie migracji (CRITICAL)

**Migracja musi zostać uruchomiona lokalnie, ale NIE przez agenta.** Agent nie pisze do bazy
deweloperskiej (`agent-usage.md`): pisze migrację z `down()`, sprawdza ją testami na SQLite, a
zmianę schematu także przebiegiem `up()`/`down()` na jednorazowym `mysql:8.0` (niżej; tylko
poleceniem z karty zlecenia), i w punkcie 4 raportu wpisuje, że nie jest zastosowana lokalnie.
Hooki `post-merge` i `post-checkout` (niżej) robią `migrate` same, więc agent nie wykonuje
`git merge`, `git pull` ani zmiany gałęzi w katalogu, w którym te hooki działają. Lokalnie
uruchamia ją koordynator albo właściciel:

```bash
docker compose exec -T app php artisan migrate
```

**Dlaczego:** Filament form fields odwoluja sie do nowych kolumn. Bez migracji zapis rekordu rzuci `SQLSTATE[42S22]: Column not found`.

**CI/CD uruchamia migracje automatycznie** (`php artisan migrate --force`) na staging i produkcji — ale lokalnie trzeba to zrobic recznie.

**Incident 2026-01-31:** Dodano pola `hero_overlay_color`/`hero_overlay_opacity` do ServiceResource bez uruchomienia migracji lokalnie. Zapis uslugi zwrocil blad Column not found.

### Checklist po utworzeniu migracji:
1. Lokalnie uruchamia ją koordynator albo właściciel (agent tylko zgłasza to w raporcie): `docker compose exec -T app php artisan migrate`
2. Dodaj nowe pola do `$fillable` w modelu
3. Dodaj `$casts` jesli potrzebne
4. Sprawdz ze CI/CD uruchamia `migrate --force` (juz skonfigurowane)
5. Dodaj wzmiankeo migracji w release notes

---

## Indeks, na którym wisi FK, nie da się skasować (MySQL 1553, 2026-12-21)

`dropIndex()` indeksu zaczynającego się od kolumny z kluczem obcym (np. `organization_id`) przechodzi na SQLite, a na MySQL pada:
„Cannot drop index … needed in a foreign key constraint". Najpierw dodaj nowy indeks z tą kolumną na początku, dopiero potem
kasuj stary — i odwrotnie w `down()`. `renameColumn()` aktualizuje kolumny w istniejących indeksach, więc zmianę nazwy rób PRZED
dodaniem indeksu na nowej nazwie. Zmiana schematu = przebieg `up()`/`down()` na jednorazowym `mysql:8.0` (SQLite tego nie wykryje);
migracja danych z `down()` dla kolumn z samo-referencyjnym FK `cascadeOnDelete` musi najpierw odpiąć dzieci od kasowanych rodziców.

## Rollback Safety (CRITICAL — enforced automatically)

### Rules
- **MANDATORY:** Every `down()` must have a non-empty body. Empty body = blocked by `pre-commit` hook.
- **ALWAYS:** `Schema::dropIfExists()` not `Schema::drop()` — never fails on missing table.
- **Data-only migrations:** Cannot be reversed → use `throw new \RuntimeException('...')` explicitly. Sanctioned exception: an idempotent backfill of a derived value whose old values are unrecoverable and carry no information (e.g. `2026_09_10_090001_backfill_location_id_for_active_carts`, `2026_11_21_100000_backfill_rental_price_from_price_per_day`) may have a deliberate no-op `down()` that only calls `Log::info(...)` and documents why in its docblock — never a silently empty body.
- `MigrationRollbackTest` catches violations in CI before they reach develop.
- Manual audit: `php artisan migrations:check-rollback`
- Auto-run on merge/checkout: `.githooks/post-merge` + `.githooks/post-checkout` (activated via `composer install`)

### Patterns

```php
// Schema migration — always revert the column/table change
public function down(): void
{
    Schema::dropIfExists('appointments');
}

// Column change (nullable→NOT NULL): handle NULL rows FIRST or MySQL rejects the constraint
public function down(): void
{
    DB::table('users')->whereNull('password')->update([
        'password' => password_hash(\Illuminate\Support\Str::random(40), PASSWORD_BCRYPT),
    ]);
    Schema::table('users', function (Blueprint $table) {
        $table->string('password')->nullable(false)->change();
    });
}

// Irreversible data migration — explicit, never silent
public function down(): void
{
    throw new \RuntimeException('This migration is a data-only fix and cannot be rolled back safely.');
}
```

### Git Hooks Setup

Hooks live in `.githooks/` (committed to repo). They are activated automatically on `composer install`:
```bash
git config core.hooksPath .githooks
```

- `pre-commit` — rejects new migrations with empty `down()` (strips comments before checking), in the container that mounts the commit's directory
- `post-merge` — auto-runs `php artisan migrate` if migration files changed (main checkout only; never from a linked worktree, which shares the dev database)
- `post-checkout` — same but on branch switches only
