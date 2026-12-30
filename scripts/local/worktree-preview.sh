#!/usr/bin/env bash
###############################################################################
# Browser preview of ONE git worktree, on a copy of the development database.
#
#   bash scripts/local/worktree-preview.sh up <dir> [--port N]
#   bash scripts/local/worktree-preview.sh down <dir>
#   bash scripts/local/worktree-preview.sh status
#
# `up` starts four containers:
#
#   <base>-db     the main stack's MySQL image, filled once from a dump of the
#                 development database. The development database is only read.
#   <base>-redis  an empty Redis
#   <base>-php    the main stack's app image, with <dir> at /var/www
#   <base>-web    nginx, plain HTTP on 127.0.0.1:<port>, for *.localhost
#
# The first three sit on an INTERNAL network of the preview's own, created
# without a host address on it: no route to the internet, to this machine or to
# the main stack. So whatever is saved in the preview stays in the copy, and no
# e-mail, SMS or other outgoing call leaves the preview -- the copy holds real
# addresses and the application picks its mail server from the database, not
# from MAIL_MAILER. An action that sends a message fails at the sending step.
# Only nginx is also on Docker's default bridge, which is what publishes the port.
#
# `down` removes exactly those four containers and that network, by name, and
# only if they carry this directory in their label. An `up` that fails or is
# interrupted removes what that run created (told apart by a label that is
# different for every run), and nothing else.
#
# Guide: app/docs/guides/praca-w-kilku-katalogach.md ("Podgląd w przeglądarce")
###############################################################################

set -euo pipefail

SCRIPT_DIR="$(cd "${BASH_SOURCE[0]%/*}" && pwd -P)"
ROOT="${SCRIPT_DIR%/scripts/local}"
# shellcheck source=../../.claude/hooks/lib/worktree-stack.sh
source "$ROOT/.claude/hooks/lib/worktree-stack.sh"

PREVIEW_PREFIX="$REGISTRO_PREVIEW_PREFIX"
PREVIEW_LABEL="$REGISTRO_PREVIEW_LABEL"
# Whether `up` created the empty .env mount point in the directory.
PREVIEW_ENV_LABEL="$PREVIEW_LABEL.env"
# Which run of `up` created the object: different for every run.
PREVIEW_RUN_LABEL="$PREVIEW_LABEL.run"
PARTS=(web php redis db)
DEFAULT_PORT=8448

die() {
    echo "worktree-preview: $*" >&2
    exit 1
}

usage() {
    echo "usage: $0 up <dir> [--port N] | down <dir> | status" >&2
    exit 64
}

require_docker() {
    command -v docker >/dev/null 2>&1 || die "docker is not available here (run this inside WSL)"
    docker ps -q >/dev/null 2>&1 || die "cannot talk to the Docker daemon"
}

# preview_base DIR -- prevwt-<directory name>-<hash of the full path>.
preview_base() {
    local name
    name="$(registro_wt_name "$1")"
    printf '%s%s\n' "$PREVIEW_PREFIX" "${name#"$REGISTRO_WT_PREFIX"}"
}

# label_of KIND NAME [LABEL] -- a label of a container or network (by default the
# directory it was created for). Non-zero when there is no such object.
label_of() {
    local label="${3:-$PREVIEW_LABEL}"
    case "$1" in
        network) docker network inspect "$2" --format "{{index .Labels \"$label\"}}" 2>/dev/null ;;
        *) docker container inspect "$2" --format "{{index .Config.Labels \"$label\"}}" 2>/dev/null ;;
    esac
}

image_of() {
    docker inspect "$1" --format '{{.Config.Image}}' 2>/dev/null || true
}

running() {
    [ "$(docker inspect "$1" --format '{{.State.Running}}' 2>/dev/null || true)" = true ]
}

# sql CONTAINER QUERY -- one value from that container's own database. The
# password travels in the container's environment, never on a command line.
sql() {
    docker exec "$1" sh -c 'MYSQL_PWD="$MYSQL_PASSWORD" mysql -N -h127.0.0.1 -u"$MYSQL_USER" "$MYSQL_DATABASE" -e "$1"' _ "$2" 2>/dev/null
}

# app_config CONTAINER KEY -- what the application itself resolved, not what the
# environment says: a .env in the directory can outrank a variable. Non-zero
# when the application could not be asked at all.
app_config() {
    local out
    out="$(docker exec -w /var/www "$1" php artisan config:show "$2" 2>/dev/null)" || return 1
    printf '%s\n' "$out" | awk -v key="$2" '$1 == key { print $NF }'
}

# test_container_exists DIR -- the directory's test stack mounts the same
# vendor/ and public/build/: removing a mount point on the host unmounts it
# inside that running container.
test_container_exists() {
    [ -n "$(registro_container_state "$(registro_wt_name "$1")")" ]
}

# remove_preview DIR -- containers and network of DIR's preview, by exact name.
remove_preview() {
    local dir="$1" base part name label removed=0 env_made=""
    base="$(preview_base "$dir")"
    for part in "${PARTS[@]}"; do
        name="$base-$part"
        label="$(label_of container "$name")" || continue
        [ "$label" = "$dir" ] || die "container '$name' was not created for $dir; not touching it"
        # -v: the database image keeps its data in an anonymous volume.
        docker rm -f -v "$name" >/dev/null || die "could not remove '$name'"
        ! docker container inspect "$name" >/dev/null 2>&1 || die "'$name' is still there after docker rm"
        echo "Removed: $name"
        removed=$((removed + 1))
    done
    if label="$(label_of network "$base")"; then
        [ "$label" = "$dir" ] || die "network '$base' was not created for $dir; not touching it"
        env_made="$(label_of network "$base" "$PREVIEW_ENV_LABEL")" || env_made=""
        docker network rm "$base" >/dev/null || die "could not remove network '$base'"
        echo "Removed: network $base"
        removed=$((removed + 1))
    fi
    if [ "$removed" -eq 0 ]; then
        echo "Nothing to remove: there is no preview for $dir."
        return 0
    fi
    # The empty .env `up` created as a mount point; one that was there before stays.
    if [ "$env_made" = created ] && [ -f "$dir/.env" ] && [ ! -s "$dir/.env" ]; then
        rm -f "$dir/.env"
    fi
    if ! test_container_exists "$dir"; then
        rmdir "$dir/vendor" "$dir/public/build" 2>/dev/null || true
    fi
}

# --- up ------------------------------------------------------------------------
# A failed or interrupted `up` removes what THIS run created and nothing else.
# Every object carries the run's own label, so the names alone decide nothing:
# another session's `up` for the same directory may be a second ahead, or may
# have replaced this run's preview while it was still copying the database.
UP_DONE=1
UP_DIR=""
UP_BASE=""
UP_RUN=""
UP_ENV_MADE=0

up_cleanup() {
    local rc=$? part name mine=0 left=""
    [ "$UP_DONE" -eq 0 ] || return 0
    [ "$rc" -ne 0 ] || rc=1
    # Finish whatever happens: a second Ctrl+C, a closed terminal, a reader of
    # this output that is gone (every message below may fail to be written).
    set +e
    trap '' INT TERM HUP PIPE
    trap - EXIT
    echo "worktree-preview: 'up' did not finish; removing what this run created" >&2
    # Without an answer from Docker this run's objects cannot be told from
    # another run's, so nothing is touched, and that is said.
    if ! docker version >/dev/null 2>&1; then
        echo "worktree-preview: Docker does not answer, so nothing was removed. When it does, run: bash scripts/local/worktree-preview.sh down $UP_DIR" >&2
        exit "$rc"
    fi
    for part in "${PARTS[@]}"; do
        name="$UP_BASE-$part"
        [ "$(label_of container "$name" "$PREVIEW_RUN_LABEL")" = "$UP_RUN" ] || continue
        docker rm -f -v "$name" >/dev/null 2>&1 || left="$left $name"
    done
    if [ "$(label_of network "$UP_BASE" "$PREVIEW_RUN_LABEL")" = "$UP_RUN" ]; then
        mine=1
        docker network rm "$UP_BASE" >/dev/null 2>&1 || left="$left network:$UP_BASE"
    fi
    # The mount points go with the network: when the network is another run's
    # by now, so are the empty .env and the directories.
    if [ "$mine" -eq 1 ] && [ "$UP_ENV_MADE" -eq 1 ] && [ -f "$UP_DIR/.env" ] && [ ! -s "$UP_DIR/.env" ]; then
        rm -f "$UP_DIR/.env"
    fi
    if [ "$mine" -eq 1 ] && ! test_container_exists "$UP_DIR"; then
        rmdir "$UP_DIR/vendor" "$UP_DIR/public/build" 2>/dev/null
    fi
    [ -z "$left" ] ||
        echo "worktree-preview: could not remove:$left. Remove them with: bash scripts/local/worktree-preview.sh down $UP_DIR" >&2
    exit "$rc"
}

cmd_up() {
    local dir="$1" port="$2" main deps base net app_c db_c redis_c web_c
    local image db_image redis_image web_image vendor_src build_src env_src="" public_src=""
    local part ok i src_tables dst_tables code env_label=kept got run_label

    [ -d "$dir" ] || die "no such directory: $dir"
    dir="$(registro_realdir "$dir")"
    [ "$(registro_git_at "$dir" rev-parse --show-toplevel 2>/dev/null)" = "$dir" ] ||
        die "$dir is not the top directory of a git work tree"
    [ -f "$dir/artisan" ] || die "$dir has no artisan file, so there is nothing to preview there"
    main="$(registro_main_tree "$dir")"
    [ "$dir" != "$main" ] || die "$dir is the main checkout: the main stack already serves it"
    [ ! -e "$dir/bootstrap/cache/config.php" ] ||
        die "$dir has bootstrap/cache/config.php: a cached configuration ignores the preview's settings. Remove that file first"
    case "$port" in
        '' | *[!0-9]*) die "the port must be a number, got '$port'" ;;
    esac
    [ "$port" -ge 1024 ] && [ "$port" -le 65535 ] || die "the port must be between 1024 and 65535, got $port"
    require_docker
    # Before the database copy, not after it.
    if (exec 3<>"/dev/tcp/127.0.0.1/$port") 2>/dev/null; then
        die "port $port on 127.0.0.1 is already in use: pick another with --port"
    fi

    app_c="${REGISTRO_APP_CONTAINER:-registro-app}"
    db_c="${REGISTRO_MYSQL_CONTAINER:-registro-mysql}"
    redis_c="${REGISTRO_REDIS_CONTAINER:-registro-redis}"
    web_c="${REGISTRO_NGINX_CONTAINER:-registro-nginx}"
    running "$db_c" || die "the development database container '$db_c' is not running: start the main stack first"
    image="$(image_of "$app_c")"
    db_image="$(image_of "$db_c")"
    redis_image="$(image_of "$redis_c")"
    web_image="$(image_of "$web_c")"
    [ -n "$image" ] && [ -n "$redis_image" ] && [ -n "$web_image" ] ||
        die "the main stack's containers ('$app_c', '$redis_c', '$web_c') were not found: start the main stack first"

    deps="${REGISTRO_WT_DEPS:-$main}"
    vendor_src="$dir/vendor"
    [ -f "$vendor_src/autoload.php" ] || vendor_src="$deps/vendor"
    [ -f "$vendor_src/autoload.php" ] || die "no vendor/autoload.php in $dir or in $deps"
    build_src="$dir/public/build"
    [ -f "$build_src/manifest.json" ] || build_src="$deps/public/build"
    [ -f "$build_src/manifest.json" ] || die "no public/build/manifest.json in $dir or in $deps"
    [ ! -e "$dir/public/hot" ] || die "$dir has public/hot: pages would ask a dev server for their styles. Remove that file first"
    # The directory's own .env wins; otherwise the main checkout's is mounted
    # read-only, so no copy of its secrets is left in the directory.
    if [ ! -s "$dir/.env" ]; then
        env_src="$main/.env"
        [ -s "$env_src" ] || die "no .env in $dir and none in $main"
        [ -e "$dir/.env" ] || env_label=created
    fi
    # Uploaded files: the directory's own if it has any, otherwise the main
    # checkout's, read-only.
    if [ -d "$main/storage/app/public" ] && [ -d "$dir/storage/app/public" ] &&
        [ -z "$(find "$dir/storage/app/public" -mindepth 1 ! -name .gitignore -print -quit)" ]; then
        public_src="$main/storage/app/public"
    fi

    base="$(preview_base "$dir")"
    net="$base"
    for part in "${PARTS[@]}"; do
        ! docker container inspect "$base-$part" >/dev/null 2>&1 ||
            die "'$base-$part' already exists. A preview is a snapshot: run 'down $dir' first, then 'up' again"
    done
    ! docker network inspect "$net" >/dev/null 2>&1 || die "network '$net' already exists: run 'down $dir' first"

    # From here on, whatever ends this run early removes what it created
    UP_DONE=0
    UP_DIR="$dir"
    UP_BASE="$base"
    UP_RUN="$(date +%s)-$$-$RANDOM"
    run_label="$PREVIEW_RUN_LABEL=$UP_RUN"
    trap up_cleanup EXIT
    trap 'echo "worktree-preview: interrupted" >&2; exit 130' INT TERM HUP

    # The network goes first: its name is taken atomically, so of two `up` runs
    # for one directory the second stops here, having created nothing.
    # gateway_mode_ipv4=isolated: Docker puts no address of this machine on the
    # network. Without it an "internal" network still reaches every service
    # that listens on all interfaces here (measured).
    # IPv4 only, said outright: the check below reads the IPv4 gateway.
    docker network create --internal --ipv6=false -o com.docker.network.bridge.gateway_mode_ipv4=isolated \
        --label "$PREVIEW_LABEL=$dir" --label "$PREVIEW_ENV_LABEL=$env_label" --label "$run_label" "$net" >/dev/null ||
        die "could not create network '$net': is another 'up' for this directory running? (Docker's own message is above; an Engine that does not know the gateway mode 'isolated' refuses here too)"
    # An older Docker accepts the option and ignores it: ask what it made.
    got="$(docker network inspect "$net" --format '{{range .IPAM.Config}}{{.Gateway}}{{end}}' 2>/dev/null)" || got="unknown"
    case "$got" in
        *[0-9].[0-9]* | unknown)
            die "this Docker put the machine itself on the preview's network (gateway '$got'): the preview could reach services running here. A newer Docker Engine is needed"
            ;;
    esac

    # Docker would create missing mount points itself, owned by root.
    mkdir -p "$dir/vendor" "$dir/public/build"
    if [ "$env_label" = created ]; then
        : >"$dir/.env"
        UP_ENV_MADE=1
    fi

    # --- the database copy -------------------------------------------------------
    local MYSQL_DATABASE MYSQL_USER MYSQL_PASSWORD MYSQL_ROOT_PASSWORD
    MYSQL_DATABASE="$(docker exec "$db_c" printenv MYSQL_DATABASE)" || die "could not read the database name from '$db_c'"
    MYSQL_USER="$(docker exec "$db_c" printenv MYSQL_USER)" || die "could not read the database user from '$db_c'"
    MYSQL_PASSWORD="$(docker exec "$db_c" printenv MYSQL_PASSWORD)" || die "could not read the database password from '$db_c'"
    MYSQL_ROOT_PASSWORD="$(docker exec "$db_c" printenv MYSQL_ROOT_PASSWORD)" || MYSQL_ROOT_PASSWORD="$MYSQL_PASSWORD"
    [ -n "$MYSQL_DATABASE" ] && [ -n "$MYSQL_USER" ] && [ -n "$MYSQL_PASSWORD" ] ||
        die "'$db_c' does not name a database, a user and a password"
    # Passed by NAME: the values never appear on a command line.
    export MYSQL_DATABASE MYSQL_USER MYSQL_PASSWORD MYSQL_ROOT_PASSWORD
    docker run -d --name "$base-db" --network "$net" --label "$PREVIEW_LABEL=$dir" --label "$run_label" \
        -e MYSQL_DATABASE -e MYSQL_USER -e MYSQL_PASSWORD -e MYSQL_ROOT_PASSWORD \
        "$db_image" >/dev/null || die "could not start '$base-db'"

    echo "Waiting for the empty copy to accept connections..."
    ok=0
    for ((i = 0; i < ${REGISTRO_PREVIEW_DB_TRIES:-90}; i++)); do
        # The image starts MySQL twice; three answers in a row mean the second start.
        if sql "$base-db" 'select 1' >/dev/null; then
            ok=$((ok + 1))
            [ "$ok" -lt 3 ] || break
        else
            ok=0
        fi
        sleep "${REGISTRO_PREVIEW_DB_SLEEP:-2}"
    done
    [ "$ok" -ge 3 ] || die "'$base-db' did not accept connections in time"

    echo "Copying the development database (read-only dump of '$db_c')..."
    docker exec "$db_c" sh -c 'MYSQL_PWD="$MYSQL_PASSWORD" mysqldump -h127.0.0.1 -u"$MYSQL_USER" --single-transaction --no-tablespaces "$MYSQL_DATABASE"' |
        docker exec -i "$base-db" sh -c 'MYSQL_PWD="$MYSQL_PASSWORD" mysql -h127.0.0.1 -u"$MYSQL_USER" "$MYSQL_DATABASE"' ||
        die "the dump did not load into '$base-db'"
    src_tables="$(sql "$db_c" 'select count(*) from information_schema.tables where table_schema = database()')" || src_tables=""
    dst_tables="$(sql "$base-db" 'select count(*) from information_schema.tables where table_schema = database()')" || dst_tables=""
    [ -n "$dst_tables" ] && [ "$dst_tables" != 0 ] && [ "$dst_tables" = "$src_tables" ] ||
        die "the copy has ${dst_tables:-no} tables and the development database ${src_tables:-an unknown number}: not a usable copy"

    # --- redis, php, web ---------------------------------------------------------
    docker run -d --name "$base-redis" --network "$net" --label "$PREVIEW_LABEL=$dir" --label "$run_label" \
        "$redis_image" >/dev/null || die "could not start '$base-redis'"

    local php_args=(-d --name "$base-php" --network "$net" --label "$PREVIEW_LABEL=$dir" --label "$run_label"
        --user "$(id -u):$(id -g)" --entrypoint "" -w /var/www
        -v "$dir:/var/www" -v "$vendor_src:/var/www/vendor:ro" -v "$build_src:/var/www/public/build:ro")
    local web_args=(--name "$base-web" --label "$PREVIEW_LABEL=$dir" --label "$run_label"
        -p "127.0.0.1:$port:80"
        -v "$dir:/var/www:ro" -v "$build_src:/var/www/public/build:ro")
    [ -z "$env_src" ] || php_args+=(-v "$env_src:/var/www/.env:ro")
    if [ -n "$public_src" ]; then
        php_args+=(-v "$public_src:/var/www/storage/app/public:ro")
        web_args+=(-v "$public_src:/var/www/storage/app/public:ro")
    fi
    # An OS variable outranks every .env file. The *_URL forms outrank the host
    # variables inside the application, so they are emptied too.
    docker run "${php_args[@]}" \
        -e DB_CONNECTION=mysql -e DB_URL= -e DB_HOST="$base-db" -e DB_PORT=3306 \
        -e REDIS_URL= -e REDIS_HOST="$base-redis" -e REDIS_PORT=6379 -e REDIS_PASSWORD= \
        -e QUEUE_CONNECTION=sync -e FILESYSTEM_DISK=public \
        -e MAIL_MAILER=log -e MAIL_HOST=127.0.0.1 -e MAIL_PORT=1 -e MAIL_USERNAME= -e MAIL_PASSWORD= \
        -e SMSAPI_TOKEN= \
        -e APP_URL="http://localhost:$port" -e APP_DOMAIN=localhost \
        -e SESSION_DOMAIN= -e SESSION_SECURE_COOKIE=false \
        "$image" php-fpm >/dev/null || die "could not start '$base-php'"

    # nginx starts on Docker's default bridge (an internal network publishes no
    # port) and is then joined to the preview's network to reach PHP by name.
    local PREVIEW_NGINX_CONF
    PREVIEW_NGINX_CONF="$(nginx_conf "$base-php")"
    export PREVIEW_NGINX_CONF
    # shellcheck disable=SC2016  # expanded by the shell inside the container
    docker create "${web_args[@]}" -e PREVIEW_NGINX_CONF "$web_image" \
        sh -c 'printf "%s\n" "$PREVIEW_NGINX_CONF" >/etc/nginx/conf.d/default.conf && exec nginx -g "daemon off;"' >/dev/null ||
        die "could not create '$base-web'"
    docker network connect "$net" "$base-web" || die "could not join '$base-web' to '$net'"
    docker start "$base-web" >/dev/null || die "could not start '$base-web' (is port $port taken? try --port)"

    sleep "${REGISTRO_PREVIEW_SETTLE:-2}"
    for part in "${PARTS[@]}"; do
        running "$base-$part" || die "'$base-$part' stopped right after it started: docker logs $base-$part"
    done
    if ! got="$(app_config "$base-php" database.default)"; then
        # Its own words, before the cleanup removes the container that said them.
        docker exec -w /var/www "$base-php" php artisan config:show database.default 2>&1 | tail -n 5 >&2 || true
        die "the application in $dir does not start (its last lines are above), so it could not be asked which database it uses"
    fi
    [ "$got" = mysql ] || die "the application in '$base-php' uses the '${got:-unknown}' connection, not the copy (does $dir/.env set DB_CONNECTION?)"
    got="$(app_config "$base-php" database.connections.mysql.host)" || got=""
    [ "$got" = "$base-db" ] || die "the application in '$base-php' resolved the database host '${got:-unknown}', not the copy"

    UP_DONE=1
    trap - EXIT INT TERM HUP
    echo "Preview of $dir"
    echo "  http://localhost:$port/            the platform's own page"
    echo "  http://<company>.localhost:$port/  a company's site and panel"
    echo "  database: a copy made now, $dst_tables tables; the development database was only read"
    echo "  no way out: e-mail, SMS and other outgoing calls do not leave the preview"
    [ -z "$public_src" ] || echo "  uploaded files: $public_src (read-only)"
    if command -v curl >/dev/null 2>&1; then
        code="$(curl -s -o /dev/null -m 60 -w '%{http_code}' "http://127.0.0.1:$port/" -H "Host: localhost:$port" || true)"
        echo "  first request: HTTP ${code:-none}"
        case "$code" in
            2?? | 3??) ;;
            *) echo "WARNING: the first request did not succeed. Look at $dir/storage/logs/laravel.log" >&2 ;;
        esac
    fi
    echo "Remove it with: bash $0 down $dir"
}

# nginx_conf PHP_CONTAINER -- plain HTTP for *.localhost, PHP by container name.
nginx_conf() {
    # shellcheck disable=SC2016  # nginx variables, not shell variables
    printf '%s\n' \
        'server {' \
        '    listen 80 default_server;' \
        '    server_name localhost *.localhost;' \
        '    resolver 127.0.0.11 valid=5s ipv6=off;' \
        '    client_max_body_size 25M;' \
        '    root /var/www/public;' \
        '    index index.php index.html;' \
        '    location /storage/ { alias /var/www/storage/app/public/; }' \
        '    location /livewire/ { try_files $uri $uri/ /index.php?$query_string; }' \
        '    location ~ \.php$ {' \
        '        try_files $uri =404;' \
        "        set \$upstream_app $1:9000;" \
        '        fastcgi_pass $upstream_app;' \
        '        fastcgi_index index.php;' \
        '        include fastcgi_params;' \
        '        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;' \
        '    }' \
        '    location / { try_files $uri $uri/ /index.php?$query_string; }' \
        '}'
}

cmd_down() {
    require_docker
    remove_preview "$(registro_realdir "$1")"
}

cmd_status() {
    local out
    require_docker
    out="$(docker ps -a --filter "label=$PREVIEW_LABEL" \
        --format "{{.Names}}  [{{.Status}}]  {{.Ports}}  {{.Label \"$PREVIEW_LABEL\"}}")" ||
        die "could not list containers"
    if [ -z "$out" ]; then
        echo "No worktree previews."
    else
        printf '%s\n' "$out"
    fi
}

case "${1:-}" in
    up)
        case $# in
            2) cmd_up "$2" "$DEFAULT_PORT" ;;
            4) [ "$3" = --port ] || usage; cmd_up "$2" "$4" ;;
            *) usage ;;
        esac
        ;;
    down) [ $# -eq 2 ] || usage; cmd_down "$2" ;;
    status) [ $# -eq 1 ] || usage; cmd_status ;;
    *) usage ;;
esac
