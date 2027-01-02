#!/bin/bash
###############################################################################
# A stack installed before the server package is a full git clone. Moving it to
# the package must remove the repository and nothing that belongs to the tenant,
# survive being interrupted, and never touch the clone the shared stack needs.
###############################################################################
set -uo pipefail
source "$(dirname "${BASH_SOURCE[0]}")/../lib/harness.sh"
test_start "clone -> package: repository gone, tenant data untouched, resumable"
sandbox_init
install_fake_root

REPO="$SANDBOX/repo"
new_package_repo "$REPO" v1.0.0
echo "# v1.1.0" >>"$REPO/docker-compose.prod.yml"
tag_package_repo "$REPO" v1.1.0
PKG="$(build_package "$REPO" v1.1.0 "$SANDBOX/out")"
place() { bash "$SCRIPTS_DIR/place-release-files.sh" stack "$PKG" "$1" 2>&1; }

make_stack() {
    git clone -q "$REPO" "$1"
    git -C "$1" checkout -q v1.0.0
    echo "TENANT_SLUG=acme" >"$1/.env"
    printf "APP_KEY='base64:abc'\n" >"$1/.env.secrets"
    chmod 600 "$1/.env.secrets"
    echo "MAIL_USERNAME=x" >"$1/.env.bak-manual"
    echo "networks: {}" >"$1/docker-compose.tenant-network.override.yml"
    echo "rendered" >"$1/docker/nginx/production/app.tenant.local.conf"
    echo "note" >"$1/app/docs/operator note.txt"
}
DATA=(.env .env.secrets .env.bak-manual docker-compose.tenant-network.override.yml
    docker/nginx/production/app.tenant.local.conf "app/docs/operator note.txt")
# Content, mode AND inode: "rewritten with the same content" is not untouched.
data_sum() { (cd "$1" && sha256sum "${DATA[@]}" && stat -c '%n %a %i' "${DATA[@]}") 2>&1; }

check_converted() {
    local dir="$1" label="$2"
    [ ! -e "$dir/.git" ] && [ ! -e "$dir/.git.removing" ] || fail "${label}: a .git directory is left"
    [ ! -e "$dir/app/docs/runbook.md" ] && [ ! -e "$dir/.github" ] && [ ! -e "$dir/scripts" ] \
        || fail "${label}: repository files are left"
    cmp -s "$PKG/docker-compose.prod.yml" "$dir/docker-compose.prod.yml" \
        || fail "${label}: docker-compose.prod.yml is not the new release's"
}

# --- plain conversion ---
mkdir -p "$SANDBOX/stacks"
S="$SANDBOX/stacks/acme"
make_stack "$S"
BEFORE="$(data_sum "$S")"
OUT="$(place "$S")" || fail "conversion failed: ${OUT}"
check_converted "$S" "conversion"
assert_eq "$BEFORE" "$(data_sum "$S")" "tenant data after the conversion"
[ ! -e "$S/local-changes-before-package.patch" ] || fail "a patch was written although nothing was edited"

# --- running it again changes nothing ---
AFTER="$(tree_sum "$S")"
place "$S" >/dev/null || fail "the second run failed"
assert_eq "$AFTER" "$(tree_sum "$S")" "directory after a second run"

# --- hand edits in tracked files are kept as a patch, interrupted half-way ---
S="$SANDBOX/stacks/edited"
make_stack "$S"
echo "# edited by the operator" >>"$S/docker-compose.edge.yml"
BEFORE="$(data_sum "$S")"
fake_exe rm <<'EOS'
# Kills the script on the first tracked file it deletes, like a power cut.
case "$*" in "-f -- "*) [ ! -e "$SANDBOX/cut-power" ] || { kill -9 "$PPID"; exit 137; } ;; esac
exec /bin/rm "$@"
EOS
: >"$SANDBOX/cut-power"
place "$S" >/dev/null && fail "the interrupted run reported success"
mv "$SANDBOX/cut-power" "$SANDBOX/power-is-back"
[ -d "$S/.git" ] || fail "an interrupted run removed .git before it was done"
assert_eq "600" "$(stat -c %a "$S/local-changes-before-package.patch" 2>/dev/null)" "mode of the saved patch"
PATCH_BEFORE="$(sha256sum <"$S/local-changes-before-package.patch")"
OUT="$(place "$S")" || fail "resuming failed: ${OUT}"
check_converted "$S" "resumed conversion"
assert_eq "$BEFORE" "$(data_sum "$S")" "tenant data after a resumed conversion"
assert_contains "$(cat "$S/local-changes-before-package.patch")" "+# edited by the operator" "saved patch"
assert_eq "$PATCH_BEFORE" "$(sha256sum <"$S/local-changes-before-package.patch")" "patch after the resumed run"

# --- local work a patch of plain edits would miss: refused, nothing touched ---
for what in staged-file local-commit other-branch-commit stash hidden-edit; do
    L="$SANDBOX/stacks/$what"
    make_stack "$L"
    case "$what" in
        staged-file) echo x >"$L/extra.conf"; git -C "$L" add extra.conf ;;
        local-commit) echo x >"$L/extra.conf"; git -C "$L" add extra.conf; git -C "$L" -c user.name=t -c user.email=t@example.com commit -qm fix ;;
        other-branch-commit) git -C "$L" checkout -q -b server-fix; echo x >"$L/extra.conf"; git -C "$L" add extra.conf
            git -C "$L" -c user.name=t -c user.email=t@example.com commit -qm fix; git -C "$L" checkout -q v1.0.0 ;;
        stash) echo "# x" >>"$L/docker-compose.edge.yml"; git -C "$L" -c user.name=t -c user.email=t@example.com stash -q ;;
        hidden-edit) git -C "$L" update-index --assume-unchanged docker-compose.edge.yml; echo "# x" >>"$L/docker-compose.edge.yml" ;;
    esac
    BEFORE="$(cd "$L" && find . -path ./.git -prune -o -type f -print0 | LC_ALL=C sort -z | xargs -0 sha256sum)"
    place "$L" >/dev/null && fail "a clone with a ${what} was converted"
    assert_eq "$BEFORE" "$(cd "$L" && find . -path ./.git -prune -o -type f -print0 | LC_ALL=C sort -z | xargs -0 sha256sum)" "files of a clone with a ${what}"
    [ -d "$L/.git" ] || fail "the .git of a clone with a ${what} is gone"
done

# --- interrupted while deleting .git itself ---
mkdir -p "$S/.git.removing/objects"
place "$S" >/dev/null || fail "a leftover .git.removing broke the run"
[ ! -e "$S/.git.removing" ] || fail "a leftover .git.removing (the repository's history) was not deleted"

# --- a .git that git cannot read: the parent repository must not answer ---
OUTER="$SANDBOX/outer"
new_repo "$OUTER" main
mkdir -p "$OUTER/stack/.git"
echo keep >"$OUTER/stack/f.txt"
BEFORE="$(tree_sum "$OUTER/stack")"
place "$OUTER/stack" >/dev/null && fail "a damaged .git was accepted"
assert_eq "$BEFORE" "$(tree_sum "$OUTER/stack")" "directory with a damaged .git"

# --- the control directory ---
C="$SANDBOX/control" OPT="$SANDBOX/opt"
export REGISTRO_TOOLS_DIR="$OPT" REGISTRO_LEGACY_APP_DIR="$C"
install_release() { bash "$PKG/scripts/server/install-release.sh" "$@" 2>&1; }
git clone -q "$REPO" "$C"
echo "server {}" >"$C/docker/nginx/edge/tenants.d/acme.conf"
printf 'APP_DOMAIN=example.com\nAPP_KEY=base64:abc\n' >"$C/.env"
BEFORE="$(tree_sum "$C")"
OUT="$(install_release --replace-clone)" && fail "--replace-clone replaced the clone of a shared stack"
assert_contains "$OUT" "APP_KEY" "reason for refusing"
[ ! -e "$OPT" ] || fail "a refused --replace-clone still installed something"
OUT="$(install_release)" || fail "installing next to a clone failed: ${OUT}"
assert_eq "$BEFORE" "$(tree_sum "$C")" "control clone when --replace-clone was not given"
assert_contains "$OUT" "--replace-clone" "hint about the clone"

# No .env proves nothing about what runs from this clone.
mv "$C/.env" "$SANDBOX/env-away"
install_release --replace-clone >/dev/null && fail "--replace-clone accepted a clone without an .env"
# A clone that cannot be converted is found before the scripts are replaced.
printf 'APP_DOMAIN=example.com\n' >"$C/.env"
echo x >"$C/extra.conf"; git -C "$C" add extra.conf
OPT_BEFORE="$(tree_sum "$OPT")"
install_release --replace-clone >/dev/null && fail "--replace-clone accepted a clone with a staged file"
assert_eq "$OPT_BEFORE" "$(tree_sum "$OPT")" "installed scripts after a refused conversion"
git -C "$C" rm -q --cached extra.conf

OUT="$(install_release --replace-clone)" || fail "--replace-clone failed: ${OUT}"
[ -f "$C/extra.conf" ] || fail "a file git does not track was removed"
[ ! -e "$C/.git" ] && [ ! -e "$C/app" ] || fail "the control clone is still there"
assert_eq "APP_DOMAIN=example.com" "$(cat "$C/.env")" "control .env"
assert_eq "server {}" "$(cat "$C/docker/nginx/edge/tenants.d/acme.conf")" "tenant vhost"
cmp -s "$PKG/docker-compose.edge.yml" "$C/docker-compose.edge.yml" || fail "the edge compose file is not the package's"

test_finish
