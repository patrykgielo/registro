---
name: test
description: Run Pint + PHPUnit tests in Docker. Reports results and treats every failure as a regression.
argument-hint: "[optional --filter pattern]"
disable-model-invocation: true
allowed-tools: Bash, Read
effort: low
---

# /test — Run Tests

## Step 1: Verify .env.testing exists

```bash
test -f .env.testing && echo "OK" || echo "MISSING — tests will hit dev MySQL!"
```

If MISSING — **STOP**. Create `.env.testing` with `DB_CONNECTION=sqlite` and `DB_DATABASE=:memory:`.

## Step 2: Pint

```bash
docker compose exec -T app ./vendor/bin/pint --test
```

Report: pass/fail.

## Step 3: PHPUnit

```bash
docker compose exec -T app php artisan test $ARGUMENTS
```

## Step 4: Analyze Results

**Pre-existing failures: none.** Verified 2026-12-29: `test.yml` is green on the full suite
(MySQL), and the tests that used to be listed here pass locally on SQLite.

Any failure = **new regression**, must fix. If a failure really predates your change, prove it on
a clean `origin/develop` and report it; do not add a list of excused tests.

Report: **"Pint: [pass/fail]. Tests: [X passed, Y failed]. New failures: [list or none]."**
