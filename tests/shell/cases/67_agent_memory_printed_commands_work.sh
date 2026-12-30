#!/bin/bash
###############################################################################
# Pins: every command the hook and the script print can be run as printed.
#
# THE BUG: right after a session start had moved the clone, the printed --check
# stopped with "does not contain the commit the start folder is on" -- nothing
# had fetched the WSL tree. CHECK ONLY did not say how to record, and the last
# lines showed a WSL path to somebody sitting in Git Bash.
#
# Here the printed lines are cut out of the output and executed, with the same
# fake wsl.exe the other cases use.
###############################################################################
set -uo pipefail
source "$(dirname "${BASH_SOURCE[0]}")/../lib/harness.sh"
source "$(dirname "${BASH_SOURCE[0]}")/../lib/agent_memory_fixture.sh"
test_start "memory notes: the printed commands run as printed, from the session start to the publishing step"
memory_fixture

command_in() { printf '%s\n' "$1" | grep -o 'MSYS_NO_PATHCONV=1 wsl\.exe .*' | sed -n "${2:-1}p"; }
# run_printed COMMAND -- as somebody pasting it would, with WSL's own variable
# set inside, which is how the script knows it was called through wsl.exe.
run_printed() {
    OUT="$(env -u REGISTRO_WIN_CLONE -u AGENT_MEMORY_BRANCH WSL_DISTRO_NAME=Distro bash -c "$1" 2>&1)"
    RC=$?
}
hook_message() {
    printf '%s' "$OUT" | python3 -c 'import json, sys; print(json.load(sys.stdin)["systemMessage"])'
}

fresh
clone_write "$M/a.md" 'note a\nsecond line\nlearned today\n'
upstream_write "code.php" '<?php // moved\n'
sync_hook X=1
assert_eq "$(origin_head)" "$(head_of "$CLONE")" "the clone moved; the tree was not fetched"
printed="$(command_in "$(hook_message)")"
assert_contains "$printed" "--check" "the hook prints a command"

tree_refs="$(git -C "$TREE" for-each-ref)"
run_printed "$printed"
assert_eq "0" "$RC" "the hook's command works right after the fast-forward (${OUT})"
assert_contains "$OUT" "+learned today" "...and shows the note"
assert_contains "$OUT" "CHECK ONLY" "...as a look only"
assert_eq "$tree_refs" "$(git -C "$TREE" for-each-ref)" "...without touching a single ref of the tree"

record="$(command_in "$OUT")"
assert_contains "$record" "agent-memory-pr.sh" "CHECK ONLY says how to record"
assert_not_contains "$record" "--check" "...without --check"
run_printed "$record"
assert_eq "0" "$RC" "the printed record command works (${OUT})"
branch="$(git -C "$TREE" for-each-ref --format='%(refname:short)' 'refs/heads/feature/agent-memory-*')"
assert_contains "$branch" "feature/agent-memory-" "...and creates the branch"
assert_eq "" "$(git -C "$ORIGIN" for-each-ref 'refs/heads/feature/*')" "nothing was published by the script"

publish_line="$(command_in "$OUT")"
assert_contains "$publish_line" "-e git -C" "the next step is given in the Git Bash form"
assert_contains "$OUT" "gh pr create --base develop --head $branch" "...and the pull request command"
run_printed "$publish_line"
assert_eq "0" "$RC" "the printed publishing command works when a person runs it (${OUT})"
assert_eq "$(git -C "$TREE" rev-parse "$branch")" "$(git -C "$ORIGIN" rev-parse "refs/heads/$branch")" "...on the sandbox origin"

# options survive into the printed command, and a path with a space is quoted
fresh
git -C "$TREE" worktree add -q "$SANDBOX/a tree" -b spare 2>/dev/null
upstream_write "$M/a.md" 'upstream text\n'
clone_write "$M/a.md" 'local text\n'
clone_write "$M/p.md" 'ask someone@company.pl\n'
sync_hook X=1
run_printed "MSYS_NO_PATHCONV=1 wsl.exe -d Distro -e bash '$CLONE/scripts/local/agent-memory-pr.sh' --check --branch feature/kept --take-clone '$M/a.md' --allow '$M/p.md' '$SANDBOX/a tree'"
# the start folder did not move (conflict), so it has not fetched less than the tree
assert_eq "0" "$RC" "check with options (${OUT})"
record="$(command_in "$OUT")"
run_printed "$record"
assert_eq "0" "$RC" "the record command keeps --take-clone, --allow and --branch ($record -> $OUT)"
assert_eq "local text" "$(git -C "$TREE" show "feature/kept:$M/a.md")" "...and records them"
git -C "$TREE" worktree remove --force "$SANDBOX/a tree"

# outside WSL there is no wsl.exe to go through
fresh
clone_write "$M/a.md" 'x\n'
OUT="$(env -u WSL_DISTRO_NAME REGISTRO_WIN_CLONE="$CLONE" bash "$REPO_ROOT/scripts/local/agent-memory-pr.sh" --check "$TREE" 2>&1)"
assert_not_contains "$OUT" "wsl.exe" "not inside WSL: plain commands"
assert_contains "$OUT" "bash '" "...still a command to run"

test_finish
