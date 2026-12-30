#!/bin/bash
###############################################################################
# Pins: the subagent quality gate leaves one line per outcome in a file the
# coordinating session can read.
#
# THE GAP: on exit 0 the hook's stderr reaches nobody and its systemMessage only
# the person at the screen. A session that delegated work to an agent could not
# tell "the gate passed" from "the gate never ran" -- and a plain pass printed
# nothing at all.
#
#   - a pass, a skip and a block each append a line naming the directory;
#   - the file is <main checkout>/storage/logs/subagent-quality-gate.log, also
#     when the change is in another worktree;
#   - where storage/logs/ does not exist nothing is created;
#   - a log that cannot be written never changes the gate's verdict.
#
# `docker` is faked; git is real.
###############################################################################
set -uo pipefail
source "$(dirname "${BASH_SOURCE[0]}")/../lib/harness.sh"
test_start "subagent gate: every outcome leaves a line in the main checkout's log, and the log never changes the verdict"

HOOK="$REPO_ROOT/.claude/hooks/subagent-quality-gate.sh"
sandbox_init
SANDBOX="$(cd "$SANDBOX" && pwd -P)"

R="$SANDBOX/app"
W="$SANDBOX/app-side"
new_repo "$R" develop
mkdir -p "$R/storage/logs"
printf '*\n!.gitignore\n' >"$R/storage/logs/.gitignore"
: >"$R/artisan"
echo '{"a":1}' >"$R/composer.lock"
printf '/vendor\n' >"$R/.gitignore"
git -C "$R" add -A
git -C "$R" commit -qm skeleton
git -C "$R" worktree add -q -b feature/side "$W" >/dev/null 2>&1
LOG="$R/storage/logs/subagent-quality-gate.log"

DOCKER_STATE="$SANDBOX/containers"
mkdir -p "$DOCKER_STATE"
export DOCKER_STATE PINT_RC="$SANDBOX/pint-rc"
echo 0 >"$PINT_RC"
container() { printf '%s\n%s\n%s\n' "$2" "$3" "${4:-}" >"$DOCKER_STATE/$1"; }
fake_exe docker <<'EOS'
f() { sed -n "${2}p" "$DOCKER_STATE/$1"; }
case "$1" in
    inspect)
        [ -f "$DOCKER_STATE/$2" ] || exit 1
        echo "$(f "$2" 1)|$(f "$2" 2)|$(f "$2" 3)" ;;
    exec)
        case "$*" in
            *"pint --test"*) exit "$(cat "$PINT_RC")" ;;
            *"artisan test"*) echo "  Tests:    3 passed (5 assertions)" ;;
        esac ;;
esac
exit 0
EOS

INPUT='{}'
gate() {
    printf '%s' "$INPUT" | env -u REGISTRO_HOOK_ASSUME_WINDOWS -u REGISTRO_TESTS -u REGISTRO_APP_CONTAINER \
        REGISTRO_HOOK_ORIGIN=windows REGISTRO_WSL_TREE="$R" CLAUDE_PROJECT_DIR="$R" \
        bash "$HOOK" >"$SANDBOX/stdout" 2>"$SANDBOX/stderr"
    RC=$?
}
log() { cat "$LOG" 2>/dev/null || true; }
name_w="$(bash -c 'source "$1/.claude/hooks/lib/worktree-stack.sh" && registro_wt_name "$2"' _ "$REPO_ROOT" "$W")"

# --- 1. nothing changed anywhere: said in the log ---------------------------------
gate
assert_eq "0" "$RC" "no change: exit 0"
assert_contains "$(log)" "nothing to check" "a run with nothing to check is recorded"

# --- 2. a pass in a side worktree is recorded in the MAIN checkout's log ------------
container "$name_w" true "$W" "$R/vendor"
echo '<?php // side' >"$W/side.php"
: >"$LOG"
gate
assert_eq "0" "$RC" "pass: exit 0"
assert_contains "$(log)" "PASSED -- $W in '$name_w'" "the pass names the directory and the container"
assert_contains "$(log)" "Tests:    3 passed" "and carries the test summary"
[ ! -e "$W/storage/logs/subagent-quality-gate.log" ] || fail "the log belongs in the main checkout, not in the worktree"
case "$(log | head -1)" in
    20[0-9][0-9]-[0-9][0-9]-[0-9][0-9]T*) ;;
    *) fail "each line starts with a timestamp, got: $(log | head -1)" ;;
esac
assert_eq "" "$(git -C "$R" status --porcelain)" "the log is gitignored: the main checkout stays clean"
# a second stop APPENDS: the history of earlier stops stays readable
gate
assert_eq "2" "$(grep -c 'PASSED -- ' "$LOG")" "the second pass is a second line, the first one is still there"

# --- 2b. the second stop after a block is not checked -- and says so ----------------
# Without a line, the PASSED above would read as the verdict on this stop.
INPUT='{"stop_hook_active": true}'
: >"$LOG"
gate
assert_eq "0" "$RC" "second stop: exit 0"
assert_contains "$(log)" "NOT VERIFIED -- second stop after a block" "the unchecked second stop is recorded as not verified"
assert_not_contains "$(log)" "PASSED" "and never as a pass"
INPUT='{}'

# --- 3. a skip (no container) is recorded -------------------------------------------
rm "$DOCKER_STATE/$name_w"
: >"$LOG"
gate
assert_eq "0" "$RC" "skip: exit 0"
assert_contains "$(log)" "SKIPPED" "the skip is recorded"
assert_contains "$(log)" "$W" "with the directory"
assert_not_contains "$(log)" "PASSED" "and never as a pass"

# --- 4. a block is recorded, and still blocks ----------------------------------------
container "$name_w" true "$W" "$R/vendor"
echo 1 >"$PINT_RC"
: >"$LOG"
gate
assert_eq "2" "$RC" "block: exit 2"
assert_contains "$(log)" "BLOCKED -- $W: Pint style check failed" "the block is recorded with its reason"
echo 0 >"$PINT_RC"

# --- 5. a log that cannot be written does not change the verdict ----------------------
rm -f "$LOG"
mkdir "$LOG" # a directory where the file should be: every append fails
gate
assert_eq "0" "$RC" "an unwritable log: the pass is still a pass"
assert_not_contains "$(cat "$SANDBOX/stdout")" "SKIPPED" "and nothing is reported as skipped"
assert_not_contains "$(cat "$SANDBOX/stderr")" "subagent-quality-gate.log" "and the failed write prints nothing"
rmdir "$LOG"

# --- 6. no storage/logs/ in the main checkout: nothing is created ----------------------
git -C "$R" rm -rq storage
git -C "$R" commit -qm "no storage"
rm -rf "$R/storage"
gate
assert_eq "0" "$RC" "no storage/logs: exit 0"
[ ! -e "$R/storage" ] || fail "the gate must not create storage/ in the main checkout"

test_finish
