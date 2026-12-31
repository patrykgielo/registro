# shellcheck shell=bash
# shellcheck disable=SC2034  # the REGISTRO_* results are read by the callers
###############################################################################
# Which container tests which working tree.
#
# Shared by scripts/local/worktree-stack.sh (which creates the containers),
# the subagent quality gate and .githooks/pre-commit (which use them), so the
# three cannot disagree about a container's name.
#
# Only two containers are ever considered for a directory: its own worktree
# stack and the main stack's app container. Any other container that happens to
# mount the directory is left alone -- its environment is unknown, and a test
# run in a container pointed at a real database destroys that database.
###############################################################################

# Container and compose project name prefix. It cannot collide with `registro-*`.
REGISTRO_WT_PREFIX="gatewt-"
# Label carrying the directory a stack was created for.
REGISTRO_WT_LABEL="pl.registro.worktree-stack"
# The same two for a directory's browser preview (scripts/local/worktree-preview.sh).
# Here because the test stack must know a preview exists: both mount the
# directory's vendor/ and public/build/.
REGISTRO_PREVIEW_PREFIX="prevwt-"
REGISTRO_PREVIEW_LABEL="pl.registro.worktree-preview"

# registro_git_at DIR ARGS... -- git about DIR, not about whatever repository the
# calling git hook's environment points at.
registro_git_at() {
    local dir="$1"
    shift
    env -u GIT_DIR -u GIT_WORK_TREE -u GIT_INDEX_FILE -u GIT_COMMON_DIR \
        git -c safe.directory='*' -C "$dir" "$@"
}

# registro_main_tree DIR -- the main checkout of the repository DIR belongs to.
registro_main_tree() {
    registro_git_at "$1" worktree list --porcelain 2>/dev/null | sed -n '1s/^worktree //p'
}

# registro_realdir DIR -- canonical path, also for a directory that is gone.
registro_realdir() {
    (cd "$1" 2>/dev/null && pwd -P) || realpath -m -- "$1"
}

# registro_wt_name DIR -- gatewt-<directory name>-<hash of the full path>.
registro_wt_name() {
    local dir slug hash
    dir="$(registro_realdir "$1")"
    slug="$(printf '%s' "${dir##*/}" | tr '[:upper:]' '[:lower:]' | tr -c 'a-z0-9' '-' | cut -c1-30)"
    hash="$(printf '%s' "$dir" | sha1sum | cut -c1-8)"
    printf '%s%s-%s\n' "$REGISTRO_WT_PREFIX" "$slug" "$hash"
}

# registro_container_state NAME -- "running|<source of /var/www>|<source of
# /var/www/vendor>"; empty when there is no such container (or no docker).
registro_container_state() {
    docker inspect "$1" --format '{{.State.Running}}|{{range .Mounts}}{{if eq .Destination "/var/www"}}{{.Source}}{{end}}{{end}}|{{range .Mounts}}{{if eq .Destination "/var/www/vendor"}}{{.Source}}{{end}}{{end}}' 2>/dev/null || true
}

# registro_container_for TREE -- sets REGISTRO_CONTAINER to a running container
# whose /var/www IS that tree, and REGISTRO_CONTAINER_VENDOR to the directory its
# vendor/ is mounted from ("" = the tree's own). Non-zero when there is none,
# with REGISTRO_CONTAINER_WHY saying what was looked at. REGISTRO_DOCKER_DOWN=1
# means nothing could be looked at: that is not "there is no container".
registro_container_for() {
    local tree name state running mount vendor seen=""
    tree="$(registro_realdir "$1")"
    REGISTRO_CONTAINER=""
    REGISTRO_CONTAINER_VENDOR=""
    REGISTRO_CONTAINER_WHY=""
    REGISTRO_DOCKER_DOWN=0
    for name in "$(registro_wt_name "$tree")" "${REGISTRO_APP_CONTAINER:-registro-app}"; do
        state="$(registro_container_state "$name")"
        if [ -z "$state" ]; then
            if ! docker ps -q >/dev/null 2>&1; then
                REGISTRO_DOCKER_DOWN=1
                REGISTRO_CONTAINER_WHY="the Docker daemon cannot be reached, so no container could be looked up"
                return 1
            fi
            seen="$seen; no container '$name'"
            continue
        fi
        IFS='|' read -r running mount vendor <<<"$state"
        if [ "$running" != true ]; then
            seen="$seen; container '$name' is not running"
        elif [ -z "$mount" ] || [ "$(registro_realdir "$mount")" != "$tree" ]; then
            seen="$seen; container '$name' mounts ${mount:-nothing} at /var/www"
        else
            REGISTRO_CONTAINER="$name"
            REGISTRO_CONTAINER_VENDOR="$vendor"
            return 0
        fi
    done
    REGISTRO_CONTAINER_WHY="${seen#; }"
    return 1
}

# registro_stack_command TREE SCRIPTS_ROOT -- the one command that starts a
# container for TREE. SCRIPTS_ROOT is used when the main checkout does not have
# the script yet.
registro_stack_command() {
    local tree main script
    tree="$(registro_realdir "$1")"
    main="$(registro_main_tree "$tree")"
    if [ "$tree" = "$main" ]; then
        printf 'bash %q' "$tree/scripts/local/up.sh"
        return 0
    fi
    script="$main/scripts/local/worktree-stack.sh"
    [ -f "$script" ] || script="$(registro_realdir "$2")/scripts/local/worktree-stack.sh"
    printf 'bash %q up %q' "$script" "$tree"
}

# registro_lock_differs TREE VENDOR_SOURCE -- true when the borrowed vendor/ was
# installed for a different composer.lock than the tree's.
registro_lock_differs() {
    [ -n "$2" ] || return 1
    [ "$(registro_realdir "$2")" != "$(registro_realdir "$1/vendor")" ] || return 1
    ! cmp -s "$1/composer.lock" "${2%/*}/composer.lock"
}
