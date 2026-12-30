#!/bin/bash
###############################################################################
# Pins: each git worktree is tested in ITS OWN container.
#
# THE BUG: the gate knew one container, `registro-app`, which mounts one
# directory. Work in any other worktree ended with SKIPPED: no Pint, no tests.
# And the git hooks, run from a linked worktree, reached for that same stack --
# post-checkout would `php artisan migrate` the developers' database with the
# schema of a side branch.
#
#   - the gate execs into the container whose /var/www IS the changed tree
#     (its worktree stack, else the main app container), never another one;
#   - with none, SKIPPED names the one command that starts it;
#   - scripts/local/worktree-stack.sh up/down/status, names derived from the
#     directory, `down` removes only its own container by exact name;
#   - .githooks: pre-commit uses the commit's directory, post-checkout and
#     post-merge never migrate from a linked worktree.
#
# `docker` is faked with a small registry of containers; git is real.
###############################################################################
set -uo pipefail
source "$(dirname "${BASH_SOURCE[0]}")/../lib/harness.sh"
test_start "worktree stacks: the gate and git hooks use the container of the right directory; up/down touch only their own"

HOOK="$REPO_ROOT/.claude/hooks/subagent-quality-gate.sh"
STACK="$REPO_ROOT/scripts/local/worktree-stack.sh"
sandbox_init
SANDBOX="$(cd "$SANDBOX" && pwd -P)"

R="$SANDBOX/app"
W="$SANDBOX/app-side"
new_repo "$R" develop
mkdir -p "$R/database/migrations" "$R/public"
: >"$R/artisan"
: >"$R/public/index.php"
echo '{"a":1}' >"$R/composer.lock"
printf '/vendor\n/public/build\n' >"$R/.gitignore"
git -C "$R" add -A
git -C "$R" commit -qm skeleton
git -C "$R" worktree add -q -b feature/side "$W" >/dev/null 2>&1
mkdir -p "$R/vendor/pestphp/pest" "$R/vendor/pestphp/pest-plugin-browser" "$R/public/build"
echo '<?php' >"$R/vendor/autoload.php"
echo '{}' >"$R/public/build/manifest.json"

# --- fake docker: one file per container in $DOCKER_STATE --------------------
# line 1 running, line 2 /var/www source, line 3 vendor source, line 4 label
DOCKER_STATE="$SANDBOX/containers"
mkdir -p "$DOCKER_STATE"
export DOCKER_STATE
container() { # NAME RUNNING MOUNT [VENDOR] [LABEL]
    printf '%s\n%s\n%s\n%s\n' "$2" "$3" "${4:-}" "${5:-}" >"$DOCKER_STATE/$1"
}
fake_exe docker <<'EOS'
f() { sed -n "${2}p" "$DOCKER_STATE/$1"; }
case "$1" in
    inspect)
        [ -f "$DOCKER_STATE/$2" ] || exit 1
        case "${4:-}" in
            *State.Running*) echo "$(f "$2" 1)|$(f "$2" 2)|$(f "$2" 3)" ;;
            *Config.Labels*) f "$2" 4 ;;
            *Config.Image*) echo app-app ;;
        esac ;;
    image) exit 0 ;;
    rm) rm -f "$DOCKER_STATE/${!#}" ;;
    ps) case "$*" in *-a*) for c in "$DOCKER_STATE"/*; do
            [ -f "$c" ] && [ -n "$(sed -n 4p "$c")" ] && echo "$(basename "$c")  [Up]  $(sed -n 4p "$c")"
        done ;; esac ;;
    compose)
        # `up`: register the container the way the compose file would.
        case "$*" in
            *" up -d") printf '%s\n%s\n%s\n%s\n' true "$REGISTRO_WT_DIR" "$REGISTRO_WT_VENDOR" "$REGISTRO_WT_DIR" >"$DOCKER_STATE/$REGISTRO_WT_NAME"
                printf 'ro=%s,%s db=%s\n' "$REGISTRO_WT_VENDOR_RO" "$REGISTRO_WT_BUILD_RO" "$REGISTRO_WT_BUILD" >>"$CALL_LOG.env" ;;
        esac ;;
    exec)
        case "$*" in
            *"artisan test"*) echo "  Tests:    3 passed (5 assertions)" ;;
        esac ;;
esac
exit 0
EOS

gate() { # -- the Windows-forwarded shape, main tree = $R
    printf '%s' '{}' | env -u REGISTRO_HOOK_ASSUME_WINDOWS -u REGISTRO_TESTS -u REGISTRO_APP_CONTAINER \
        REGISTRO_HOOK_ORIGIN=windows REGISTRO_WSL_TREE="$R" CLAUDE_PROJECT_DIR="$R" \
        bash "$HOOK" >"$SANDBOX/stdout" 2>"$SANDBOX/stderr"
    RC=$?
}
execs() { grep '^docker exec ' "$CALL_LOG" || true; }
out() { cat "$SANDBOX/stdout"; }

# --- 1. the worktree's own stack is used, not the main app container ----------
name_w="$(bash -c 'source "$1/.claude/hooks/lib/worktree-stack.sh" 2>/dev/null && registro_wt_name "$2"' _ "$REPO_ROOT" "$W")"
case "$name_w" in
    gatewt-app-side-*) ;;
    *) fail "the container name is derived from the directory with the gatewt- prefix, got [$name_w]" ;;
esac
container registro-app true "$R"
container "$name_w" true "$W" "$R/vendor" "$W"
echo '<?php // side' >"$W/side.php"
: >"$CALL_LOG"
gate
assert_eq "0" "$RC" "side worktree passes"
assert_contains "$(execs)" "$name_w ./vendor/bin/pint --test" "Pint runs in the worktree's container"
assert_contains "$(execs)" "$name_w php artisan test --parallel" "...and so do the tests"
assert_not_contains "$(execs)" "registro-app" "...and nothing runs in the main app container"
assert_not_contains "$(out)" "SKIPPED" "not skipped"

# --- 2. changes in the main tree still go to registro-app ----------------------
rm "$W/side.php"
echo '<?php // main' >"$R/main.php"
: >"$CALL_LOG"
gate
assert_contains "$(execs)" "registro-app ./vendor/bin/pint" "main tree: the main app container"
assert_not_contains "$(execs)" "gatewt-" "...not a worktree stack"
rm "$R/main.php"

# --- 3. a stopped stack, or a stranger that mounts the tree, is not used -------
echo '<?php // side' >"$W/side.php"
container "$name_w" false "$W" "$R/vendor" "$W"
container somebody-elses true "$W"
: >"$CALL_LOG"
gate
assert_eq "0" "$RC" "no usable container does not block"
assert_eq "" "$(execs)" "nothing is executed anywhere"
assert_contains "$(out)" "SKIPPED" "loudly skipped"
assert_contains "$(out)" "did NOT run" "...in so many words"
assert_contains "$(out)" "not running" "...saying the stack is stopped"
assert_contains "$(out)" "worktree-stack.sh up $W" "...with the one command that starts it"

# --- 4. a borrowed vendor/ with another composer.lock: passes, with a reservation
container "$name_w" true "$W" "$R/vendor" "$W"
gate
assert_not_contains "$(out)" "RESERVATION" "same composer.lock: no reservation"
echo '{"a":2}' >"$W/composer.lock"
gate
assert_eq "0" "$RC" "a different lock does not block"
assert_contains "$(out)" "PASSED WITH A RESERVATION" "...but the pass is qualified where the user sees it"
git -C "$W" checkout -q composer.lock

# --- 5. worktree-stack.sh: up, up again, status, down --------------------------
rm "$DOCKER_STATE"/*
stack() { env -u REGISTRO_WT_DEPS -u REGISTRO_WT_IMAGE bash "$STACK" "$@" >"$SANDBOX/stdout" 2>"$SANDBOX/stderr"; RC=$?; }
: >"$CALL_LOG"
: >"$CALL_LOG.env"
stack up "$W"
assert_eq "0" "$RC" "up succeeds ($(cat "$SANDBOX/stderr" 2>/dev/null))"
assert_contains "$(grep '^docker compose' "$CALL_LOG")" "-p $name_w -f $REPO_ROOT/docker-compose.worktree.yml up -d" "explicit project name and file"
assert_contains "$(cat "$CALL_LOG.env")" "ro=true,true db=$R/public/build" "vendor and build are borrowed read-only from the main checkout"
[ -d "$W/vendor" ] && [ -d "$W/public/build" ] || fail "up creates the mount points itself (docker would make them root-owned)"
stack up "$W"
assert_eq "0" "$RC" "up twice is fine"
assert_eq "1" "$(find "$DOCKER_STATE" -type f | wc -l | tr -d ' ')" "...and leaves one container"
stack status
assert_contains "$(out)" "$name_w" "status lists it"

container registro-app true "$R"
container somebody-elses true "$W"
: >"$CALL_LOG"
stack down "$W"
assert_eq "0" "$RC" "down succeeds"
assert_eq "docker rm -f $name_w" "$(grep '^docker rm' "$CALL_LOG")" "down removes exactly its own container, by name"
[ -f "$DOCKER_STATE/registro-app" ] && [ -f "$DOCKER_STATE/somebody-elses" ] || fail "down touched another container"
[ ! -e "$W/vendor" ] && [ ! -e "$W/public/build" ] || fail "down removes the empty mount points"
stack down "$W"
assert_eq "0" "$RC" "down with nothing to remove is not an error"
assert_contains "$(out)" "Nothing to remove" "...and says so"

# a worktree with its OWN vendor/ and build: `down` must not delete them
mkdir -p "$W/vendor/pestphp/pest" "$W/vendor/pestphp/pest-plugin-browser" "$W/public/build"
echo '<?php' >"$W/vendor/autoload.php"
echo keep >"$W/vendor/own-package.txt"
echo '{}' >"$W/public/build/manifest.json"
stack up "$W"
assert_eq "0" "$RC" "up with own vendor succeeds"
stack down "$W"
assert_eq "0" "$RC" "down with own vendor succeeds"
[ -f "$W/vendor/own-package.txt" ] && [ -f "$W/public/build/manifest.json" ] || fail "down deleted the worktree's own vendor/ or public/build/"
rm -rf "$W/vendor" "$W/public/build"

# --- 5b. the compose file itself: what protects the dev database and main vendor
assert_eq "DB_CONNECTION=sqlite DB_DATABASE=:memory: vendor_ro=\${REGISTRO_WT_VENDOR_RO:-true} build_ro=\${REGISTRO_WT_BUILD_RO:-true}" \
    "$(python3 - "$REPO_ROOT/docker-compose.worktree.yml" <<'PY'
import re, sys
path = sys.argv[1]
try:
    import yaml
    app = yaml.safe_load(open(path))["services"]["app"]
    env = app.get("environment") or {}
    ro = {v["target"]: v.get("read_only") for v in app["volumes"]}
    vendor, build = ro.get("/var/www/vendor"), ro.get("/var/www/public/build")
except ImportError:
    # No PyYAML: the exact lines, comments ignored.
    lines = [l.strip() for l in open(path) if not l.lstrip().startswith("#")]
    env = dict(re.match(r'(\w+): "?(.*?)"?$', l).groups() for l in lines if l.startswith("DB_"))
    text = "\n".join(lines)
    def mount(target):
        m = re.search(r"target: %s\nread_only: (\S+)" % re.escape(target), text)
        return m.group(1) if m else None
    vendor, build = mount("/var/www/vendor"), mount("/var/www/public/build")
print("DB_CONNECTION=%s DB_DATABASE=%s vendor_ro=%s build_ro=%s"
      % (env.get("DB_CONNECTION"), env.get("DB_DATABASE"), vendor, build))
PY
)" "compose: tests are pinned to SQLite, borrowed directories are read-only"

container "$name_w" true "$W" "" "/somewhere/else"
: >"$CALL_LOG"
stack down "$W"
assert_eq "1" "$RC" "a same-named container made for another directory is refused"
assert_eq "" "$(grep '^docker rm' "$CALL_LOG" || true)" "...and not removed"
stack up "$W"
assert_eq "1" "$RC" "up refuses it too"
rm "$DOCKER_STATE/$name_w"

# --- 6. git hooks, real git ----------------------------------------------------
# A copy of the hooks with the layout they have in a checkout.
mkdir -p "$SANDBOX/copy/.githooks" "$SANDBOX/copy/.claude/hooks/lib"
cp "$REPO_ROOT"/.githooks/{pre-commit,post-checkout,post-merge} "$SANDBOX/copy/.githooks/"
cp "$REPO_ROOT/.claude/hooks/lib/worktree-stack.sh" "$SANDBOX/copy/.claude/hooks/lib/" 2>/dev/null || true
hook_in() { # DIR HOOK ARGS...
    local dir="$1" h="$2"
    shift 2
    (cd "$dir" && env -u REGISTRO_APP_CONTAINER bash "$SANDBOX/copy/.githooks/$h" "$@") >"$SANDBOX/stdout" 2>&1
    RC=$?
}
migrates() { grep -E '^docker .*artisan migrate( |$)' "$CALL_LOG" || true; }

# a commit of migrations on the side branch, so there is something to migrate
before="$(git -C "$W" rev-parse HEAD)"
mkdir -p "$W/database/migrations"
echo '<?php' >"$W/database/migrations/2030_01_01_000000_x.php"
git -C "$W" add database
git -C "$W" commit -qm migration
after="$(git -C "$W" rev-parse HEAD)"

: >"$CALL_LOG"
hook_in "$W" post-checkout "$before" "$after" 1
assert_eq "0" "$RC" "post-checkout in a linked worktree succeeds"
assert_eq "" "$(migrates)" "post-checkout in a linked worktree does NOT migrate"
assert_contains "$(out)" "NOT migrating" "...and says so"

git -C "$W" update-ref ORIG_HEAD "$before"
: >"$CALL_LOG"
hook_in "$W" post-merge 0
assert_eq "" "$(migrates)" "post-merge in a linked worktree does NOT migrate"

# composer.lock changed in a linked worktree: the main stack is not the answer
echo '{"a":3}' >"$W/composer.lock"
git -C "$W" commit -qm lock composer.lock
hook_in "$W" post-merge 0
assert_contains "$(out)" "composer.lock changed" "the change is still announced"
assert_not_contains "$(out)" "docker compose exec app composer install" "...without pointing at the main stack"

# the main checkout still migrates
git -C "$R" merge -q --ff-only feature/side >/dev/null 2>&1
: >"$CALL_LOG"
hook_in "$R" post-merge 0
assert_contains "$(migrates)" "artisan migrate" "post-merge in the main checkout still migrates"
: >"$CALL_LOG"
hook_in "$R" post-checkout "$before" "$after" 1
assert_contains "$(migrates)" "artisan migrate" "post-checkout in the main checkout still migrates"

# pre-commit: a staged migration is checked in the container of THIS directory
echo '<?php' >"$W/database/migrations/2030_01_02_000000_y.php"
git -C "$W" add database
container registro-app true "$R"
: >"$CALL_LOG"
hook_in "$W" pre-commit
assert_eq "1" "$RC" "pre-commit in a worktree with no container refuses the commit"
assert_eq "" "$(execs)" "...without checking another directory's files"
assert_contains "$(out)" "worktree-stack.sh up $W" "...and names the command"
container "$name_w" true "$W" "$R/vendor" "$W"
: >"$CALL_LOG"
hook_in "$W" pre-commit
assert_eq "0" "$RC" "pre-commit passes with the worktree's container"
assert_contains "$(execs)" "$name_w php artisan migrations:check-rollback" "...which is where it checks"

test_finish
