# SVG logo sanitisation (`SvgLogoSanitizer`)

**Status:** stable · **Code:** `app/Support/Media/SvgLogoSanitizer.php` · **Library:** `enshrined/svg-sanitize` ^1.1.1

## What it is

The one implementation that cleans an uploaded SVG logo before it becomes publicly reachable on the
`public` disk. Every logo upload field that accepts `image/svg+xml` calls it after storing the file:

| Caller | Field |
|---|---|
| `DesignHub::processLogoUpload()` | Design Hub logo |
| `SystemSettings` appearance tab, `saveUploadedFileUsing` | `appearance.header_logo` |
| `SystemSettings` appearance tab, `saveUploadedFileUsing` | `appearance.footer_logo` |

```php
$path = $file->storePublicly('settings/logos', 'public');

if ($mimeType === 'image/svg+xml') {
    app(SvgLogoSanitizer::class)->sanitizeStoredFile($path);   // disk defaults to 'public'
}

return $path;
```

## Behaviour

- `new Sanitizer` + `removeRemoteReferences(true)` per call (the library object is stateful).
- Clean result: written back over the stored file, same path.
- **Fail closed:** if the library returns `false` (not XML, DTD/entity declaration, non-SVG root, any
  internal error) **or** the result is empty/whitespace, the stored file is deleted first and
  `\Exception('SVG contains dangerous content')` is thrown. The constant is
  `SvgLogoSanitizer::REJECTED_MESSAGE`.
- A missing stored file is read as `''` and therefore rejected too.

The empty-result rejection was added when the three inline copies were merged (before, `sanitize('')`
returned `''` and an empty file was kept). Real uploads never hit it: a 0-byte file is not detected as
`image/svg+xml` and fails the raster magic-bytes check first.

## Rules for new upload fields

- Resolve it from the container (`app(...)`), never `new SvgLogoSanitizer` and never an inline
  `Sanitizer`: page tests swap the binding with `$this->mock(SvgLogoSanitizer::class)` to prove the
  field goes through it.
- **A new logo field must be added to the hardcoded list in `ValidatesLogoUploads::assertLogoUploadsAcceptable()`**
  (`data.appearance.header_logo`, `data.appearance.footer_logo`) and call `LogoUploadStorer::store()` from its
  `saveUploadedFileUsing`. The list is deliberately not derived dynamically. Forget it and the field is still checked
  inside `store()`, but a rejected sibling leaves the other upload stored.
- The class is deliberately **not `final`** (Mockery cannot double a final class) and not static.
- Add a test case for the new field. Removing the call from a field must fail a test:
  - `tests/Feature/Filament/SystemSettingsLogoSvgSanitizationTest.php`: drives the real
    SystemSettings page (Livewire `->set('data.appearance.<field>', ...)->call('saveAppearanceSettings')`)
    once per field: dirty SVG stored clean, DTD-entity SVG rejected with nothing stored, mock spy `once()`.
  - `tests/Feature/Security/SvgSanitizationTest.php`: DesignHub real path (library behaviour).
  - `tests/Feature/Security/SvgLogoSanitizerTest.php`: the class contract (reject list incl. empty,
    delete on reject, disk argument) + DesignHub spy.

## Size limit and raster signature check (PNG / WebP / JPEG)

In front of the sanitiser, one shared implementation (it used to be copied into the same three callers):

| Piece | Role |
|---|---|
| `App\Support\Media\RasterImageSignature::detect($path)` | magic bytes: PNG, JPEG, WebP strict (`RIFF` + 4 bytes + `WEBP`; a bare `RIFF` is also WAV/AVI). Returns `png`/`webp`/`jpeg`/`null` |
| `App\Rules\LogoImageSignature` | the one decision (`accepts()`), also a `ValidationRule`; message `rules.logo_image.signature` (pl + en). Judges only an uploaded file; SVG (by MIME) and stored string paths pass. NOT attached to the page `FileUpload`s (see below) |
| `App\Support\Media\LogoUploadStorer::store($file, $statePath)` | `assertAcceptable()` (size first, then signature) -> `storePublicly('settings/logos','public')` -> SVG sanitise. Size limit = `LogoUploadStorer::MAX_KILOBYTES` (1024), message `rules.logo_image.max_size` (pl + en, limit interpolated via `maxSizeLabel()`), SVG included. A size read that throws (temp file purged by Livewire after 24 h, disk error) fails closed with `rules.logo_image.unreadable` on the field, not a 500. Rejection = `ValidationException` keyed to `$statePath`; an SVG the sanitiser refuses is still `\Exception(REJECTED_MESSAGE)` |
| `App\Filament\Traits\ValidatesLogoUploads::assertLogoUploadsAcceptable()` | page-level pre-check, called FIRST in `saveAppearanceSettings()` / `saveBrandIdentitySettings()` |

Why the pre-check exists: these pages never validate their schema, so a rule on a `FileUpload`
(`->rules([...])`) would be dead code there. Checked in Filament 4.17 vendor: component rules run only from
`Schema::validate()` (called by `Schema::getState()` and the Wizard); `updatedInteractsWithSchemas()` only fires
`afterStateUpdated` hooks; Filament never calls `validateOnly()` and blocks the client from calling
`validate`/`validateOnly`; Livewire's upload endpoint applies only the global
`livewire.temporary_file_upload.rules`. `saveSettingsGroup()` uses per-field `getState()` and stores every
pending upload (`callBeforeStateDehydrated()`) before validating anything, so without the pre-check a rejected
footer logo would leave the header logo already stored. The same applies to `maxSize()` / `acceptedFileTypes()`:
client-side hints on these pages. That is why the server enforces the size itself: `LogoUploadStorer::MAX_KILOBYTES`
is the one number, used by all four `->maxSize(...)` calls, their helper texts (`maxSizeLabel()`) and by
`assertAcceptable()` (Laravel `max:` semantics:
exactly 1 MiB passes, one byte more is refused). Size is checked before the header is read, so a file that is both
too big and the wrong type gets the size message. Never write a literal in `->maxSize()` on a logo field: the client
limit would drift from the server one. Without this check the only server cap was Livewire's 12 MB temp-upload rule.
The browser side (FilePond) may count a kilobyte as 1000 bytes, so it can refuse slightly earlier than the server -
the safe direction; the shared constant guarantees the same configured limit, not the same byte count.

Tests: `tests/Feature/Media/LogoUploadStorerSizeLimitTest.php` (byte-exact boundary, SVG, order),
`tests/Feature/Media/LogoUploadStorerTemporaryFileTest.php` (real `TemporaryUploadedFile` size read from the temp
disk, missing temp file -> `unreadable`) and `tests/Feature/Filament/LogoSizeLimitPagesTest.php`
(both pages x both fields, sibling not stored, wiring of `maxSize` and helper texts). In Livewire tests
`getSize()`/`getMimeType()` are parsed from the fake filename, so page tests prove the wiring, not the disk read;
signature cases: `tests/Feature/Filament/LogoImageSignaturePagesTest.php`.

`ImageInspector` (catalog importer) was not reused: it takes downloaded bytes, enforces size/dimension caps
(32 px minimum) and throws catalog exceptions.
