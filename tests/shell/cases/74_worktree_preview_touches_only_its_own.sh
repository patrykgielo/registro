#!/bin/bash
###############################################################################
# Pins: scripts/local/worktree-preview.sh shows a worktree in the browser on a
# COPY of the development database, and removes only what it created.
#
# THE GAP IT CLOSES: a browser check of a separate directory was rebuilt by hand
# every time, from memory, next to other people's running containers. The ways
# that goes wrong: a preview pointed at the development database, a preview that
# sends real e-mail to the addresses in the copy, and a cleanup that removes
# somebody else's container.
#
#   - `up` creates four containers and one INTERNAL network, all carrying the
#     directory in a label; database, Redis and PHP are on that network only
#     (no way out), nginx on it and on the default bridge;
#   - the application is ASKED which database it resolved, not the environment;
#   - the development database is only read (printenv, mysqldump, two selects);
#   - the database password never appears on a command line or in the output;
#   - a failed dump, a short copy, a container that will not start and an
#     interrupted run each remove what THAT RUN created -- never the preview
#     another run made for the same directory a moment earlier;
#   - `down` removes those four containers (with their volumes) and that network
#     by exact name, and refuses a container with the right name and another
#     directory's label;
#   - the mount points survive while the directory's other stack exists;
#   - the main checkout, a cached configuration and a bad port are refused
#     before anything is created.
#
# `docker` and `curl` are faked; git is real.
###############################################################################
set -uo pipefail
source "$(dirname "${BASH_SOURCE[0]}")/../lib/harness.sh"
test_start "worktree preview: a copy of the database with no way out, own containers and network only, no password on a command line"

PREVIEW="$REPO_ROOT/scripts/local/worktree-preview.sh"
sandbox_init
SANDBOX="$(cd "$SANDBOX" && pwd -P)"

R="$SANDBOX/app"
W="$SANDBOX/app-side"
new_repo "$R" develop
mkdir -p "$R/storage/app/public" "$R/public"
: >"$R/artisan"
printf '*\n!.gitignore\n' >"$R/storage/app/public/.gitignore"
printf '/vendor\n/public/build\n/.env\n' >"$R/.gitignore"
git -C "$R" add -A
git -C "$R" commit -qm skeleton
git -C "$R" worktree add -q -b feature/side "$W" >/dev/null 2>&1
# what only the main checkout has
mkdir -p "$R/vendor" "$R/public/build"
: >"$R/vendor/autoload.php"
echo '{}' >"$R/public/build/manifest.json"
echo 'APP_KEY=base64:main' >"$R/.env"
echo photo >"$R/storage/app/public/photo.jpg"

SECRET='Pa55-w0rd-Of-The-Dev-Database'
# A port nothing listens on: `up` really probes it.
PORT=$((20000 + RANDOM % 20000))
S="$SANDBOX/docker"
mkdir -p "$S/c" "$S/n" "$S/env" "$S/nets" "$S/loaded" "$S/run"
export S SECRET W
# The fake's own log, one write per call: the two ends of the dump pipeline run
# at the same time, and the harness's CALL_LOG takes several writes per call.
CALLS="$S/calls"
: >"$CALLS"
echo 0 >"$S/dump-rc"
echo 42 >"$S/tables-dev"
echo 42 >"$S/tables-copy"
: >"$S/fail-run"
: >"$S/race"
: >"$S/db-never-ready"
: >"$S/old-docker"
: >"$S/swap"
: >"$S/artisan-fails"
: >"$S/daemon-dies"
: >"$S/docker-down"
# container NAME IMAGE RUNNING LABEL [MOUNT]
container() { printf '%s\n%s\n%s\n%s\n' "$2" "$3" "${4:-}" "${5:-}" >"$S/c/$1"; }
main_stack() {
    container registro-app app-image true ""
    container registro-mysql mysql-image true ""
    container registro-redis redis-image true ""
    container registro-nginx nginx-image true ""
    printf 'MYSQL_DATABASE=devdb\nMYSQL_USER=devuser\nMYSQL_PASSWORD=%s\nMYSQL_ROOT_PASSWORD=%s\n' "$SECRET" "$SECRET" >"$S/env/registro-mysql"
}
main_stack

fake_exe docker <<'EOS'
printf '%s\n' "docker $*" >>"$S/calls"
# The daemon is gone: every call fails, whatever it asks.
[ ! -s "$S/docker-down" ] || exit 1
line() { sed -n "${2}p" "$S/c/$1" 2>/dev/null; }
fmt_of() { while [ $# -gt 0 ]; do [ "$1" = --format ] && { printf '%s' "$2"; return; }; shift; done; }
# new_container NAME LABEL RUNNING NETWORK
new_container() { printf 'some-image\n%s\n%s\n\n' "$3" "$2" >"$S/c/$1"; printf '%s\n' "$4" >"$S/nets/$1"; printf '%s\n' "${5:-}" >"$S/run/$1"; }
case "$1" in
    ps)
        filter=""
        while [ $# -gt 0 ]; do [ "$1" = --filter ] && filter="$2"; shift; done
        case "$filter" in
            "") ;;
            label=pl.registro.worktree-preview)
                for f in "$S"/c/prevwt-*; do [ -f "$f" ] && echo "${f##*/}"; done ;;
            label=pl.registro.worktree-preview=*)
                for f in "$S"/c/prevwt-*; do
                    [ -f "$f" ] && [ "$(sed -n 3p "$f")" = "${filter#label=pl.registro.worktree-preview=}" ] && echo "${f##*/}"
                done ;;
        esac
        exit 0 ;;
    network)
        case "$2" in
            create)
                shift 2; label=""; envlabel=""; runlabel=""; internal=no; hostless=no
                while [ $# -gt 1 ]; do
                    case "$1" in
                        --internal) internal=yes ;;
                        -o) [ "$2" = com.docker.network.bridge.gateway_mode_ipv4=isolated ] && hostless=yes; shift ;;
                        --label)
                            case "$2" in
                                *.env=*) envlabel="${2#*=}" ;;
                                *.run=*) runlabel="${2#*=}" ;;
                                *) label="${2#*=}" ;;
                            esac
                            shift ;;
                    esac
                    shift
                done
                if [ -s "$S/race" ]; then
                    # Another `up` for the same directory got there first.
                    for p in db redis php web; do new_container "$1-$p" "$W" true "$1" another-run; done
                    printf '%s\nkept\nyes\nyes\nanother-run\n' "$W" >"$S/n/$1"
                    exit 1
                fi
                # A Docker that does not know the option accepts it and ignores it.
                [ ! -s "$S/old-docker" ] || hostless=no
                printf '%s\n%s\n%s\n%s\n%s\n' "$label" "$envlabel" "$internal" "$hostless" "$runlabel" >"$S/n/$1" ;;
            inspect)
                [ -f "$S/n/$3" ] || exit 1
                case "$(fmt_of "$@")" in
                    "") ;;
                    *IPAM*) if [ "$(sed -n 4p "$S/n/$3")" = yes ]; then echo "invalid IP"; else echo "172.31.0.1"; fi ;;
                    *worktree-preview.env*) sed -n 2p "$S/n/$3" ;;
                    *worktree-preview.run*) sed -n 5p "$S/n/$3" ;;
                    *) sed -n 1p "$S/n/$3" ;;
                esac ;;
            connect) printf '%s\n' "$3" >>"$S/nets/$4" ;;
            rm) rm -f "$S/n/$3" ;;
        esac
        exit 0 ;;
    container | inspect)
        [ "$1" = container ] && shift
        name="$2"
        [ -f "$S/c/$name" ] || exit 1
        case "$(fmt_of "$@")" in
            *Config.Image*) line "$name" 1 ;;
            *State.Running*Mounts*) echo "$(line "$name" 2)|$(line "$name" 4)|" ;;
            *State.Running*) line "$name" 2 ;;
            *worktree-preview.run*) cat "$S/run/$name" 2>/dev/null ;;
            *Labels*) line "$name" 3 ;;
        esac
        exit 0 ;;
    run | create)
        kind="$1"; shift; name=""; label=""; runlabel=""; net=bridge; : >"$S/env.tmp.$$"
        while [ $# -gt 0 ]; do
            case "$1" in
                --name) name="$2"; shift 2 ;;
                --label) case "$2" in *.run=*) runlabel="${2#*=}" ;; *) label="${2#*=}" ;; esac; shift 2 ;;
                --network) net="$2"; shift 2 ;;
                -e) case "$2" in
                        *=*) printf '%s\n' "$2" >>"$S/env.tmp.$$" ;;
                        *) printf '%s=%s\n' "$2" "${!2-}" >>"$S/env.tmp.$$" ;;
                    esac
                    shift 2 ;;
                *) shift ;;
            esac
        done
        if [ "$kind" = run ] && [ "$name" = "$(cat "$S/fail-run")" ]; then rm -f "$S/env.tmp.$$"; exit 125; fi
        new_container "$name" "$label" "$([ "$kind" = run ] && echo true || echo false)" "$net" "$runlabel"
        mv "$S/env.tmp.$$" "$S/env/$name"
        exit 0 ;;
    start)
        [ "$2" != "$(cat "$S/fail-run")" ] || exit 1
        sed -i '2s/.*/true/' "$S/c/$2"
        exit 0 ;;
    rm)
        for a in "$@"; do name="$a"; done
        rm -f "$S/c/$name" "$S/env/$name" "$S/nets/$name" "$S/run/$name"
        exit 0 ;;
    exec)
        shift; stdin=0
        while :; do
            case "$1" in
                -i) stdin=1; shift ;;
                -w) shift 2 ;;
                *) break ;;
            esac
        done
        name="$1"; shift
        [ -f "$S/c/$name" ] || exit 1
        case "$1" in
            printenv) v="$(sed -n "s/^$2=//p" "$S/env/$name")"; [ -n "$v" ] || exit 1; echo "$v" ;;
            php)
                [ ! -s "$S/artisan-fails" ] || { echo "PHP Fatal error: the branch does not boot" >&2; exit 255; }
                case "$4" in
                    database.default) v="$(sed -n 's/^DB_CONNECTION=//p' "$S/env/$name")" ;;
                    database.connections.mysql.host) v="$(sed -n 's/^DB_HOST=//p' "$S/env/$name")" ;;
                esac
                printf '\n  %s ............ %s  \n\n' "$4" "$v" ;;
            sh)
                case "$3" in
                    *mysqldump*)
                        if [ -s "$S/daemon-dies" ]; then echo yes >"$S/docker-down"; exit 1; fi
                        if [ -s "$S/swap" ]; then
                            # Meanwhile another session ran `down` and `up` for the same
                            # directory: the names are the same, the objects are not ours.
                            for f in "$S"/run/prevwt-*; do echo another-run >"$f"; done
                            for f in "$S"/n/prevwt-*; do sed -i '5s/.*/another-run/' "$f"; done
                        fi
                        echo "-- dump of $name"; exit "$(cat "$S/dump-rc")" ;;
                    *"mysql -N"*)
                        case "$5" in
                            *"select 1"*) [ ! -s "$S/db-never-ready" ] || exit 1; echo 1 ;;
                            *) if [ "$name" = registro-mysql ]; then cat "$S/tables-dev"; else cat "$S/tables-copy"; fi ;;
                        esac ;;
                    *mysql*) [ "$stdin" = 1 ] && cat >"$S/loaded/$name" ;;
                esac ;;
        esac
        exit 0 ;;
esac
exit 0
EOS
fake_exe curl <<'EOS'
printf 200
EOS

preview() {
    env -u REGISTRO_APP_CONTAINER -u REGISTRO_WT_DEPS REGISTRO_PREVIEW_DB_SLEEP="${DB_SLEEP:-0}" REGISTRO_PREVIEW_SETTLE=0 \
        bash "$PREVIEW" "$@" >"$SANDBOX/out" 2>&1
    RC=$?
    OUT="$(cat "$SANDBOX/out")"
}
up() { preview up "$W" --port "$PORT"; }
names() { (cd "$S/c" && ls | tr '\n' ' '); }
nets_of() { tr '\n' ' ' <"$S/nets/$1" 2>/dev/null; }
base="prevwt-$(bash -c 'source "$1/.claude/hooks/lib/worktree-stack.sh" && n="$(registro_wt_name "$2")" && printf %s "${n#gatewt-}"' _ "$REPO_ROOT" "$W")"
name_w="$(bash -c 'source "$1/.claude/hooks/lib/worktree-stack.sh" && registro_wt_name "$2"' _ "$REPO_ROOT" "$W")"
BEFORE="$(names)"
nothing_left() {
    assert_eq "$BEFORE" "$(names)" "$1: no container of the run is left"
    assert_eq "" "$(ls "$S/n")" "$1: nor its network"
    [ ! -e "$W/.env" ] || fail "$1: nor the empty .env mount point"
}

# --- 1. refused before anything is created ----------------------------------------
preview up "$R" --port "$PORT"
assert_eq "1" "$RC" "the main checkout is refused"
assert_contains "$OUT" "main checkout" "and the message says why"
preview up "$W" --port 80
assert_eq "1" "$RC" "a privileged port is refused"
preview up "$W" --port 84x8
assert_eq "1" "$RC" "a port that is not a number is refused"
mkdir -p "$W/bootstrap/cache"
: >"$W/bootstrap/cache/config.php"
up
assert_eq "1" "$RC" "a cached configuration is refused"
rm -rf "$W/bootstrap"
nothing_left "refused runs"
assert_not_contains "$(cat "$CALLS")" "docker run" "no container was started by a refused run"
assert_not_contains "$(cat "$CALLS")" "network create" "no network was created by a refused run"

# --- 2. up: four containers, an internal network, PHP pointed at the copy ----------
: >"$CALLS"
up
assert_eq "0" "$RC" "up: exit 0 (output: $OUT)"
for part in db redis php web; do
    assert_eq "$W" "$(sed -n 3p "$S/c/$base-$part" 2>/dev/null)" "'$base-$part' exists and carries the directory in its label"
    assert_eq "true" "$(sed -n 2p "$S/c/$base-$part" 2>/dev/null)" "'$base-$part' is running"
done
assert_eq "$W" "$(sed -n 1p "$S/n/$base" 2>/dev/null)" "the network carries the directory in its label"
assert_eq "yes" "$(sed -n 3p "$S/n/$base" 2>/dev/null)" "the network is INTERNAL: nothing on it reaches the internet, the host or the main stack"
assert_eq "yes" "$(sed -n 4p "$S/n/$base" 2>/dev/null)" "and it is created without an address of this machine on it: services running here are out of reach too"
assert_contains "$(grep "network create" "$CALLS")" "--ipv6=false" "IPv4 only, said outright: the check reads the IPv4 gateway"
for part in db redis php; do
    assert_eq "$base " "$(nets_of "$base-$part")" "'$base-$part' is on the preview's network and on no other"
done
assert_eq "bridge $base " "$(nets_of "$base-web")" "nginx is on the default bridge (the published port) and on the preview's network"
PHP_ENV="$(cat "$S/env/$base-php")"
assert_contains "$PHP_ENV" "DB_HOST=$base-db" "PHP points at the copy"
assert_contains "$PHP_ENV" "DB_CONNECTION=mysql" "whatever a .env says about the connection"
assert_contains "$PHP_ENV" "DB_URL=
" "a DB_URL from a .env is emptied: it would outrank the host"
assert_contains "$PHP_ENV" "QUEUE_CONNECTION=sync" "queues run inline"
assert_contains "$PHP_ENV" "FILESYSTEM_DISK=public" "uploads use the public disk"
assert_contains "$PHP_ENV" "SMSAPI_TOKEN=
" "no SMS token reaches the preview"
assert_contains "$(cat "$S/env/$base-db")" "MYSQL_PASSWORD=$SECRET" "the copy gets the credentials through the environment"
assert_contains "$(cat "$S/loaded/$base-db")" "dump of registro-mysql" "the dump of the development database was loaded into the copy"
LOG="$(cat "$CALLS")"
assert_contains "$LOG" "config:show database.connections.mysql.host" "the application is asked which database host it resolved"
assert_not_contains "$LOG" "$SECRET" "the password is on no command line"
assert_not_contains "$OUT" "$SECRET" "and not in the output"
assert_contains "$LOG" "127.0.0.1:$PORT:80" "the page is published on the loopback address only"
assert_contains "$LOG" "$R/.env:/var/www/.env:ro" "the main checkout's .env is mounted read-only"
assert_contains "$LOG" "$R/storage/app/public:/var/www/storage/app/public:ro" "uploaded files come read-only from the main checkout"
[ -f "$W/.env" ] && [ ! -s "$W/.env" ] || fail "the mount point .env in the directory is an empty file"
assert_contains "$OUT" "http://localhost:$PORT/" "the address is printed"
# the development containers: read, never changed
dev_calls="$(grep -E 'registro-(mysql|app|redis|nginx)' "$CALLS" | grep -vE '^docker (inspect|container inspect) ' || true)"
assert_eq "" "$(printf '%s\n' "$dev_calls" | grep -vE '^docker exec registro-mysql (printenv MYSQL_[A-Z_]+$|sh -c )' || true)" "the only calls on development containers are printenv and a shell in the database container"
assert_eq "" "$(printf '%s\n' "$dev_calls" | grep 'sh -c' | grep -vE 'mysqldump .*--single-transaction|mysql -N .* _ select count\(\*\) from information_schema\.tables where table_schema = database\(\)$' || true)" "and that shell only dumps, or counts tables"

# --- 3. a second up refuses: a preview is a snapshot -------------------------------
up
assert_eq "1" "$RC" "up twice: refused"
assert_contains "$OUT" "already exists" "and says to run down first"
for part in db redis php web; do
    [ -f "$S/c/$base-$part" ] || fail "the refused second up leaves the first preview alone ('$base-$part')"
done

# --- 4. down: exactly its own, by name, with their volumes --------------------------
container prevwt-other-11111111-db mysql-image true "$SANDBOX/other"
container "gatewt-unrelated" app-image true ""
: >"$CALLS"
preview down "$W"
assert_eq "0" "$RC" "down: exit 0 (output: $OUT)"
assert_eq "gatewt-unrelated prevwt-other-11111111-db $BEFORE" "$(names)" "only the preview's four containers are gone"
assert_eq "" "$(ls "$S/n")" "the network is gone"
[ ! -e "$W/.env" ] || fail "the empty .env mount point is removed"
[ ! -e "$W/vendor" ] && [ ! -e "$W/public/build" ] || fail "the empty mount points are removed when no test container uses them"
assert_eq "4" "$(grep -c '^docker rm ' "$CALLS")" "four containers removed, one call each"
assert_eq "4" "$(grep -cE "^docker rm -f -v $base-(db|redis|php|web)$" "$CALLS")" "each by its exact name, with its volumes: the database keeps the copy in one"
: >"$W/.env" # an empty .env somebody made: not this script's
preview down "$W"
assert_eq "0" "$RC" "down twice: exit 0"
assert_contains "$OUT" "Nothing to remove" "and it says there was nothing"
[ -f "$W/.env" ] || fail "with nothing to remove, an empty .env in the directory is left alone"
rm -f "$S/c/prevwt-other-11111111-db" "$S/c/gatewt-unrelated"
# ... and an empty .env that was there BEFORE up is still there after down
up
preview down "$W"
[ -f "$W/.env" ] || fail "an empty .env that existed before up survives down"
rm -f "$W/.env"

# --- 5. down refuses a container that is not this directory's ----------------------
container "$base-db" mysql-image true "/somewhere/else"
preview down "$W"
assert_eq "1" "$RC" "a container with this name and another label: refused"
[ -f "$S/c/$base-db" ] || fail "and it is still there"
rm -f "$S/c/$base-db"

# --- 6. a failed dump removes what the run created ---------------------------------
echo 3 >"$S/dump-rc"
up
assert_eq "1" "$RC" "a failed dump: exit 1"
assert_contains "$OUT" "did not load" "with the reason"
nothing_left "a failed dump"
echo 0 >"$S/dump-rc"

# --- 7. a copy with fewer tables is not a preview -----------------------------------
echo 7 >"$S/tables-copy"
up
assert_eq "1" "$RC" "a short copy: exit 1"
assert_contains "$OUT" "not a usable copy" "with the reason"
nothing_left "a short copy"
echo 42 >"$S/tables-copy"

# --- 8. a container that will not start removes the rest ----------------------------
echo "$base-web" >"$S/fail-run"
up
assert_eq "1" "$RC" "the web container does not start: exit 1"
assert_contains "$OUT" "try --port" "the message points at the port"
nothing_left "a web container that does not start"
echo "$base-php" >"$S/fail-run"
up
assert_eq "1" "$RC" "the PHP container does not start: exit 1"
nothing_left "a PHP container that does not start"
: >"$S/fail-run"

# --- 9. the application did not resolve the copy: not a preview ----------------------
# A .env in the directory can outrank what the script passes; only the application knows.
fake_bin="$FAKEBIN/docker"
sed -i 's|database.default) v=.*|database.default) v=sqlite ;;|' "$fake_bin"
up
assert_eq "1" "$RC" "the application uses another connection: exit 1"
assert_contains "$OUT" "uses the 'sqlite' connection, not the copy" "with what it resolved"
nothing_left "a preview that would not use the copy"
sed -i "s|database.default) v=sqlite ;;|database.default) v=\"\$(sed -n 's/^DB_CONNECTION=//p' \"\$S/env/\$name\")\" ;;|" "$fake_bin"

# --- 10. an interrupted up removes what it created -----------------------------------
echo yes >"$S/db-never-ready"
env -u REGISTRO_APP_CONTAINER -u REGISTRO_WT_DEPS REGISTRO_PREVIEW_DB_SLEEP=1 REGISTRO_PREVIEW_SETTLE=0 \
    bash "$PREVIEW" up "$W" --port "$PORT" >"$SANDBOX/out" 2>&1 &
pid=$!
for _ in $(seq 1 100); do [ -f "$S/c/$base-db" ] && break; sleep 0.1; done
[ -f "$S/c/$base-db" ] || fail "the interrupted run got as far as the database container"
kill -TERM "$pid"
wait "$pid"
RC=$?
assert_eq "130" "$RC" "an interrupted up exits 130"
assert_contains "$(cat "$SANDBOX/out")" "removing what this run created" "and says it is cleaning up"
nothing_left "an interrupted up"
: >"$S/db-never-ready"

# --- 11. two ups for one directory: the loser removes nothing of the winner's ---------
echo yes >"$S/race"
up
assert_eq "1" "$RC" "the second of two simultaneous ups: exit 1"
: >"$S/race"
for part in db redis php web; do
    [ -f "$S/c/$base-$part" ] || fail "the loser left the winner's '$base-$part' alone"
done
[ -f "$S/n/$base" ] || fail "and the winner's network"
preview down "$W"
nothing_left "after the winner's down"

# --- 11b. this run's preview was replaced while it copied: it removes nothing ----------
# Same names, another run's objects (another session ran `down` and `up` meanwhile).
echo yes >"$S/swap"
echo 3 >"$S/dump-rc"
up
assert_eq "1" "$RC" "the run whose preview was replaced fails on its dump: exit 1"
echo 0 >"$S/dump-rc"
: >"$S/swap"
[ -f "$S/c/$base-db" ] || fail "a container with this run's NAME and another run's label is left alone"
[ -f "$S/n/$base" ] || fail "and so is the network"
[ -e "$W/.env" ] || fail "and so is the empty .env: it is the other run's mount point now"
preview down "$W"
nothing_left "after the other run's down"

# --- 11b2. Docker stops answering while the copy runs: said, nothing touched ----------
# Nothing can be told apart without an answer, so nothing is removed, and the
# message names the command that removes it later.
echo yes >"$S/daemon-dies"
up
assert_eq "1" "$RC" "a run that lost Docker fails: exit 1"
: >"$S/daemon-dies"
: >"$S/docker-down"
assert_contains "$OUT" "Docker does not answer, so nothing was removed" "it says that nothing could be removed"
assert_contains "$OUT" "worktree-preview.sh down $W" "and how to remove it later"
[ -f "$S/c/$base-db" ] || fail "what could not be told apart is left where it is"
[ -e "$W/.env" ] || fail "and so is the .env mount point: the later down removes it"
preview down "$W"
nothing_left "after the later down"

# --- 11c. a Docker that leaves this machine on the internal network: no preview -------
echo yes >"$S/old-docker"
up
assert_eq "1" "$RC" "the machine itself is on the preview's network: exit 1"
assert_contains "$OUT" "put the machine itself on the preview's network" "with the reason"
nothing_left "a network that is not closed to this machine"
: >"$S/old-docker"

# --- 11d. the reader of the output is gone: the cleanup still runs ---------------------
# A closed terminal, a killed caller. Without care the first message to the dead
# pipe kills the script before it can remove anything.
# The test asks for the default action of SIGPIPE itself: a caller may have it
# ignored already, and an ignored signal stays ignored in every child.
if env --default-signal=PIPE true 2>/dev/null; then
    echo 3 >"$S/dump-rc"
    (
        sleep 0.5 # the reader below has exited by now
        exec env --default-signal=PIPE -u REGISTRO_APP_CONTAINER -u REGISTRO_WT_DEPS REGISTRO_PREVIEW_DB_SLEEP=0 REGISTRO_PREVIEW_SETTLE=0 \
            bash "$PREVIEW" up "$W" --port "$PORT"
    ) 2>&1 | true
    echo 0 >"$S/dump-rc"
    nothing_left "an up whose output nobody reads any more"
fi

# --- 11e. the application does not start: said plainly, nothing left --------------------
echo yes >"$S/artisan-fails"
up
assert_eq "1" "$RC" "the application could not be asked: exit 1"
assert_contains "$OUT" "does not start" "and the message says so"
nothing_left "a branch that does not boot"
: >"$S/artisan-fails"

# --- 11f. a busy port is refused before anything is created ----------------------------
if command -v python3 >/dev/null 2>&1; then
    python3 -c 'import socket, sys, time
s = socket.socket()
s.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEADDR, 1)
s.bind(("127.0.0.1", int(sys.argv[1])))
s.listen(1)
time.sleep(60)' "$PORT" &
    listener=$!
    for _ in $(seq 1 50); do
        (exec 3<>"/dev/tcp/127.0.0.1/$PORT") 2>/dev/null && break
        sleep 0.1
    done
    : >"$CALLS"
    up
    kill "$listener" 2>/dev/null
    wait "$listener" 2>/dev/null
    assert_eq "1" "$RC" "a port something listens on: exit 1"
    assert_contains "$OUT" "already in use" "with the reason"
    assert_not_contains "$(cat "$CALLS")" "network create" "and nothing was created first"
    nothing_left "a busy port"
fi

# --- 12. the directory's own .env and its test container are respected ----------------
echo 'APP_KEY=base64:own' >"$W/.env"
container "$name_w" app-image true "" "$W"
: >"$CALLS"
up
assert_eq "0" "$RC" "up with an own .env: exit 0 (output: $OUT)"
assert_not_contains "$(cat "$CALLS")" "/var/www/.env" "no .env is mounted over the directory's own"
preview down "$W"
assert_eq "APP_KEY=base64:own" "$(cat "$W/.env")" "down leaves a .env that has content"
[ -d "$W/vendor" ] && [ -d "$W/public/build" ] || fail "down leaves the mount points while the directory's test container exists"
# ... and the other way round: the test stack's `down` leaves them while a preview exists.
# Removing a mount point on the host unmounts it inside the running container.
up
sed -i "3s|.*|$W|" "$S/c/$name_w" # the label worktree-stack.sh looks for
: >"$CALLS"
bash "$REPO_ROOT/scripts/local/worktree-stack.sh" down "$W" >"$SANDBOX/out" 2>&1
assert_eq "0" "$?" "the test stack's down: exit 0 (output: $(cat "$SANDBOX/out"))"
[ ! -f "$S/c/$name_w" ] || fail "the test container is removed"
assert_contains "$(cat "$CALLS")" "--filter label=pl.registro.worktree-preview=$W" "it asks for previews of exactly this directory"
[ -d "$W/vendor" ] && [ -d "$W/public/build" ] || fail "the test stack's down leaves the mount points while a preview of the directory exists"
preview down "$W"
[ ! -e "$W/vendor" ] && [ ! -e "$W/public/build" ] || fail "the last one down removes the empty mount points"
# a preview of ANOTHER directory does not keep this directory's mount points
container "$name_w" app-image true "$W" "$W"
container prevwt-other-11111111-db mysql-image true "$SANDBOX/other"
mkdir -p "$W/vendor" "$W/public/build"
bash "$REPO_ROOT/scripts/local/worktree-stack.sh" down "$W" >"$SANDBOX/out" 2>&1
[ ! -e "$W/vendor" ] && [ ! -e "$W/public/build" ] || fail "another directory's preview does not keep this directory's mount points"
rm -f "$S/c/prevwt-other-11111111-db"

# --- 13. without the main stack there is nothing to copy -----------------------------
rm -f "$W/.env"
rm -f "$S/c/registro-mysql"
up
assert_eq "1" "$RC" "no development database container: exit 1"
assert_contains "$OUT" "start the main stack first" "and it says what to do"

test_finish
