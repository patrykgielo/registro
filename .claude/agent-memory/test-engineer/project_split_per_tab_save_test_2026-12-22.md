---
name: split-per-tab-save-test
description: How ServiceFormPerTabSaveTest was split into 3 classes + abstract base for CI shard balance (2026-12-22); the method, the traps
metadata:
  type: project
---

`ServiceFormPerTabSaveTest` (63 tests, 140 s on CI) was split on 2026-12-22 into `ServiceFormPerTabSave{Ownership,AccessAndFeedback,DataIntegrity}Test` plus the abstract `ServiceFormPerTabSaveTestCase` (fixtures; file name NOT `*Test.php`). SQLite 58.0 / 47.2 / 57.0 s. Worktree `app-ci`, branch `feature/split-service-form-per-tab-save-test`, not committed by me.

**Why:** ParaTest cannot split a file; one file ~ a whole shard is the CI floor.

**How to apply (for the next split):**
- A test method with a data provider is the atomic unit: keep data-set names, so split by method, not by data set. Measure per method with `--log-junit` (names are prettified in the XML, aggregate with `re.sub(' with data set.*','')`).
- The class was NOT `#[Group('slow')]` and not in `SlowGroupIsDeclaredTest::SLOW_CLASSES`; the brief assumed it was. Do not add the tag during a pure split (changes the fast scope).
- `php artisan test --list-tests <several paths>` works; `artisan test --parallel` takes ONE path, so use a dir + `--filter=` for several classes. The last list line ends in a stray `.`; strip it before diffing ids.
- Pint complains (`no_extra_blank_lines`) about a generated file that ends with test-double classes appended after a blank; run `pint <file>` once.
- Weights file: keep `-k1,1nr -k2,2` order under `LC_ALL=C`; derived entries get a `# DERIVED` header line.
