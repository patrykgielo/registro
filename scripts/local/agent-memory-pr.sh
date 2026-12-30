#!/usr/bin/env bash
###############################################################################
# Turn the agent memory notes waiting in the session start folder into a branch
# ready for a pull request.
#
# Agents write notes under .claude/agent-memory/ in the folder a session starts
# in. That folder only follows the upstream branch, so the notes never reach the
# repository by themselves. .claude/hooks/session-sync.sh says how many wait.
#
#   bash scripts/local/agent-memory-pr.sh [--check] [--branch NAME]
#        [--take-clone PATH]... [--allow PATH]... [TREE]
#
#   --check            show what would be recorded; write nothing anywhere.
#                      Compares with upstream as the start folder last fetched it
#   --branch NAME      branch to create (default feature/agent-memory-<time>)
#   --take-clone PATH  upstream changed this note too and the version in the
#                      start folder is the one to keep (after merging by hand)
#   --allow PATH       the private-data check refuses lines of this note wrongly:
#                      record it anyway, and print every line that lets through
#   TREE               git work tree whose repository gets the branch
#                      (default $REGISTRO_WSL_TREE)
#
# Environment:
#   REGISTRO_WIN_CLONE   the session start folder (default: the repository this
#                        script is in)
#   REGISTRO_WSL_TREE    default TREE
#   REGISTRO_UPSTREAM    default: upstream of the start folder's branch
#   AGENT_MEMORY_BRANCH  same as --branch
#
# It never writes to the start folder, never switches a branch or touches files
# in TREE (the commit is built with a temporary index), never publishes and never
# opens a pull request.
#
# Exit: 0 done or nothing to do; 1 refused (private data, or a note upstream
# changed too); 2 could not run.
###############################################################################
set -euo pipefail

mem=".claude/agent-memory"

die() {
    printf 'STOP: %s\n' "$*" >&2
    exit 2
}

check=0
tree=""
branch="${AGENT_MEMORY_BRANCH:-}"
take=()
allow=()
again=() # the same options without --check, for the commands printed below
while [ $# -gt 0 ]; do
    case "$1" in
        --check) check=1 ;;
        --branch)
            [ $# -ge 2 ] || die "--branch needs a name"
            branch="$2"
            shift
            ;;
        --take-clone)
            [ $# -ge 2 ] || die "--take-clone needs a path"
            take+=("$2")
            again+=(--take-clone "$2")
            shift
            ;;
        --allow)
            [ $# -ge 2 ] || die "--allow needs a path"
            allow+=("$2")
            again+=(--allow "$2")
            shift
            ;;
        -h | --help)
            sed -n '2,/^set -euo/p' "${BASH_SOURCE[0]}" | grep '^#'
            exit 0
            ;;
        -*) die "unknown option $1" ;;
        *)
            [ -z "$tree" ] || die "more than one tree given"
            tree="$1"
            ;;
    esac
    shift
done

self="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd -P)/${BASH_SOURCE[0]##*/}"
script_root="${self%/scripts/local/*}"
clone="${REGISTRO_WIN_CLONE:-$script_root}"
tree="${tree:-${REGISTRO_WSL_TREE:-/var/www/projects/registro/app}}"

export GIT_TERMINAL_PROMPT=0 GCM_INTERACTIVE=never
# core.safecrlf: a note written on Windows is stored with LF (.gitattributes);
# that is expected here, not something to warn about.
c() { git -c safe.directory='*' -c core.safecrlf=false -C "$clone" "$@"; }
t() { git -c safe.directory='*' -c core.safecrlf=false -C "$tree" "$@"; }

common_dir() { # DIR -- the .git directory its repository keeps its refs in
    (cd "$1" && d="$(git -c safe.directory='*' rev-parse --git-common-dir)" && cd "$d" && pwd -P)
}

[ -d "$clone" ] || die "start folder not found: $clone"
[ -d "$tree" ] || die "tree not found: $tree"
c rev-parse --git-dir >/dev/null 2>&1 || die "$clone is not a git repository"
t rev-parse --git-dir >/dev/null 2>&1 || die "$tree is not a git work tree"
[ -z "$(c rev-parse --show-prefix)" ] || die "$clone is not the root of its work tree"
clone_common="$(common_dir "$clone")" || die "cannot resolve the repository of $clone"
tree_common="$(common_dir "$tree")" || die "cannot resolve the repository of $tree"
[ ! "$clone_common" -ef "$tree_common" ] ||
    die "the start folder and the tree are the same repository. Give another TREE, or set REGISTRO_WIN_CLONE to the start folder"
tree="$(cd "$tree" && pwd)" # printed commands must work from any directory

upstream="${REGISTRO_UPSTREAM:-}"
if [ -z "$upstream" ]; then
    upstream="$(c rev-parse --abbrev-ref --symbolic-full-name '@{u}' 2>/dev/null)" ||
        die "the branch of $clone has no upstream; set REGISTRO_UPSTREAM"
fi
remote="${upstream%%/*}"
base_branch="${upstream#*/}"

# u: the repository upstream is read from. --check must write nothing, so it
# cannot fetch; it reads what the start folder itself fetched at session start.
if [ "$check" = 1 ]; then
    u() { c "$@"; }
    where="the start folder"
else
    u() { t "$@"; }
    where="$tree"
    t fetch --quiet "$remote" || die "git fetch in $tree failed -- not cutting a branch from a stale $upstream"
fi
ucommit="$(u rev-parse -q --verify "$upstream^{commit}")" || die "$upstream is unknown in $where"
clone_head="$(c rev-parse --verify HEAD)" || die "cannot read HEAD of $clone"
u merge-base --is-ancestor "$clone_head" "$ucommit" 2>/dev/null ||
    die "$upstream in $where does not contain the commit the start folder is on (${clone_head:0:9}). The start folder has commits of its own, or the two follow different remotes"

tmp="$(mktemp -d "${TMPDIR:-/tmp}/agent-memory-XXXXXX")"
trap 'rm -rf "$tmp"' EXIT
mkdir -p "$tmp/notes"

# Only ls-tree, ls-files, hash-object and cat-file ever read the start folder:
# none of them writes to it, not even to refresh its index (`status` would).

# --- what the start folder's HEAD and upstream hold ---------------------------
declare -A base_oid=() up_oid=() up_mode=()
base_paths=()
up_paths=()

mapfile -d '' -t entries < <(c ls-tree -r -z HEAD -- "$mem")
wait "$!" || die "cannot list the notes of HEAD in $clone"
for e in "${entries[@]+"${entries[@]}"}"; do
    read -r _ _ oid <<<"${e%%$'\t'*}"
    p="${e#*$'\t'}"
    base_oid["$p"]="$oid"
    base_paths+=("$p")
done

mapfile -d '' -t entries < <(u ls-tree -r -z "$ucommit" -- "$mem")
wait "$!" || die "cannot list the notes of $upstream in $tree"
for e in "${entries[@]+"${entries[@]}"}"; do
    read -r mode _ oid <<<"${e%%$'\t'*}"
    p="${e#*$'\t'}"
    up_oid["$p"]="$oid"
    up_mode["$p"]="$mode"
    up_paths+=("$p")
done

# --- the start folder's files, copied first -----------------------------------
# Everything below reads the COPY: a note an agent is writing right now cannot
# change between the check for private data and the commit.
if [ ! -d "$clone/$mem" ] && [ ${#base_paths[@]} -gt 0 ]; then
    die "$clone/$mem is missing. Not reading that as 'every note was removed'"
fi
files=()
if [ -d "$clone/$mem" ]; then
    mapfile -d '' -t files < <(cd "$clone" && find "$mem" ! -type d -print0 | LC_ALL=C sort -z)
    wait "$!" || die "cannot list $clone/$mem"
fi

# Files an ignore rule hides. One that upstream tracks is an ordinary note; the
# others can never be recorded, and are named so that somebody renames them.
declare -A ignored=()
mapfile -d '' -t entries < <(c ls-files -z -o -i --exclude-standard -- "$mem")
wait "$!" || die "cannot list the ignored files in $clone/$mem"
for p in "${entries[@]+"${entries[@]}"}"; do ignored["$p"]=1; done

changed=()
hidden=()
declare -A ours=()
for p in "${files[@]+"${files[@]}"}"; do
    if [ -L "$clone/$p" ] || [ ! -f "$clone/$p" ]; then
        die "$p is not a regular file (a link would publish whatever it points at)"
    fi
    mkdir -p "$tmp/notes/${p%/*}"
    cp "$clone/$p" "$tmp/notes/$p"
    oid="$(c hash-object --path="$p" -- "$tmp/notes/$p")" || die "cannot read $p"
    [ "$oid" != "${base_oid[$p]:-}" ] || continue
    if [ -n "${ignored[$p]:-}" ] && [ -z "${up_oid[$p]:-}" ]; then
        case "${p##*/}" in
            .DS_Store | Thumbs.db | desktop.ini | *.swp | *~) ;; # OS and editor litter
            *) hidden+=("$p") ;;
        esac
        continue
    fi
    ours["$p"]="$oid"
    changed+=("$p")
done
for p in "${base_paths[@]+"${base_paths[@]}"}"; do
    [ -e "$clone/$p" ] || changed+=("$p")
done

# --- sort them ----------------------------------------------------------------
contains() { # NEEDLE ITEM...
    local needle="$1" x
    shift
    for x in "$@"; do [ "$x" != "$needle" ] || return 0; done
    return 1
}
for p in "${take[@]+"${take[@]}"}"; do
    contains "$p" "${changed[@]+"${changed[@]}"}" || die "--take-clone $p: no such note is waiting"
done
for p in "${allow[@]+"${allow[@]}"}"; do
    contains "$p" "${changed[@]+"${changed[@]}"}" || die "--allow $p: no such note is waiting"
done

# only_appended PATH -- the note is upstream's version with something added at
# the end (recorded, appended to, then merged). Nothing upstream has is lost by
# recording it. Same rule as session-sync.sh; no object is written here.
only_appended() {
    local p="$1" theirs="${up_oid[$1]}" base="${base_oid[$1]:-}" file="$tmp/notes/$1" size first
    # The bytes git would store: LF line endings when that is what gives its id.
    sed 's/\r$//' "$file" >"$tmp/stored"
    [ "$(c hash-object --no-filters -- "$tmp/stored")" = "${ours[$p]}" ] || cp "$file" "$tmp/stored"
    size="$(u cat-file -s "$theirs")"
    first="$(head -c "$size" "$tmp/stored" | c hash-object --no-filters --stdin)"
    [ "$first" = "$theirs" ] || return 1
    [ -n "$base" ] || return 0
    # Upstream is also the beginning of the start folder's old version: somebody
    # removed the end upstream, and recording the note would bring it back.
    first="$(u cat-file blob "$base" 2>/dev/null | head -c "$size" | c hash-object --no-filters --stdin || true)"
    [ "$first" != "$theirs" ] || [ "$(u cat-file -s "$base")" = "$size" ]
}

record=()
already=()
conflicts=()
for p in "${changed[@]+"${changed[@]}"}"; do
    mine="${ours[$p]:-}"
    theirs="${up_oid[$p]:-}"
    clash=0
    if [ -n "$mine" ] && [ -z "$theirs" ]; then
        for u in "${up_paths[@]+"${up_paths[@]}"}"; do
            [ "${u,,}" != "${p,,}" ] || clash=1
        done
    fi
    if [ "$mine" = "$theirs" ]; then
        already+=("$p")
    elif [ "$clash" = 0 ] && [ "$theirs" = "${base_oid[$p]:-}" ]; then
        record+=("$p")
    elif [ -n "$mine" ] && [ -n "$theirs" ] && only_appended "$p"; then
        record+=("$p")
    elif contains "$p" "${take[@]+"${take[@]}"}"; then
        record+=("$p")
    else
        conflicts+=("$p")
    fi
done

if [ ${#hidden[@]} -gt 0 ]; then
    printf 'NOT recorded: git ignore rules hide these files. Rename them to have them moved:\n'
    printf '  %s\n' "${hidden[@]}"
fi
if [ ${#already[@]} -gt 0 ]; then
    printf 'Already on %s, not recorded again:\n' "$upstream"
    printf '  %s\n' "${already[@]}"
fi
if [ ${#record[@]} -eq 0 ] && [ ${#conflicts[@]} -eq 0 ]; then
    printf 'Nothing to record: no agent memory note in %s waits for %s.\n' "$clone" "$upstream"
    exit 0
fi

# --- print every note ---------------------------------------------------------
show() { # PATH
    if [ -z "${ours[$1]:-}" ]; then
        printf '\n=== removed: %s\n' "$1"
    elif [ -z "${up_oid[$1]:-}" ]; then
        printf '\n=== new: %s\n' "$1"
        sed 's/^/  | /' "$tmp/notes/$1"
        printf '\n'
    else
        printf '\n=== changed: %s (- upstream, + start folder)\n' "$1"
        diff -u --strip-trailing-cr --label "upstream/$1" --label "start-folder/$1" \
            <(u cat-file blob "${up_oid[$1]}") "$tmp/notes/$1" || true
    fi
}
for p in "${record[@]+"${record[@]}"}" "${conflicts[@]+"${conflicts[@]}"}"; do
    [ -z "$p" ] || show "$p"
done
printf '\n'

# --- what must not enter a public repository ----------------------------------
# private_data LINE -- prints what matched and returns 0; returns 1 if clean.
# It knows the shapes below and no others: a bare user name, a host name, a
# public IP address or a password in prose passes. A person still reads.
private_data() {
    local LC_ALL=C s="$1" t re
    # Percent-encoded separators hide a path from every rule below.
    t="${s//%3[Aa]/:}"
    t="${t//%5[Cc]/\\}"
    t="${t//%2[Ff]/\/}"
    t="${t//%40/@}"
    # Take out what is public by nature: the forges' ssh user, retina image
    # names, documentation domains, the generic server and container accounts.
    for re in \
        '(^|[^A-Za-z0-9._%+-])git@(github\.com|gitlab\.com|bitbucket\.org)($|[^A-Za-z0-9-])' \
        '@[0-9]+x\.(png|jpg|jpeg|gif|webp|avif|svg)' \
        '[A-Za-z0-9._%+-]+@(([A-Za-z0-9-]+\.)*example\.(com|org|net)|([A-Za-z0-9-]+\.)+(example|test|invalid))($|[^A-Za-z0-9.-]|\.($|[^A-Za-z0-9]))' \
        '/home/(deploy|laravel|runner)($|[^A-Za-z0-9._-])'; do
        while [[ $t =~ $re ]]; do t="${t/"${BASH_REMATCH[0]}"/ }"; done
    done

    re='(^|[^A-Za-z0-9])[A-Za-z]:[\\/]'
    if [[ $t =~ $re ]]; then echo "drive-letter path" && return 0; fi
    re='/mnt/[A-Za-z]($|[^A-Za-z0-9_-])'
    if [[ $t =~ $re ]]; then echo "/mnt/<drive> path" && return 0; fi
    re='(^|[^A-Za-z0-9_./:-])/[c-z]/[A-Za-z0-9._-]+'
    if [[ $t =~ $re ]]; then echo "Git Bash drive path" && return 0; fi
    # users/ and home/, either slash, any case, with or without a drive. A name
    # before the slash (Resources\Users\..., app/Users/) is code, not a home.
    re='(^|[^a-z0-9_.-])([\\/]+[a-z])?[\\/]+(users|home|root)[\\/]+[a-z0-9._-]+'
    if [[ ${t,,} =~ $re ]]; then echo "home-directory path" && return 0; fi
    re='wsl(\.localhost|\$)[\\/].*[\\/]home[\\/]'
    if [[ ${t,,} =~ $re ]]; then echo "home-directory path" && return 0; fi
    re='(^|[^A-Za-z0-9_~])~[A-Za-z_][A-Za-z0-9_-]*/'
    if [[ $t =~ $re ]]; then echo "another user's home (~name/)" && return 0; fi
    # Claude Code names a project folder after its path: C--Users-<name>-...
    re='(^|[^a-z0-9])[a-z]--users-[a-z0-9]|(^|[^a-z0-9-])-(home|users)-[a-z0-9._]+-'
    if [[ ${t,,} =~ $re ]]; then echo "project-folder name with a user name in it" && return 0; fi
    re='(^|[^0-9.])(10\.[0-9]{1,3}|192\.168|172\.(1[6-9]|2[0-9]|3[01]))\.[0-9]{1,3}\.[0-9]{1,3}($|[^0-9])'
    if [[ $t =~ $re ]]; then echo "private IP address" && return 0; fi
    re='(^|[^A-Za-z0-9])(gh[pousr]_[A-Za-z0-9]{8,}|github_pat_[A-Za-z0-9_]{8,}|sk-[A-Za-z0-9_-]{16,}|AKIA[0-9A-Z]{12,})|BEGIN [A-Z ]*PRIVATE KEY'
    if [[ $t =~ $re ]]; then echo "secret or private key" && return 0; fi
    re='[A-Za-z0-9._%+-]+@[A-Za-z0-9-]+(\.[A-Za-z0-9-]+)*\.[A-Za-z]{2,}'
    if [[ $t =~ $re ]]; then echo "e-mail address" && return 0; fi
    re='(clickup\.com|linear\.app/|atlassian\.net|trello\.com/[cb]/|/browse/[a-z][a-z0-9]+-[0-9]+)'
    if [[ ${t,,} =~ $re ]]; then echo "issue-tracker link" && return 0; fi
    return 1
}

# scan PATH -- only the lines upstream's version of the note does not have:
# what is already published is not this script's to withhold.
refused=0
# hit PATH WHERE RULE TEXT -- refuse, or let through when --allow names the file.
hit() {
    if [ "$3" = "secret or private key" ]; then
        # never overridable, and never echoed: take it out of the note
        printf 'REFUSED %s%s: %s (--allow does not cover secrets: remove it from the note)\n' "$1" "$2" "$3"
        refused=1
    elif contains "$1" "${allow[@]+"${allow[@]}"}"; then
        printf 'ALLOWED by --allow %s%s: %s: %s\n' "$1" "$2" "$3" "$4"
    else
        printf 'REFUSED %s%s: %s\n' "$1" "$2" "$3"
        refused=1
    fi
}
scan() {
    local p="$1" rule row published=/dev/null
    if rule="$(private_data "$p")"; then
        hit "$p" " (file name)" "$rule" "$p"
    fi
    if [ "$(LC_ALL=C tr -d '\000' <"$tmp/notes/$p" | wc -c)" -ne "$(wc -c <"$tmp/notes/$p")" ]; then
        printf 'REFUSED %s: contains NUL bytes (UTF-16?), so it cannot be checked. Save it as UTF-8\n' "$p"
        refused=1
        return 0
    fi
    if [ -n "${up_oid[$p]:-}" ]; then
        u cat-file blob "${up_oid[$p]}" >"$tmp/published" || die "cannot read $p from $upstream"
        published="$tmp/published"
    fi
    LC_ALL=C awk '{ sub(/\r$/, "") }
        FILENAME == ARGV[1] { seen[$0] = 1; next }
        !($0 in seen) { print FNR ":" $0 }' "$published" "$tmp/notes/$p" >"$tmp/added" || die "cannot check $p"
    while IFS= read -r row; do
        if rule="$(private_data "${row#*:}")"; then
            hit "$p" ":${row%%:*}" "$rule" "${row#*:}"
        fi
    done <"$tmp/added"
}
for p in "${record[@]+"${record[@]}"}" "${conflicts[@]+"${conflicts[@]}"}"; do
    [ -z "$p" ] || [ -z "${ours[$p]:-}" ] || scan "$p"
done

# The commands printed here are read by somebody in Git Bash. Run from inside
# WSL, they have to go back in through wsl.exe.
quoted() { printf "'%s'" "${1//\'/\'\\\'\'}"; }
prefix=""
if [ -n "${WSL_DISTRO_NAME:-}" ]; then prefix="MSYS_NO_PATHCONV=1 wsl.exe -d $WSL_DISTRO_NAME -e "; fi
record_command() {
    local cmd="$prefix" arg
    local -a env_args=()
    [ "$clone" = "$script_root" ] || env_args+=("REGISTRO_WIN_CLONE=$clone")
    [ -z "${REGISTRO_UPSTREAM:-}" ] || env_args+=("REGISTRO_UPSTREAM=$REGISTRO_UPSTREAM")
    [ ${#env_args[@]} -eq 0 ] || cmd+="env "
    for arg in "${env_args[@]+"${env_args[@]}"}"; do cmd+="${arg%%=*}=$(quoted "${arg#*=}") "; done
    cmd+="bash $(quoted "$self")"
    [ -z "$branch" ] || cmd+=" --branch $(quoted "$branch")"
    for arg in "${again[@]+"${again[@]}"}"; do
        case "$arg" in --*) cmd+=" $arg" ;; *) cmd+=" $(quoted "$arg")" ;; esac
    done
    printf '%s %s\n' "$cmd" "$(quoted "$tree")"
}

if [ ${#conflicts[@]} -gt 0 ]; then
    printf '%s changed these notes too:\n' "$upstream"
    printf '  %s\n' "${conflicts[@]}"
    printf '%s\n' "Make the note in the start folder say what should be kept (both sides are shown above)," \
        "then add --take-clone <path> for each to the command below."
fi
if [ "$refused" = 1 ]; then
    printf '%s\n' "A line refused wrongly: add --allow <path> to the command below. It lets every refused" \
        "line of that note through and prints each one."
fi
if [ "$refused" = 1 ] || [ ${#conflicts[@]} -gt 0 ]; then
    printf 'Nothing was recorded. The command:\n  %s\n' "$(record_command)"
    exit 1
fi
if [ "$check" = 1 ]; then
    printf 'CHECK ONLY: nothing was changed. %s note(s) would be recorded on top of %s (%s, as last fetched in the start folder).\n' \
        "${#record[@]}" "$upstream" "${ucommit:0:9}"
    printf 'Read them above, then record them with:\n  %s\n' "$(record_command)"
    exit 0
fi

# --- record, without touching any work tree -----------------------------------
branch="${branch:-feature/agent-memory-$(date +%Y%m%d-%H%M%S)}"
git check-ref-format "refs/heads/$branch" 2>/dev/null || die "not a valid branch name: $branch"
case "$branch" in
    develop | staging | main | "$base_branch") die "never recording onto $branch" ;;
esac
! t rev-parse -q --verify "refs/heads/$branch" >/dev/null || die "branch $branch already exists in $tree"

ti() { GIT_INDEX_FILE="$tmp/index" git -c safe.directory='*' -C "$tree" "$@"; }
ti read-tree "$ucommit"
for p in "${record[@]}"; do
    if [ -z "${ours[$p]:-}" ]; then
        ti update-index --force-remove -- "$p"
    else
        blob="$(t hash-object -w --path="$p" -- "$tmp/notes/$p")"
        ti update-index --add --cacheinfo "${up_mode[$p]:-100644},$blob,$p"
    fi
done
new_tree="$(ti write-tree)"

# Last gate: whatever happened above, only the memory folder may differ.
mapfile -d '' -t touched < <(t diff-tree -r -z --name-only --no-renames "$ucommit" "$new_tree")
wait "$!" || die "cannot verify the new tree"
[ ${#touched[@]} -gt 0 ] || die "the new tree equals $upstream; nothing to commit"
for p in "${touched[@]}"; do
    case "$p" in
        "$mem"/*) ;;
        *) die "refusing to commit a change outside $mem: $p" ;;
    esac
done

commit="$(
    {
        printf 'chore(agent-memory): add %s waiting note(s)\n\n' "${#touched[@]}"
        printf -- '- %s\n' "${touched[@]}"
    } | t commit-tree "$new_tree" -p "$ucommit"
)" || die "could not create the commit (is user.name / user.email set in $tree?)"
t update-ref "refs/heads/$branch" "$commit" "" || die "could not create branch $branch"

printf 'Recorded %s note(s) on branch %s (%s) in %s, on top of %s (%s).\n' \
    "${#touched[@]}" "$branch" "${commit:0:9}" "$tree" "$upstream" "${ucommit:0:9}"
printf 'No work tree was changed and nothing was published. When you have read the notes:\n'
printf '  %sgit -C %s push -u %s %s\n' "$prefix" "$(quoted "$tree")" "$remote" "$branch"
printf '  gh pr create --base %s --head %s\n' "$base_branch" "$branch"
