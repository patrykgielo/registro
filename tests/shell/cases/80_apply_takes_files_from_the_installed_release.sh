#!/bin/bash
###############################################################################
# apply.sh used to `git clone` the whole repository onto the server. It must
# take the release's files from /opt/registro/releases/<tag>, call git for
# nothing, refuse a release that is missing or damaged before touching the
# tenant, and go back to an older release the same way it goes forward.
#
# Runs the real script; the run ends at `docker network create`, right after
# the files, the rendered vhost and .env.secrets are in place.
###############################################################################
set -uo pipefail
source "$(dirname "${BASH_SOURCE[0]}")/../lib/harness.sh"
test_start "apply.sh: release files come from the installed package, never from git"
sandbox_init
install_fake_root

OPT="$SANDBOX/opt" STACKS="$SANDBOX/stacks"
REPO="$SANDBOX/repo"
new_package_repo "$REPO" v1.0.0
echo "# v1.1.0" >>"$REPO/docker-compose.prod.yml"
tag_package_repo "$REPO" v1.1.0
export REGISTRO_TOOLS_DIR="$OPT" REGISTRO_LEGACY_APP_DIR="$SANDBOX/control"
export REGISTRO_RELEASES_ROOT="$OPT/releases" REGISTRO_STACKS_ROOT="$STACKS"
for v in v1.0.0 v1.1.0; do
    bash "$(build_package "$REPO" "$v" "$SANDBOX/out")/scripts/server/install-release.sh" >/dev/null 2>&1 \
        || fail "installing ${v} failed"
done
# A tenant installed before the package: a clone with its secrets in it.
mkdir -p "$STACKS"
git clone -q "$REPO" "$STACKS/old-clone"
git -C "$STACKS/old-clone" checkout -q v1.0.0

fake_exe dig <<'EOS'
echo 192.0.2.10
EOS
fake_exe docker <<'EOS'
case "$1 $2" in "network create"|"network inspect") exit 1 ;; esac
exit 0
EOS
: >"$CALL_LOG"
apply() { OUT="$(bash "$OPT/apply.sh" "$1" "$2" "$1.example.com" --foreground 2>&1)"; RC=$?; }
STOPPED_AT="docker network create failed"

# --- a release nobody installed ---
apply acme v9.9.9
assert_eq "2" "$RC" "exit code for a release that is not on the server"
assert_contains "$OUT" "v9.9.9" "message for a missing release"
[ ! -e "$STACKS/acme/docker-compose.prod.yml" ] || fail "a missing release still wrote files for the tenant"

# --- first installation ---
apply acme v1.0.0
assert_contains "$OUT" "$STOPPED_AT" "the run got past the release files"
S="$STACKS/acme"
cmp -s "$OPT/releases/v1.0.0/docker-compose.prod.yml" "$S/docker-compose.prod.yml" || fail "compose file is not v1.0.0's"
assert_contains "$(cat "$S/docker/nginx/production/app.tenant.local.conf" 2>/dev/null)" "acme" "rendered vhost"
[ -f "$S/.env.secrets" ] || fail ".env.secrets was not created"
SECRETS="$(sha256sum <"$S/.env.secrets")"

# --- forward and back ---
apply acme v1.1.0
assert_contains "$(tail -1 "$S/docker-compose.prod.yml")" "v1.1.0" "compose file after the update"
apply acme v1.0.0
cmp -s "$OPT/releases/v1.0.0/docker-compose.prod.yml" "$S/docker-compose.prod.yml" || fail "going back did not restore v1.0.0's compose file"
assert_eq "$SECRETS" "$(sha256sum <"$S/.env.secrets")" ".env.secrets after update and return"

# --- a tenant that is still a clone ---
cp -p "$S/.env.secrets" "$STACKS/old-clone/.env.secrets"
apply old-clone v1.0.0
assert_contains "$OUT" "$STOPPED_AT" "a clone gets past the release files"
[ ! -e "$STACKS/old-clone/.git" ] || fail "the clone's .git is still there"
assert_eq "$SECRETS" "$(sha256sum <"$STACKS/old-clone/.env.secrets")" ".env.secrets of a converted clone"

# --- a release damaged on disk ---
echo "# edited on the server" >>"$OPT/releases/v1.1.0/docker-compose.prod.yml"
BEFORE="$(sha256sum "$S/docker-compose.prod.yml" "$S/.env.secrets")"
apply acme v1.1.0
assert_eq "2" "$RC" "exit code for a damaged release"
assert_eq "$BEFORE" "$(sha256sum "$S/docker-compose.prod.yml" "$S/.env.secrets")" "tenant files after refusing a damaged release"

# --- no git on the machine: a first installation must not need it ---
fake_exe git <<'EOS'
echo "git was called" >&2
exit 127
EOS
: >"$CALL_LOG"
apply fresh v1.0.0
assert_contains "$OUT" "$STOPPED_AT" "a first installation without git"
assert_eq "" "$(grep '^git' "$CALL_LOG")" "git calls during a first installation"

test_finish
