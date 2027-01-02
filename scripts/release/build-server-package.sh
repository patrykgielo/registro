#!/bin/bash
###############################################################################
# Registro server package -- build
#
# Packs the files a server needs (compose, nginx, operator scripts) from ONE
# released tag into registro-server-<tag>.tar.gz. The server gets this archive
# instead of a git clone: no history, no application source, no documentation,
# no repository address and no credential.
#
# Runs on the operator's computer or on a CI runner, never on a server. Needs
# only git and GNU tar -- nothing here knows which service hosts the repository.
#
# Usage:
#   bash scripts/release/build-server-package.sh <tag> [output-directory]
#
# Files come from the tag, never from the working tree. The same tag always
# gives the same archive, byte for byte, so its checksum can be compared
# between machines.
#
# A tag from before the package existed has no scripts/server/package.manifest.
# For such a tag the archive holds the `stack` files only: enough to take a
# tenant back to that version with the (newer) tools already on the server.
#
# Exit codes: 0 - built, 1 - usage error, 2 - the tag cannot be packaged
###############################################################################

set -euo pipefail

die() { echo "ERROR: $1" >&2; exit "${2:-1}"; }

[ $# -ge 1 ] && [ $# -le 2 ] || die "usage: build-server-package.sh <tag> [output-directory]"
TAG="$1"
OUT_DIR="${2:-.}"
[[ "$TAG" =~ ^v[0-9]+\.[0-9]+\.[0-9]+(-[A-Za-z0-9.]+)?$ ]] \
    || die "invalid tag '$TAG' -- expected vMAJOR.MINOR.PATCH[-suffix]"
[ -d "$OUT_DIR" ] || die "output directory '$OUT_DIR' does not exist"
OUT_DIR="$(cd "$OUT_DIR" && pwd)"

REPO="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
readonly TAG OUT_DIR REPO
readonly MANIFEST="scripts/server/package.manifest"
readonly NAME="registro-server-${TAG}"

git -C "$REPO" rev-parse -q --verify "refs/tags/${TAG}^{commit}" >/dev/null \
    || die "tag ${TAG} does not exist in this repository (git fetch --tags?)" 2

WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT
readonly ROOT="${WORK}/${NAME}"
mkdir -p "${ROOT}/$(dirname "$MANIFEST")"

HAS_SCRIPTS=true
if git -C "$REPO" cat-file -e "${TAG}:${MANIFEST}" 2>/dev/null; then
    git -C "$REPO" show "${TAG}:${MANIFEST}" >"${WORK}/manifest"
else
    echo "${TAG} predates the server package -- packing the stack files only" >&2
    # Written out, not taken from today's manifest: a file added to that one
    # later does not exist in these tags.
    printf 'stack %s\n' docker-compose.prod.yml docker/nginx/production/app.tenant.conf >"${WORK}/manifest"
    HAS_SCRIPTS=false
fi

paths=()
while read -r class path; do
    [ -n "$class" ] || continue
    case "$class" in \#*) continue ;; esac
    # The manifest of an older tag is written by the block above, so it does
    # not exist in the tag itself.
    [ "$path" = "$MANIFEST" ] && continue
    git -C "$REPO" cat-file -e "${TAG}:${path}" 2>/dev/null \
        || die "${path} is listed in ${MANIFEST} but does not exist at ${TAG}" 2
    paths+=("$path")
done <"${WORK}/manifest"
[ "${#paths[@]}" -gt 0 ] || die "${MANIFEST} at ${TAG} lists no files" 2

git -C "$REPO" archive --format=tar "$TAG" -- "${paths[@]}" | tar -x -C "$ROOT"
cp "${WORK}/manifest" "${ROOT}/${MANIFEST}"
printf '%s\n' "$TAG" >"${ROOT}/RELEASE"

# A server belongs to the customer, who has root on it: whatever is in here is
# handed over. Our own machines and domains must not be.
readonly OWN_NAMES='srv[0-9]+\.hstgr\.cloud|registrolabs|registroapps|github\.com/patrykgielo'
if leaks="$(grep -rnEi "$OWN_NAMES" "$ROOT")"; then
    printf '%s\n' "${leaks//"$ROOT"\//}" >&2
    die "the files above name our own servers or repository -- remove that before packaging" 2
fi

(
    cd "$ROOT"
    find . -type f ! -name SHA256SUMS -print0 | LC_ALL=C sort -z | xargs -0 sha256sum >SHA256SUMS
)

ARCHIVE="${OUT_DIR}/${NAME}.tar.gz"
MTIME="$(git -C "$REPO" log -1 --format=%ct "${TAG}^{commit}")"
tar -C "$WORK" --sort=name --format=gnu --owner=0 --group=0 --numeric-owner \
    --mode='u=rwX,go=rX' --mtime="@${MTIME}" -cf - "$NAME" | gzip -n >"${ARCHIVE}.tmp"
mv -f "${ARCHIVE}.tmp" "$ARCHIVE"

SUM="$(sha256sum "$ARCHIVE" | cut -d' ' -f1)"
cat <<OUT
${ARCHIVE}
sha256 ${SUM}

On the server, as root, after copying the archive to /root:
  cd /root && echo "${SUM}  ${NAME}.tar.gz" | sha256sum -c && tar -xzf ${NAME}.tar.gz

OUT
if [ "$HAS_SCRIPTS" = false ]; then
    cat <<OUT
then, with the scripts of a newer release that are already on that machine:
  /opt/registro/install-release.sh /root/${NAME}
OUT
    exit 0
fi
cat <<OUT
then, on a new machine:
  bash /root/${NAME}/scripts/setup-production-server.sh
or, on a machine that is already set up:
  bash /root/${NAME}/scripts/server/install-release.sh
OUT
