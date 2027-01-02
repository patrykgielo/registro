# Registro Documentation

## Architecture Overview

Registro to multi-tenant SaaS dla rezerwacji i wypożyczeń. Każdy tenant (Organization) działa na własnej subdomenie (`slug.registro.app`).

### Kluczowe koncepty

| Koncept | Opis | Pliki |
|---------|------|-------|
| **Organization** | Tenant — firma klienta z booking_type + industry | `app/Models/Organization.php` |
| **Industry** | Branża (equipment_rental, auto_detailing, general_services) | `app/Enums/Industry.php` |
| **BelongsToOrganization** | Trait izolujący dane per tenant (global scope) | `app/Traits/BelongsToOrganization.php` |
| **TenantFeature** | Helper sprawdzający feature flags per tenant | `app/Support/TenantFeature.php` |
| **TenantUrl** | Generator URL z subdomeną tenanta | `app/Support/TenantUrl.php` |
| **ResolveTenant** | Middleware rozwiązujący tenant z subdomeny | `app/Http/Middleware/ResolveTenant.php` |

### Tenant resolution flow

```
Request → nginx (*.registro.local) → ResolveTenant middleware
  → Extract subdomain from Host header
  → Find Organization by slug (cached)
  → Set on request attributes + app binding
  → Force request origin: URL::forceRootUrl() + filesystems.disks.public.url
                          + Storage::forgetDisk('public')
  → BelongsToOrganization global scope filters all queries
```

The origin-forcing step decides the host of every generated URL **and every file address**
on a shared stack. It does not run on the queue, in the scheduler or in CLI — see
[`guides/multi-tenancy-architecture.md`](guides/multi-tenancy-architecture.md).

### booking_type vs Industry

```
Industry (user-facing)          →  booking_type (technical)
─────────────────────────────────────────────────────────
equipment_rental                →  item_rental
auto_detailing                  →  time_slot
general_services                →  time_slot
```

Industry DERIVE'uje booking_type. Nie ustawiaj booking_type ręcznie.

### Feature flags & Modules

**Features** (boolean toggles): `settings.features.X` — priorytet: explicit > industry > booking_type
**Modules** (resource groups, Phase 6): `settings.modules.X` — priorytet: explicit > industry > booking_type

Modules gatują widoczność Resources w Filament, Features gatują pola w formularzach.

---

## Documentation Index

| Section | Lokalizacja | Opis |
|---------|-------------|------|
| **Architecture** | `architecture/` | Mermaid diagrams: panel/data isolation, infrastructure, tenant provisioning, request flow |
| **Analytics** | `analytics/` | Tech reference + client guide dla systemu analitycznego |
| **Features** | `features/` | Dokumentacja funkcjonalności |
| **Guides** | `guides/` | How-to guides i best practices |
| **Organizacja agentów** | [`organizacja-agentow/`](organizacja-agentow/karta-zlecenia.md) | Wzory pracy z agentami: [karta zlecenia](organizacja-agentow/karta-zlecenia.md), [raport wykonania](organizacja-agentow/raport-wykonania.md), [progi ryzyka](organizacja-agentow/progi-ryzyka.md), [pliki gorące](organizacja-agentow/pliki-gorace.md), [zasady produktu](organizacja-agentow/zasady-produktu.md), [pomiar pracy agentów](organizacja-agentow/pomiar.md), [jak agenci się uczą](organizacja-agentow/uczenie-sie.md) |
| **Karty obszarów** | [`obszary/`](obszary/README.md) | Mapa obszaru produktu do przeczytania przed pracą: granice, kluczowe pliki, niezmienniki z testami, kto dostarcza treść |
| **Decisions** | `decisions/` | Architecture Decision Records (ADR) |
| **Security** | `security/` | Review guide, protection patterns, history of fixed issues |
| **Legal** | `legal/` | GDPR assessments (analytics-gdpr-lia.md) |
| **Deployment** | `deployment/` | Deploy scripts, pre-deployment checks. **Start here for installing a tenant: [`deployment/instalacja-tenanta-od-zera.md`](deployment/instalacja-tenanta-od-zera.md)** — the operator path from an unprepared server to a working client, in Polish, one line of explanation per command. Signing in to the platform panel, for the owner: [`deployment/logowanie-do-platformy.md`](deployment/logowanie-do-platformy.md). What a server receives for a release: [`deployment/server-package.md`](deployment/server-package.md). Every other deployment doc is a deep-dive on one piece of it. |
| **Dependencies** | `dependencies.md` | External packages i wersje |

### Architecture

Mermaid diagrams, verified against current code — the reference set for "how does this actually
work," not just "how was it designed to work." See also `guides/multi-tenancy-architecture.md`
for the conceptual overview these deep-dive.

| Diagram | Plik | Covers |
|---------|------|--------|
| Panel Isolation | `architecture/panel-isolation.md` | `/platform` vs `/admin` split, authorization layering, the boundary behind VULN-003 and the EditOrder PII leak |
| Data Isolation | `architecture/data-isolation.md` | `organization_id` scoping end-to-end — `ResolveTenant` → `BelongsToOrganization` fail-closed scope |
| Infrastructure | `architecture/infrastructure.md` | Docker Compose topology across dev/staging/prod, real drift between the 4 compose files |
| Tenant Provisioning | `features/tenant-stack-provisioning.md` | `registro:tenant-provision` CLI → active tenant; automatic vs. manual `onboarding:seed-vertical`. (Old public self-serve wizard doc archived: `docs/archive/features/tenant-provisioning-wizard.md`.) |
| Request Flow | `architecture/request-flow.md` | Checkout sequence diagram (thin-controller pattern) + the sync/async queue boundary |

### Features

| Feature | Plik | Status |
|---------|------|--------|
| Onboarding & Registration | `features/onboarding-and-registration.md` | Phase 5 complete |
| Tenant-Stack Provisioning | `features/tenant-stack-provisioning.md` | CLI provisioning + singleton lock for dedicated per-client stacks |
| CMS Page Menu | `features/cms-page-menu.md` | Stable |
| Catalog JSON importer | `features/catalog-json-importer.md` | `catalog:import` / `catalog:import-revert` / `catalog:import-status`: all-or-nothing import of a rental catalogue from JSON, ledger-scoped revert |
| SVG logo sanitisation | `features/svg-logo-sanitization.md` | `SvgLogoSanitizer`: the one place uploaded SVG logos are cleaned (DesignHub + SystemSettings header/footer); fail closed; every caller pinned by a test |
| Section library (panel) | `features/section-library.md` | `SectionBuilder`: cards with pictures instead of the block picker, labelled list actions, which block types each public page prints |
| Content-grid visibility | `features/content-grid-visibility.md` | Block "Siatka treści": what the public sees per type, picker = renderer |
| Password reset flow | `features/password-reset-flow.md` | Entry from the `/admin` and `/platform` login screens; why not Filament's `passwordReset()` |
| SMS System | `features/sms-system/` | Stable |
| SEO Meta Tags | `features/seo-meta-tags.md` | Phase A complete (Post/Portfolio/Page/Service) |
| Order Handover/Return Protocols | `features/order-protocols.md` | Download-only PDFs, generated on demand |
| Customer profile: e-mail change and data download | [`features/profil-klienta-email-i-dane.md`](features/profil-klienta-email-i-dane.md) | What the GDPR file contains, the 3-per-hour limit with its own counter, one error bag per form |
| Customer account deletion (specification) | [`features/usuwanie-konta-klienta.md`](features/usuwanie-konta-klienta.md) | What is broken today, what disappears at once, what stays and for how long, delivery in three steps |
| Post-Login/Registration Return | `features/post-login-return.md` | `IntendedDestination` + `CustomerLandingUrl`, session-only (no `?redirect=`) |
| Lokalizacje / oddziały (multi-branch) | [`features/lokalizacje/`](features/lokalizacje/README.md) | **Fazy 0-2 zmergowane** (PR #227-#231): oddział jako encja + karta na stronie + stan magazynowy per oddział. **Fazy 3-9 wstrzymane** decyzją właściciela produktu do czasu weryfikacji testów pół-automatycznych |
| Oferta na stronie (sekcje algorytmiczne, linki, kategorie, rekomendacje, promocje) | [`features/oferta-na-stronie/`](features/oferta-na-stronie/README.md) | **Fazy 0–5 na UAT.** Faza 6: zapytania, kontakt i oddziały (6A–6D) zmergowane, opinie (6F) przed specyfikacją, pytania i odpowiedzi (6E) zrezygnowano; fazy 7–9 zaplanowane |

### Guides

| Guide | Plik |
|-------|------|
| Multi-Tenancy Architecture | `guides/multi-tenancy-architecture.md` |
| Booking vs Rental Models | `guides/booking-vs-rental.md` |
| Filament v4 Best Practices | `guides/filament-v4-best-practices.md` |
| Filament v4 Migration | `guides/filament-v4-migration-guide.md` |
| Filament v4 Components | `guides/filament-v4-component-architecture.md` |
| Filament v4 Widgets | `guides/filament-v4-widgets-guide.md` |
| CMS Layouts | `guides/cms-layouts.md` |
| Localisation (pl + en) | `guides/localisation.md` |
| Druga maszyna i Remote Control | `guides/druga-maszyna-i-remote-control.md` |
| Lokalny start na Windows/WSL2 (jedna komenda, keepalive, 502 po starcie, autostart) | `guides/lokalny-start-wsl.md` |
| Praca w kilku katalogach: kontener testowy na worktree, bramka jakości, `SKIPPED` | `guides/praca-w-kilku-katalogach.md` |
| ClickUp: skrypt zamiast konektora, życie zgłoszenia | `guides/clickup.md` |

---

## Multi-Tenancy Phases

| Phase | Status | Opis |
|-------|--------|------|
| 1. Foundation | ✅ Complete | Organization model, tenant isolation, Platform panel |
| 2. Feature Flags | ✅ Complete | hasFeature(), TenantFeature, conditional visibility |
| 3. Item Rental Models | ✅ Complete | RentalCategory, Service (item_rental), Rental |
| 4. Subdomain Resolution | ✅ Complete | ResolveTenant, auth flow, EnsureSuperAdmin |
| 5. Onboarding + Verticals | ✅ Complete | Industry enum, 3-step wizard, vertical seeders |
| 6. Module System + Security | ✅ Complete | Module gating, permission namespacing, tenant isolation |
| 7. Public Rental Booking | 🔲 Future | UI for item_rental tenants |
| 8. Marketplace | 🔲 Future | Root domain tenant listings |
| 9. Billing | ❌ Nie planowane | Brak subskrypcji, planów, triali i Stripe. Rozliczenie umowne: wdrożenie + dostęp (zwykle roczny) + wsparcie; płatności ewidencjonowane ręcznie (`TenantPayment`) |
| 10. Branding | 🔲 Future | Custom logos, colors, domains |

See `memory/phases-roadmap.md` for details.
