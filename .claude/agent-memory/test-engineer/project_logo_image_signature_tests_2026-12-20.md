---
name: logo-image-signature-tests
description: Tests for the logo-upload magic-byte check (RasterImageSignature / LogoImageSignature / LogoUploadStorer / ValidatesLogoUploads) and what each layer really guards, measured by mutation
metadata:
  type: project
---

Tests written 2026-12-20 on `feature/logo-image-signature-check`: `tests/Unit/Support/Media/RasterImageSignatureTest.php`,
`tests/Unit/Rules/LogoImageSignatureTest.php`, `tests/Feature/Media/LogoUploadStorerTest.php`,
`tests/Feature/Filament/LogoImageSignaturePagesTest.php`, shared byte fixtures in trait `tests/Support/LogoImageFixtures.php`
(first file in `tests/Support/`).

- Page-level pre-check (`assertLogoUploadsAcceptable()`) is only falsifiable by a "valid FIRST field stored before the
  sibling is refused" test: a single impostor is still rejected without it, because the storer's own check inside
  `saveUploadedFileUsing` fires first. Commenting the call out failed only the sibling + two-bad cases (per page), not the
  8 single-impostor cases per page. Write sibling-order tests, not just "bad file -> error".
- Livewire `->set(path, UploadedFile)` on a Filament FileUpload APPENDS to the state list; a retry after a rejection must
  `->set(path, [])` first (what the remove button does) or the impostor is still in state.
- `HasGroupedSettings::saveSettingsGroup()` never resets the component error bag: a rejection's error stays on the same
  component instance after a successful retry, so `assertHasNoErrors()` after the retry fails; assert the stored file instead.
- In `Livewire::test`, a fake upload's mime is its DECLARED mime (by extension), not content-sniffed; so impostor fixtures
  must not be named `.svg`.
- `wsl.exe -- bash script.sh 'a|b'` re-parses the pipe; pass test filters through a file the script reads.
