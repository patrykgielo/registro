#!/bin/bash
###############################################################################
# Pins: session-sync.sh -- a NEW (untracked) agent memory note survives the
# fast-forward and is counted at session start. Before, the hook looked at
# tracked files only, so new notes piled up unseen.
###############################################################################
set -uo pipefail
source "$(dirname "${BASH_SOURCE[0]}")/../lib/harness.sh"
source "$(dirname "${BASH_SOURCE[0]}")/../lib/agent_memory_fixture.sh"
test_start "session-sync.sh: a new untracked memory note does not block the fast-forward and is counted"
memory_fixture

fresh
upstream_write ".claude/rules/two.md" 'rule two\n'
clone_write "$M/fresh-note.md" 'brand new\n'
sync_hook X=1
assert_eq "$(origin_head)" "$(head_of "$CLONE")" "the clone was fast-forwarded"
assert_eq "brand new" "$(cat "$CLONE/$M/fresh-note.md")" "the new note is unchanged"
assert_contains "$OUT" "1 agent memory note waits" "the report counts it"

# every file counts, also inside a folder git has never seen and with a space
fresh
clone_write ".claude/agent-memory/another-agent/MEMORY.md" 'index\n'
clone_write ".claude/agent-memory/another-agent/with space.md" 'x\n'
sync_hook X=1
assert_contains "$OUT" "2 agent memory notes wait" "files are counted, not folders"

# a new file elsewhere is not a note
fresh
mkdir -p "$CLONE/.local-setup" && echo keep >"$CLONE/.local-setup/x.txt"
sync_hook X=1
assert_eq "" "$OUT" "an untracked file outside the memory folder is not counted"

test_finish
