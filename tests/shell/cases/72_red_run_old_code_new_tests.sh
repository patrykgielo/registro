#!/bin/bash
###############################################################################
# Pins: scripts/local/red-run.sh runs the NEW tests on the OLD code without
# writing to the directory somebody works in.
#
# THE GAP IT CLOSES: "the test fails on the old code" was evidence nobody could
# repeat. Agents must not stash or check out in a shared tree, so each one
# improvised, and the read-only verifier could only write COULD NOT CHECK for
# the one claim a bug fix rests on.
#
#   - the copy gets the base version of every changed file outside tests/, loses
#     the files the change added, and keeps the tests as they are now;
#   - the same tests run first on the CURRENT code in the copy and must pass:
#     a test that fails in a copy for a reason of its own proves nothing;
#   - exit 0 only for a real red (a failed test), 1 when everything passes,
#     2 when there is no result: a crash, a control that is not green, no
#     container, a non-SQLite database, a cached configuration, a copy that is
#     short of a file, nothing to put back, an argument that is not a test path,
#     a directory that changed while the run went on;
#   - nothing is written through a link in the copy into the directory, which
#     is mounted in the same container;
#   - the directory is untouched and the copy is gone afterwards.
#
# `docker exec` is faked by running the command on the host; git, sh and tar
# are real. `php` is a fake that records what the copy looked like.
###############################################################################
set -uo pipefail
source "$(dirname "${BASH_SOURCE[0]}")/../lib/harness.sh"
test_start "red-run: new tests on the old code, in a copy; red, not red and no result are three different exits"

RED_RUN="$REPO_ROOT/scripts/local/red-run.sh"
sandbox_init
SANDBOX="$(cd "$SANDBOX" && pwd -P)"

R="$SANDBOX/app"
new_repo "$R" feature/x
mkdir -p "$R/app" "$R/tests/Feature" "$R/bootstrap/cache" "$R/storage/logs"
echo 'old' >"$R/app/Changed.php"
echo 'gone later' >"$R/app/Deleted.php"
echo 'base linked' >"$R/app/Linked.php"
echo 'old tool' >"$R/app/Tool.sh"
chmod +x "$R/app/Tool.sh"
mkdir "$R/app/Dir"
echo 'in a directory' >"$R/app/Dir/a.php"
echo 'old test' >"$R/tests/Feature/OldTest.php"
git -C "$R" add -A
git -C "$R" commit -qm base
git -C "$R" update-ref refs/remotes/origin/develop HEAD
BASE="$(git -C "$R" rev-parse HEAD)"
# the change: one commit and some uncommitted work on top of it
echo 'committed' >"$R/app/Changed.php"
git -C "$R" commit -qam "part one"
echo 'new' >"$R/app/Changed.php"
rm "$R/app/Deleted.php"
echo 'added' >"$R/app/Added.php"
echo 'new test' >"$R/tests/Feature/NewTest.php"
echo 'old test, edited' >"$R/tests/Feature/OldTest.php"
# ... and a file the change turned into a link to another file OF THE DIRECTORY,
# which holds work nobody has committed. Putting the old version back must not
# write through that link.
echo 'precious, uncommitted' >"$R/app/Victim.php"
rm "$R/app/Linked.php"
ln -s "$R/app/Victim.php" "$R/app/Linked.php"
# ... an executable file the change edited, and a directory it replaced with a file
echo 'new tool' >"$R/app/Tool.sh"
rm -r "$R/app/Dir"
echo 'now a file' >"$R/app/Dir"

mkdir -p "$SANDBOX/tmp"
# What the fake `php artisan test` answers: on the current code (control) and on
# the old code. It tells them apart by the content of app/Changed.php in its cwd.
export PHP_SAW="$SANDBOX/php-saw" PHP_MODE="$SANDBOX/php-mode" PHP_CONTROL="$SANDBOX/php-control"
export PHP_DB="$SANDBOX/php-db" PHP_TOUCH="$SANDBOX/php-touch" PHP_RUNS="$SANDBOX/php-runs" PHP_BG="$SANDBOX/php-bg"
echo red >"$PHP_MODE"
echo green >"$PHP_CONTROL"
echo sqlite >"$PHP_DB"

DOCKER_STATE="$SANDBOX/containers"
mkdir -p "$DOCKER_STATE"
export DOCKER_STATE
container() { printf '%s\n%s\n%s\n' "$2" "$3" "${4:-}" >"$DOCKER_STATE/$1"; }
fake_exe docker <<'EOS'
f() { sed -n "${2}p" "$DOCKER_STATE/$1"; }
case "$1" in
    inspect)
        [ -f "$DOCKER_STATE/$2" ] || exit 1
        echo "$(f "$2" 1)|$(f "$2" 2)|$(f "$2" 3)" ;;
    ps) exit 0 ;;
    exec)
        shift
        wd=""
        while :; do
            case "$1" in
                -i) shift ;;
                -w) wd="$2"; shift 2 ;;
                *) break ;;
            esac
        done
        shift # the container name
        if [ -n "$wd" ]; then cd "$wd" || exit 97; fi
        "$@" ;;
esac
EOS
fake_exe php <<'EOS'
case "$*" in
    *"config:show database.default"*)
        echo ""
        echo "  database.default ........ $(cat "$PHP_DB")  "
        exit 0 ;;
esac
verdict() {
    case "$1" in
        red) echo "  Tests:    1 failed, 1 passed (3 assertions)"; exit 1 ;;
        green) echo "  Tests:    2 passed (3 assertions)"; exit 0 ;;
        crash) echo "PHP Fatal error: something"; exit 255 ;;
        oddexit) echo "  Tests:    2 passed (3 assertions)"; exit 1 ;;
        skipped) echo "  Tests:    2 skipped (0 assertions)"; exit 0 ;;
        hang)
            # a process that outlives the killed client and still works in the copy
            setsid sleep 300 </dev/null >/dev/null 2>&1 &
            echo $! >"$PHP_BG"
            sleep 300 ;;
    esac
}
if [ "$(cat app/Changed.php 2>/dev/null)" = new ]; then
    echo control >>"$PHP_RUNS"
    verdict "$(cat "$PHP_CONTROL")"
fi
echo old >>"$PHP_RUNS"
{
    echo "cwd=$PWD"
    echo "args=$*"
    echo "changed=$(cat app/Changed.php 2>/dev/null)"
    echo "deleted=$(cat app/Deleted.php 2>/dev/null)"
    echo "added=$([ -e app/Added.php ] && echo present || echo absent)"
    echo "linked=$(cat app/Linked.php 2>/dev/null) ($([ -L app/Linked.php ] && echo link || echo file))"
    echo "tool=$(cat app/Tool.sh 2>/dev/null) ($([ -x app/Tool.sh ] && echo executable || echo plain))"
    echo "dir=$(cat app/Dir/a.php 2>/dev/null)"
    echo "newtest=$(cat tests/Feature/NewTest.php 2>/dev/null)"
    echo "oldtest=$(cat tests/Feature/OldTest.php 2>/dev/null)"
} >"$PHP_SAW"
# "somebody else is writing in the directory while the run goes on"
[ ! -s "$PHP_TOUCH" ] || echo 'edited meanwhile' >>"$(cat "$PHP_TOUCH")"
verdict "$(cat "$PHP_MODE")"
EOS

run() {
    : >"$PHP_RUNS"
    OUT="$(REGISTRO_RED_SRC="$R" REGISTRO_RED_TMP="$SANDBOX/tmp" bash "$RED_RUN" "$@" 2>&1)"
    RC=$?
}
status() { git -C "$R" status --porcelain -uall; }
copies() { find "$SANDBOX/tmp" -mindepth 1 -maxdepth 1 | wc -l | tr -d ' '; }
runs() { tr '\n' ' ' <"$PHP_RUNS"; }

container registro-app true "$R"
BEFORE="$(status)"

# --- 1. red: old code, new tests, directory untouched, copy gone -----------------
: >"$PHP_SAW"
run "$R" tests/Feature/NewTest.php tests/Feature/OldTest.php
assert_eq "0" "$RC" "green on the current code and a failed test on the old code is exit 0 (output: $OUT)"
assert_eq "control old " "$(runs)" "the control run on the current code comes first, then the old code"
assert_contains "$OUT" "control green -- Tests:    2 passed" "the control result is printed"
assert_contains "$OUT" "RESULT RED -- old code: Tests:    1 failed, 1 passed" "the result line carries the numbers"
assert_contains "$(cat "$PHP_SAW")" "changed=old" "the changed file has its BASE content in the copy (not the committed half, not the working tree)"
assert_contains "$(cat "$PHP_SAW")" "deleted=gone later" "a file the change deleted is back in the copy"
assert_contains "$(cat "$PHP_SAW")" "added=absent" "a file the change added is not in the copy"
assert_contains "$(cat "$PHP_SAW")" "newtest=new test" "the new test is in the copy"
assert_contains "$(cat "$PHP_SAW")" "oldtest=old test, edited" "an edited test keeps its current content"
assert_contains "$(cat "$PHP_SAW")" "args=artisan test tests/Feature/NewTest.php tests/Feature/OldTest.php" "exactly the named tests run"
assert_not_contains "$(cat "$PHP_SAW")" "cwd=$R" "the tests run in the copy, not in the directory"
assert_eq "new" "$(cat "$R/app/Changed.php")" "the directory keeps the new code"
assert_eq "$BEFORE" "$(status)" "git status of the directory is unchanged"
assert_eq "0" "$(copies)" "the copy is removed"
# the link: the old version is a regular file in the copy, and nothing went through it
assert_contains "$(cat "$PHP_SAW")" "linked=base linked (file)" "a file the change turned into a link is a plain file with its base content in the copy"
assert_eq "precious, uncommitted" "$(cat "$R/app/Victim.php")" "nothing was written through the link into the directory"
[ -L "$R/app/Linked.php" ] || fail "the link in the directory is still a link"
assert_contains "$(cat "$PHP_SAW")" "tool=old tool (executable)" "an executable file is put back executable"
assert_contains "$(cat "$PHP_SAW")" "dir=in a directory" "a directory the change replaced with a file is a directory again"

# --- 2. everything passes on the old code: not red -------------------------------
echo green >"$PHP_MODE"
run "$R" tests/Feature/NewTest.php
assert_eq "1" "$RC" "tests that pass on the old code are exit 1"
assert_contains "$OUT" "RESULT NOT RED" "and it says so"
assert_eq "0" "$(copies)" "the copy is removed after a green run too"

# --- 3. a crash on the old code is not a failing test -----------------------------
echo crash >"$PHP_MODE"
run "$R" tests/Feature/NewTest.php
assert_eq "2" "$RC" "a run without a 'Tests:' line is exit 2"
assert_contains "$OUT" "NO RESULT" "and it is named NO RESULT"
assert_not_contains "$OUT" "RESULT RED" "never counted as red"
assert_eq "0" "$(copies)" "the copy is removed after a crash"
# ... nor is a non-zero exit whose summary names no failed test
echo oddexit >"$PHP_MODE"
run "$R" tests/Feature/NewTest.php
assert_eq "2" "$RC" "a non-zero exit with no failed test in the summary is exit 2"
assert_not_contains "$OUT" "RESULT RED" "and never red"
# ... nor is a run in which no test passed "not red"
echo skipped >"$PHP_MODE"
run "$R" tests/Feature/NewTest.php
assert_eq "2" "$RC" "everything skipped on the old code is exit 2, not 'passes on both'"
assert_not_contains "$OUT" "RESULT NOT RED" "and it is not called not red"
echo red >"$PHP_MODE"
echo skipped >"$PHP_CONTROL"
run "$R" tests/Feature/NewTest.php
assert_eq "2" "$RC" "a control in which nothing passed is not green: exit 2"
assert_eq "control " "$(runs)" "and the old code was not run"
echo green >"$PHP_CONTROL"

# --- 3b. an interrupted run stops what it started and removes the copy --------------
# The client is killed; a process it started lives on inside the copy.
echo hang >"$PHP_MODE"
: >"$PHP_RUNS"
: >"$PHP_BG"
REGISTRO_RED_SRC="$R" REGISTRO_RED_TMP="$SANDBOX/tmp" setsid bash "$RED_RUN" "$R" tests/Feature/NewTest.php >"$SANDBOX/int.out" 2>&1 &
pid=$!
for _ in $(seq 1 100); do
    [ -s "$PHP_BG" ] && break
    sleep 0.1
done
[ -s "$PHP_BG" ] || fail "the interrupted run got as far as the old code"
bg="$(cat "$PHP_BG")"
kill -TERM -- "-$pid" 2>/dev/null || kill -TERM "$pid"
wait "$pid"
RC=$?
assert_eq "2" "$RC" "an interrupted run is exit 2 (output: $(cat "$SANDBOX/int.out"))"
assert_contains "$(cat "$SANDBOX/int.out")" "red-run: interrupted" "and says so"
assert_not_contains "$(cat "$SANDBOX/int.out")" "RESULT" "with no verdict"
for _ in $(seq 1 30); do
    kill -0 "$bg" 2>/dev/null || break
    sleep 0.1
done
if kill -0 "$bg" 2>/dev/null; then
    kill "$bg" 2>/dev/null
    fail "a process still working in the copy is stopped"
fi
assert_eq "0" "$(copies)" "the copy is removed after an interrupt"
assert_eq "$BEFORE" "$(status)" "and the directory is untouched"
echo red >"$PHP_MODE"

# --- 3c. the reader of the output goes away: the copy is still removed ---------------
# After the first line, so the next message is written when the copy already exists.
# The test asks for the default action of SIGPIPE itself: a caller may have it
# ignored already, and an ignored signal stays ignored in every child.
if env --default-signal=PIPE true 2>/dev/null; then
    REGISTRO_RED_SRC="$R" REGISTRO_RED_TMP="$SANDBOX/tmp" env --default-signal=PIPE \
        bash "$RED_RUN" "$R" tests/Feature/NewTest.php 2>&1 | head -n 1 >/dev/null
    assert_eq "0" "$(copies)" "a run whose output nobody reads any more still removes its copy"
fi

# --- 4. the control: tests that fail in the copy on the CURRENT code prove nothing --
for control in red crash; do
    echo "$control" >"$PHP_CONTROL"
    : >"$PHP_SAW"
    run "$R" tests/Feature/NewTest.php
    assert_eq "2" "$RC" "control $control: exit 2"
    assert_contains "$OUT" "not green in the copy even on the CURRENT code" "control $control: with the reason"
    assert_not_contains "$OUT" "RESULT RED" "control $control: never red"
    assert_eq "control " "$(runs)" "control $control: the old code was not run at all"
    assert_eq "0" "$(copies)" "control $control: the copy is removed"
done
echo green >"$PHP_CONTROL"

# --- 5. an explicit base ---------------------------------------------------------
: >"$PHP_SAW"
run --base HEAD "$R" tests/Feature/NewTest.php
assert_eq "0" "$RC" "--base is accepted"
assert_contains "$(cat "$PHP_SAW")" "changed=committed" "the copy has the named base, here the last commit"

# --- 6. the copy would not test on SQLite: nothing runs ---------------------------
echo mysql >"$PHP_DB"
run "$R" tests/Feature/NewTest.php
assert_eq "2" "$RC" "a non-SQLite test database is exit 2"
assert_contains "$OUT" "would not test on SQLite (database.default: mysql)" "with the reason"
assert_eq "" "$(runs)" "and no test was started"
assert_eq "0" "$(copies)" "the copy is removed"
echo sqlite >"$PHP_DB"

# --- 7. somebody edits the directory during the run: no result ---------------------
# An edit to a file that is ALREADY modified: the list of changed names stays the same.
echo "$R/app/Changed.php" >"$PHP_TOUCH"
run "$R" tests/Feature/NewTest.php
assert_eq "2" "$RC" "the directory changed during the run: exit 2"
assert_contains "$OUT" "changed during the run" "with the reason"
assert_not_contains "$OUT" "RESULT RED" "and no verdict"
: >"$PHP_TOUCH"
echo 'new' >"$R/app/Changed.php"

# --- 8. an incomplete copy is no result --------------------------------------------
if [ "$(id -u)" -ne 0 ]; then
    echo secret >"$R/storage/unreadable"
    chmod 000 "$R/storage/unreadable"
    run "$R" tests/Feature/NewTest.php
    assert_eq "2" "$RC" "a file the copy could not read: exit 2"
    assert_contains "$OUT" "could not copy" "with the reason"
    assert_eq "" "$(runs)" "and no test was started on a short copy"
    assert_eq "0" "$(copies)" "the partial copy is removed"
    chmod 600 "$R/storage/unreadable"
    rm "$R/storage/unreadable"
fi

# --- 9. arguments that are not test paths are refused before anything runs --------
: >"$CALL_LOG"
for bad in "--filter=X" "-dfoo=bar" "app/Changed.php" "tests/../app/Changed.php" "tests/Feature/Missing.php"; do
    run "$R" "$bad"
    assert_eq "2" "$RC" "[$bad] is refused"
done
assert_not_contains "$(cat "$CALL_LOG")" "docker exec" "nothing was executed in the container for refused arguments"

# --- 10. a cached configuration ---------------------------------------------------
: >"$R/bootstrap/cache/config.php"
run "$R" tests/Feature/NewTest.php
assert_eq "2" "$RC" "a cached configuration is exit 2"
assert_contains "$OUT" "bootstrap/cache/config.php" "and it is named"
rm "$R/bootstrap/cache/config.php"

# --- 11. no container that mounts the directory ------------------------------------
container registro-app true "$SANDBOX/elsewhere"
: >"$CALL_LOG"
run "$R" tests/Feature/NewTest.php
assert_eq "2" "$RC" "no container for the directory is exit 2"
assert_contains "$OUT" "no running container mounts" "with the reason"
assert_not_contains "$(cat "$CALL_LOG")" "docker exec" "and nothing ran in the stranger"
container registro-app true "$R"

# --- 12. only tests changed: there is no old code to compare with -------------------
rm "$R/app/Added.php" "$R/app/Victim.php" "$R/app/Linked.php" "$R/app/Dir"
git -C "$R" checkout -q "$BASE" -- app
run "$R" tests/Feature/NewTest.php
assert_eq "2" "$RC" "nothing outside tests/ differs: exit 2"
assert_contains "$OUT" "nothing outside tests/ differs" "with the reason"

# --- 13. a linked DIRECTORY in the copy: nothing is created or written through it -----
# The directory is mounted in the same container, so a link that git ignores (and
# the copy therefore keeps) can lead from the copy straight back into it.
R2="$SANDBOX/app2"
new_repo "$R2" feature/y
mkdir -p "$R2/app/Ign/deeper" "$R2/tests/Feature" "$R2/app/Real"
echo 'old' >"$R2/app/Ign/deeper/old.php"
echo 'kept' >"$R2/app/Real/keep.php"
echo 'a test' >"$R2/tests/Feature/NewTest.php"
git -C "$R2" add -A
git -C "$R2" commit -qm base
git -C "$R2" update-ref refs/remotes/origin/develop HEAD
rm -r "$R2/app/Ign"
echo '/app/Ign' >"$R2/.gitignore"
ln -s "$R2/app/Real" "$R2/app/Ign"
echo new >"$R2/app/Changed.php"
container registro-app true "$R2"
: >"$PHP_RUNS"
OUT="$(REGISTRO_RED_SRC="$R2" REGISTRO_RED_TMP="$SANDBOX/tmp" bash "$RED_RUN" "$R2" tests/Feature/NewTest.php 2>&1)"
RC=$?
assert_eq "2" "$RC" "a file that could only be put back through a link out of the copy: exit 2 (output: $OUT)"
assert_contains "$OUT" "could not put app/Ign/deeper/old.php back" "with the file named"
[ ! -e "$R2/app/Real/deeper" ] || fail "no directory was created in the real directory through the link"
assert_eq "keep.php" "$(ls "$R2/app/Real")" "and nothing was written there"
assert_eq "0" "$(copies)" "the copy is removed"

test_finish
