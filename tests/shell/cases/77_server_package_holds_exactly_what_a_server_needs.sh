#!/bin/bash
###############################################################################
# The server package replaces a git clone on machines that belong to customers.
# Pins: nothing a server needs is missing, nothing else is inside, our own
# machine names cannot slip in, and a tag always gives the same archive.
###############################################################################
set -uo pipefail
source "$(dirname "${BASH_SOURCE[0]}")/../lib/harness.sh"
test_start "server package: complete, nothing else inside, no own names, reproducible"
sandbox_init

# --- the manifest keeps up with the repository ---
for f in "$SCRIPTS_DIR"/*.sh; do
    manifest_paths | grep -qx "scripts/server/$(basename "$f")" \
        || fail "scripts/server/$(basename "$f") is not in package.manifest -- it would never reach a server"
done
# Every ./docker path the two server compose files mount must be packaged
# (rendered *.local.conf files come from the packaged templates).
MOUNTS="$(grep -hoE '^\s+- \./docker/[^:$]+' "$REPO_ROOT/docker-compose.prod.yml" "$REPO_ROOT/docker-compose.edge.yml" | sed 's|.*- \./||')"
[ -n "$MOUNTS" ] || fail "no ./docker mounts found -- this check is not checking anything"
for mount in $MOUNTS; do
    case "$mount" in
        *.local.conf) mount="${mount%.local.conf}.conf" ;;
    esac
    manifest_paths | grep -qE "^${mount%/}(/|\$)" || fail "compose mounts ./${mount}, which is not packaged"
done

# --- contents ---
REPO="$SANDBOX/repo"
new_package_repo "$REPO" v9.0.0
PKG="$(build_package "$REPO" v9.0.0 "$SANDBOX/out")" || fail "the package could not be built"
EXPECTED="$( { manifest_paths; echo RELEASE; echo SHA256SUMS; } | LC_ALL=C sort)"
assert_eq "$EXPECTED" "$(cd "$PKG" && find . -type f | sed 's|^\./||' | LC_ALL=C sort)" "files in the package"
assert_eq "v9.0.0" "$(cat "$PKG/RELEASE")" "RELEASE"
(cd "$PKG" && sha256sum --quiet -c SHA256SUMS) || fail "the package does not match its own checksums"
LEAKS="$(grep -rniE 'srv[0-9]+\.hstgr|registrolabs|registroapps|github\.com/patrykgielo' "$PKG")"
assert_eq "" "$LEAKS" "own machine, domain or repository names in the package"

# --- same tag, same archive, whatever the working tree holds by then ---
FIRST="$(sha256sum <"$SANDBOX/out/registro-server-v9.0.0.tar.gz")"
echo "# edited after the release" >>"$REPO/scripts/server/apply.sh"
sleep 1
build_package "$REPO" v9.0.0 "$SANDBOX/again" >/dev/null || fail "the second build failed"
assert_eq "$FIRST" "$(sha256sum <"$SANDBOX/again/registro-server-v9.0.0.tar.gz")" "checksum of the second build"

# --- a listed file missing at the tag ---
git -C "$REPO" checkout -q -- .
git -C "$REPO" rm -q scripts/server/tenant-restore.sh
tag_package_repo "$REPO" v9.0.1
if OUT="$(build_package "$REPO" v9.0.1 "$SANDBOX/missing" 2>&1)"; then
    fail "a package was built although tenant-restore.sh does not exist at the tag"
fi
assert_contains "$OUT" "tenant-restore.sh" "message about the missing file"
[ ! -e "$SANDBOX/missing/registro-server-v9.0.1.tar.gz" ] || fail "an incomplete archive was left behind"

# --- one of our own names in a packaged file ---
git -C "$REPO" checkout -q v9.0.0 -- .
echo "# ssh deploy@srv1234567.hstgr.cloud" >>"$REPO/scripts/server/tenant-check.sh"
tag_package_repo "$REPO" v9.0.2
if OUT="$(build_package "$REPO" v9.0.2 "$SANDBOX/leak" 2>&1)"; then
    fail "a package naming our own server was built"
fi
assert_contains "$OUT" "scripts/server/tenant-check.sh" "message naming the leaking file"

# --- a tag from before the package existed: stack files only ---
git -C "$REPO" checkout -q v9.0.0 -- .
git -C "$REPO" rm -q scripts/server/package.manifest
tag_package_repo "$REPO" v8.0.0
# Today's manifest lists a stack file that did not exist back then.
{ cat "$SCRIPTS_DIR/package.manifest"; echo "stack docker/nginx/production/added-later.conf"; } >"$REPO/scripts/server/package.manifest"
OLD="$(build_package "$REPO" v8.0.0 "$SANDBOX/old")" || fail "an older tag could not be packaged"
EXPECTED="$(printf '%s\n' RELEASE SHA256SUMS docker-compose.prod.yml docker/nginx/production/app.tenant.conf scripts/server/package.manifest | LC_ALL=C sort)"
assert_eq "$EXPECTED" "$(cd "$OLD" && find . -type f | sed 's|^\./||' | LC_ALL=C sort)" "files in a package of an older tag"
assert_contains "$(cat "$SANDBOX/old/build.log")" "/opt/registro/install-release.sh /root/registro-server-v8.0.0" "instructions for a package without scripts"
assert_not_contains "$(cat "$SANDBOX/old/build.log")" "setup-production-server.sh" "instructions for a package without scripts"

test_finish
