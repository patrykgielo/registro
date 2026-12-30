---
name: project-ci-phpunit-shards-2026-12-22
description: test.yml PHPUnit split into matrix shards + gate named "PHPUnit Tests"; one test file is the time floor; how local shard checks were run; what stayed unverified until the first real run
metadata:
  type: project
---

`test.yml` was restructured 2026-12-22 (branch `feature/ci-phpunit-shards`, worktree `/var/www/projects/registro/app-ci`, not committed by me): jobs `changes`, `lint` (Pint + composer audit + shard-vs-`--list-tests` proof), `migrate-smoke`, `shards` (matrix, N = list length, K/N from `strategy.job-index`/`job-total`), gate `tests-gate` named `PHPUnit Tests`. Splitter: `scripts/ci/test-shards.sh` (LPT by `scripts/ci/test-shard-weights.tsv`, config heaviest-first). Pinned by shell cases 54 and 55.

**Why it is not just "add shards":** `ServiceFormPerTabSaveTest` is ~19% of all test time (134 s alone on SQLite, 294 s alone on MySQL locally) and ParaTest/Pest parallelise per FILE, so it is the wall-time floor for any N>=2. Target <=4 min needs that file split into ~3 classes (tests/ change, test-engineer). Pest 4.3.2 `--shard` is count-based and substring-`--filter` based, so it was rejected.

**How to apply:** if asked about CI duration, check the per-file weights / the biggest file first. Weights in the repo are a SEED from local SQLite; real ones come from the `shard-times-*` artifacts of the first run (recipe in ci-cd-troubleshooting.md, 2026-12-22). Local MySQL in Docker on WSL is far slower than a runner (fsync + per-worker migrations; use tmpfs datadir + `--innodb-flush-log-at-trx-commit=0` for functional checks only, never for timings). Running the suite in a container against a worktree needs a WRITABLE vendor copy (read-only vendor makes `artisan test --parallel` exit 255 after green tests because Pest writes `vendor/pestphp/pest/.temp`) and `public/build` copied in (tests need the Vite manifest). See [[docker-ancestor-filter-kills-dev-containers]] for the cleanup mistake made during this work.
