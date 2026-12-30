# System Settings — Module-Aware Tab Visibility

**Implemented:** 2026-03-28, branch `feature/system-settings-module-tabs`

---

## Overview

`SystemSettings` (`/admin/{slug}/system-settings`) shows settings tabs conditionally based on
which modules are active for the current tenant. This mirrors the existing navigation-item gating
via `BaseResource.$module` + `Organization.hasModule()`.

**Principle:** if a module's nav items are hidden → its settings tab is hidden too.

---

## Tab → Module Mapping

| Tab | Required module | Always visible? |
|-----|----------------|-----------------|
| Ogólne | — | ✅ always |
| Booking | `bookings` | only time_slot / both tenants |
| System rezerwacji | `bookings` | only time_slot / both tenants |
| Map | `website` | only tenants with website module |
| Kontakt | — | ✅ always |
| Wygląd | — | ✅ always |
| Marketing | `website` | only tenants with website module |
| Email | `communication` | only tenants with communication module |
| SMS | `communication` | only tenants with communication module |
| CMS | `website` | only tenants with website module |
| Integrations | `website` | only tenants with website module |
| Checkout | `rentals` | only item_rental / both tenants |

---

## Default Modules per Industry

| Industry | Modules | Visible tabs |
|----------|---------|--------------|
| EquipmentRental | services, rentals, website | Ogólne, Map, Kontakt, Wygląd, Marketing, CMS, Integrations, Checkout |
| AutoDetailing | services, bookings, website | Ogólne, Booking, System rezerwacji, Map, Kontakt, Wygląd, Marketing, CMS, Integrations |
| GeneralServices | services, bookings, website | (same as AutoDetailing) |

Super-admins (no tenant context) always see **all 12 tabs**.

---

## Implementation

**File:** `app/Filament/Pages/SystemSettings.php`

```php
private const TAB_MODULE_MAP = [
    'booking'        => 'bookings',
    'booking_wizard' => 'bookings',
    'map'            => 'website',
    'marketing'      => 'website',
    'email'          => 'communication',
    'sms'            => 'communication',
    'cms'            => 'website',
    'integrations'   => 'website',
    'checkout'       => 'rentals',
];

private function isTabVisible(string $tab): bool
{
    $module = self::TAB_MODULE_MAP[$tab] ?? null;
    if ($module === null) return true;

    $tenant = TenantFeature::currentTenant();
    if ($tenant === null) return true; // super-admin sees all

    return $tenant->hasModule($module);
}
```

Each gated tab has `->visible(fn () => $this->isTabVisible('key'))`.

---

## CMS: privacy policy and terms pages

Two optional settings of the `cms` group, chosen in **Ustawienia systemowe -> CMS -> Dokumenty prawne w stopce**:
`cms.privacy_policy_page_id` and `cms.terms_page_id` (keys and logic: `app/Support/Cms/LegalLinks.php`).

- Only the organization's **own** row counts (`SettingsManager::getOwnForOrganization()`): a global row would hold
  another organization's page id. This applies to the form and to the footer.
- The Select offers this organization's pages, drafts marked; the helper text says when the chosen page is hidden.
  Saving refuses another organization's page. A deleted page loads as empty, so it never blocks saving the tab.
- The storefront footer links a page only when `LinkResolver` finds it reachable (own tenant, published). Otherwise
  there is no link and no container. No tenant on the host means no links.

---

## Defaults: the form shows what the application uses

A setting without a row in `settings` still has a value: the default the code falls back to. The form has to show that
value, because saving a tab writes every field of the tab, not only the changed one. When the form showed something
else, one unrelated save turned the default into a wrong stored value:

| Setting | Default used by the application | Written by a save before the fix | Affected |
|---|---|---|---|
| `checkout.settlement_offline_enabled` | on | off, when the shop had read the setting first | every company that had never saved the tab |
| `checkout.settlement_online_enabled` | on | off | every company that had never saved the tab |
| `checkout.offline_reservation_hold_hours` | 48 | empty, read as 1 hour | every company that had never saved the tab |
| `checkout.terms_label`, `rodo_label`, `withdrawal_label` | default consent text | empty: a consent checkbox without text | only installations without platform rows for them |
| `checkout.deposit_policy_note` | default note | empty | only installations without platform rows for it |
| `general.vat_rate` | 23 | empty, read as 0% | companies without a row, on saving the General tab |

`SettingSeeder` creates platform rows for the consent texts and the deposit note, so on a normal installation the form
showed those texts. It creates none for the payment methods, the hold hours or the VAT rate. A new company gets its own
VAT row at provisioning.

The four consent and note editors are given HTML: a default or a seeded text is plain, so `SystemSettings` wraps it in
`<p>` when it fills the form (`RichEditorHtml`), because not every libxml version does that while parsing.

There were two causes:

1. **The form was filled from stored rows only.** Filament ignores a field's `->default()` when the form is filled with
   an array, and a toggle turns a missing value into "off".
2. **`SettingsManager::getGlobal()` cached the default of whoever asked first.** For up to an hour every other caller got
   that value instead of its own default, so a check for "no row" (`get($key) === null`) stopped working.

The rules that follow from it:

- Each default lives in one place, `SettingsManager::DEFAULTS`, and is used both by the code that reads the setting and
  by the form (`allWithDefaults()`, on `SystemSettings` and `DesignHub`). A new setting that is "on" or non-empty without
  a row goes into that list; `->default()` on the field does nothing on these pages.
- The cache stores "no row", never a caller's default. The platform-wide cache key changed name, so defaults the
  previous code cached there are not read after a deploy. Company keys kept their name and the "no row" mark kept its
  text, so their old entries are still understood.
- The online payment toggle shows what the company chose. Whether Przelewy24 is configured decides only what the
  checkout offers.
- A blank VAT rate means 23%, a blank reservation time means 48 hours, and a blank consent text means the default text.
  This also repairs rows saved blank before the fix. A stored VAT rate of 0 stays 0. A blank deposit note stays blank:
  the note is optional and a company may want none.
- A stored "off" is always respected. Rows written wrongly before the fix cannot be told apart from a deliberate choice,
  so they are not changed; the company turns the method back on in the Checkout tab.

---

## Adding a New Settings Tab

When adding a new tab that belongs to a module:

1. Add the tab key → module mapping to `TAB_MODULE_MAP`
2. Add `->visible(fn () => $this->isTabVisible('your_key'))` to the tab
3. Update the table above in this doc

---

## Super-Admin Permission Analysis (2026-03-28)

Findings from codebase audit — known limitations, not yet addressed:

| Issue | Impact | Priority |
|-------|--------|----------|
| Roles are global (not per-tenant) | Changing admin role permissions affects ALL tenants | Future sprint |
| `communication` module bundles email + SMS | Can't enable one without the other | Low — split if needed |
| No audit trail for permission changes | Security gap | Future sprint |
| Feature flags not Spatie-gated | Minor inconsistency | Low |

These are **out of scope** for the current sprint. The module-toggle UI in OrganizationResource
(super-admin platform panel) already provides sufficient per-tenant control for the current phase.
