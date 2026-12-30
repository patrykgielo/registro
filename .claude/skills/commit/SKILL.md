---
name: commit
description: Stage named files and create a conventional commit on a feature branch, after Pint and tests are green for exactly this state. Use after completing implementation work.
argument-hint: "[optional commit message override]"
disable-model-invocation: true
allowed-tools: Bash, Read, Grep, Glob
effort: low
---

# /commit - safe commit

Do not skip steps.

## Gotchas
- NEVER `git add -A` or `git add .`: they pick up `.env`, credentials and stray dumps.
- NEVER commit to `develop`, `staging` or `main`; the PreToolUse hook blocks it.
- A failed commit did not happen. Fix, then make a NEW commit; do not amend.
- Message in English, no AI attribution.

## Step 1: Branch

```bash
git branch --show-current
```

On `develop`, `staging` or `main`: **stop** and create a feature branch.

## Step 2: What changed

```bash
git status --short
git diff --stat
```

List the files. Flag anything that does not belong to this change (`.env`, credentials, large
binaries, files of another task) and leave it out.

## Step 3: Pint and tests, once

If Pint and the fast or full suite already ran in this session, in the container of THIS
directory, on exactly this state of the files (nothing edited since), state that result and go
on. Do not run the suite a second time. A run with `--filter`, or a run in another directory's
container, does not count.

Otherwise:

```bash
docker compose exec -T app ./vendor/bin/pint --test
docker compose exec -T app php artisan test --parallel --exclude-group=slow
```

- `-T app` tests the main checkout only. In a separate directory use that directory's own
  container: `app/docs/guides/praca-w-kilku-katalogach.md`.
- The full suite (`php artisan test --parallel`) instead of the fast one when a changed path
  matches `SLOW_TRIGGERS_RE` in `.claude/hooks/subagent-quality-gate.sh`, or the risk is high or
  critical.

Any failure: fix before going on.

## Step 4: Stage and commit

```bash
git add <each file by its path>
git commit -m "type(scope): description"
```

Types: `feat`, `fix`, `refactor`, `test`, `docs`, `chore`, `style`. If `$ARGUMENTS` is given,
it is the message.

## Step 5: Verify

```bash
git log --oneline -1
git status --short
```

State: **"Committed: [hash] [message]. Branch: [name]. Tests: [ran now / ran earlier on this state]. Left uncommitted: [files or none]."**
