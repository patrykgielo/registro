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
   `requiresModule`.
2. One picture `resources/svg/sections/{picture}.svg` (viewBox `0 0 200 120`).

A card for a **new block type** also needs the block in `BuilderBlocks`, a branch in the storefront
dispatcher(s), and the type listed in `SectionEditor` for every page that prints it
(`SectionRenderedTypesTest` fails otherwise). `SectionLibraryTest::pageCards()` lists the card keys.

`state` is laid over the block's own defaults key by key: `fill()` runs first, then the card's values.
A nested group such as `query` must be given whole (`BuilderBlocks::gridQueryDefaults()`).

## Which cards are offered

`SectionLibrary::available()` filters by:

- the types the public page of this editor prints (`SectionEditor::renderedTypes()`; the page layout or the
  product's service type decides),
- `superAdminOnly` (custom HTML),
- `requiresModule` and, for content lists, `ContentGridResolver::availableContentTypes()`.

Gating is on **cards only**. A block type is never hidden per tenant or role by the library, because a hidden
type drops stored sections out of the editor. Stored sections that the current layout does not print stay in
the list with the badge "Nie pokaże się na tej stronie".

`custom_html` keeps the `->visible()` it already had on the block type (super-admin only): a tenant admin does
not see a stored custom HTML section.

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

The pages do not share one dispatcher, so the lists differ:

| Page | Dispatcher | Prints |
|---|---|---|
| Page (default, full width, minimal), post, promotion, portfolio | `components/cms/partials/builder-blocks.blade.php`, `portfolio/show.blade.php` | all types |
| Page with the home layout | `components/cms/layouts/home.blade.php` | hero, content_grid, feature_list, cta_banner, text_block, custom_html |
| Rental product | `services/show.blade.php` | text_block, content_grid, image |
| Time-slot product | `services/show.blade.php` | text_block, content_grid, image, quote, cta, service_features |

## Untrusted input

The card key and the item uuid arrive from the browser. Both are checked (registry plus what is offered now;
the item must be a rendered item of this list); anything else changes nothing. The item header is markup built
in PHP: every piece of stored text goes through `e()`, including `aria-label` (Filament merges extra
attributes unescaped).

## Tests

`tests/Feature/Filament/SectionLibraryTest.php`, `tests/Feature/Cms/SectionRenderedTypesTest.php`.
The action modal is not part of the Livewire test HTML — assert on `getMountedAction()`.
