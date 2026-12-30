#!/bin/bash
###############################################################################
# Pins: session-sync.sh -- a MODIFIED tracked agent memory note does not stop
# the fast-forward of the session start folder.
#
# THE BUG: agents write notes under .claude/agent-memory/ in the folder the
# session starts in. The files are tracked, so one changed note made the hook
# refuse the fast-forward and every later session ran on stale rules and agent
# definitions.
###############################################################################
set -uo pipefail
source "$(dirname "${BASH_SOURCE[0]}")/../lib/harness.sh"
source "$(dirname "${BASH_SOURCE[0]}")/../lib/agent_memory_fixture.sh"
test_start "session-sync.sh: a modified memory note upstream did not touch does not block the fast-forward and is counted"
memory_fixture

# one modified note, upstream moved somewhere else
fresh
upstream_write ".claude/rules/two.md" 'rule two\n'
clone_write "$M/a.md" 'note a\nsecond line\nlearned today\n'
before="$(sum_of "$CLONE/$M/a.md")"
sync_hook X=1
assert_eq "0" "$RC" "exit status"
assert_eq "$(origin_head)" "$(head_of "$CLONE")" "the clone was fast-forwarded"
assert_eq "$before" "$(sum_of "$CLONE/$M/a.md")" "the note is unchanged"
assert_contains "$OUT" "1 agent memory note waits" "the report counts the waiting note"
assert_contains "$OUT" "agent-memory-pr.sh" "...and names the command"
assert_not_contains "$OUT" "NOT fast-forwarded" "no refusal"

# two modified notes and one removed one, upstream changed yet another note
fresh
upstream_write "$M/new-upstream.md" 'from elsewhere\n'
clone_write "$M/a.md" 'changed a\n'
clone_write "$M/MEMORY.md" '- [a](a.md)\n'
rm "$CLONE/$M/b.md"
sync_hook X=1
assert_eq "$(origin_head)" "$(head_of "$CLONE")" "fast-forwarded although upstream touched OTHER notes"
assert_eq "changed a" "$(cat "$CLONE/$M/a.md")" "modified note kept"
[ ! -e "$CLONE/$M/b.md" ] || fail "the removed note came back"
assert_contains "$OUT" "3 agent memory notes wait" "plural count, removal included"

# the clone is already current: the count is still reported, at every start
fresh
clone_write "$M/a.md" 'changed a\n'
sync_hook X=1
assert_contains "$OUT" "1 agent memory note waits" "current clone with a waiting note says so"

test_finish
