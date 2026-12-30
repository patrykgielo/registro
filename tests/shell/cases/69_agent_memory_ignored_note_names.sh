#!/bin/bash
###############################################################################
# Pins: a note whose name an ignore rule matches is named, not silently left
# behind.
#
# THE BUG: with the repository's own ignore rules a note called
# feedback_db_credentials.md, *.sql or *.key was invisible to `git status`: the
# hook counted nothing and the script said "Nothing to record". And when upstream
# tracked such a name, every session start refused the merge without saying why.
###############################################################################
set -uo pipefail
source "$(dirname "${BASH_SOURCE[0]}")/../lib/harness.sh"
source "$(dirname "${BASH_SOURCE[0]}")/../lib/agent_memory_fixture.sh"
test_start "memory notes: files hidden by ignore rules are named by the hook and the script, and never block silently"
memory_fixture

# the repository's real ignore rules, part of the sandbox's starting point
cp "$REPO_ROOT/.gitignore" "$SEED/.gitignore"
publish
SEED_START="$(git -C "$SEED" rev-parse HEAD)"
C="$M/feedback_db_credentials.md"

run_pr() {
    OUT="$(env REGISTRO_WIN_CLONE="$CLONE" bash "$REPO_ROOT/scripts/local/agent-memory-pr.sh" "$@" 2>&1)"
    RC=$?
}

fresh
clone_write "$C" 'never store the password here\n'
clone_write "$M/dump.sql" 'select 1;\n'
clone_write "$M/id.key" 'x\n'
clone_write "$M/.DS_Store" 'litter\n'
assert_eq "" "$(status_of "$CLONE")" "fixture: git status does not see them"
sync_hook X=1
assert_contains "$OUT" "ignore rules hide" "the hook says so"
assert_contains "$OUT" "$C" "...naming the credentials note"
assert_contains "$OUT" "$M/dump.sql" "...the sql file"
assert_contains "$OUT" "$M/id.key" "...and the key file"
assert_not_contains "$OUT" ".DS_Store" "operating system litter is not reported"
assert_not_contains "$OUT" "wait" "they are not counted as waiting: nothing would collect them"

run_pr --check "$TREE"
assert_eq "0" "$RC" "script: exit status"
assert_contains "$OUT" "NOT recorded" "the script says so"
assert_contains "$OUT" "$C" "...by name"
assert_contains "$OUT" "Nothing to record" "nothing else waits"

clone_write "$M/a.md" 'a real change\n'
run_pr "$TREE"
assert_eq "0" "$RC" "with a real note beside them (${OUT})"
assert_contains "$OUT" "$M/dump.sql" "still named"
assert_eq "$M/a.md" "$(git -C "$TREE" diff --name-only 'origin/develop' "$(git -C "$TREE" for-each-ref --format='%(refname)' 'refs/heads/feature/agent-memory-*')")" "only the real note is recorded"

# --- upstream tracks such a name -------------------------------------------------
fresh
clone_write "$C" 'local version\n'
upstream_write "$C" 'upstream version\n'
head="$(head_of "$CLONE")"
idx="$(index_of "$CLONE")"
sync_hook X=1
assert_eq "$head" "$(head_of "$CLONE")" "different content: not moved"
assert_eq "local version" "$(cat "$CLONE/$C")" "different content: file kept"
assert_eq "$idx" "$(index_of "$CLONE")" "different content: index unchanged"
assert_contains "$OUT" "differently: $C" "different content: the file is named"

fresh
clone_write "$C" 'same\n'
upstream_write "$C" 'same\n'
sync_hook X=1
assert_eq "$(origin_head)" "$(head_of "$CLONE")" "identical content: fast-forwarded"
assert_eq "same" "$(cat "$CLONE/$C")" "identical content: kept"
assert_eq "" "$(status_of "$CLONE")" "identical content: clean"

test_finish
