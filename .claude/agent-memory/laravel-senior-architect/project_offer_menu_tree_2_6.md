---
name: project_offer_menu_tree_2_6
description: 2026-12-21 offer phase 2.6/2.7 backend - menu as one tree per location (header/footer, depth 2), MenuTree draft contract, PageMenuSync, traps found
metadata:
  type: project
---

Branch feature/offer-phase2-link-autosuggest (worktree app-offer, PR #327): owner rejected the flat Menu view; approved mockup => one tree per location. Spec lives in `app/docs/features/oferta-na-stronie/faza-2-linki-i-menu.md` sections 2.6/2.7 (supersedes Decyzje 3-4).

- `App\Support\Cms\MenuTree` = draft contract (load/loadAll/describe/newNode/validate/save(drafts, ?revision)/revision/preview); `PageMenuSync` keeps `Page.show_in_menu` in step both ways; `NavigationService::resolveNodes()` is the ONE render rule for storefront and editor preview; cache key `navigation.menu.v3`.
- **Why:** tree is the single source; pages no longer merged.
- **Traps found:** `Model::wasRecentlyCreated` stays true on the instance for every later save (use `created` event, not `saved`); MySQL error 1553 when dropping an index that an FK relies on (SQLite hides it) - verified only by a throwaway `mysql:8.0` run; `RentalCategoryFactory` has only 8 unique names (faker overflow after 8 categories per test).
- **How to apply:** frontend agent builds the Filament editor page + one-field link picker on top of this contract; `MenuItemResource` is a transitional flat resource to be replaced.
