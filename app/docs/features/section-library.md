# Section library (panel)

The block editor of Pages, Posts, Promotions, Portfolio and Products. What a section **saves** is unchanged:
`content` is still a list of `{type, data}` blocks defined by `app/Filament/Support/BuilderBlocks.php`.
No migration; a stored page saved without edits keeps the same `content`.

## Parts

| File | Role |
|---|---|
| `app/Filament/Forms/Components/SectionBuilder.php` | Filament `Builder` subclass: hides the native picker, adds `addSection` / `insertSection` (slide-over), duplicate-below, delete with confirmation, labelled header actions, count line and empty state |
| `app/Filament/Sections/SectionLibrary.php` | The card registry, gating, and "which card does this stored block look like" |
| `app/Filament/Sections/SectionPreset.php` | One card |
| `app/Filament/Sections/SectionGroup.php` | Groups and their order |
| `app/Filament/Sections/SectionEditor.php` | The five editors and **which block types each public page prints** |
| `app/Filament/Sections/SectionGuard.php` | Server-side rule on the list: what the form does not render stays as stored |
| `app/Filament/Support/BuilderBlockSummary.php` | Header of a list item: picture, name, summary, badges |
| `resources/views/filament/sections/library.blade.php` | Slide-over content |
| `resources/js/section-library.js` | Search, group jumps, and opening/focusing a newly added section |
| `resources/css/filament/section-library.css` | Styles (imported by `admin.css`) |
| `resources/svg/sections/*.svg` | Card pictures |

A resource only says which editor it is and which blocks it has:

```php
SectionBuilder::make('content')
    ->editor(SectionEditor::Post)
    ->blocks(BuilderBlocks::allBlocks('posts'))
```

## Adding a card

1. One `new SectionPreset(...)` in `SectionLibrary::all()` — key, block type, group, business name, one
   sentence on when to use it, picture name, search synonyms, optional `state`, `superAdminOnly`,
   `requiresModule` (one module, or a list where any one is enough).
2. One picture `resources/svg/sections/{picture}.svg` (viewBox `0 0 200 120`).

`SectionLibraryTest::pageCards()` lists the card keys. When several cards share one block type, give each a
`matcher`: the item header takes the name and picture of the first card of that type whose `matches()` accepts
the stored data.

`state` is laid over the block's own defaults key by key: `fill()` runs first, then the card's values.
A nested group such as `query` must be given whole (`BuilderBlocks::gridQueryDefaults()`).

## Adding a block

| Place | What goes there |
|---|---|
| `BuilderBlocks::allBlocks()` (or its own class, like `CategoryBlocks`) | the form, built with `BlockShell` |
| `components/cms/partials/builder-blocks.blade.php` | one branch; also the list of narrow types when the block brings no container of its own |
| `components/content-blocks/{type}.blade.php` | the storefront view; it renders nothing when there is nothing to show |
| `SectionEditor` | the type, for every editor whose public page prints it |
| `SectionLibrary` + `resources/svg/sections/` | at least one card |
| `BuilderBlockSummary` | the fields used for the title, and badges that are true from the form state alone |

`SectionRenderedTypesTest` compares `SectionEditor` with what the pages really print, and
`ServiceFormEditCharacterizationTest::blockCases()` keeps the stored data unchanged through a save.

Form helpers: `BlockShell` (tabs, collapsed "Więcej opcji", `fallBackTo()` for a choice whose stored value is
missing or unknown), `VisualChoice` (radios with a picture and a text label), `CategoryPickFields`
(all / picked categories of the current tenant, with a server-side maximum). A `Toggle` needs no hydration hook
for a missing key: its cast turns it into `false`, so read switches in the block's data class and keep
`->default(true)` for new sections only.

## Category blocks

`category_tiles` and `product_tabs` read everything through `CategoryTilesBlock::fromData()` and
`ProductTabsBlock::fromData()` (`app/Support/Storefront/`); `null` means the page prints nothing. Both take the
tenant from `TenantFeature::currentTenant()`, require the rentals module and never trust stored ids.
The number of queries does not depend on the number of categories or tabs. The query in
`CategoryTiles::activeCategories()` must select `organization_id`: `Service::publicCategory()` compares it, and
without it every product link in the tabs points at the address for products without a category (404). The panel diagnosis
(`CategoryBlockDiagnostics`) is a scoped service, so one state is counted once per request.

`SectionTone` (`app/Support/Cms/`) reads the section background: `isDark` and `cardTheme` drive the older blocks
and the product tiles. The category blocks write their own text by `lightText` (dark solid or gradient, or a
photo under a dark overlay) and `textSurface` (neither light nor dark text reaches 4.5:1 all over, so the text
gets a white surface).

## Inquiry block

`inquiry_form` reads everything through `InquiryFormBlock::fromData()`; `null` (no `rentals` or `services` module)
prints nothing. The contact card comes from `ContactDetails::current()` (`app/Support/Storefront/`): selected branch,
then the active primary branch, then the company settings, never mixed, resolved once per request; from a branch it also prints whether it is open now. The contact bar and
the phone buttons do not use this rule: `ContactChrome` takes the phone and the hours separately. On a shared stack
only the company's own settings rows count, because the global row is the platform's address. Above 200 visible
products the equipment list is dropped. Form ids carry a random prefix: a modal and several blocks may share a page.

## Which cards are offered

`SectionLibrary::available()` filters by:

- the types the public page of this editor prints (`SectionEditor::renderedTypes()`; only a product's service type
  narrows them),
- `superAdminOnly` (custom HTML),
- `requiresModule` and, for content lists, `ContentGridResolver::availableContentTypes()`.

Gating is on **cards only**. A block type is never hidden per tenant or role by the library, because a hidden
type drops stored sections out of the editor. Stored sections that are not printed stay in
the list with the badge "Nie pokaże się na tej stronie".

`custom_html` keeps the `->visible()` it already had on the block type (super-admin only): a tenant admin does
not see a stored custom HTML section.

## Server-side guard for blocks the user does not see

`->visible()` on a block type only decides what the form shows. It is **not access control**: Filament
validates, dehydrates and sanitises only the entries whose block it renders, and writes every other entry of
the submitted list as it arrived.

`SectionGuard` (`app/Filament/Sections/`), a validation rule on `SectionBuilder` and therefore on all five
editors, closes this. The form processes the entries it renders. **All other entries, in their order, must equal
those stored in the database when the save request loads the record**; on a create page there are none. The order
of keys inside an entry and `1.0` versus `1` do not matter. Any difference is a validation error on the section
list and nothing is saved.

The guard relies on Filament giving a dotted item key a new one before it builds the fields, so that a rendered
key is never read as a nested path. `SectionGuardTest` fails if that stops.

- A tenant admin cannot add, change, remove or retype a custom HTML section. Saving a page that holds one, and
  moving, duplicating or deleting the sections around it, works as before.
- A super-admin renders every block, so only unknown or malformed entries fall under the guard. An unknown type
  already stored blocks nobody's save.
- The rule is implicit: a null or missing list is checked too, because saving it would delete stored sections.
- The guard protects content, not position: only forged state could move a section the user does not see relative
  to the others, and that adds no code.
- A list entry that is not an array stops Filament with an error before any rule runs; nothing is saved.
- If the platform administrator changes such a section while someone has the form open, that save is refused
  and a page refresh picks the change up.
- A new editor of `content` must use `SectionBuilder`. Writes that bypass the form (console import, seeders,
  maintenance commands) are not covered.

## A section the user does not see

It stays in the state, at its place, and is saved unchanged. Filament's own `moveUp`, `moveDown`, `reorder` and
`delete` work on the raw state (they accept its uuid, and a move of other sections pushes it to the end), so
`SectionBuilder` replaces all four: only a rendered uuid is accepted, and the rendered sections are permuted
among the places rendered sections already hold. The count line is built from the raw state: it mentions
sections "that only the platform administrator changes" and never calls such a page empty. The product heading
counts all stored sections.

## Item behaviour

- **Duplicate with an unsaved upload.** A `TemporaryUploadedFile` is deleted once stored, so the copy gets its
  own temporary copy (`withOwnUploads()`). Nothing is written to the content folders before the form is saved,
  only Livewire temporary files (their folder is on the public disk), and the copy is validated like the
  original. The copy's upload field looks empty until the save (FilePond gets no
  preview for a pending file), so the notification says so. A new pick in a single-file block field replaces
  whatever the state holds (`BlockStyling::keepNewestFile()`); in a gallery copy the hidden photos stay and
  new ones are added next to them.
- **Header summary** never falls back to a stored file name.
- **Failed save.** A section with a key in the error bag under `{statePath}.{uuid}.data` carries the chip
  "Uzupełnij pola".
- **"Wybierz elementy".** `content_items` is not live; the chip follows the browser state with Alpine
  (`$wire.$get`), so picking costs no extra request.
- **Rozwiń / Zwiń** are two buttons on one spot; `section-library.js` moves focus to the one that stays visible,
  and the pair has no CSS transition so it can take focus at once.

## Storefront dispatchers

| Page | Dispatcher | Prints |
|---|---|---|
| Page (every layout), post, promotion, portfolio | `components/cms/partials/builder-blocks.blade.php` | all types |
| Rental product | `services/show.blade.php` | text_block, content_grid, image |
| Time-slot product | `services/show.blade.php` | text_block, content_grid, image, quote, cta, service_features |

The home layout has no container, so it passes `contained` and the narrow blocks (image, gallery, video, quote,
cta, two and three columns) get their own. The portfolio page passes `portfolio`, which keeps its own quote and
button colours. A block without a string `type`, without an array `data` or without its main value is skipped,
and a block that prints nothing gets no wrapper (the dispatcher buffers each block). Its position in the tracking
attributes stays the stored one. A video is framed only for an `http(s)` address.

Stored values may have any shape: the dispatcher drops non-scalar values of the narrow blocks and, for the
other blocks, of the section settings (`$sectionSettings`); `section-wrapper` repeats this for the product page,
which does not use the dispatcher. A new narrow block with a list field must be exempted there.

## Untrusted input

The card key and the item uuid arrive from the browser. Both are checked (registry plus what is offered now;
the item must be a rendered item of this list); anything else changes nothing. The item header is markup built
in PHP: every piece of stored text goes through `e()`, including `aria-label` (Filament merges extra
attributes unescaped).

## Tests

`tests/Feature/Filament/SectionLibraryTest.php`, `tests/Feature/Cms/SectionRenderedTypesTest.php`,
`tests/Feature/Cms/BuilderBlocksDispatcherTest.php`, `tests/Feature/Cms/CategoryBlocksDataTest.php`,
`tests/Feature/Filament/CategoryBlocksEditorTest.php`, `tests/Feature/Storefront/CategoryBlocksRenderTest.php`.
The action modal is not part of the Livewire test HTML — assert on `getMountedAction()`.
