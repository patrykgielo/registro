#!/bin/bash
###############################################################################
# Registro server package -- install on this machine
#
# Takes an unpacked registro-server-<tag> directory (built by
# scripts/release/build-server-package.sh) and installs it:
#
#   /opt/registro/*.sh                operator scripts
#   /opt/registro/TOOLS_VERSION       which release those scripts come from
#   /var/www/registro                 edge files (the control directory)
#   /opt/registro/releases/<tag>/     files apply.sh copies into each tenant
#
# The release directory is written LAST. apply.sh refuses a tag that has none,
# so a tenant can only be moved to a release whose scripts are already here.
#
# Usage (as root):
#   bash registro-server-<tag>/scripts/server/install-release.sh [options]
#   /opt/registro/install-release.sh [options] <unpacked-package-directory>
#
# The second form is for packages of tags from before the package existed:
# they carry no scripts of their own.
#
# Options:
#   --verify-only    check the package and this machine, change nothing
#   --shared-stack   this machine also runs the shared stack: install deploy.sh,
#                    leave /var/www/registro alone (deploy.sh manages it)
#   --replace-clone  /var/www/registro is a git clone used only for the edge:
#                    replace it with the package files, keeping .env and every
#                    file git does not track
#
# Going back: a package older than the installed scripts adds its release
# directory and leaves the newer scripts and edge files in place.
#
# Exit codes: 0 - ok, 1 - usage error, 2 - package or machine not fit,
#             3 - installation failed part-way (run it again)
###############################################################################

set -euo pipefail
umask 022

# Overridable for tests/shell only, same as in apply.sh.
readonly TOOLS_DIR="${REGISTRO_TOOLS_DIR:-/opt/registro}"
readonly RELEASES_ROOT="${REGISTRO_RELEASES_ROOT:-${TOOLS_DIR}/releases}"
readonly CONTROL_DIR="${REGISTRO_LEGACY_APP_DIR:-/var/www/registro}"
readonly DEPLOY_USER="deploy"
readonly MANIFEST="scripts/server/package.manifest"

log() { echo "[release] $*"; }
die() { echo "[release] ERROR: $1" >&2; exit "${2:-2}"; }

VERIFY_ONLY=false
SHARED_STACK=false
REPLACE_CLONE=false
PACKAGE=""
while [ $# -gt 0 ]; do
    case "$1" in
        --verify-only) VERIFY_ONLY=true ;;
        --shared-stack) SHARED_STACK=true ;;
        --replace-clone) REPLACE_CLONE=true ;;
        -*) die "unknown option: $1" 1 ;;
        *) [ -z "$PACKAGE" ] || die "only one package directory at a time" 1; PACKAGE="$1" ;;
    esac
    shift
done
[ "$SHARED_STACK" = false ] || [ "$REPLACE_CLONE" = false ] \
    || die "--shared-stack and --replace-clone exclude each other: the shared stack needs its clone" 1
[ "$(id -u)" -eq 0 ] || die "run as root" 1

PACKAGE="${PACKAGE:-$(dirname "${BASH_SOURCE[0]}")/../..}"
[ -d "$PACKAGE" ] || die "${PACKAGE} is not a directory" 1
SOURCE="$(cd "$PACKAGE" && pwd -P)"
readonly VERIFY_ONLY SHARED_STACK REPLACE_CLONE SOURCE

###############################################################################
# Checks -- nothing is changed before all of them pass
###############################################################################

for f in RELEASE SHA256SUMS "$MANIFEST"; do
    [ -f "${SOURCE}/${f}" ] \
        || die "${SOURCE} is not a server package: ${f} is missing. Build one with scripts/release/build-server-package.sh"
done

# Everything below reads a copy only root can write to: what was checked is
# then what gets installed, wherever the package was unpacked.
WORK="$(mktemp -d)"
STARTED=false
on_exit() {
    local rc=$?
    rm -rf "${WORK:?}"
    # A command that failed on its own after the first change is still a
    # half-finished installation, not a usage error.
    if [ "$STARTED" = true ] && [ "$rc" -eq 1 ]; then
        echo "[release] ERROR: the installation did not finish -- run it again" >&2
        rc=3
    fi
    exit "$rc"
}
trap on_exit EXIT
readonly WORK PACKAGE="${WORK}/package"
cp -R -P "$SOURCE" "$PACKAGE" || die "the package cannot be copied to ${WORK} (disk full?)"
[ -z "$(find "$PACKAGE" ! -type f ! -type d -print -quit)" ] || die "the package contains something else than files"

TAG="$(cat "${PACKAGE}/RELEASE")"
readonly TAG
[[ "$TAG" =~ ^v[0-9]+\.[0-9]+\.[0-9]+(-[A-Za-z0-9.]+)?$ ]] || die "RELEASE holds '${TAG}', not a version"

intact() { (cd "$1" && sha256sum --quiet --strict -c SHA256SUMS) >/dev/null 2>&1; }

# Two separate questions. The checksums say nothing was damaged or lost on the
# way; the manifest says nothing was left out when the package was built. Who
# built it is a third question, answered by the checksum of the archive that
# build-server-package.sh printed, compared before unpacking.
if ! intact "$PACKAGE"; then
    (cd "$PACKAGE" && sha256sum --quiet --strict -c SHA256SUMS) 2>&1 | sed 's/^/  /' >&2 || true
    die "the package is damaged or incomplete (see above) -- copy it again"
fi

paths_of() { awk -v c="$1" '$1 == c { print $2 }' "${PACKAGE}/${MANIFEST}"; }
mapfile -t ALL_PATHS < <(awk '$1 != "" && $1 !~ /^#/ { print $2 }' "${PACKAGE}/${MANIFEST}")
mapfile -t TOOLS < <(paths_of tool)
mapfile -t SHARED_TOOLS < <(paths_of shared)
mapfile -t CONTROL_FILES < <(paths_of control)
for path in "${ALL_PATHS[@]}"; do
    [ -f "${PACKAGE}/${path}" ] || die "the package lists ${path} but does not contain it"
    awk -v p="./${path}" '$2 == p { f = 1 } END { exit !f }' "${PACKAGE}/SHA256SUMS" \
        || die "${path} has no checksum in the package"
done

INSTALLED=""
[ ! -f "${TOOLS_DIR}/TOOLS_VERSION" ] || INSTALLED="$(cat "${TOOLS_DIR}/TOOLS_VERSION")"

# `~` sorts before the end of the string, so v1.0.0-rc2 < v1.0.0-rc10 < v1.0.0.
older_than() {
    [ "$1" != "$2" ] \
        && [ "$(printf '%s\n%s\n' "${1/-/\~}" "${2/-/\~}" | LC_ALL=C sort -V | sed -n 1p)" = "${1/-/\~}" ]
}

# Names the release whose scripts are being put in place; removed at the end.
# While it exists, TOOLS_VERSION says less than what is really installed.
readonly UNFINISHED_MARK="${TOOLS_DIR}/.installing"
if [ -f "$UNFINISHED_MARK" ]; then
    UNFINISHED="$(cat "$UNFINISHED_MARK")"
    if older_than "$TAG" "$UNFINISHED"; then
        die "the installation of ${UNFINISHED} did not finish -- install that package again before an older one"
    fi
fi

INSTALL_TOOLS=true
if [ "${#TOOLS[@]}" -eq 0 ]; then
    [ -n "$INSTALLED" ] \
        || die "${TAG} is a package without operator scripts -- install a newer release on this machine first"
    INSTALL_TOOLS=false
elif [ -n "$INSTALLED" ] && older_than "$TAG" "$INSTALLED"; then
    INSTALL_TOOLS=false
fi
[ "$REPLACE_CLONE" = false ] || [ "$INSTALL_TOOLS" = true ] \
    || die "--replace-clone needs a package at least as new as the installed scripts (${INSTALLED}), this one is ${TAG}"

RELEASE_PRESENT=false
if [ -d "${RELEASES_ROOT}/${TAG}" ] && intact "${RELEASES_ROOT}/${TAG}"; then
    cmp -s "${PACKAGE}/SHA256SUMS" "${RELEASES_ROOT}/${TAG}/SHA256SUMS" \
        || die "${TAG} is already installed here with different content. A released version never changes: find out which package is the real one"
    RELEASE_PRESENT=true
fi

INSTALL_CONTROL=false
if [ "$INSTALL_TOOLS" = true ] && [ "${#CONTROL_FILES[@]}" -gt 0 ] && [ "$SHARED_STACK" = false ]; then
    INSTALL_CONTROL=true
    if [ -e "${CONTROL_DIR}/.git" ] && [ "$REPLACE_CLONE" = false ]; then
        INSTALL_CONTROL=false
    elif [ -e "${CONTROL_DIR}/.git" ]; then
        # The shared stack cannot start without APP_KEY, and its deploy.sh
        # cannot work without the clone. A missing .env proves nothing.
        [ -f "${CONTROL_DIR}/.env" ] \
            || die "${CONTROL_DIR}/.env does not exist, so this may be the shared stack -- refusing to replace its clone"
        if grep -qE '^[[:space:]]*(export[[:space:]]+)?APP_KEY=' "${CONTROL_DIR}/.env"; then
            die "${CONTROL_DIR}/.env has an APP_KEY: the shared stack runs from this clone and its deploy.sh needs it -- refusing to replace it"
        fi
        # Through stdin: ${DEPLOY_USER} cannot read this script's own copy.
        runuser -u "$DEPLOY_USER" -- bash -s -- --check "$CONTROL_DIR" \
            <"${PACKAGE}/scripts/server/place-release-files.sh" \
            || die "the clone in ${CONTROL_DIR} cannot be replaced (see above)"
    fi
fi

log "Package ${TAG}: complete, ${#ALL_PATHS[@]} files"
[ "$VERIFY_ONLY" = false ] || exit 0

###############################################################################
# Install
###############################################################################

STARTED=true
mkdir -p "$TOOLS_DIR" "$RELEASES_ROOT"
exec 9>"${RELEASES_ROOT}/.install.lock"
flock -n 9 || die "another installation is running" 3
[ "$INSTALLED" = "$(cat "${TOOLS_DIR}/TOOLS_VERSION" 2>/dev/null || true)" ] \
    || die "another installation finished in the meantime -- run this again" 3

# A copy readable by ${DEPLOY_USER}: the package itself usually sits in /root.
STAGED="${RELEASES_ROOT}/.incoming"
rm -rf "$STAGED"
mkdir -p "$STAGED"
# The manifest is named on its own: a package of a tag from before the package
# existed has one that does not list itself.
for path in RELEASE SHA256SUMS "$MANIFEST" "${ALL_PATHS[@]}"; do
    install -D -m 644 "${PACKAGE}/${path}" "${STAGED}/${path}"
done
intact "$STAGED" || die "copying the package failed (disk full?)" 3

install_tool() {
    local name
    name="$(basename "$1")"
    # Renamed into place: a script that is running right now keeps its old file.
    install -m 755 "${STAGED}/$1" "${TOOLS_DIR}/.${name}.new"
    mv -f "${TOOLS_DIR}/.${name}.new" "${TOOLS_DIR}/${name}"
}

if [ "$INSTALL_TOOLS" = true ]; then
    printf '%s\n' "$TAG" >"$UNFINISHED_MARK"
    for path in "${TOOLS[@]}"; do install_tool "$path"; done
    for path in ${SHARED_TOOLS[@]+"${SHARED_TOOLS[@]}"}; do
        if [ "$SHARED_STACK" = true ] || [ -f "${TOOLS_DIR}/$(basename "$path")" ]; then
            install_tool "$path"
        fi
    done
    log "Scripts in ${TOOLS_DIR}: ${INSTALLED:-none} -> ${TAG}"
else
    log "Scripts in ${TOOLS_DIR} stay at ${INSTALLED}: ${TAG} is older"
fi

if [ "$INSTALL_CONTROL" = true ]; then
    if [ ! -d "$CONTROL_DIR" ]; then
        mkdir -p "$CONTROL_DIR"
        chown "${DEPLOY_USER}:${DEPLOY_USER}" "$CONTROL_DIR"
    fi
    # As ${DEPLOY_USER}, who owns this directory: root writing there would
    # follow any symlink that account (or whoever took it over) left behind.
    runuser -u "$DEPLOY_USER" -- bash "${STAGED}/scripts/server/place-release-files.sh" \
        control "$STAGED" "$CONTROL_DIR" \
        || die "could not write the edge files to ${CONTROL_DIR} -- run this again" 3
    log "Edge files in ${CONTROL_DIR}: ${TAG}"
elif [ -e "${CONTROL_DIR}/.git" ] && [ "$SHARED_STACK" = false ] && [ "$INSTALL_TOOLS" = true ]; then
    log "${CONTROL_DIR} is a git clone and was left as it is. If no shared stack runs from it, run this again with --replace-clone"
fi

# Written after the edge files, so an interrupted run is repeated in full.
[ "$INSTALL_TOOLS" = false ] || {
    printf '%s\n' "$TAG" >"${TOOLS_DIR}/.TOOLS_VERSION.new"
    mv -f "${TOOLS_DIR}/.TOOLS_VERSION.new" "${TOOLS_DIR}/TOOLS_VERSION"
    rm -f "$UNFINISHED_MARK"
}

if [ "$RELEASE_PRESENT" = true ]; then
    rm -rf "$STAGED"
else
    rm -rf "${RELEASES_ROOT:?}/${TAG}"
    mv "$STAGED" "${RELEASES_ROOT}/${TAG}"
fi

log "Release ${TAG} is ready. Move a tenant to it, as ${DEPLOY_USER}: ${TOOLS_DIR}/apply.sh <slug> ${TAG} <hosts>"
