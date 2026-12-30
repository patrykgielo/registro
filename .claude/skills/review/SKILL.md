---
name: review
description: Review the current change by sending it to the project's review agents (code, security, interface, infrastructure) and relaying their reports. Keeps no checklist of its own.
argument-hint: "[files, commit range or scope to review]"
disable-model-invocation: true
allowed-tools: Read, Grep, Glob, Bash, Agent
effort: high
---

# /review - review a change

The checklists live in the review agents' definitions (`.claude/agents/`). This skill only
decides who reviews and hands them the change.

## Current context
- Branch: !`git branch --show-current`
- Uncommitted: !`git status --short | head -20`

## Step 1: Scope

`$ARGUMENTS` given: that is the scope. Otherwise:

```bash
git fetch origin
git diff --name-only origin/develop...HEAD
git status --short
```

The scope is the branch against `origin/develop`, plus uncommitted files. Say which.

## Step 2: Who reviews

| Reviewer | When |
|---|---|
| `code-reviewer` | always |
| `agent-security-audit-specialist` | always |
| `ui-quality-reviewer` | the scope has views, components, CSS, Alpine or panel layout |
| `devops-engineer` | the scope has scripts, Docker, CI or hooks |

## Step 3: Hand over

Start them in ONE message so they run in parallel. Each brief contains:

- the directory and the exact range (`git diff <base>...<head>`, or "uncommitted files in <dir>");
- the goal and the acceptance criteria, if this session knows them;
- the risk level, if known (`app/docs/organizacja-agentow/progi-ryzyka.md`);
- "report in the seven points".

Do NOT include your own opinion of the change: a reviewer that is handed a verdict confirms it.

## Step 4: Relay

Give the user each report's findings as the reviewer wrote them, grouped by reviewer, most severe
first, with `file:line`. Add nothing and drop nothing. If two reviewers disagree, show both.

End with: **"Blockers: [n]. Should fix: [n]. Not verified by the reviewers: [list]."**

Do not fix anything here. Fixing is a separate step, one round (`/implement`, Gate 6).
