#!/bin/bash
###############################################################################
# Pins two smaller faults of session-sync.sh:
#   * a note rewritten with CRLF line endings, otherwise unchanged, was counted
#     as waiting at every start while the script had nothing to record;
#   * when two sessions start together, the one whose merge fails must not undo
#     index entries after the other has already moved the clone.
###############################################################################
set -uo pipefail
source "$(dirname "${BASH_SOURCE[0]}")/../lib/harness.sh"
source "$(dirname "${BASH_SOURCE[0]}")/../lib/agent_memory_fixture.sh"
test_start "session-sync.sh: a CRLF rewrite is not a waiting note; a session that lost the race leaves the index alone"
memory_fixture

REAL_GIT="$(command -v git)"
export REAL_GIT

# --- CRLF only ---------------------------------------------------------------------
fresh
clone_write "$M/a.md" 'note a\r\nsecond line\r\n'
clone_write "$M/b.md" 'note b\r\n'
sync_hook X=1
assert_eq "" "$OUT" "line endings only: nothing to say"

clone_write "$M/MEMORY.md" '- changed\n'
sync_hook X=1
assert_contains "$OUT" "1 agent memory note waits" "one real change among rewrites: counted once"

# upstream changes a note that was only rewritten: nothing to lose, so it moves
fresh
clone_write "$M/a.md" 'note a\r\nsecond line\r\n'
upstream_write "$M/a.md" 'a from upstream\n'
sync_hook X=1
assert_eq "$(origin_head)" "$(head_of "$CLONE")" "rewrite + upstream change: fast-forwarded"
assert_eq "a from upstream" "$(cat "$CLONE/$M/a.md")" "rewrite + upstream change: upstream's content"
assert_not_contains "$OUT" "wait" "nothing waits"

# --- two sessions --------------------------------------------------------------------
# The fake merge does what the other session would have done -- moves the clone --
# and then fails, as the second `git merge` does.
fresh
upstream_write "$M/c.md" 'merged\n'
clone_write "$M/c.md" 'merged\n'
fake_exe git <<'EOS'
printf '%s\n' "$*" >>"$SANDBOX/git-argv.log"
case " $* " in
    *" merge --ff-only "*)
        "$REAL_GIT" "$@"
        exit 1
        ;;
esac
exec "$REAL_GIT" "$@"
EOS
: >"$SANDBOX/git-argv.log"
sync_hook X=1
rm "$FAKEBIN/git"
assert_eq "$(origin_head)" "$(head_of "$CLONE")" "the other session's merge stands"
after="$(sed -n '/merge --ff-only/,$p' "$SANDBOX/git-argv.log")"
assert_contains "$after" "merge --ff-only" "the log saw the merge (the check below is not vacuous)"
assert_not_contains "$after" "update-index" "no index entry is touched after losing the race"
assert_not_contains "$OUT" "was NOT updated" "no false report that the clone is behind"
assert_contains "$OUT" "another process moved the clone" "...but what happened"
assert_eq "" "$(status_of "$CLONE")" "the clone is clean"

test_finish
