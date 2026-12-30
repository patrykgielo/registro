#!/bin/bash
###############################################################################
# Pins: session-sync.sh -- a memory note that truly conflicts with upstream
# stops the fast-forward, leaves every byte (and the index) as it was, and the
# report names the file and the command to run.
#
# Includes the one case where git itself would have destroyed a note: by
# default `git merge` SILENTLY OVERWRITES a locally ignored file.
###############################################################################
set -uo pipefail
source "$(dirname "${BASH_SOURCE[0]}")/../lib/harness.sh"
source "$(dirname "${BASH_SOURCE[0]}")/../lib/agent_memory_fixture.sh"
test_start "session-sync.sh: a conflicting memory note blocks the fast-forward, is named, and nothing changes"
memory_fixture

# expect_conflict LABEL FILE -- run the hook and require: clone not moved, file
# byte-for-byte unchanged, index and status unchanged, file and command named.
expect_conflict() {
    local label="$1" file="$2" head sum st idx
    head="$(head_of "$CLONE")"
    sum="$(sum_of "$CLONE/$file")"
    st="$(status_of "$CLONE")"
    idx="$(index_of "$CLONE")"
    sync_hook X=1
    assert_eq "0" "$RC" "$label: exit status"
    assert_eq "$head" "$(head_of "$CLONE")" "$label: clone NOT moved"
    assert_eq "$sum" "$(sum_of "$CLONE/$file")" "$label: the file is byte-for-byte unchanged"
    assert_eq "$st" "$(status_of "$CLONE")" "$label: status unchanged"
    assert_eq "$idx" "$(index_of "$CLONE")" "$label: index unchanged"
    assert_contains "$OUT" "$file" "$label: the report names the file"
    assert_contains "$OUT" "agent-memory-pr.sh" "$label: ...and the command"
    assert_contains "$OUT" "--check" "$label: ...which only looks"
    assert_contains "$OUT" "NOT fast-forwarded" "$label: the refusal is said"
}

fresh
upstream_write "$M/a.md" 'upstream version\n'
clone_write "$M/a.md" 'local version\n'
expect_conflict "both changed" "$M/a.md"

fresh
upstream_write "$M/c.md" 'upstream new\n'
clone_write "$M/c.md" 'local new\n'
expect_conflict "both added" "$M/c.md"

fresh
upstream_write "$M/b.md" 'upstream b changed\n'
rm "$CLONE/$M/b.md"
expect_conflict "removed here, changed upstream (git would resurrect it)" "$M/b.md"

fresh
git -C "$SEED" rm -q "$M/a.md" && publish
clone_write "$M/a.md" 'local version\n'
expect_conflict "changed here, removed upstream" "$M/a.md"

fresh
upstream_write "$M/a.md" 'upstream version\n'
clone_write "$M/a.md" 'staged only here\n'
git -C "$CLONE" add "$M/a.md"
clone_write "$M/a.md" 'upstream version\n'
expect_conflict "worktree equals upstream but a different version is staged" "$M/a.md"

# On the Windows start folder Note.md and note.md are ONE file.
fresh
upstream_write "$M/c.md" 'upstream lower case\n'
clone_write "$M/C.md" 'local upper case\n'
expect_conflict "names differ only in case" "$M/C.md"

# A note matched by an ignore rule is invisible to `git status`. Plain
# `git merge --ff-only` overwrites it without a word.
fresh
printf '%s\n' "$M/d.md" >>"$CLONE/.git/info/exclude"
clone_write "$M/d.md" 'ignored local note\n'
upstream_write "$M/d.md" 'upstream d\n'
expect_conflict "ignored note" "$M/d.md"

# The same hazard outside the memory folder, which the hook does not look into:
# --no-overwrite-ignore is what keeps the file.
fresh
printf '%s\n' "local.cfg" >>"$CLONE/.git/info/exclude"
clone_write "local.cfg" 'mine\n'
upstream_write "local.cfg" 'upstream\n'
head="$(head_of "$CLONE")"
sync_hook X=1
assert_eq "mine" "$(cat "$CLONE/local.cfg")" "an ignored file is never overwritten"
assert_eq "$head" "$(head_of "$CLONE")" "ignored file: clone NOT moved"
assert_contains "$OUT" "was refused" "ignored file: the refusal is said"

# One identical copy next to one conflict: the identical one is not touched
# either, because nothing is going to move.
fresh
upstream_write "$M/a.md" 'upstream version\n'
upstream_write "$M/b.md" 'same everywhere\n'
clone_write "$M/a.md" 'local version\n'
clone_write "$M/b.md" 'same everywhere\n'
expect_conflict "mixed identical and conflicting" "$M/a.md"

test_finish
