#!/usr/bin/env bash
###############################################################################
# One test container per git worktree.
#
#   bash scripts/local/worktree-stack.sh up <dir>
#   bash scripts/local/worktree-stack.sh down <dir>
#   bash scripts/local/worktree-stack.sh status
#
# The container mounts <dir> at /var/www, publishes no port and has no database:
# tests run on SQLite. A worktree has no vendor/ and no public/build/, so they are
# borrowed read-only from the main checkout (REGISTRO_WT_DEPS overrides that
# directory); a worktree that has its own uses its own.
#
# Guide: app/docs/guides/praca-w-kilku-katalogach.md
###############################################################################

set -euo pipefail

SCRIPT_DIR="$(cd "${BASH_SOURCE[0]%/*}" && pwd -P)"
ROOT="${SCRIPT_DIR%/scripts/local}"
# shellcheck source=../../.claude/hooks/lib/worktree-stack.sh
source "$ROOT/.claude/hooks/lib/worktree-stack.sh"
COMPOSE_FILE="$ROOT/docker-compose.worktree.yml"

die() {
    echo "worktree-stack: $*" >&2
    exit 1
}

usage() {
    echo "usage: $0 up <dir> | down <dir> | status" >&2
    exit 64
}

require_docker() {
    command -v docker >/dev/null 2>&1 || die "docker is not available here (run this inside WSL)"
    # "No such container" and "cannot reach the daemon" must not look alike.
    docker ps -q >/dev/null 2>&1 || die "cannot talk to the Docker daemon"
}

label_of() {
    docker inspect "$1" --format "{{index .Config.Labels \"$REGISTRO_WT_LABEL\"}}" 2>/dev/null
}

cmd_up() {
    local dir main deps name image label state running mount vendor_src build_src
    local vendor_ro=true build_ro=true
    [ -d "$1" ] || die "no such directory: $1"
    dir="$(registro_realdir "$1")"
    [ "$(registro_git_at "$dir" rev-parse --show-toplevel 2>/dev/null)" = "$dir" ] ||
        die "$dir is not the top directory of a git work tree"
    [ -f "$dir/artisan" ] || die "$dir has no artisan file, so there is nothing to test there"
    require_docker

    main="$(registro_main_tree "$dir")"
    deps="${REGISTRO_WT_DEPS:-$main}"

    if [ -f "$dir/vendor/autoload.php" ]; then
        vendor_src="$dir/vendor"
        vendor_ro=false
    else
        vendor_src="$deps/vendor"
        [ -f "$vendor_src/autoload.php" ] ||
            die "no vendor/autoload.php in $dir or in $deps (run 'composer install' in one of them)"
    fi
    if [ -f "$dir/public/build/manifest.json" ]; then
        build_src="$dir/public/build"
        build_ro=false
    else
        build_src="$deps/public/build"
        [ -f "$build_src/manifest.json" ] ||
            die "no public/build/manifest.json in $dir or in $deps (run 'npm run build' in one of them)"
    fi

    # The image the main stack runs.
    image="${REGISTRO_WT_IMAGE:-}"
    [ -n "$image" ] ||
        image="$(docker inspect "${REGISTRO_APP_CONTAINER:-registro-app}" --format '{{.Config.Image}}' 2>/dev/null || true)"
    [ -n "$image" ] || image="${main##*/}-app"
    docker image inspect "$image" >/dev/null 2>&1 ||
        die "image '$image' does not exist; build the main stack first, or set REGISTRO_WT_IMAGE"

    name="$(registro_wt_name "$dir")"
    if label="$(label_of "$name")" && [ "$label" != "$dir" ]; then
        die "a container named '$name' exists and was not created for $dir; not touching it"
    fi

    # Docker would create a missing mount point itself, owned by root.
    mkdir -p "$dir/vendor" "$dir/public/build"
    # The two directories that get a tmpfs must exist: nothing can be created
    # under a read-only mount. An empty directory is all that is added.
    local pkg
    for pkg in pest pest-plugin-browser; do
        [ -d "$vendor_src/pestphp/$pkg" ] ||
            die "$vendor_src has no pestphp/$pkg: run 'composer install' (with dev packages) there"
        mkdir -p "$vendor_src/pestphp/$pkg/.temp"
    done

    # --env-file /dev/null: nothing from any .env takes part.
    REGISTRO_WT_NAME="$name" REGISTRO_WT_DIR="$dir" REGISTRO_WT_IMAGE="$image" \
        REGISTRO_WT_UID="$(id -u)" REGISTRO_WT_GID="$(id -g)" \
        REGISTRO_WT_VENDOR="$vendor_src" REGISTRO_WT_VENDOR_RO="$vendor_ro" \
        REGISTRO_WT_BUILD="$build_src" REGISTRO_WT_BUILD_RO="$build_ro" \
        docker compose --env-file /dev/null -p "$name" -f "$COMPOSE_FILE" up -d ||
        die "docker compose up failed for '$name'"

    # What the daemon says now, not what compose reported.
    state="$(registro_container_state "$name")"
    IFS='|' read -r running mount _ <<<"$state"
    [ "$running" = true ] && [ "$(registro_realdir "$mount")" = "$dir" ] ||
        die "'$name' is not running with $dir at /var/www (state: ${state:-no container})"
    docker exec -w /var/www "$name" sh -c 'test -f vendor/autoload.php && test -f public/build/manifest.json && test -w vendor/pestphp/pest/.temp && test -w vendor/pestphp/pest-plugin-browser/.temp' ||
        die "'$name' runs, but inside it vendor/autoload.php or public/build/manifest.json is missing, or Pest's .temp directories are not writable"

    echo "Running: $name"
    echo "  /var/www            $dir"
    echo "  /var/www/vendor     $vendor_src (read-only: $vendor_ro)"
    echo "  /var/www/public/build  $build_src (read-only: $build_ro)"
    if registro_lock_differs "$dir" "$vendor_src"; then
        echo "WARNING: composer.lock in $dir differs from the one in $deps." >&2
        echo "  Tests here run against the OTHER set of packages. See" >&2
        echo "  app/docs/guides/praca-w-kilku-katalogach.md (\"Inny composer.lock\")." >&2
    fi
}

cmd_down() {
    local dir name label state mount vendor
    dir="$(registro_realdir "$1")"
    require_docker
    name="$(registro_wt_name "$dir")"
    if ! label="$(label_of "$name")"; then
        echo "Nothing to remove: there is no container '$name' for $dir."
        return 0
    fi
    [ "$label" = "$dir" ] || die "container '$name' was not created for $dir; not touching it"
    state="$(registro_container_state "$name")"
    IFS='|' read -r _ mount vendor <<<"$state"

    docker rm -f "$name" >/dev/null || die "could not remove '$name'"
    ! docker inspect "$name" >/dev/null 2>&1 || die "'$name' is still there after docker rm"

    # The empty mount points `up` left behind. rmdir refuses anything non-empty.
    # Not while a browser preview of this directory exists: it mounts the same
    # two, and removing a mount point here unmounts it inside that container.
    if [ -z "$(docker ps -a -q --filter "label=$REGISTRO_PREVIEW_LABEL=$dir" 2>/dev/null)" ]; then
        rmdir "$dir/vendor" "$dir/public/build" 2>/dev/null || true
    fi
    echo "Removed: $name"
}

cmd_status() {
    local out
    require_docker
    out="$(docker ps -a --filter "label=$REGISTRO_WT_LABEL" \
        --format "{{.Names}}  [{{.Status}}]  {{.Label \"$REGISTRO_WT_LABEL\"}}")" ||
        die "could not list containers"
    if [ -z "$out" ]; then
        echo "No worktree stacks."
    else
        printf '%s\n' "$out"
    fi
}

case "${1:-}" in
    up) [ $# -eq 2 ] || usage; cmd_up "$2" ;;
    down) [ $# -eq 2 ] || usage; cmd_down "$2" ;;
    status) [ $# -eq 1 ] || usage; cmd_status ;;
    *) usage ;;
esac
