#!/bin/bash
###############################################################################
# Pins: a note that was recorded, appended to in the start folder, and then
# merged does not jam the clone.
#
# THE BUG: HEAD held the old note, upstream the recorded one, the start folder
# the recorded one plus more. That read as "changed on both sides" and the
# fast-forward was refused at every session start. MEMORY.md files are appended
# to all the time, so it was bound to happen.
###############################################################################
set -uo pipefail
source "$(dirname "${BASH_SOURCE[0]}")/../lib/harness.sh"
source "$(dirname "${BASH_SOURCE[0]}")/../lib/agent_memory_fixture.sh"
test_start "memory notes: a note appended to after it was recorded lets the fast-forward through and is collected again"
memory_fixture

run_pr() { # args... -> $OUT, $RC
    OUT="$(env REGISTRO_WIN_CLONE="$CLONE" AGENT_MEMORY_BRANCH=feature/notes \
        bash "$REPO_ROOT/scripts/local/agent-memory-pr.sh" "$@" 2>&1)"
    RC=$?
}
record_and_merge() {
    run_pr "$TREE"
    assert_eq "0" "$RC" "recording (${OUT})"
    git -C "$TREE" push -q origin feature/notes:develop 2>/dev/null || fail "fixture: merge into the sandbox origin"
    git -C "$TREE" branch -q -D feature/notes
}
# expect_moved LABEL FILE -- the clone follows upstream, the file keeps every byte.
expect_moved() {
    local label="$1" file="$2" sum
    sum="$(sum_of "$CLONE/$file")"
    sync_hook X=1
    assert_eq "$(origin_head)" "$(head_of "$CLONE")" "$label: fast-forwarded"
    assert_eq "$sum" "$(sum_of "$CLONE/$file")" "$label: the file keeps every byte"
    assert_not_contains "$OUT" "NOT fast-forwarded" "$label: no refusal"
    assert_contains "$OUT" "1 agent memory note waits" "$label: the addition waits for the next collection"
}

# --- an existing note, recorded, then appended to --------------------------------
fresh
clone_write "$M/a.md" 'note a\nsecond line\nfirst addition\n'
record_and_merge
clone_write "$M/a.md" 'note a\nsecond line\nfirst addition\nsecond addition\n'
expect_moved "modified note" "$M/a.md"
assert_eq " M $M/a.md" "$(status_of "$CLONE")" "modified note: shows as modified against the new HEAD"
run_pr "$TREE"
assert_eq "0" "$RC" "the next collection takes it (${OUT})"
assert_eq "+second addition" "$(git -C "$TREE" diff origin/develop feature/notes -- "$M/a.md" | grep '^[+-][^+-]')" "...and only the addition"

# --- a new note: untracked here, already upstream in its first form ----------------
fresh
clone_write "$M/n.md" 'first\n'
record_and_merge
clone_write "$M/n.md" 'first\nsecond\n'
expect_moved "new note" "$M/n.md"

# --- written on Windows, so with CRLF -------------------------------------------
fresh
clone_write "$M/a.md" 'note a\r\nsecond line\r\nfirst addition\r\n'
record_and_merge
clone_write "$M/a.md" 'note a\r\nsecond line\r\nfirst addition\r\nsecond addition\r\n'
expect_moved "CRLF note" "$M/a.md"

# --- the script, run before any session start has moved the clone -------------------
fresh
clone_write "$M/a.md" 'note a\nsecond line\nfirst addition\n'
record_and_merge
clone_write "$M/a.md" 'note a\nsecond line\nfirst addition\nsecond addition\n'
run_pr "$TREE"
assert_eq "0" "$RC" "before the sync: no --take-clone needed (${OUT})"
assert_eq "$(cat "$CLONE/$M/a.md")" "$(git -C "$TREE" show "feature/notes:$M/a.md")" "before the sync: the whole note is recorded"

# --- git refuses for another reason: the index goes back ---------------------------
fresh
upstream_write "$M/a.md" 'note a\nsecond line\nmerged\n'
upstream_write "docs.txt" 'upstream docs\n'
clone_write "$M/a.md" 'note a\nsecond line\nmerged\nappended\n'
clone_write "docs.txt" 'untracked here\n'
head="$(head_of "$CLONE")"
st="$(status_of "$CLONE")"
idx="$(index_of "$CLONE")"
sync_hook X=1
assert_eq "$head" "$(head_of "$CLONE")" "refused merge: clone not moved"
assert_eq "$st" "$(status_of "$CLONE")" "refused merge: status as before"
assert_eq "$idx" "$(index_of "$CLONE")" "refused merge: index as before"
assert_contains "$OUT" "was refused" "refused merge: said"

# --- what must still be a conflict --------------------------------------------------
# upstream removed the end of the note: keeping the local file would bring it back
fresh
upstream_write "$M/a.md" 'note a\n'
clone_write "$M/a.md" 'note a\nsecond line\nappended\n'
head="$(head_of "$CLONE")"
idx="$(index_of "$CLONE")"
sync_hook X=1
assert_eq "$head" "$(head_of "$CLONE")" "shortened upstream: clone not moved"
assert_eq "$idx" "$(index_of "$CLONE")" "shortened upstream: index unchanged"
assert_contains "$OUT" "differently: $M/a.md" "shortened upstream: named as a conflict"
run_pr "$TREE"
assert_eq "1" "$RC" "shortened upstream: the script refuses too"

# upstream reworded an existing line
fresh
upstream_write "$M/a.md" 'note a, reworded\nsecond line\n'
clone_write "$M/a.md" 'note a\nsecond line\nappended\n'
head="$(head_of "$CLONE")"
sync_hook X=1
assert_eq "$head" "$(head_of "$CLONE")" "reworded upstream: clone not moved"
assert_contains "$OUT" "differently: $M/a.md" "reworded upstream: named"

test_finish
