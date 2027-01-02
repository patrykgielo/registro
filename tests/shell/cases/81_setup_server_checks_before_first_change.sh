#!/bin/bash
###############################################################################
# setup-production-server.sh used to warn about missing operator scripts and
# still end with "Server ready"; the first tenant then failed on a missing
# apply.sh. It also turned password login off without looking whether anyone
# could log in with a key. Both must stop it before it changes anything.
#
# The real script runs with `apt-get` as the tripwire: it is the first command
# that changes the machine, so "never called" means "nothing was changed".
###############################################################################
set -uo pipefail
source "$(dirname "${BASH_SOURCE[0]}")/../lib/harness.sh"
test_start "setup-production-server.sh: incomplete package or no usable key = nothing changed"
sandbox_init
install_fake_root
for cmd in apt-get systemctl ufw useradd usermod timedatectl sysctl docker; do
    fake_exe "$cmd" <<'EOS'
exit 99
EOS
done
changes() { grep -E '^(apt-get|systemctl|ufw|useradd|usermod|timedatectl|sysctl|docker)' "$CALL_LOG"; }
export REGISTRO_TOOLS_DIR="$SANDBOX/opt" REGISTRO_LEGACY_APP_DIR="$SANDBOX/control"
SETUP=scripts/setup-production-server.sh

new_package_repo "$SANDBOX/repo" v1.0.0
PKG="$(build_package "$SANDBOX/repo" v1.0.0 "$SANDBOX/out")"

# The real script would prepare THIS machine if its checks let it through, so
# only packages that must be refused are ever handed to it.
for path in $(manifest_paths tool); do
    name="$(basename "$path")"
    cp -r "$PKG" "$SANDBOX/without-$name"
    mv "$SANDBOX/without-$name/$path" "$SANDBOX/taken-$name"
    : >"$CALL_LOG"
    OUT="$(bash "$SANDBOX/without-$name/$SETUP" 2>&1)"
    assert_eq "2" "$?" "exit code without ${name}"
    assert_not_contains "$OUT" "Server ready" "output without ${name}"
    assert_eq "" "$(changes)" "changing commands without ${name}"
done

# The script alone, the way the old instructions copied it.
mkdir -p "$SANDBOX/alone"
cp "$PKG/$SETUP" "$SANDBOX/alone/"
: >"$CALL_LOG"
OUT="$(bash "$SANDBOX/alone/setup-production-server.sh" 2>&1)"
assert_eq "2" "$?" "exit code when the script was copied on its own"
assert_eq "" "$(changes)" "changing commands when the script was copied on its own"

# --- key check: the real function, on a directory this test owns ---
eval "$(extract_between_exact "$REPO_ROOT/$SETUP" 'root_key_problem() {' '}')"
ME="$(/usr/bin/id -un)"
H="$SANDBOX/home"
mkdir -m 755 "$H"; mkdir -m 700 "$H/.ssh"
AK="$H/.ssh/authorized_keys"
ssh-keygen -q -t ed25519 -N '' -C me -f "$SANDBOX/key"
KEY="$(cat "$SANDBOX/key.pub")"
put() { printf '%s\n' "$1" >"$AK"; chmod 600 "$AK"; }

[ -n "$(root_key_problem "$AK" "$ME")" ] || fail "a missing authorized_keys was accepted"
put "$KEY"
assert_eq "" "$(root_key_problem "$AK" "$ME")" "a normal key"
for opt in 'from="192.0.2.1"' 'expiry-time="20200101"' cert-authority 'principals="x"' unknown-option; do
    put "$opt $KEY"
    [ -n "$(root_key_problem "$AK" "$ME")" ] || fail "a key limited by ${opt} was accepted as a sure way in"
done
put "host.example.com $KEY"
[ -n "$(root_key_problem "$AK" "$ME")" ] || fail "a known_hosts line was accepted as a key"
put "no-port-forwarding,no-X11-forwarding $KEY"
assert_eq "" "$(root_key_problem "$AK" "$ME")" "a key with options that still allow a session"
put "no-port-forwarding,command=\"echo 'Please login as the user ubuntu'\" $KEY"
[ -n "$(root_key_problem "$AK" "$ME")" ] || fail "a cloud image's refused root key was accepted"
put "# $KEY"
[ -n "$(root_key_problem "$AK" "$ME")" ] || fail "a commented-out key was accepted"
put "ssh-ed25519 AAAAbroken me"
[ -n "$(root_key_problem "$AK" "$ME")" ] || fail "a damaged key was accepted"
put "$KEY"; chmod 777 "$H/.ssh"
[ -n "$(root_key_problem "$AK" "$ME")" ] || fail "a directory anyone can write to was accepted (sshd ignores its keys)"

# The real lines that act on the answer, with the answer given by this test.
ACT="$(extract_between_contains "$REPO_ROOT/$SETUP" 'KEY_PROBLEM="$(root_key_problem' 'log "Root')"
assert_contains "$ACT" "root_key_problem" "the lines that act on the key check"
act() { (set -euo pipefail; die() { exit "${2:-1}"; }; log() { :; }; root_key_problem() { printf '%s' "$1"; }; eval "${ACT//\/root\/.ssh\/authorized_keys/\"$1\"}"; echo went-on); }
assert_eq "" "$(act "no key")" "what follows when root has no usable key"
assert_eq "went-on" "$(act "")" "what follows when root has a usable key"

# The check has to run before the first change, not merely exist.
CHECK_LINE="$(grep -nE 'root_key_problem /root' "$REPO_ROOT/$SETUP" | head -1 | cut -d: -f1)"
FIRST_CHANGE="$(grep -nE '^(apt-get|timedatectl|install|cat >|sysctl|ufw|useradd|systemctl)' "$REPO_ROOT/$SETUP" | head -1 | cut -d: -f1)"
[ -n "$CHECK_LINE" ] && [ -n "$FIRST_CHANGE" ] && [ "$CHECK_LINE" -lt "$FIRST_CHANGE" ] \
    || fail "the key check (line ${CHECK_LINE:-none}) does not come before the first change (line ${FIRST_CHANGE:-none})"

test_finish
