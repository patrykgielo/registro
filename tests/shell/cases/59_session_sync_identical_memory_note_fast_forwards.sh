#!/bin/bash
###############################################################################
# Pins: session-sync.sh -- a note that is byte-identical to upstream (it was
# already merged) does not block the fast-forward. git alone refuses even then,
# for a modified and for an untracked file alike.
#
# The hook gets past that without deleting or rewriting the file: it only puts
# the identical content into the index. The unchanged modification time proves
# the file was never written.
###############################################################################
set -uo pipefail
source "$(dirname "${BASH_SOURCE[0]}")/../lib/harness.sh"
source "$(dirname "${BASH_SOURCE[0]}")/../lib/agent_memory_fixture.sh"
test_start "session-sync.sh: a memory note identical to upstream lets the fast-forward through without being rewritten"
memory_fixture

OLD=978307200 # 2001-01-01

# modified and untracked, both already upstream
fresh
upstream_write "$M/a.md" 'merged a\n'
upstream_write "$M/c.md" 'merged new note\n'
clone_write "$M/a.md" 'merged a\n'
clone_write "$M/c.md" 'merged new note\n'
touch -d "@$OLD" "$CLONE/$M/a.md" "$CLONE/$M/c.md"
sync_hook X=1
assert_eq "$(origin_head)" "$(head_of "$CLONE")" "fast-forwarded"
assert_eq "merged a" "$(cat "$CLONE/$M/a.md")" "modified note: content kept"
assert_eq "merged new note" "$(cat "$CLONE/$M/c.md")" "new note: content kept"
assert_eq "$OLD" "$(stat -c %Y "$CLONE/$M/a.md")" "modified note: never rewritten"
assert_eq "$OLD" "$(stat -c %Y "$CLONE/$M/c.md")" "new note: never rewritten"
assert_eq "" "$(status_of "$CLONE")" "nothing left over"
assert_not_contains "$OUT" "wait" "nothing waits any more"

# one merged, one still waiting
fresh
upstream_write "$M/a.md" 'merged a again\n'
clone_write "$M/a.md" 'merged a again\n'
clone_write "$M/z.md" 'still local\n'
sync_hook X=1
assert_eq "$(origin_head)" "$(head_of "$CLONE")" "fast-forwarded with one note still waiting"
assert_contains "$OUT" "1 agent memory note waits" "only the unmerged one is counted"
assert_eq "still local" "$(cat "$CLONE/$M/z.md")" "the waiting note is kept"

# removed both here and upstream
fresh
git -C "$SEED" rm -q "$M/b.md" && publish
rm "$CLONE/$M/b.md"
sync_hook X=1
assert_eq "$(origin_head)" "$(head_of "$CLONE")" "removed on both sides: fast-forwarded"
assert_eq "" "$(status_of "$CLONE")" "removed on both sides: clean"

# git refuses for an unrelated reason AFTER the identical note was recorded in
# the index: the index goes back to what it was.
fresh
upstream_write "$M/a.md" 'merged a third\n'
upstream_write "$M/c.md" 'merged c\n'
upstream_write "docs.txt" 'upstream docs\n'
clone_write "$M/a.md" 'merged a third\n'
clone_write "$M/c.md" 'merged c\n'
clone_write "docs.txt" 'untracked here\n'
head="$(head_of "$CLONE")"
st="$(status_of "$CLONE")"
idx="$(index_of "$CLONE")"
sync_hook X=1
assert_eq "$head" "$(head_of "$CLONE")" "refused merge: clone not moved"
assert_eq "$st" "$(status_of "$CLONE")" "refused merge: status as before"
assert_eq "$idx" "$(index_of "$CLONE")" "refused merge: index as before"
assert_eq "merged a third" "$(cat "$CLONE/$M/a.md")" "refused merge: note kept"
assert_contains "$OUT" "was refused" "refused merge: said"

test_finish
