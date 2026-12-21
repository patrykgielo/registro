# Tenant Website Seeder (`onboarding:seed-website`)

## Problem

A freshly-provisioned tenant (`registro:tenant-provision`) has no CMS pages. The public root
(`/`) renders `home-fallback.blade.php` — a neutral "coming soon" placeholder, not a sales-ready
homepage — and the header/footer navigation is empty (menu items come exclusively from
published, `show_in_menu = true` `Page` rows — see `cms-page-menu.md`). For demos and real
onboarding this is a blocker: no company name, no product presentation, no working menu.

`onboarding:seed-website` is an **onboarding command, run once per new tenant by an operator**,
not part of `registro:tenant-provision`'s automatic flow (same reasoning as
`onboarding:seed-vertical` — see `onboarding.md`). It is intentionally **not** built on the
`demo:seed` framework: that framework hard-blocks production (`guardProduction()`) and requires
`config('demo.enabled')`, but new tenants are provisioned on production machines
(`APP_ENV=production`) — using it would make the command unusable exactly where it's needed.

## Usage

```bash
php artisan onboarding:seed-website {organization} [--force] [--dry-run]
```

- `{organization}` — numeric ID or slug.
- `--force` — required when the organization already has any CMS pages. Deletes **all** of the
  organization's pages (not just ones this command previously created — mirrors
  `onboarding:seed-vertical`'s purge semantics) and recreates them.
- `--dry-run` — preview only, no writes. Mirrors the real exit code (`FAILURE` if a real run
  would fail for lack of `--force`).

Follows the mandatory 5-part destructive-command pattern from `console-commands.md`
(dry-run / confirm gate / audit log / transaction+rollback / guard-before-purge).

## What it creates

Everything is read from the `Organization` (and its `Service` catalogue) **at run time** — no
hardcoded company name, industry, or product list. A second tenant never sees the first tenant's
name or products.

| Page | Slug | In menu? | Notes |
|---|---|---|---|
| Homepage | `strona-glowna` | No | `hero` + `text_block` (+ `content_grid` if the tenant has active services) + `feature_list` + `cta_banner`. Layout: `full-width` (see "Layout choice" below). |
| About | `o-nas` | Yes (header) | Always created — the one universal, industry-agnostic menu entry, so the menu is never empty even for tenants with no rental catalogue. |
| Rental link | — (a `MenuItem`, not a page) | Yes (header), only if `$org->supportsRentals()` | Menu entry pointing at the rental catalogue — see "Rental menu link" below. |

The homepage is registered as the tenant's homepage via the `cms.homepage_page_id` setting (see
"Setting write" below) — the same mechanism `PageResource`'s "Set as homepage" action uses.

## Pitfalls this command works around

### 1. `SettingsManager::set()` would leak the homepage globally

`SettingsManager::set()` targets `TenantFeature::currentTenant()?->id`, which is **always `null`
in a console command with no ambient tenant**. Calling it here would write
`organization_id = NULL` — a GLOBAL setting every tenant without their own override inherits —
silently making tenant A's homepage tenant B's homepage too. The seeder bypasses
`SettingsManager` entirely and writes the `Setting` row directly, scoped to the tenant, exactly
like `SeedOrganizationDefaults::seedSettings()` does:

```php
Setting::withoutGlobalScope('organization')->updateOrCreate(
    ['organization_id' => $org->id, 'group' => 'cms', 'key' => 'homepage_page_id'],
    ['value' => [$page->id]]   // scalars are always wrapped in an array for JSON storage
);
```

`SettingsManager::clearCache()` is private, so the seeder replicates its two cache keys manually
after every write/clear: `settings:tenant:{orgId}:cms:homepage_page_id` and
`settings:tenant:{orgId}:cms`.

**Test coverage:** `SeedWebsiteCommandTest::test_homepage_setting_is_organization_scoped_not_global`
asserts a tenant-scoped row exists AND that no `organization_id IS NULL` row for the same
group/key was created.

### 2. Layout choice: `full-width`, not `home`

`PageLayout::HOME` (`cms/layouts/home.blade.php`) looks like the obvious choice for a homepage,
but it only renders **6 of the 13** builder block types (`hero`, `content_grid`, `feature_list`,
`cta_banner`, `text_block`, `custom_html`) — any other block silently disappears, no error. The
seeder uses `PageLayout::FULL_WIDTH` instead, which renders through
`x-cms.partials.builder-blocks` (all 13 types) — the same path the one real configured page in
this codebase uses. The seeder only emits the 5 "advanced" block types anyway, so this is
forward-compatible if the seeder is ever extended with a basic block (`quote`, `two_columns`,
etc.) that `home` doesn't support at all.

### 3. `content_grid` with `content_type: 'rental_items'` is dead

`BuilderBlocks.php` references `content_type === 'rental_items'` for the "styl kart" field's
visibility, but `ContentGridResolver::CONTENT_TYPES` has no `rental_items` entry — using it
resolves to nothing, so the block renders nothing (`resolveItems()` returns an empty collection for an
unknown type). Product presentation on the homepage uses
`content_type: 'services'` with real `Service` IDs resolved at seed time
(`Service::visibleOnSite()` — active and, for time_slot, published; ordered by `sort_order`) — `RentalCategory` cannot be displayed by any block
in the resolver's registry at all; there is no way to present it except linking to
`/wypozyczalnia`.

### 4. Empty catalogue: the block is omitted, not seeded empty

If the tenant has zero visible services, the `content_grid` block is **not added** to `content`
at all (rather than added with `content_items: []`). Since 2026-10-04 a `content_grid` with nothing
visible renders nothing (no heading, no warning box), so the reason is simply that there is no point
storing an empty block — it is also not seeded when the only services are active-but-unpublished.

### 5. `--force` purge order: setting before pages — defense-in-depth, not a live necessity here

`PageObserver::deleting()` throws if the page being deleted is the organization's current
homepage. `purge()` clears `cms.homepage_page_id` **first**, then deletes the pages.

**Correction (2026-08-16 review):** the original version of this doc claimed this ordering was
*required* to avoid that exception firing on the very first `--force` re-run. That claim is false
for this command specifically, and was never verified before being written down — exactly the
kind of unverified mechanism-claim this project has been burned by before (see
`docker-compose.prod.yml`'s Redis `CHOWN` capability incident). Verified empirically instead:

`PageObserver` reads the homepage ID via `SettingsManager::get()`, which resolves the tenant
through `TenantFeature::currentTenant()`. In a console command there is no ambient
request/session/Filament tenant, so `currentTenant()` always returns `null`, `get()` falls through
to `getGlobal()` (`WHERE organization_id IS NULL`), and this codebase **never writes a global**
`cms.homepage_page_id` row (confirmed: `Setting::withoutGlobalScope('organization')
->whereNull('organization_id')->where('group', 'cms')->where('key', 'homepage_page_id')->exists()`
is `false` on the dev database). The guard's condition (`$homepageId && $homepageId ==
$page->id`) is therefore always false when this command runs it — **the exception this ordering
supposedly prevents cannot fire in this code path today.**

The ordering is kept anyway, as defense-in-depth: this exact `purge()` method would be reachable
from a future tenant-context caller (e.g. a Filament bulk action run from inside `/admin`, where
`currentTenant()` DOES resolve a real organization) — in that context the guard is live and the
ordering is genuinely load-bearing. `SeedWebsiteCommandTest::test_force_flag_reseeds_and_replaces_the_homepage`
only pins the end state (old homepage page gone, new one seeded, setting repointed) — identical
under either ordering — so it does not, and cannot, prove this dependency for the console path.

## Rental menu link (a `MenuItem`)

Since offer phase 2 the catalogue entry is a **`MenuItem`** (`label` "Wypożyczalnia", header, `position 0` - first in the header tree; "O nas" joins after it through its `show_in_menu` flag,
`url '/wypozyczalnia'`, `url_ref {catalogue, rentals}`), not a stand-in page, and the seeded hero / banner buttons carry the
same pointer (`/wypozyczalnia` → `catalogue:rentals`, `/uslugi` → `catalogue:services`). Only created when
`$org->supportsRentals()` is true (`auto_detailing`/`general_services` tenants get the universal `o-nas` entry only).
`purge()` (`--force`) deletes the tenant's menu items together with its pages, so a re-seed never stacks duplicates.

**Tenants seeded BEFORE this change** keep their stand-in page `wypozyczalnia` (`show_in_menu`, `menu_order 10`) — it still
works only because `/wypozyczalnia` is registered ahead of the CMS catch-all route, and nothing migrates it. When such a tenant
adds a catalogue menu item by hand, `NavigationService` drops the stand-in page as a duplicate (same address; the menu item
wins) — one entry, not two.

## Homepage placeholder (`home-fallback.blade.php`)

Fixed alongside the seeder: the placeholder previously showed the developer-facing English string
"Homepage Not Configured" / "Please configure homepage in admin panel." to every public visitor,
regardless of auth state. It now shows a neutral Polish "Strona w przygotowaniu" / "Wróć do nas
wkrótce." message; the existing `@can('viewAny', Page::class)`-gated "Skonfiguruj stronę główną"
CTA is unchanged (route logic in `routes/web.php` was not touched).

**Note found while fixing this (not fixed here — no `PagePolicy` exists):** `@can('viewAny',
\App\Models\Page::class)` has no registered policy for `Page` at all, so `Gate::check()` denies
unconditionally for every user, including real admins — the CTA is currently dead code for
everyone, not just anonymous visitors. Flagged for separate investigation.

## Known issue found, not fixed here

`NavigationService::getMenuItems()` caches under `navigation.pages.{$location}` —
**no tenant ID in the cache key.** The first tenant to hit `/` on a fresh cache populates
`navigation.pages.header`/`navigation.pages.footer` for **every** tenant for up to 30 minutes
(`Page::booted()`'s `saved`/`deleted` hooks only clear these two global keys, which happens to
paper over the bug on the *same* tenant's own edits — it does nothing for a second tenant reading
a first tenant's cached menu). This is a real cross-tenant content leak, pre-existing and
unrelated to this change; out of scope for this PR.
