#!/bin/bash
###############################################################################
# Registro production server bootstrap
#
# Prepares a bare Ubuntu 24.04 VPS to run Registro. Machine only -- it installs
# no application, pulls no image, touches no database.
#
# Runs ON the server, as root, from an unpacked server package -- the operator
# scripts it installs are the ones in that package, all from one release. How
# to build the package and copy it here: scripts/release/build-server-package.sh
# prints the commands.
#
#   bash /root/registro-server-<tag>/scripts/setup-production-server.sh [--shared-stack]
#
# --shared-stack: this machine also runs the shared multi-tenant stack, which
# lives in its own git checkout and is released by deploy.sh.
#
# Before the first change it checks that the package is complete and that root
# can log in with a key. Either one missing ends the run with nothing touched.
#
# Idempotent: safe to re-run. Every step checks its own end state first, so a
# half-finished run can simply be repeated.
#
# Exit codes: 0 - ok, 1 - usage/environment error, 2 - verification failed
###############################################################################

set -euo pipefail

readonly DEPLOY_USER="deploy"
readonly PROJECT_DIR="/var/www/registro"
readonly DEPLOY_SCRIPT_DIR="/opt/registro"
readonly SWAP_FILE="/swapfile"
readonly SWAP_SIZE_MB=2048
readonly TIMEZONE="Europe/Warsaw"

readonly GREEN='\033[0;32m'
readonly YELLOW='\033[1;33m'
readonly RED='\033[0;31m'
readonly NC='\033[0m'

log()  { echo -e "${GREEN}[+]${NC} $*"; }
warn() { echo -e "${YELLOW}[!]${NC} $*"; }
die()  { echo -e "${RED}[x]${NC} $*" >&2; exit "${2:-1}"; }

SHARED_STACK=false
for arg in "$@"; do
    case "$arg" in
        --shared-stack) SHARED_STACK=true ;;
        *) die "unknown argument: ${arg} (only --shared-stack is accepted)" ;;
    esac
done
readonly SHARED_STACK

[ "$(id -u)" -eq 0 ] || die "run as root"
[ -r /etc/os-release ] && . /etc/os-release
[ "${ID:-}" = "ubuntu" ] || warn "not Ubuntu (${ID:-unknown}) -- proceeding anyway"

###############################################################################
log "Checks before the first change"
###############################################################################

PACKAGE_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
readonly PACKAGE_DIR
readonly INSTALL_RELEASE="${PACKAGE_DIR}/scripts/server/install-release.sh"
INSTALL_OPTIONS=()
[ "$SHARED_STACK" = false ] || INSTALL_OPTIONS+=(--shared-stack)

[ -f "$INSTALL_RELEASE" ] \
    || die "${INSTALL_RELEASE} not found -- run this script from an unpacked server package, not on its own. Nothing was changed" 2
bash "$INSTALL_RELEASE" --verify-only ${INSTALL_OPTIONS[@]+"${INSTALL_OPTIONS[@]}"} \
    || die "the server package is not usable (see above). Nothing was changed" 2

# This script turns password login off further down. Prints why root could not
# get back in with a key afterwards; prints nothing when it could.
root_key_problem() {
    local file="$1" owner="$2" path line usable=false
    [ -s "$file" ] || { echo "${file} is missing or empty"; return 0; }
    # sshd (StrictModes) silently ignores the file when anyone else can write
    # to it or to a directory above it.
    for path in "$file" "$(dirname "$file")" "$(dirname "$(dirname "$file")")"; do
        if [ "$(stat -c %U "$path")" != "$owner" ] || [ $((0$(stat -c %a "$path") & 022)) -ne 0 ]; then
            echo "${path} must belong to ${owner} and be writable only by ${owner}, or sshd ignores the key"
            return 0
        fi
    done
    while IFS= read -r line || [ -n "$line" ]; do
        [[ "$line" =~ ^[[:space:]]*(#|$) ]] && continue
        # Only a bare key, or one whose options take nothing away from a login.
        # Anything else may let nobody in: a forced command (cloud images ship
        # root's key with one that prints "please log in as ubuntu"), an
        # address the operator is not at, an expiry date, an unknown option.
        shopt -s nocasematch
        [[ "$line" =~ ^[[:space:]]*(((no-)?(port-forwarding|agent-forwarding|x11-forwarding|user-rc)|pty)(,((no-)?(port-forwarding|agent-forwarding|x11-forwarding|user-rc)|pty))*[[:space:]]+)?(ssh-|ecdsa-|sk-) ]] \
            || { shopt -u nocasematch; continue; }
        shopt -u nocasematch
        if ssh-keygen -l -f /dev/stdin <<<"$line" >/dev/null 2>&1; then usable=true; fi
    done <"$file"
    [ "$usable" = true ] || echo "${file} has no key without restrictions (a forced command, from=, an expiry date and similar do not count)"
}

KEY_PROBLEM="$(root_key_problem /root/.ssh/authorized_keys root)"
[ -z "$KEY_PROBLEM" ] \
    || die "${KEY_PROBLEM}. Password login is about to be disabled and nobody could log in. Add your public key, log in with it once, then run this again. Nothing was changed" 2
log "Root has an unrestricted key"

###############################################################################
log "System packages"
###############################################################################

export DEBIAN_FRONTEND=noninteractive
apt-get update -qq
apt-get upgrade -y -qq
apt-get install -y -qq \
    ca-certificates curl wget gnupg lsb-release unzip \
    ufw htop vim certbot unattended-upgrades jq \
    dnsutils restic
# Only the shared stack is released from a git checkout.
[ "$SHARED_STACK" = false ] || apt-get install -y -qq git

# dnsutils: `dig`, apply.sh's own precondition before attaching a tenant to
# the edge -- see app/docs/deployment/tenant-apply.md.
# restic: apply.sh's durable per-tenant backup step. Debian/Ubuntu ships a
# real (if sometimes slightly older) restic in the default archive -- no PPA
# or manual binary needed, confirmed against Ubuntu 24.04's own package list.

timedatectl set-timezone "$TIMEZONE"
log "Timezone: $(timedatectl show -p Timezone --value)"

# Security updates only, applied automatically. Reboots stay manual.
cat >/etc/apt/apt.conf.d/20auto-upgrades <<'EOF'
APT::Periodic::Update-Package-Lists "1";
APT::Periodic::Unattended-Upgrade "1";
EOF

###############################################################################
log "Swap (${SWAP_SIZE_MB} MB)"
###############################################################################

# A small VPS running MySQL + Redis + PHP-FPM + Horizon has no headroom.
# Migrations and queue bursts are where the OOM killer usually shows up.
# `swapon --show | grep -q .` would be the obvious form and is the exact
# pipefail trap this script warns about further down: grep -q exits on the first
# line, the writer takes SIGPIPE, and the pipeline reports failure even though
# the match succeeded. It happens to survive today only because the output is
# small enough that swapon usually finishes writing first.
if [ -n "$(swapon --show --noheadings)" ]; then
    log "Swap already active: $(swapon --show=NAME,SIZE --noheadings | tr '\n' ' ')"
else
    fallocate -l "${SWAP_SIZE_MB}M" "$SWAP_FILE" || dd if=/dev/zero of="$SWAP_FILE" bs=1M count="$SWAP_SIZE_MB"
    chmod 600 "$SWAP_FILE"
    mkswap "$SWAP_FILE" >/dev/null
    swapon "$SWAP_FILE"
    grep -q "^${SWAP_FILE}" /etc/fstab || echo "${SWAP_FILE} none swap sw 0 0" >>/etc/fstab
    log "Swap enabled"
fi

sysctl -q -w vm.swappiness=10
grep -q '^vm.swappiness' /etc/sysctl.conf || echo 'vm.swappiness=10' >>/etc/sysctl.conf

###############################################################################
log "Docker"
###############################################################################

if ! command -v docker >/dev/null 2>&1; then
    curl -fsSL https://get.docker.com -o /tmp/get-docker.sh
    sh /tmp/get-docker.sh
    rm -f /tmp/get-docker.sh
fi
apt-get install -y -qq docker-compose-plugin
systemctl enable --now docker

# Without log rotation the JSON log files grow until the disk is full -- weeks,
# not months. Merge rather than overwrite: cloud images ship their own
# daemon.json (this VPS came with default-address-pools), so writing the file
# wholesale would discard the provider's settings, while skipping it entirely
# when the file exists would silently leave rotation unconfigured.
mkdir -p /etc/docker
DESIRED_DAEMON='{"log-driver":"json-file","log-opts":{"max-size":"10m","max-file":"3"},"live-restore":true}'

if [ -s /etc/docker/daemon.json ]; then
    current="$(cat /etc/docker/daemon.json)"
else
    current='{}'
fi

merged="$(jq -S --argjson want "$DESIRED_DAEMON" '. * $want' <<<"$current")" \
    || die "/etc/docker/daemon.json is not valid JSON -- fix it by hand" 2

if [ "$(jq -S . <<<"$current")" = "$merged" ]; then
    log "Docker daemon.json already correct"
else
    cp /etc/docker/daemon.json "/etc/docker/daemon.json.bak-$(date +%s)" 2>/dev/null || true
    printf '%s\n' "$merged" >/etc/docker/daemon.json
    systemctl restart docker
    log "Docker daemon.json updated (log rotation + live-restore), previous file backed up"
fi

docker --version
docker compose version

###############################################################################
log "User: ${DEPLOY_USER}"
###############################################################################

if ! id -u "$DEPLOY_USER" >/dev/null 2>&1; then
    adduser --disabled-password --gecos "" "$DEPLOY_USER"
fi
usermod -aG docker "$DEPLOY_USER"

# Deliberately NOT in sudo. Membership in `docker` is already root-equivalent
# (docker run -v /:/host), so adding sudo buys nothing and widens what a
# compromised CI key reaches. Administration happens as root over a separate key.
# Same pipefail reason as the swap check above: match on a captured string, not
# through a pipe into grep -q.
if [[ " $(id -nG "$DEPLOY_USER") " == *" sudo "* ]]; then
    warn "${DEPLOY_USER} is in the sudo group -- remove it: deluser ${DEPLOY_USER} sudo"
fi

# apply.sh (task 6, stack-per-tenant epic) detaches from its SSH session via
# `systemd-run --user`. Without lingering, ${DEPLOY_USER}'s systemd --user
# instance -- and everything running under it -- is torn down the moment the
# last session for that user closes, which is exactly the SSH session apply.sh
# is trying to detach FROM. `loginctl enable-linger` keeps that instance alive
# independent of any login session. Idempotent: re-enabling an already-lingering
# user is a no-op.
loginctl enable-linger "$DEPLOY_USER"
log "Enabled lingering for ${DEPLOY_USER} (keeps systemd --user alive after SSH logout)"

install -d -m 700 -o "$DEPLOY_USER" -g "$DEPLOY_USER" "/home/${DEPLOY_USER}/.ssh"
if [ ! -s "/home/${DEPLOY_USER}/.ssh/authorized_keys" ]; then
    if [ -s /root/.ssh/authorized_keys ]; then
        cp /root/.ssh/authorized_keys "/home/${DEPLOY_USER}/.ssh/authorized_keys"
        chown "${DEPLOY_USER}:${DEPLOY_USER}" "/home/${DEPLOY_USER}/.ssh/authorized_keys"
        chmod 600 "/home/${DEPLOY_USER}/.ssh/authorized_keys"
        warn "Seeded ${DEPLOY_USER}'s authorized_keys from root's -- replace with the CI key"
        warn "and prepend the forced command before wiring up GitHub Actions (see below)."
    else
        warn "No authorized_keys for ${DEPLOY_USER} -- add the CI key before deploying"
    fi
fi

###############################################################################
log "Directories"
###############################################################################

install -d -m 755 -o "$DEPLOY_USER" -g "$DEPLOY_USER" "$PROJECT_DIR"
install -d -m 755 -o root -g root "$DEPLOY_SCRIPT_DIR"

install -m 664 -o "$DEPLOY_USER" -g "$DEPLOY_USER" /dev/null /var/log/registro-deploy.log 2>/dev/null || true
install -d -m 755 -o "$DEPLOY_USER" -g "$DEPLOY_USER" /var/backups/registro

###############################################################################
log "Tenant stacks (task 6, stack-per-tenant epic)"
###############################################################################

# /opt is root:root 755 by default -- NOT world-writable -- so apply.sh's own
# `mkdir -p /opt/stacks` fails with permission denied the first time it runs
# as ${DEPLOY_USER} unless this directory already exists and is owned by that
# user. Found by actually running apply.sh detached (systemd-run --user) with
# this directory absent: the unit exited 1 within a second, and journalctl
# showed only "Main process exited, code=exited, status=1/FAILURE" -- no
# reason, because the script died before it could create anywhere to write
# its own log or status file. Pre-creating it here is what makes that failure
# mode structurally unreachable rather than something an operator discovers
# once, expensively, on the first real tenant.
install -d -m 755 -o "$DEPLOY_USER" -g "$DEPLOY_USER" /opt/stacks
install -d -m 700 -o "$DEPLOY_USER" -g "$DEPLOY_USER" /opt/registro/tenant-backups

# All operator scripts, the edge files and this release's tenant files, from one
# package. Root-owned: the scripts run from root's cron, and deploy.sh is a
# forced command that the account it constrains must not be able to edit.
bash "$INSTALL_RELEASE" ${INSTALL_OPTIONS[@]+"${INSTALL_OPTIONS[@]}"} \
    || die "installing the server package failed (see above) -- fix that and run this script again" 2

install -m 644 -o root -g root /dev/null /var/log/registro-tenant-check.log 2>/dev/null || true

# stdout redirected to /dev/null -- tenant-check.sh writes findings to its own
# log file when (and only when) there is something to report, same pattern as
# sync-certificate.sh below. Relying on cron's mail-on-output instead would
# depend on this host's local MTA actually working, which this project has
# repeatedly found is not a safe assumption.
cat >/etc/cron.d/registro-tenant-check <<'CRON'
# Audit every tenant stack under /opt/stacks (see /opt/registro/tenant-check.sh)
*/30 * * * * root /opt/registro/tenant-check.sh >/dev/null 2>&1
CRON
chmod 644 /etc/cron.d/registro-tenant-check
log "Installed /etc/cron.d/registro-tenant-check (every 30 min, silent when clean)"

# Certificate reconciliation.
#
# One certificate carries every tenant hostname as a SAN, re-issued over HTTP-01
# whenever the tenant list changes (why not a wildcard: sync-certificate.sh's
# own header). Root-owned because certbot writes /etc/letsencrypt and nginx has
# to be reloaded.
install -m 644 -o root -g root /dev/null /var/log/registro-certificate.log 2>/dev/null || true

# Every 15 minutes: the script exits immediately when the name set is unchanged,
# so this costs nothing until a tenant is added or removed. It bounds the window
# in which a brand-new tenant's subdomain still shows a browser warning.
cat >/etc/cron.d/registro-certificate <<'CRON'
# Reconcile the TLS certificate with the live tenant list (see /opt/registro/sync-certificate.sh)
*/15 * * * * root /opt/registro/sync-certificate.sh >/dev/null 2>&1
CRON
chmod 644 /etc/cron.d/registro-certificate
log "Installed /etc/cron.d/registro-certificate (every 15 min, no-op when unchanged)"

# Certificate EXPIRY probe -- independent of the reconciler above. That
# script only re-issues on a NAME CHANGE (its own "Certificate already
# covers N name(s) -- nothing to do" branch) -- actual time-based renewal is
# certbot's own separate systemd timer. Nothing until now noticed if THAT
# timer stopped firing; the outage would be the first signal. Root, same as
# sync-certificate.sh above, purely so it can read the legacy checkout's
# .env regardless of who owns it -- the probe itself only opens a TLS
# connection to 127.0.0.1:443, it never touches /etc/letsencrypt or reloads
# nginx. Daily, not every 15 minutes: this is a synchronous few-second probe
# against a value (days until expiry) that does not change meaningfully
# faster than once a day, unlike the reconciler's own name-list, which can
# change the moment a tenant is provisioned.
install -m 644 -o root -g root /dev/null /var/log/registro-certificate-expiry.log 2>/dev/null || true

# Same silent-when-clean convention as tenant-check.sh/sync-certificate.sh
# above -- stdout to /dev/null, the script's own log file is the durable
# record and it only grows on a finding. Optional webhook alerting
# (REGISTRO_CERT_ALERT_URL, no vendor implied) is this operator's decision,
# not installed here -- add it to this line, or to /etc/environment, if
# wanted; unset means log-only, same as every other check on this machine
# today.
cat >/etc/cron.d/registro-certificate-expiry <<'CRON'
# Fail loudly if the certificate served on :443 is close to expiry (see /opt/registro/check-certificate-expiry.sh)
0 6 * * * root /opt/registro/check-certificate-expiry.sh >/dev/null 2>&1
CRON
chmod 644 /etc/cron.d/registro-certificate-expiry
log "Installed /etc/cron.d/registro-certificate-expiry (daily, silent when healthy)"

###############################################################################
log "SSH hardening"
###############################################################################

# The filename must sort FIRST, not last. sshd keeps the FIRST value it sees for
# a keyword -- the opposite of nearly every other drop-in config system -- and
# Ubuntu's cloud images ship /etc/ssh/sshd_config.d/50-cloud-init.conf containing
# `PasswordAuthentication yes`. A file named 99-registro.conf is read after it
# and is therefore completely inert: the box goes on accepting password logins
# while the config file says otherwise. Observed on this exact server.
rm -f /etc/ssh/sshd_config.d/99-registro.conf
cat >/etc/ssh/sshd_config.d/00-registro.conf <<'EOF'
PasswordAuthentication no
PermitRootLogin prohibit-password
KbdInteractiveAuthentication no
X11Forwarding no
MaxAuthTries 3
EOF

sshd -t || die "sshd config invalid -- NOT restarting sshd, fix /etc/ssh/sshd_config.d/00-registro.conf" 2
systemctl reload ssh

# Assert the value actually took effect rather than trusting that writing the
# file was enough -- that assumption is what this whole block exists to correct.
#
# Every directive written above is verified, not just the first one. Checking
# only PasswordAuthentication would leave the same first-wins trap open for the
# other four -- and KbdInteractiveAuthentication in particular is the standard
# way password logins survive `PasswordAuthentication no`, because PAM answers
# the keyboard-interactive prompt instead.
#
# `sshd -T` is captured ONCE into a variable, and every lookup reads that string.
#
# The obvious form, `sshd -T | awk '$1 == k {print $2; exit}'`, is the exact
# SIGPIPE-under-pipefail trap this script warns about for `grep -q` -- awk's
# `exit` closes the pipe before sshd has finished writing, sshd dies of SIGPIPE,
# and `set -o pipefail` propagates 141 out of the assignment. Under `set -e` the
# script then dies SILENTLY, mid-run, with no message at all.
#
# That is not hypothetical: it is what killed the first real bootstrap of this
# server on 2026-08-02, at exactly this point. Measured on that host, 9 of 10
# runs returned 141. It survived earlier runs only because there was a single
# lookup instead of five, so the race was rolled once rather than five times.
SSHD_EFFECTIVE="$(sshd -T 2>/dev/null || true)"
[ -n "$SSHD_EFFECTIVE" ] || die "sshd -T produced no output -- cannot verify SSH hardening" 2

# No early `exit`: awk consumes the whole string, so nothing can take SIGPIPE.
sshd_value() {
    printf '%s\n' "$SSHD_EFFECTIVE" \
        | awk -v k="$1" '$1 == k && !seen { v = $2; seen = 1 } END { print v }'
}

# Variadic: several directives have more than one accepted spelling.
assert_sshd() {
    local keyword="$1" actual expected
    shift
    actual="$(sshd_value "$keyword")"
    for expected in "$@"; do
        [ "$actual" = "$expected" ] && return 0
    done
    die "sshd ${keyword} is '${actual:-unset}', expected one of: $* -- another sshd_config.d file sorts before 00-registro.conf" 2
}

# The assertions themselves run AFTER the firewall block, not here. They are
# hard failures by design, and aborting at this point would leave the box with
# no ufw at all -- trading a possible SSH misconfiguration for a guaranteed
# absence of a firewall, which is the worse of the two.

###############################################################################
log "Firewall"
###############################################################################

# This host publishes an AAAA record and serves over IPv6, so the firewall must
# cover it. Ubuntu ships IPV6=yes, but an inherited /etc/default/ufw may not --
# and with it off, ufw silently protects only half the attack surface.
if grep -q '^IPV6=no' /etc/default/ufw 2>/dev/null; then
    sed -i 's/^IPV6=no/IPV6=yes/' /etc/default/ufw
    warn "Enabled IPV6=yes in /etc/default/ufw"
fi

ufw --force reset >/dev/null
ufw default deny incoming >/dev/null
ufw default allow outgoing >/dev/null
ufw allow 22/tcp >/dev/null
ufw allow 80/tcp >/dev/null
ufw allow 443/tcp >/dev/null
ufw --force enable >/dev/null

# Plain ufw does not cover ports Docker publishes: Docker inserts its own rules
# into the DOCKER-USER chain, ahead of ufw's. Without ufw-docker, a published
# 3306 is reachable from the internet with ufw reporting "deny incoming".
if [ ! -x /usr/local/bin/ufw-docker ]; then
    wget -q -O /usr/local/bin/ufw-docker \
        https://github.com/chaifeng/ufw-docker/raw/master/ufw-docker
    chmod +x /usr/local/bin/ufw-docker
fi
/usr/local/bin/ufw-docker install >/dev/null

# `ufw-docker install` is DEFAULT-DENY for everything Docker publishes. Without
# the two rules below the site is unreachable from the internet the moment nginx
# comes up -- fails closed, but it looks like a broken application, not a
# firewall. The `ufw allow 80/443` rules above do NOT cover this: they apply to
# the INPUT chain, while container traffic is routed through DOCKER-USER.
#
# Deliberately the port-based `ufw route` form rather than
# `ufw-docker allow registro-nginx 80`. The latter resolves and pins the
# container's current IP, which changes every time `up -d` recreates it, and
# repairing that needs `ufw-docker reload` as root -- something the deploy user
# cannot run. Port-based rules survive container recreation untouched.
ufw route allow proto tcp from any to any port 80 >/dev/null
ufw route allow proto tcp from any to any port 443 >/dev/null

# MySQL and Redis are deliberately absent: they are reachable only on the
# compose network. If a published 3306 ever appears, this default-deny is what
# keeps it off the internet.

systemctl restart ufw
ufw status verbose

###############################################################################
log "SSH hardening -- assertions"
###############################################################################

# Deferred from the SSH block above so that a failure here leaves a firewalled
# machine rather than an open one. See the note there.
assert_sshd passwordauthentication no
# `prohibit-password` is what the config file says; `sshd -T` normalises it to
# the older synonym `without-password` on OpenSSH as shipped with Ubuntu 24.04.
# Both mean key-only root login. Asserting only the modern spelling failed on the
# real server even though the setting was correct.
assert_sshd permitrootlogin prohibit-password without-password
assert_sshd kbdinteractiveauthentication no
assert_sshd x11forwarding no
assert_sshd maxauthtries 3
log "SSH: password + keyboard-interactive auth disabled, root login key-only"

###############################################################################
log "Verification"
###############################################################################

fail=0
# NOTE: never use `grep -q` inside these expressions. This script runs under
# `set -o pipefail`, and grep -q closes the pipe on first match, so the upstream
# command dies of SIGPIPE and the pipeline reports failure on a PASSING check.
# Plain grep reads the whole stream; the redirect below discards its output.
check() {
    if eval "$2" >/dev/null 2>&1; then
        echo -e "  ${GREEN}ok${NC}   $1"
    else
        echo -e "  ${RED}FAIL${NC} $1"
        fail=1
    fi
}

check "docker runs"                       "docker run --rm hello-world"
check "${DEPLOY_USER} can use docker"     "su - ${DEPLOY_USER} -c 'docker ps'"
check "${PROJECT_DIR} owned by ${DEPLOY_USER}" "[ \"\$(stat -c %U ${PROJECT_DIR})\" = ${DEPLOY_USER} ]"
INSTALLED_SCRIPTS="$(awk '$1 == "tool" { n = split($2, p, "/"); print p[n] }' "${PACKAGE_DIR}/scripts/server/package.manifest")"
[ "$SHARED_STACK" = false ] || INSTALLED_SCRIPTS+=" deploy.sh"
for script in $INSTALLED_SCRIPTS; do
    check "${script} installed root:root"     "[ \"\$(stat -c '%U:%a' ${DEPLOY_SCRIPT_DIR}/${script})\" = 'root:755' ]"
    check "${script} not writable by ${DEPLOY_USER}" "! su - ${DEPLOY_USER} -c 'test -w ${DEPLOY_SCRIPT_DIR}/${script}'"
done
check "scripts' version can be read"      "grep '^v[0-9]' ${DEPLOY_SCRIPT_DIR}/TOOLS_VERSION"
check "swap active"                       "swapon --show --noheadings | grep ."
check "ufw active"                        "ufw status | grep 'Status: active'"
check "ufw covers IPv6"                   "grep '^IPV6=yes' /etc/default/ufw"
# Without these two the DOCKER-USER default-deny installed above silently drops
# all traffic to the published container ports.
check "ufw routes port 80 to containers"  "ufw status | grep '^80/tcp .*ALLOW FWD'"
check "ufw routes port 443 to containers" "ufw status | grep '^443/tcp .*ALLOW FWD'"
# Via sshd_value, not a fresh `sshd -T | awk ... exit` pipeline: see the note on
# SSHD_EFFECTIVE above. These are the checks whose own comment block warns about
# exactly this, so getting it wrong here twice would be its own indictment.
check "password auth disabled"             "[ \"\$(sshd_value passwordauthentication)\" = no ]"
check "keyboard-interactive auth disabled" "[ \"\$(sshd_value kbdinteractiveauthentication)\" = no ]"
check "root login key-only"                "case \"\$(sshd_value permitrootlogin)\" in prohibit-password|without-password) true ;; *) false ;; esac"
# Certbot's HTTP-01 challenge resolves AAAA first and never falls back to IPv4.
# If this host has a global IPv6 address, the stack must be reachable over it or
# certificate issuance fails against a site that otherwise works fine.
check "global IPv6 address present"       "ip -6 addr show scope global | grep inet6"
check "IPv6 default route present"        "ip -6 route show default | grep default"

echo ""
if [ "$fail" -ne 0 ]; then
    die "verification failed -- fix the items above before deploying" 2
fi

cat <<EOF

$(log "Server ready. Scripts: $(cat "${DEPLOY_SCRIPT_DIR}/TOOLS_VERSION") (${DEPLOY_SCRIPT_DIR}/TOOLS_VERSION). Remaining manual steps:")

  1. Replace ${DEPLOY_USER}'s authorized_keys with its own key.

  2. As ${DEPLOY_USER}, log in to the image registry once so releases need no token:
       su - ${DEPLOY_USER} -c 'docker login ghcr.io -u <user> --password-stdin'

EOF

if [ "$SHARED_STACK" = true ]; then
    cat <<EOF
  3. Give the CI key the forced command (one line, no wrapping):

       command="${DEPLOY_SCRIPT_DIR}/deploy.sh",no-pty,no-agent-forwarding,no-port-forwarding,no-X11-forwarding,restrict ssh-ed25519 AAAA... ci

  4. git clone the repository into ${PROJECT_DIR} as ${DEPLOY_USER}, create .env
     from .env.production.example, run ./scripts/validate-env.sh production, then
     scripts/deploy-init.sh to bring docker-compose.prod.yml up.

EOF
else
    cat <<EOF
  3. As ${DEPLOY_USER}, create ${PROJECT_DIR}/.env with ONLY these keys. The
     shared stack is never started here, so nothing else is read from it, and
     neither validate-env.sh nor deploy-init.sh belongs on this machine:

       APP_DOMAIN=<this machine's domain, e.g. example.com>
       CERT_DIR=<the same domain -- the name certbot files the certificate under>
       NGINX_RELOAD_CONTAINER=registro-edge-nginx

     The last line matters from the FIRST certificate on: the edge is the only
     nginx on ports 80/443 here. Without it sync-certificate.sh reloads
     "registro-nginx", which does not exist on this machine, and stops with an
     error right after a successful certificate request.

  4. As ${DEPLOY_USER}, start the edge and install the first tenant:
     ${DEPLOY_SCRIPT_DIR}/apply.sh <slug> $(cat "${PACKAGE_DIR}/RELEASE") <hosts> --foreground

EOF
fi

cat <<EOF
  5. Verify nothing but 22/80/443 is reachable once the stack is up:
       ss -tlnp && docker ps --format '{{.Names}} {{.Ports}}'

EOF
