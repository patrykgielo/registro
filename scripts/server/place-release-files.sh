#!/bin/bash
###############################################################################
# Registro server package -- copy one class of release files into a directory
#
# Called by apply.sh (class `stack`, into the tenant's own directory) and by
# install-release.sh (class `control`, into the control directory). Not meant
# to be run by hand.
#
# Usage: place-release-files.sh <class> <release-directory> <target-directory>
#        place-release-files.sh --check <target-directory>
#            only tell whether the target can take the files; change nothing
#
# It writes the listed files and touches nothing else -- except when the target
# is a git clone from before the package existed. Then it also removes what the
# clone brought: every file git tracks and the .git directory. Files git does
# not track (.env, .env.secrets, rendered nginx config, tenant vhosts) are data
# and stay exactly as they are. Hand edits of tracked files are saved as a
# patch. Work of any other kind that only the clone holds (local commits,
# staged files, stashes) stops the conversion: a person has to look at it.
#
# Order matters for an interrupted run: new files first, then the old tracked
# ones, .git last. As long as .git is there, the next run simply does it again.
#
# Exit codes: 0 - ok, 1 - usage error, 3 - failed
###############################################################################

set -euo pipefail
umask 022

log() { echo "$*"; }
die() { echo "ERROR: $1" >&2; exit "${2:-3}"; }

CHECK_ONLY=false
if [ $# -eq 2 ] && [ "$1" = --check ]; then
    CHECK_ONLY=true
    DIR="$2"
else
    [ $# -eq 3 ] || die "usage: place-release-files.sh <class> <release-directory> <target-directory>" 1
    readonly CLASS="$1" RELEASE_DIR="$2"
    DIR="$3"
fi
readonly CHECK_ONLY DIR
[ -d "$DIR" ] || die "${DIR} does not exist"
TARGET="$(cd "$DIR" && pwd -P)"
readonly TARGET
[ "$TARGET" != / ] || die "refusing to work on /"

cd "$TARGET"

# What the clone holds and neither the package nor the patch below would keep.
only_in_clone() {
    git diff --cached --quiet HEAD -- || echo "staged changes (git diff --cached)"
    [ -z "$(git rev-list -n1 HEAD --branches --not --remotes --tags 2>&1)" ] \
        || echo "commits made on this machine (git log HEAD --branches --not --remotes --tags)"
    ! git rev-parse -q --verify refs/stash >/dev/null || echo "stashed changes (git stash list)"
    [ -z "$(git ls-files -v | grep -E '^([a-z]|S)' || true)" ] \
        || echo "files git was told to ignore changes in (git ls-files -v)"
}

CLONE=false
if [ -f .git ]; then
    die "${TARGET} is a linked git worktree, not a clone -- refusing to convert it"
elif [ -d .git ]; then
    # Without this check a damaged .git would make git answer for a PARENT
    # repository, and the list of files to delete would be someone else's.
    [ "$(git rev-parse --show-toplevel 2>/dev/null || true)" = "$TARGET" ] \
        || die "${TARGET}/.git exists but git cannot read it as the root of a clone -- nothing was changed"
    CLONE=true
    if [ ! -e .git/registro-converting ]; then
        FOUND="$(only_in_clone)"
        [ -z "$FOUND" ] || die "${TARGET} is a git clone with work that exists nowhere else: ${FOUND//$'\n'/, }. Move it out first -- nothing was changed"
    fi
fi
[ "$CHECK_ONLY" = false ] || exit 0

readonly MANIFEST="${RELEASE_DIR}/scripts/server/package.manifest"
[ -r "$MANIFEST" ] || die "${MANIFEST} is missing"
mapfile -t FILES < <(awk -v c="$CLASS" '$1 == c { print $2 }' "$MANIFEST")
[ "${#FILES[@]}" -gt 0 ] || die "this release has no files of class '${CLASS}'"

if [ "$CLONE" = true ]; then
    TRACKED="$(mktemp)"
    trap 'rm -f "$TRACKED"' EXIT
    git ls-files -z >"$TRACKED"

    # Edits made by hand in tracked files would be lost; keep them as a patch.
    # Only once: on a repeated run the difference also contains our own copies.
    if [ ! -e .git/registro-converting ]; then
        PATCH="local-changes-before-package.patch"
        git diff --binary --no-renames --diff-filter=d HEAD >"${PATCH}.tmp" \
            || die "cannot read local changes in ${TARGET} -- nothing was changed"
        if [ -s "${PATCH}.tmp" ]; then
            chmod 600 "${PATCH}.tmp"
            mv -f "${PATCH}.tmp" "$PATCH"
            log "Local edits of tracked files saved in ${TARGET}/${PATCH}"
        else
            rm -f "${PATCH}.tmp"
        fi
        : >.git/registro-converting
    fi
fi

for path in "${FILES[@]}"; do
    [ -f "${RELEASE_DIR}/${path}" ] || die "${RELEASE_DIR}/${path} is missing"
    mkdir -p "$(dirname "$path")"
    cp "${RELEASE_DIR}/${path}" "${path}.tmp"
    chmod 644 "${path}.tmp"
    mv -f "${path}.tmp" "$path"
done

if [ "$CLONE" = true ]; then
    log "Removing the git clone from ${TARGET} (data files stay)..."
    declare -A KEEP=([.env]=1 [.env.secrets]=1)
    for path in "${FILES[@]}"; do KEEP["$path"]=1; done

    while IFS= read -r -d '' path; do
        [ -n "${KEEP[$path]:-}" ] || rm -f -- "$path"
    done <"$TRACKED"
    # Only directories that are now empty: rmdir never removes a file.
    xargs -0 -r dirname -z -- <"$TRACKED" | LC_ALL=C sort -zu \
        | xargs -0 -r rmdir -p --ignore-fail-on-non-empty -- 2>/dev/null || true

    # Renamed first: a half-deleted .git would fail the check above forever.
    rm -rf .git.removing
    mv .git .git.removing
fi
rm -rf .git.removing
