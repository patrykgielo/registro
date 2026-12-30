---
name: project-offer-phase2-links-menu
description: Offer phase 2 (2026-12-20, branch feature/offer-phase2-link-autosuggest) — link pointers `{type,id}` in `X_ref`, MenuItem + NavigationService merge, cms:relativize-links; Filament traps found
metadata:
  type: project
---

Phase 2 of "Oferta na stronie" implemented on `feature/offer-phase2-link-autosuggest` (not committed by me; coordinator commits). Tech doc: `app/docs/features/oferta-na-stronie/linki-i-menu.md`; spec + deviations: `faza-2-linki-i-menu.md`.

**Why it matters / non-obvious facts**
- Link stored as `X` (text/cache) + optional `X_ref` `{type,id}`; unreachable target => element NOT rendered (never `#`, never 500). `LinkFields::MAP` is the single list of link fields.
- Filament `Select` on an array-valued JSON key: default `OptionStateCast` nulls non-scalars on hydrate, so the pointer vanished on first save — needs a custom `LinkRefStateCast`. Found by the "open and save unchanged" test, not by validation tests.
- In this Filament version `dehydrated(false)` fields ARE still validated (`isValidatedWhenNotDehydrated` defaults true); `preload()` options are fetched lazily (`getOptionsForJs`) on open.
- MySQL JSON columns return keys re-ordered (`id` before `type`): compare pointer arrays with `assertEquals`, not `assertSame`.
- NavigationService cache entry shape changed => new key `navigation.menu.v2.*`; `active` is computed per request (was frozen by the warming request) and cached hrefs are relative (were absolute, host of the warming request).
- Tooling: worktree files are only writable through wsl.exe scripts (python3 patches); `php artisan test --parallel` takes ONE path; `$this->seed()` / `run()` are TestCase methods — don't name helpers that way.
- `PanelWalkthroughTest` needs a fixture for every new Filament resource (existing + new record).

**How to apply:** new link field => `LinkPicker` + `LinkFields::MAP`; new Select over JSON array => StateCast + open/save-unchanged test; new resource => walkthrough fixtures + ResourceAuthorizationWiringTest list.
