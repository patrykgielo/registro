#!/bin/bash
###############################################################################
# Pins: session-sync.sh -- with the memory note handling in place it is still
# silent when there is nothing to say, and still never stashes, resets, checks
# out or cleans. `merge.autoStash=true` in a user's configuration would make a
# plain `git merge --ff-only` stash and re-apply a waiting note on every session
# start -- with conflict markers left behind when the re-apply fails.
###############################################################################
set -uo pipefail
source "$(dirname "${BASH_SOURCE[0]}")/../lib/harness.sh"
source "$(dirname "${BASH_SOURCE[0]}")/../lib/agent_memory_fixture.sh"
test_start "session-sync.sh: silent with nothing to say, never stash/reset/checkout/clean, autoStash does not reach the notes"
memory_fixture

REAL_GIT="$(command -v git)"
export REAL_GIT

# silent: current clone, and a code-only advance
fresh
sync_hook X=1
assert_eq "" "$OUT" "current and clean: not a word"
fresh
upstream_write "code.php" '<?php // v2\n'
sync_hook X=1
assert_eq "$(origin_head)" "$(head_of "$CLONE")" "code-only advance fast-forwards"
assert_eq "" "$OUT" "...silently"

# autoStash configured, a modified note waiting, upstream moving
fresh
git -C "$CLONE" config merge.autoStash true
upstream_write "code.php" '<?php // v3\n'
clone_write "$M/a.md" 'waiting\n'
touch -d "@978307200" "$CLONE/$M/a.md"
sync_hook X=1
assert_eq "$(origin_head)" "$(head_of "$CLONE")" "autoStash: still fast-forwards"
assert_eq "978307200" "$(stat -c %Y "$CLONE/$M/a.md")" "autoStash: the waiting note was never stashed and rewritten"
assert_eq "waiting" "$(cat "$CLONE/$M/a.md")" "autoStash: note content"

# every git call in the two paths that write something (success and refusal
# after recording an identical note), logged
fake_exe git <<'EOS'
printf '%s\n' "$*" >>"$SANDBOX/git-argv.log"
exec "$REAL_GIT" "$@"
EOS
: >"$SANDBOX/git-argv.log"
fresh
upstream_write "$M/a.md" 'merged\n'
clone_write "$M/a.md" 'merged\n'
: >"$SANDBOX/git-argv.log"
sync_hook X=1
upstream_write "$M/b.md" 'merged b\n'
upstream_write "docs.txt" 'd\n'
clone_write "$M/b.md" 'merged b\n'
clone_write "docs.txt" 'untracked\n'
sync_hook X=1
assert_contains "$(cat "$SANDBOX/git-argv.log")" "merge --ff-only" "the log saw the merge (the check below is not vacuous)"
forbidden="$(grep -E -- '-C [^ ]+ (--literal-pathspecs |-c [^ ]+ )*(stash|reset|checkout|clean|restore|switch|rm|commit|push)( |$)' "$SANDBOX/git-argv.log" || true)"
assert_eq "" "$forbidden" "no destructive or publishing git command"

test_finish
