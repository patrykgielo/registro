---
name: test
description: Run Pint and the PHPUnit suite in Docker - the fast parallel set by default, the full set with "full", one test with a filter. Treats every failure as a regression.
argument-hint: "[full | --filter pattern]"
disable-model-invocation: true
allowed-tools: Bash, Read
effort: low
---

# /test - run the tests

**Arguments:** $ARGUMENTS

## Step 1: `.env.testing`

```bash
test -f .env.testing && echo "OK" || echo "MISSING"
```

MISSING: **stop**. Without it the tests run against the developers' MySQL and wipe it.

## Step 2: Pint

```bash
docker compose exec -T app ./vendor/bin/pint --test
```

## Step 3: PHPUnit

Pick ONE by the arguments:

| Arguments | Command |
|---|---|
| none | `docker compose exec -T app php artisan test --parallel --exclude-group=slow` |
| `full` | `docker compose exec -T app php artisan test --parallel` |
| anything else | `docker compose exec -T app php artisan test $ARGUMENTS` |

With no arguments, still run the full set when a changed path matches `SLOW_TRIGGERS_RE` in
`.claude/hooks/subagent-quality-gate.sh` (models, Filament, migrations, factories, catalogue and
onboarding actions, and more: read the list), or when the order names the risk as high or critical.

Locking, reservations, cart or stock changed: also `bash scripts/test-concurrency.sh` (MySQL;
CI does not run it; `.claude/rules/tests.md`).

The main stack tests the main checkout only. For another working directory use its own container:
`app/docs/guides/praca-w-kilku-katalogach.md`.

## Step 4: Result

**Pre-existing failures: none.** Any failure is a new regression and must be fixed. If you
believe a failure predates the change, prove it on a clean `origin/develop` and report it; do not
keep a list of excused tests.

This run is SQLite. MySQL runs in CI on the pull request.

Report: **"Pint: [pass/fail]. Tests ([fast/full/filter]): [X passed, Y failed]. New failures: [list or none]."**
