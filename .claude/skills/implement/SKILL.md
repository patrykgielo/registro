---
name: implement
description: Take one change through the full Registro process - scope and risk, branch, code, tests, reviews, one fix round, browser check, docs, lessons. Use for every code change, large or small.
argument-hint: <task description>
allowed-tools: Agent, Read, Grep, Glob, Edit, Write, Bash
effort: high
---

# /implement - the full process

Every code change goes through all gates, whatever its size. The size of a diff is not the size
of its consequence. The risk level only ADDS requirements.

**Task:** $ARGUMENTS

## Current context
- Branch: !`git branch --show-current`
- Status: !`git status --short | head -5`

## Gotchas
- **FILESYSTEM_DISK** is `public`, never `local`.
- **User model**: `first_name` / `last_name`; there is no `name` column.
- **Filament v4**: `Schema $schema`, `Filament\Actions`; authorization in the resource's `can*()` methods.
- **Tests** run in Docker only, and `.env.testing` must exist or they hit the developers' MySQL.
- **Pre-existing test failures: none.** Every failure is a regression.

---

## GATE 1: Scope and risk

Write the order before anything else, by `app/docs/organizacja-agentow/karta-zlecenia.md`. You
need it even when you do the work yourself.

1. Goal in one sentence, from the user's point of view.
2. Who supplies the content the change needs (`zasady-produktu.md`). No answer: stop and ask the user.
3. Acceptance criteria as checkable sentences. If you cannot write them, the task needs
   exploration first (`Explore`), not implementation.
4. Files the change will touch, their areas and the risk level (`progi-ryzyka.md`); which hot
   files (`pliki-gorace.md`) it may change. If the area has a card (`app/docs/obszary/`), read
   it now and put its path in the order: it names the invariants, the tests to run and the
   documents to update. Before you write "no other area is touched", search the code
   (case-insensitive) for other users of the same values, words or pattern. Every line you put
   under "already known" carries its source: the command you ran, or the file and line you read.
   What you only inferred goes under "to check".
5. The ticket. Every change to product code has one (`zasady-produktu.md`, rule 11): find it or
   create it before the code, with `scripts/clickup.py` (`app/docs/guides/clickup.md`). A change to agent configuration, rules or tooling has none.

The level ADDS these, and each one is part of this task (`progi-ryzyka.md`, "Co obowiązuje dziś"):

| Level | Added |
|---|---|
| high | the full test suite; the report's evidence repeated by `verifier` before the pull request (give it the order and the report, not your opinion; if you did the work yourself, write the seven-point report yourself and give it that) |
| critical | the above, and: a test that reproduces the problem BEFORE the change; the MySQL concurrency test when reservations, cart or stock are touched; a list of abuses in the order (who could exploit this, and how) |

State: **"Area: [n]. Risk: [level]. Criteria: [count]. Ticket: [id / none: tooling]."**

## GATE 2: Rules

`_INDEX.md` is loaded. Open the rule files whose `paths` match the files from Gate 1.

## GATE 3: Branch and directory

- On `develop`, `staging` or `main`, or on a feature branch whose pull request is already merged:
  `git fetch origin`, then `git checkout -b feature/<name> origin/develop`.
- If another change is in progress in this checkout, this one gets its own directory and its own
  test container: `app/docs/guides/praca-w-kilku-katalogach.md`. One writer per directory.

State: **"Branch: [name]. Directory: [path]."**

## GATE 4: Implementation

Do a contained change yourself. Delegate work that is large, spans layers or can run in parallel:

| Work | Agent |
|---|---|
| PHP, models, services, Filament logic | `laravel-senior-architect` |
| Blade, CSS, Alpine, panel layout | `frontend-ui-architect` |
| Tests as the main deliverable | `test-engineer` |
| Scripts, Docker, CI | `registro-devops-engineer` |

The agent gets the order from Gate 1 in full, and answers with the seven-point report
(`raport-wykonania.md`). Do not edit the same files while it works.

A report is not proof. Before going on: read the diff yourself, repeat one of the report's
evidence commands, read point 4 (not verified) and point 6 (questions), and turn point 5
(findings outside scope) into tickets in this same turn. Save the report to a file when it
arrives: the verifier needs its text, and a long session loses it.

After `laravel-senior-architect` or `frontend-ui-architect` stops, the quality gate has checked
their directory, or has not. Note the time you start the agent, then read the gate's lines:
`tail -n 5 <main checkout>/storage/logs/subagent-quality-gate.log`. Only a `PASSED` line that
names that directory AND is later than the agent's start means Pint and tests ran on this work,
and only when no `NOT VERIFIED -- second stop` line follows it: that line names no directory and
cancels every earlier `PASSED` of the same agent.
Anything else (`SKIPPED`, `NOT VERIFIED`, `BLOCKED` followed by a second stop, an older line, no
line) means nothing checked the final state: Gate 5 is then the first run, not a repeat. The
guide from Gate 3 lists the lines.

For a bug: write the test that reproduces it first, and see it fail. When the fix is already in
the tree, show the red result with `bash scripts/local/red-run.sh <directory> <test files>`: in
a throwaway copy inside the container it runs the tests on the current code (they must pass) and
then on the old code, and it does not write to the directory. Never stash or check out to see red.

## GATE 5: Tests

```bash
docker compose exec -T app ./vendor/bin/pint --test
docker compose exec -T app php artisan test --parallel --exclude-group=slow
```

`-T app` tests the main checkout only. In a separate directory use that directory's own container
(the guide from Gate 3 gives the two commands).

Run the full suite (`php artisan test --parallel`) when the risk is high or critical, or when a
changed path matches `SLOW_TRIGGERS_RE` in `.claude/hooks/subagent-quality-gate.sh` (models,
Filament, migrations, factories, catalogue and onboarding actions, and more: read the list, do not
guess).

MySQL:
- Queries, migrations, JSON columns: CI runs the whole suite on MySQL on the pull request. Say in
  the summary that this result is pending until that run is green.
- Locking, reservations, cart, stock: CI does NOT run the concurrency tests. Run
  `bash scripts/test-concurrency.sh` yourself (`.claude/rules/tests.md`) and report its result.

State: **"Pint: [pass/fail]. Tests: [suite, X passed, Y failed]."**

### Bounded retry

Tests red: no review yet. Fix it yourself, or send the SAME agent the exact output. Up to 3
cycles on the same failure. The same error a third time with no change in the diff: stop and
report to the user (`.claude/rules/agent-usage.md`). Never weaken, skip or delete a test to get
green; changing an existing assertion needs the user's approval.

## GATE 6: Reviews

Run them in parallel. Nothing is committed yet, so the scope each reviewer gets is: the directory,
the command `git diff HEAD`, and the untracked files by name (from `git status --short -uall`).
Never "against `origin/develop`": as soon as `develop` moves, that diff shows other people's
commits in reverse. For work that is already committed the command is
`git diff --merge-base origin/develop`. Add the acceptance criteria and the risk level; never
your own verdict.

| Review | When |
|---|---|
| `code-reviewer` | always |
| `agent-security-audit-specialist` | always |
| `ui-quality-reviewer` | any change to views, components, CSS, Alpine or panel layout |
| `devops-engineer` | any change to scripts, Docker, CI or hooks |

Then ONE fix round: apply blockers and should-fix items, rerun Gate 5, and run `code-reviewer`
once more on the fix. A should-fix item that lies outside the order (another area, a hot file,
behaviour beyond the ticket) is not applied here: it becomes a ticket in this turn and is listed
under "Left open". Anything still open after the round goes to the user, with your
recommendation; do not start a second round on your own.

State: **"Reviews: [which]. Blockers: [n fixed]. Left open: [list or none]."**

## GATE 7: Browser check (when anything visible changed)

Tests do not see the page. After `docker compose exec -T app npm run build` (the main checkout;
a separate directory is previewed as its guide says), open the changed screens in the browser: the full flow, phone and desktop width, both languages if text changed,
light and dark in the panel. Take screenshots for the user.

State: **"Checked in browser: [screens] OR nothing visible changed."**

## GATE 8: Documentation

Answer each one:

1. **`app/docs/`**: feature or architecture changed? Update the page.
2. **`docs/business/`**: did anything a CUSTOMER, OWNER or EMPLOYEE experiences change (a message,
   a page, a step)? Update the journey page, both `.md` and `.en.md`. Describe a limit as a step
   to take, never as a defect.
3. **`.claude/rules/`**: a trap in the code, a convention, a fixed error? Update the rule.

Check what the page ALREADY claims, not only what you add: silence about a path reads as "this
path does not exist". Before adding a row to a hand-kept list that the code also enumerates,
point at the source and its guard test instead.

State: **"Docs: [files] OR none needed because [reason]."**

## GATE 9: Lessons

`app/docs/organizacja-agentow/uczenie-sie.md`. Answer in writing, and record the answers now:

1. What did the reviews find that the author should have known beforehand? -> the area's rule; the
   third time for one role -> that agent's definition.
2. What did the user decide or correct? -> `zasady-produktu.md` or the feature's page, with the date.
3. What in this area now works differently from what the documentation says? -> fix the page now.
4. What did we learn about how rental companies work? -> `zasady-produktu.md` or the feature's page.
5. Would a future session work differently for knowing this? -> your memory, one fact per note.

State: **"Lessons: [where recorded] OR none."**

## GATE 10: Summary

- **Branch / directory**
- **Tests**: suite and result; MySQL: green in CI / pending
- **Reviews**: findings fixed, findings left open
- **Browser**: screens checked
- **Docs and lessons**: files
- **Not done / not verified**
- **Ready for commit**: yes / no

Commit and pull request only when the user asks (`/commit`, `/pr`).
