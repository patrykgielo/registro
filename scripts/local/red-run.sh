#!/usr/bin/env bash
###############################################################################
# Red run: the tests of a change against the code from BEFORE the change.
#
#   bash scripts/local/red-run.sh [--base <ref>] <dir> <test path>...
#
# "The new test fails on the old code" is evidence nobody could repeat without
# putting old code into a directory somebody is working in. This does it in a
# throwaway copy INSIDE the test container of <dir>:
#   1. copies the mounted directory to a temporary directory in the container;
#   2. CONTROL: runs `php artisan test <test path>...` in the copy as it is. It
#      must pass: a test that fails in a copy for a reason of its own (no .git,
#      no node_modules, another path) would otherwise count as proof;
#   3. in the copy, puts every changed file OUTSIDE tests/ back to <base>
#      (a file the change added is removed) and leaves tests/ as it is now;
#   4. runs the same tests again;
#   5. removes the copy.
# The script does not write to <dir>, and checks at the end that nothing there
# changed while it ran. <base> defaults to the merge base with origin/develop,
# which is also right for work that is not committed yet.
#
# Exit: 0 = RED      green on the current code, at least one failed test on the old
#       1 = NOT RED  everything passed on the old code: the tests do not prove the change
#       2 = no result (nothing ran, the control was not green, or a run crashed);
#           the message says why
#
# Guide: app/docs/guides/praca-w-kilku-katalogach.md
###############################################################################

set -uo pipefail

SCRIPT_DIR="$(cd "${BASH_SOURCE[0]%/*}" && pwd -P)"
ROOT="${SCRIPT_DIR%/scripts/local}"
# shellcheck source=../../.claude/hooks/lib/worktree-stack.sh
source "$ROOT/.claude/hooks/lib/worktree-stack.sh"

# Where the container has the directory, and where the copy goes. The shell
# tests of this script point both at a sandbox; nothing else should set them.
SRC="${REGISTRO_RED_SRC:-/var/www}"
TMP_BASE="${REGISTRO_RED_TMP:-/tmp}"

no_result() {
    echo "red-run: NO RESULT -- $*" >&2
    exit 2
}

usage() {
    echo "usage: $0 [--base <ref>] <dir> <test path under tests/>..." >&2
    exit 2
}

BASE=""
if [ "${1:-}" = "--base" ]; then
    [ $# -ge 2 ] || usage
    BASE="$2"
    shift 2
fi
[ $# -ge 2 ] || usage
[ -d "$1" ] || no_result "no such directory: $1"
DIR="$(registro_realdir "$1")"
shift

[ "$(registro_git_at "$DIR" rev-parse --show-toplevel 2>/dev/null)" = "$DIR" ] ||
    no_result "$DIR is not the top directory of a git work tree"

# Only paths of existing tests: an option here would reach `php artisan test`.
for t in "$@"; do
    case "$t" in
        tests/*) ;;
        *) no_result "'$t' is not a path under tests/ (options are not accepted)" ;;
    esac
    case "$t" in
        *..*) no_result "'$t' must not contain '..'" ;;
    esac
    [ -e "$DIR/$t" ] || no_result "no such test path in $DIR: $t"
done

if [ -z "$BASE" ]; then
    BASE="$(registro_git_at "$DIR" merge-base HEAD origin/develop 2>/dev/null)" ||
        no_result "could not find the merge base of HEAD and origin/develop in $DIR; name one with --base"
fi
BASE_SHA="$(registro_git_at "$DIR" rev-parse --verify --quiet "${BASE}^{commit}")" ||
    no_result "'$BASE' is not a commit in $DIR"

# Same refusals as the quality gate: a cached configuration outranks the test
# environment, and tests in a container that does not mount <dir> prove nothing.
[ ! -e "$DIR/bootstrap/cache/config.php" ] ||
    no_result "$DIR has bootstrap/cache/config.php, which overrides the test environment. Remove it first"
command -v docker >/dev/null 2>&1 || no_result "docker is not available here (run this inside WSL)"
if ! registro_container_for "$DIR"; then
    if [ "$REGISTRO_DOCKER_DOWN" -eq 1 ]; then
        no_result "$REGISTRO_CONTAINER_WHY"
    fi
    no_result "no running container mounts $DIR ($REGISTRO_CONTAINER_WHY). Start one with: $(registro_stack_command "$DIR" "$ROOT")"
fi
C="$REGISTRO_CONTAINER"

# What the change touched outside tests/: tracked files against the base
# (committed or not), and new files git does not track yet. A path that was a
# plain file at the base is put back; anything else the change brought is removed.
RESTORE=()
RESTORE_EXEC=()
REMOVE=()
while IFS= read -r -d '' f; do
    mode="$(registro_git_at "$DIR" ls-tree "$BASE_SHA" -- "$f" 2>/dev/null | awk '{ print $1 }')"
    case "$mode" in
        100644) RESTORE+=("$f"); RESTORE_EXEC+=(0) ;;
        100755) RESTORE+=("$f"); RESTORE_EXEC+=(1) ;;
        120000) no_result "$f was a symbolic link at ${BASE_SHA:0:7}: this script does not rebuild links" ;;
        *) REMOVE+=("$f") ;;
    esac
done < <(registro_git_at "$DIR" diff --name-only --no-renames -z "$BASE_SHA" -- . ':(exclude)tests')
while IFS= read -r -d '' f; do
    REMOVE+=("$f")
done < <(registro_git_at "$DIR" ls-files --others --exclude-standard -z -- . ':(exclude)tests')

[ $((${#RESTORE[@]} + ${#REMOVE[@]})) -gt 0 ] ||
    no_result "nothing outside tests/ differs from ${BASE_SHA:0:7} in $DIR, so the old code is the current code"

# fingerprint -- names AND content of everything that differs from HEAD, so a
# second edit to an already modified file is seen too.
fingerprint() {
    registro_git_at "$DIR" status --porcelain -uall
    registro_git_at "$DIR" diff HEAD --binary | sha1sum
    registro_git_at "$DIR" ls-files --others --exclude-standard -z |
        (cd "$DIR" && xargs -0 -r sha1sum 2>/dev/null) | sha1sum
}
STATE_BEFORE="$(fingerprint)"

RED="$TMP_BASE/red-run-$$-$RANDOM"
COPY_GONE=1
cleanup() {
    # Finish whatever happens: a second Ctrl+C or a message to a reader that
    # is gone must not leave the copy behind.
    trap '' INT TERM HUP PIPE
    # A `docker exec` client that was killed leaves its process running in the
    # container: stop whatever still works inside the copy, then remove it.
    # shellcheck disable=SC2016  # $1 belongs to the shell inside the container
    docker exec "$C" sh -c 'for p in /proc/[0-9]*; do case "$(readlink "$p/cwd" 2>/dev/null)" in "$1" | "$1"/*) kill "${p#/proc/}" 2>/dev/null ;; esac; done; exit 0' _ "$RED" >/dev/null 2>&1 || true
    docker exec "$C" rm -rf "$RED" >/dev/null 2>&1 || true
    # shellcheck disable=SC2016
    if docker exec "$C" sh -c 'test ! -e "$1"' _ "$RED" >/dev/null 2>&1; then
        COPY_GONE=1
    else
        COPY_GONE=0
        echo "red-run: WARNING: the copy $RED is still in '$C' (remove it: docker exec $C rm -rf $RED)" >&2
    fi
}
# A reader of this output that has gone away ends the run (bash still runs the
# EXIT trap), which is right: nobody is left to read a result.
trap cleanup EXIT
trap 'echo "red-run: interrupted" >&2; exit 2' INT TERM HUP

# summary_of OUTPUT -- the last 'Tests: N ...' line, without colours.
summary_of() {
    printf '%s\n' "$1" | sed 's/\x1b\[[0-9;]*[A-Za-z]//g' |
        grep -E '^[[:space:]]*Tests:[[:space:]]+[0-9]+' | tail -1 | sed 's/^[[:space:]]*//' || true
}
# A run with no passed test (everything skipped, say) is green for nobody.
has_passed() { printf '%s' "$1" | grep -Eq '[0-9]+ passed'; }

echo "red-run: $DIR against ${BASE_SHA:0:7}, in container '$C'"
COPY_GONE=0
# pipefail: a source tar that could not read a file must not leave a copy that
# is quietly short of it.
# shellcheck disable=SC2016  # $1 and $2 belong to the shell inside the container
docker exec "$C" bash -c 'set -o pipefail; mkdir "$1" && cd "$2" && tar --exclude=./node_modules --exclude=./.git --exclude=./public/storage --exclude="./storage/logs/*.log" --exclude="./storage/framework/testing/*" -cf - . | tar -xf - -C "$1"' _ "$RED" "$SRC" ||
    no_result "could not copy $SRC to $RED inside '$C' completely"

# The copy must test on SQLite, as the directory does. Asked of the application
# itself, because a container variable outranks every file.
DB="$(docker exec -w "$RED" "$C" php artisan --env=testing config:show database.default 2>/dev/null |
    awk '$1 == "database.default" { print $NF }')"
[ "$DB" = sqlite ] ||
    no_result "the copy would not test on SQLite (database.default: ${DB:-unreadable}). Nothing was run"

echo "red-run: control -- php artisan test $* (the current code, in the copy)"
OUT="$(docker exec -w "$RED" "$C" php artisan test "$@" </dev/null 2>&1)"
RC=$?
CONTROL="$(summary_of "$OUT")"
if [ "$RC" -ne 0 ] || ! has_passed "$CONTROL"; then
    printf '%s\n' "$OUT" | tail -40
    no_result "the tests are not green in the copy even on the CURRENT code (exit $RC, ${CONTROL:-no 'Tests:' line}), so a failure on the old code would prove nothing"
fi
echo "red-run: control green -- $CONTROL"

# Removals first, then the old versions: a path the change turned from a file
# into a directory (or a link) is out of the way before anything is written.
# Every write stays inside the copy: the directory itself is mounted in this
# container, and a link in the copy could point at it. So the nearest part of
# the path that exists must already lie inside the copy BEFORE a directory is
# made or a file is written under it.
# shellcheck disable=SC2016  # the shell inside the container expands these
INSIDE='a="$(dirname "$1")"; while [ ! -e "$a" ] && [ ! -L "$a" ]; do a="$(dirname "$a")"; done; case "$(realpath "$a")/" in "$(realpath "$2")"/*) ;; *) exit 9 ;; esac'
for f in ${REMOVE[@]+"${REMOVE[@]}"}; do
    docker exec "$C" sh -c "$INSIDE"'; rm -f -- "$1"' _ "$RED/$f" "$RED" ||
        no_result "could not remove $f from the copy"
    echo "  not there before: $f"
done
i=0
for f in ${RESTORE[@]+"${RESTORE[@]}"}; do
    registro_git_at "$DIR" show "$BASE_SHA:$f" |
        docker exec -i "$C" sh -c "$INSIDE"'; mkdir -p "$(dirname "$1")" && rm -rf -- "$1" && cat >"$1" && { [ "$3" = 0 ] || chmod +x "$1"; }' _ "$RED/$f" "$RED" "${RESTORE_EXEC[$i]}" ||
        no_result "could not put $f back to ${BASE_SHA:0:7} in the copy"
    echo "  old version: $f"
    i=$((i + 1))
done

echo "red-run: php artisan test $* (the old code)"
OUT="$(docker exec -w "$RED" "$C" php artisan test "$@" </dev/null 2>&1)"
RC=$?
printf '%s\n' "$OUT"

cleanup
trap - EXIT
[ "$(fingerprint)" = "$STATE_BEFORE" ] ||
    no_result "$DIR changed during the run; somebody else is writing there, so this result is not about one state of the code"

SUMMARY="$(summary_of "$OUT")"
[ -n "$SUMMARY" ] ||
    no_result "the run on the old code printed no 'Tests: N ...' line (exit $RC): it crashed or never started, which is not a failing test"

GONE="copy removed"
[ "$COPY_GONE" -eq 1 ] || GONE="COPY NOT REMOVED (see the warning above)"
echo "red-run: ${#RESTORE[@]} file(s) put back to ${BASE_SHA:0:7}, ${#REMOVE[@]} removed; $GONE; $DIR unchanged"
if [ "$RC" -ne 0 ] && printf '%s' "$SUMMARY" | grep -q 'failed'; then
    echo "red-run: RESULT RED -- old code: $SUMMARY | current code: $CONTROL"
    exit 0
fi
if [ "$RC" -eq 0 ] && has_passed "$SUMMARY"; then
    echo "red-run: RESULT NOT RED -- $SUMMARY. These tests pass on the old code, so they do not prove the change."
    exit 1
fi
no_result "the run on the old code exited $RC with neither a failed nor a passed test ($SUMMARY)"
