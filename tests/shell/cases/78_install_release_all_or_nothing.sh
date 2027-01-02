#!/bin/bash
###############################################################################
# install-release.sh: an incomplete or altered package changes nothing, a good
# one installs every script of ONE release and says which, and going back to an
# older release does not take the operator scripts back with it.
###############################################################################
set -uo pipefail
source "$(dirname "${BASH_SOURCE[0]}")/../lib/harness.sh"
test_start "install-release.sh: complete package or nothing; tools never go backwards"
sandbox_init
install_fake_root

REPO="$SANDBOX/repo"
new_package_repo "$REPO" v1.0.0-rc2
for f in scripts/server/tenant-check.sh docker-compose.prod.yml docker-compose.edge.yml; do
    echo "# rc10" >>"$REPO/$f"
done
tag_package_repo "$REPO" v1.0.0-rc10
RC2="$(build_package "$REPO" v1.0.0-rc2 "$SANDBOX/rc2")"
RC10="$(build_package "$REPO" v1.0.0-rc10 "$SANDBOX/rc10")"

OPT="$SANDBOX/opt" CONTROL="$SANDBOX/control"
export REGISTRO_TOOLS_DIR="$OPT" REGISTRO_LEGACY_APP_DIR="$CONTROL"
run() { OUT="$(bash "$1/scripts/server/install-release.sh" "${@:2}" 2>&1)"; RC=$?; }

# --- damaged packages ---
RESTORE=scripts/server/tenant-restore.sh
for damage in missing altered unlisted; do
    BAD="$SANDBOX/bad-$damage"
    cp -r "$RC2" "$BAD"
    case "$damage" in
        missing) mv "$BAD/$RESTORE" "$SANDBOX/taken-1" ;;
        altered) echo "echo altered" >>"$BAD/scripts/server/sync-certificate.sh" ;;
        # Left out at build time: the checksums are consistent, the list is not.
        unlisted) mv "$BAD/$RESTORE" "$SANDBOX/taken-2"
                  sed -i '/tenant-restore/d' "$BAD/SHA256SUMS" ;;
    esac
    run "$BAD"
    assert_eq "2" "$RC" "exit code for a package with a file ${damage}"
    assert_not_contains "$OUT" "is ready" "output for a package with a file ${damage}"
    [ ! -e "$OPT" ] && [ ! -e "$CONTROL" ] \
        || fail "a package with a file ${damage} still changed the machine"
done

run "$RC2" --verify-only
assert_eq "0" "$RC" "exit code of --verify-only"
[ ! -e "$OPT" ] || fail "--verify-only changed the machine"

# --- installation ---
run "$RC2"
assert_eq "0" "$RC" "first installation: ${OUT}"
assert_eq "v1.0.0-rc2" "$(cat "$OPT/TOOLS_VERSION")" "TOOLS_VERSION"
for path in $(manifest_paths tool); do
    f="$OPT/$(basename "$path")"
    cmp -s "$RC2/$path" "$f" || fail "$(basename "$path") was not installed from the package"
    assert_eq "755" "$(stat -c %a "$f" 2>/dev/null)" "mode of $(basename "$path")"
done
[ ! -e "$OPT/deploy.sh" ] || fail "deploy.sh (shared stack only) was installed without --shared-stack"
for path in $(manifest_paths control); do
    cmp -s "$RC2/$path" "$CONTROL/$path" || fail "${path} is not in the control directory"
done
(cd "$OPT/releases/v1.0.0-rc2" && sha256sum --quiet -c SHA256SUMS) || fail "the release directory is not intact"
assert_contains "$(grep '^runuser' "$CALL_LOG")" "deploy" "control directory written as deploy, not as root"

# --- newer: rc10 is after rc2, although "1" sorts before "2" ---
echo "APP_DOMAIN=example.com" >"$CONTROL/.env"
echo "server {}" >"$CONTROL/docker/nginx/edge/tenants.d/acme.conf"
run "$RC10"
assert_eq "0" "$RC" "upgrade: ${OUT}"
assert_eq "v1.0.0-rc10" "$(cat "$OPT/TOOLS_VERSION")" "TOOLS_VERSION after the upgrade"
assert_contains "$(tail -1 "$OPT/tenant-check.sh")" "rc10" "tenant-check.sh after the upgrade"
assert_contains "$(tail -1 "$CONTROL/docker-compose.edge.yml")" "rc10" "edge file after the upgrade"
assert_eq "APP_DOMAIN=example.com" "$(cat "$CONTROL/.env")" "control .env"
assert_eq "server {}" "$(cat "$CONTROL/docker/nginx/edge/tenants.d/acme.conf")" "tenant vhost"

# --- back to rc2: its files are available, scripts and edge stay at rc10 ---
mv "$OPT/releases/v1.0.0-rc2" "$SANDBOX/rc2-not-on-server"
run "$RC2"
assert_eq "0" "$RC" "older package: ${OUT}"
assert_eq "v1.0.0-rc10" "$(cat "$OPT/TOOLS_VERSION")" "TOOLS_VERSION after an older package"
assert_contains "$(tail -1 "$OPT/tenant-check.sh")" "rc10" "tenant-check.sh after an older package"
assert_contains "$(tail -1 "$CONTROL/docker-compose.edge.yml")" "rc10" "edge file after an older package"
[ -f "$OPT/releases/v1.0.0-rc2/docker-compose.prod.yml" ] || fail "the older release is not available"

# --- a tag from before the package: no scripts of its own, installed by ours ---
git -C "$REPO" checkout -q v1.0.0-rc2 -- .
git -C "$REPO" rm -q scripts/server/package.manifest
tag_package_repo "$REPO" v0.9.0
cp "$SCRIPTS_DIR/package.manifest" "$REPO/scripts/server/"
OLD="$(build_package "$REPO" v0.9.0 "$SANDBOX/old")"
TOOLS_BEFORE="$(cat "$OPT"/*.sh "$OPT/TOOLS_VERSION" | sha256sum)"
OUT="$(bash "$OPT/install-release.sh" "$OLD" 2>&1)"
assert_eq "0" "$?" "installing a package without scripts: ${OUT}"
assert_eq "$TOOLS_BEFORE" "$(cat "$OPT"/*.sh "$OPT/TOOLS_VERSION" | sha256sum)" "scripts after a package without scripts"
mkdir -p "$SANDBOX/stack"
bash "$OPT/place-release-files.sh" stack "$OPT/releases/v0.9.0" "$SANDBOX/stack" >/dev/null 2>&1 \
    || fail "a release without scripts cannot be placed in a stack"
cmp -s "$OLD/docker-compose.prod.yml" "$SANDBOX/stack/docker-compose.prod.yml" || fail "the old compose file did not reach the stack"
OUT="$(REGISTRO_TOOLS_DIR="$SANDBOX/empty-machine" bash "$OPT/install-release.sh" "$OLD" 2>&1)"
assert_eq "2" "$?" "exit code for a package without scripts on a machine without scripts"

# --- interrupted after the scripts were replaced: an older one must not follow ---
echo "# v1.2.0" >>"$REPO/scripts/server/tenant-check.sh"
tag_package_repo "$REPO" v1.2.0
tag_package_repo "$REPO" v1.1.0
V12="$(build_package "$REPO" v1.2.0 "$SANDBOX/v12")"
V11="$(build_package "$REPO" v1.1.0 "$SANDBOX/v11")"
mv "$FAKEBIN/runuser" "$SANDBOX/runuser-works"
fake_exe runuser <<'EOS'
exit 1
EOS
run "$V12"
assert_eq "3" "$RC" "exit code of an installation that broke half-way"
mv "$SANDBOX/runuser-works" "$FAKEBIN/runuser"
run "$V11"
assert_eq "2" "$RC" "exit code for an older package after a broken installation"
assert_contains "$OUT" "v1.2.0" "the message names the package to finish"
assert_contains "$(tail -1 "$OPT/tenant-check.sh")" "v1.2.0" "scripts after refusing the older package"
run "$V12"
assert_eq "0" "$RC" "finishing the broken installation: ${OUT}"
assert_eq "v1.2.0" "$(cat "$OPT/TOOLS_VERSION")" "TOOLS_VERSION after finishing"
run "$V11"
assert_eq "0" "$RC" "an older package once nothing is unfinished: ${OUT}"

# --- the package changes between the check and the copy ---
cp -r "$V12" "$SANDBOX/swapped"
mv "$OPT/releases/v1.2.0" "$SANDBOX/v12-not-on-server"
mv "$FAKEBIN/chown" "$SANDBOX/chown-works"
fake_exe flock <<'EOS'
# Runs after the checks, before the first file is installed.
echo "echo swapped" >>"$SANDBOX/swapped/scripts/server/tenant-check.sh"
(cd "$SANDBOX/swapped" && find . -type f ! -name SHA256SUMS -print0 | xargs -0 sha256sum >SHA256SUMS)
exit 0
EOS
run "$SANDBOX/swapped"
assert_not_contains "$(cat "$OPT/tenant-check.sh")" "echo swapped" "script changed after the package was checked"
mv "$SANDBOX/chown-works" "$FAKEBIN/chown"

# --- a released version never changes ---
cp -r "$RC10" "$SANDBOX/fake-rc10"
echo "# other content" >>"$SANDBOX/fake-rc10/docker-compose.prod.yml"
(cd "$SANDBOX/fake-rc10" && find . -type f ! -name SHA256SUMS -print0 | xargs -0 sha256sum >SHA256SUMS)
BEFORE="$(tree_sum "$OPT")"
run "$SANDBOX/fake-rc10"
assert_eq "2" "$RC" "exit code for the same version with other content"
assert_eq "$BEFORE" "$(tree_sum "$OPT")" "machine after the refused package"

# --- shared stack ---
run "$V12" --shared-stack
assert_eq "0" "$RC" "--shared-stack: ${OUT}"
[ -x "$OPT/deploy.sh" ] || fail "--shared-stack did not install deploy.sh"

test_finish
