#!/bin/bash
###############################################################################
# Pins: session-sync.sh -- the allowance for agent memory notes must not widen
# to anything else. A dirty tracked file outside .claude/agent-memory/, alone or
# mixed with notes, still means: no fast-forward, a report, nothing touched.
###############################################################################
set -uo pipefail
source "$(dirname "${BASH_SOURCE[0]}")/../lib/harness.sh"
source "$(dirname "${BASH_SOURCE[0]}")/../lib/agent_memory_fixture.sh"
test_start "session-sync.sh: a dirty tracked file outside agent memory still blocks, alone or mixed with notes"
memory_fixture

expect_blocked() {
    local label="$1" head st idx
    head="$(head_of "$CLONE")"
    st="$(status_of "$CLONE")"
    idx="$(index_of "$CLONE")"
    sync_hook X=1
    assert_eq "$head" "$(head_of "$CLONE")" "$label: clone NOT moved"
    assert_eq "$st" "$(status_of "$CLONE")" "$label: status unchanged"
    assert_eq "$idx" "$(index_of "$CLONE")" "$label: index unchanged"
    assert_contains "$OUT" "uncommitted changes to tracked files" "$label: today's report"
}

fresh
upstream_write ".claude/rules/two.md" 'rule two, scenario 1\n'
clone_write "CLAUDE.md" '# CLAUDE\nlocal edit\n'
expect_blocked "outside only"

fresh
upstream_write "$M/b.md" 'merged b\n'
clone_write "CLAUDE.md" '# CLAUDE\nlocal edit\n'
clone_write "$M/a.md" 'changed a\n'
clone_write "$M/b.md" 'merged b\n'
expect_blocked "mixed with a waiting and an identical note"

fresh
upstream_write ".claude/rules/two.md" 'rule two, scenario 2\n'
clone_write "code.php" '<?php // staged\n'
git -C "$CLONE" add code.php
expect_blocked "staged only"

# the neighbouring folder is not the memory folder
fresh
upstream_write ".claude/rules/two.md" 'rule two, scenario 3\n'
clone_write ".claude/rules/one.md" 'edited rule\n'
expect_blocked "a rule file under .claude/"

fresh
upstream_write ".claude/rules/two.md" 'rule two, scenario 4\n'
git -C "$CLONE" mv "$M/a.md" moved-out.md
expect_blocked "a note moved out of the memory folder"

test_finish
