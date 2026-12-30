---
name: pr
description: Push the feature branch and open a pull request to develop with the current milestone and a body that says what was checked. Use after commits are ready.
argument-hint: "[PR title override]"
disable-model-invocation: true
allowed-tools: Bash, Read, Grep, Glob, Write
effort: low
---

# /pr - open a pull request

## Step 1: State

```bash
git branch --show-current
git status --short
git fetch origin
git log --oneline origin/develop..HEAD
gh pr view --json state,url --jq '.state + " " + .url'
```

- Must be on `feature/*` or `bugfix/*`, with commits ahead of `origin/develop`. A `hotfix/*`
  branch goes to `main` by `.github/workflows/RELEASE_PROCESS.md`; this skill is not for it.
- `gh pr view` answers "no pull requests found" for a new branch: go on. Any OTHER error (login,
  network): **stop**; without the answer you cannot tell whether the branch is already merged.
- A pull request that is already MERGED or CLOSED for this branch: **stop**. New work needs a
  new branch from `origin/develop`.
- An OPEN one: push only (Step 2) and report its address. Do not create a second one.

## Step 2: Push

```bash
git push -u origin "$(git branch --show-current)"
```

## Step 3: Read the whole change

```bash
git diff origin/develop...HEAD --stat
git log origin/develop..HEAD --format='%h %s'
```

Read ALL commits, not only the last.

## Step 4: Milestone

```bash
gh api 'repos/{owner}/{repo}/milestones?state=open' --jq '.[] | "\(.number) \(.title)"'
```

Take the open release-candidate milestone (`vX.Y.Z-rcN`). Several open: the lowest. None open:
ask the user; do not create one. `gh pr edit --milestone` does not work in this repository
(`.claude/rules/claude-code-config.md`), so the milestone goes in at creation.

## Step 5: Create

Title: under 70 characters, English, conventional prefix. `$ARGUMENTS` overrides it.

Write the body to a file OUTSIDE the repository (the session's scratch directory), then:

```bash
gh pr create --base develop --title "..." --body-file <file> --milestone "<title from Step 4>"
```

The body, in English:

```
## What
[what changes for the user, 1-3 points]

## How it was checked
- Pint: pass. Tests: [suite], X passed, 0 failed.
- Reviews: [which ran, what they found, what was fixed]
- Browser: [screens] / nothing visible changed

## Not done / not verified
- [or "nothing"]
```

**Always `--base develop`.** The repository is public: no machine details, no tracker links, no
unfixed weaknesses in the title or body.

## Step 6: Report

State: **"PR: [URL]. Base: develop. Milestone: [title]. Commits: [count]."**

A pull request that fixes a ticket closes that ticket when it is merged, in the same step
(`.claude/rules/git-workflow.md`).
