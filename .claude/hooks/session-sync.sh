#!/bin/bash
###############################################################################
# SessionStart hook (Windows desktop app only) -- keep the mirror clone current.
#
# Claude Code loads CLAUDE.md and .claude/rules/** from the Windows clone it was
# opened in. Real work happens in WSL and the clone is only ever a read-only
# mirror, so it silently falls behind: at the time this was written it was four
# rule files behind the WSL tree, and nothing said so.
#
# Runs NATIVELY in Git Bash (HOOK_FORWARD=0) because it must operate on the
# Windows clone with Windows git -- WSL git over /mnt/c reports false mode
# changes. It reaches into WSL only to read the work tree's committed
# .claude/ + CLAUDE.md for the drift comparison.
#
# What it does, in order, and what it refuses to do:
#   1. git fetch origin                          (read-only)
#   2. git merge --ff-only @{u}                  (the only command that moves the
#      clone; refused when it has local commits, uncommitted tracked changes
#      outside .claude/agent-memory/, a detached HEAD or no upstream -- and SAYS
#      so). Untracked files, such as the clone's .local-setup/, are never
#      touched: ff-only aborts rather than overwrite one.
#
#      Agent memory notes are the exception to "uncommitted changes": agents
#      write them into the folder a session starts in, so one note would stop
#      every later update. A note upstream did not change stays as it is while
#      the clone moves. When upstream has a note's content already (identical, or
#      the local file only adds to the end of it) upstream's version is put into
#      the index -- git refuses otherwise -- and the file is not written. A note
#      upstream changed differently stops the fast-forward and is named.
#   3. say how many notes wait to be moved into the repository
#      (scripts/local/agent-memory-pr.sh does that), and name the files there
#      that git ignore rules hide from it.
#   4. compare .claude/ + CLAUDE.md of the clone against the WSL tree's current
#      branch and name the files that differ.
#
# Silent when everything is in order and no note waits. A report goes both to the
# user (systemMessage) and to Claude (additionalContext).
#
# Not a Windows session (native WSL/Linux)? Nothing to mirror: exit 0.
###############################################################################

set -uo pipefail

HOOK_FORWARD=0
# shellcheck source=lib/wsl-forward.sh
source "${BASH_SOURCE[0]%/*}/lib/wsl-forward.sh"

hook_on_windows || exit 0
# shellcheck disable=SC2034 # read by lib/json.sh
HOOK_INPUT_READ=1 # stdin is not needed; do not leave the pipe unread
cat >/dev/null 2>&1 || true

clone="${BASH_SOURCE[0]%/.claude/hooks/*}"
[ -d "$clone/.git" ] || clone="${CLAUDE_PROJECT_DIR:-$clone}"

problems=()
notes=()
export GIT_TERMINAL_PROMPT=0
# Git Credential Manager ignores GIT_TERMINAL_PROMPT and opens its own dialog; a
# modal prompt at session start would hang the hook until its timeout.
export GCM_INTERACTIVE=never

g() { git -C "$clone" "$@"; }

mem=".claude/agent-memory"

# entry_at REV PATH -- "<mode> <blob>" of PATH in REV, "" when it is not there.
# Deliberately not `rev-parse REV:PATH`: Git Bash rewrites "origin/x:.claude/..."
# into a Windows path list before git sees it.
entry_at() {
    local entry mode="" oid=""
    entry="$(g --literal-pathspecs ls-tree "$1" -- "$2")" || return 1
    [ -z "$entry" ] || read -r mode _ oid _ <<<"$entry"
    [ -z "$oid" ] || printf '%s %s' "$mode" "$oid"
}

# content_of PATH -- the blob id git would store for the file as it is now.
content_of() { g hash-object --path="$1" -- "$1" 2>/dev/null; }

# waiting_notes -- what the memory folder holds beyond HEAD:
#   waiting[]   notes with something new in them
#   eol_only[]  files git calls modified although their content is HEAD's (a CRLF
#               rewrite) -- nothing to collect
#   hidden[]    files an ignore rule hides, so nothing would ever collect them
# Non-zero = could not tell, which is not the same as "none".
waiting=()
eol_only=()
hidden=()
waiting_notes() {
    local raw=() modified=() entry p
    local -A differs=()
    waiting=()
    eol_only=()
    hidden=()
    mapfile -d '' -t raw < <(g status --porcelain -z --no-renames --untracked-files=all --ignored -- "$mem" 2>/dev/null)
    wait "$!" || return 1
    for entry in "${raw[@]+"${raw[@]}"}"; do
        p="${entry:3}"
        case "${entry:0:2}" in
            '!!')
                case "${p##*/}" in
                    .DS_Store | Thumbs.db | desktop.ini | *.swp | *~) ;; # OS and editor litter
                    *) hidden+=("$p") ;;
                esac
                ;;
            ' M') modified+=("$p") ;; # nothing staged: the index still has HEAD's
            *) waiting+=("$p") ;;
        esac
    done
    [ ${#modified[@]} -gt 0 ] || return 0

    # status calls a file modified when only its line endings were rewritten;
    # diff compares what git would store and leaves such a file out.
    mapfile -d '' -t raw < <(g diff --numstat -z --no-renames -- "$mem" 2>/dev/null)
    wait "$!" || return 1
    for entry in "${raw[@]+"${raw[@]}"}"; do
        entry="${entry#*$'\t'}"
        differs["${entry#*$'\t'}"]=1
    done
    for p in "${modified[@]}"; do
        if [ -n "${differs[$p]:-}" ]; then
            waiting+=("$p")
        else
            eol_only+=("$p")
        fi
    done
}

# only_appended PATH THEIRS -- true when the local file is upstream's blob with
# something added at the end: a note that was recorded, appended to, and then
# merged. Nothing upstream has would be lost by keeping the file.
only_appended() {
    local p="$1" theirs="$2" ours base size first
    ours="$(g hash-object -w --path="$p" -- "$p" 2>/dev/null)" || return 1
    size="$(g cat-file -s "$theirs" 2>/dev/null)" || return 1
    first="$(g cat-file blob "$ours" 2>/dev/null | head -c "$size" | g hash-object --no-filters --stdin 2>/dev/null)"
    [ "$first" = "$theirs" ] || return 1
    base="$(entry_at HEAD "$p")" || return 1
    [ -n "$base" ] || return 0
    base="${base#* }"
    # Upstream is also the beginning of what the clone started from: somebody
    # removed the end upstream, and keeping the file would bring it back.
    first="$(g cat-file blob "$base" 2>/dev/null | head -c "$size" | g hash-object --no-filters --stdin 2>/dev/null)"
    [ "$first" != "$theirs" ] || [ "$(g cat-file -s "$base" 2>/dev/null)" = "$size" ]
}

# sort_incoming -- of the local notes that upstream changes too:
#   conflicts[]  moving the clone would destroy or contradict them
#   to_stage[]   upstream has their content already; the index must get upstream's
#                version first (stage_args[] does that in one call)
#   refresh[]    content is HEAD's, only the line endings differ
# Non-zero = could not tell.
conflicts=()
to_stage=()
stage_args=()
refresh=()
sort_incoming() {
    local incoming=() local_files=() p i theirs ours staged base
    conflicts=()
    to_stage=()
    stage_args=()
    refresh=()
    local_files=("${waiting[@]+"${waiting[@]}"}" "${hidden[@]+"${hidden[@]}"}")
    [ $((${#local_files[@]} + ${#eol_only[@]})) -gt 0 ] || return 0
    mapfile -d '' -t incoming < <(g diff --name-only -z --no-renames HEAD "$upstream" -- "$mem" 2>/dev/null)
    wait "$!" || return 1
    for p in "${eol_only[@]+"${eol_only[@]}"}"; do
        for i in "${incoming[@]+"${incoming[@]}"}"; do
            [ "$p" != "$i" ] || refresh+=("$p")
        done
    done
    for p in "${local_files[@]+"${local_files[@]}"}"; do
        for i in "${incoming[@]+"${incoming[@]}"}"; do
            # Without regard to case: on Windows Note.md and note.md are one file.
            [ "${p,,}" = "${i,,}" ] || continue
            theirs="$(entry_at "$upstream" "$i")" || return 1
            if [ "$p" = "$i" ] && [ -z "$theirs" ] && [ ! -e "$clone/$p" ]; then
                continue # removed on both sides
            fi
            ours=""
            if [ "$p" = "$i" ] && [ -f "$clone/$p" ] && [ ! -L "$clone/$p" ]; then
                ours="$(content_of "$p")" || ours=""
            fi
            # Also a note removed here and changed upstream: git would bring it
            # back without a word.
            if [ -z "$ours" ] || [ -z "$theirs" ] ||
                { [ "$ours" != "${theirs#* }" ] && ! only_appended "$p" "${theirs#* }"; }; then
                conflicts+=("$p")
                continue
            fi
            staged="$(g --literal-pathspecs ls-files -s -- "$p")" || return 1
            if [[ "$staged" == *$'\n'* ]]; then # unmerged: several entries
                conflicts+=("$p")
                continue
            fi
            staged="${staged#* }"
            staged="${staged%% *}"
            [ "$staged" != "${theirs#* }" ] || continue
            base="$(entry_at HEAD "$p")" || return 1
            # A third version sitting in the index must not be replaced.
            if [ "$staged" = "${base#* }" ]; then
                to_stage+=("$p")
                stage_args+=(--cacheinfo "${theirs% *},${theirs#* },$p")
            else
                conflicts+=("$p")
            fi
        done
    done
}

# unstage -- put the index entries of to_stage[] back as they were (HEAD's, or
# none). Index only: no file is written.
unstage() {
    local p entry
    for p in "${to_stage[@]+"${to_stage[@]}"}"; do
        entry="$(entry_at HEAD "$p")"
        if [ -n "$entry" ]; then
            g update-index --cacheinfo "${entry% *},${entry#* },$p"
        else
            g update-index --force-remove -- "$p"
        fi
    done >/dev/null 2>&1
}

# notes_command -- how to look at the waiting notes. The helper runs in WSL (it
# needs the work tree) and reads this clone over /mnt.
notes_command() {
    hook_to_wsl_path "$clone"
    printf "MSYS_NO_PATHCONV=1 wsl.exe -d %s -e bash '%s/scripts/local/agent-memory-pr.sh' --check '%s'" \
        "$REGISTRO_WSL_DISTRO" "$HOOK_WSL_PATH" "$REGISTRO_WSL_TREE"
}

# --- 1. fetch ----------------------------------------------------------------
if command -v timeout >/dev/null 2>&1; then
    timeout 25 git -C "$clone" fetch --quiet origin >/dev/null 2>&1
else
    git -C "$clone" fetch --quiet origin >/dev/null 2>&1
fi || problems+=("'git fetch origin' failed (offline, or no credentials?) -- the clone may be stale")

# --- 2. fast-forward ---------------------------------------------------------
branch="$(g symbolic-ref --short -q HEAD)" || branch=""
upstream="$(g rev-parse --abbrev-ref --symbolic-full-name '@{u}' 2>/dev/null)" || upstream=""
old_head="$(g rev-parse HEAD 2>/dev/null)" || old_head=""

if [ -z "$old_head" ]; then
    problems+=("$clone is not a readable git repository -- not synchronised")
elif [ -z "$branch" ]; then
    problems+=("the clone is on a detached HEAD -- not fast-forwarded")
elif [ -z "$upstream" ]; then
    problems+=("clone branch '$branch' has no upstream -- not fast-forwarded")
else
    counts="$(g rev-list --left-right --count "HEAD...$upstream" 2>/dev/null)" || counts=""
    ahead="${counts%%[[:space:]]*}"
    behind="${counts##*[[:space:]]}"
    if ! [[ "$ahead" =~ ^[0-9]+$ && "$behind" =~ ^[0-9]+$ ]]; then
        problems+=("could not compare the clone with $upstream -- not fast-forwarded")
    elif [ "$behind" -gt 0 ]; then
        if [ "$ahead" -gt 0 ]; then
            problems+=("the clone has $ahead local commit(s) and is $behind behind $upstream (diverged) -- NOT touched; a mirror should have no local commits")
        else
            # Anything dirty OUTSIDE the memory folder blocks, as it always did.
            rc=0
            outside="$(g status --porcelain --untracked-files=no -- . ":(exclude)$mem" 2>/dev/null)" || rc=$?
            if [ "$rc" -ne 0 ]; then
                problems+=("could not read the status of the clone -- NOT fast-forwarded ($behind commit(s) behind $upstream)")
            elif [ -n "$outside" ]; then
                problems+=("the clone has uncommitted changes to tracked files and is $behind commit(s) behind $upstream -- NOT fast-forwarded")
            elif ! waiting_notes || ! sort_incoming; then
                problems+=("could not compare the agent memory notes with $upstream -- NOT fast-forwarded ($behind commit(s) behind)")
            elif [ ${#conflicts[@]} -gt 0 ]; then
                list="$(printf '%s, ' "${conflicts[@]}")"
                problems+=("$upstream changed these agent memory notes differently: ${list%, } -- NOT fast-forwarded ($behind commit(s) behind), nothing was changed. Compare both versions: $(notes_command)")
            elif [ ${#refresh[@]} -gt 0 ] && ! g --literal-pathspecs add -- "${refresh[@]}" >/dev/null 2>&1; then
                problems+=("could not write the index of the clone (another git process?) -- NOT fast-forwarded ($behind commit(s) behind $upstream)")
            elif [ ${#to_stage[@]} -gt 0 ] && ! g update-index --add "${stage_args[@]}" >/dev/null 2>&1; then
                problems+=("could not write the index of the clone (another git process?) -- NOT fast-forwarded ($behind commit(s) behind $upstream)")
            # autoStash would stash and re-apply waiting notes; by default git
            # also overwrites a locally IGNORED file without a word.
            elif g -c merge.autoStash=false merge --ff-only --no-overwrite-ignore --quiet "$upstream" >/dev/null 2>&1; then
                new_head="$(g rev-parse HEAD)"
                changed="$(g diff --name-only "$old_head" "$new_head" -- .claude CLAUDE.md 2>/dev/null | head -8 | paste -sd, -)"
                if [ -n "$changed" ]; then
                    notes+=("fast-forwarded the clone $behind commit(s) to $(g rev-parse --short HEAD); rules/CLAUDE.md changed ($changed). The copy loaded into THIS session is the old one -- /clear or restart to load the new")
                fi
            elif [ "$(g rev-parse HEAD 2>/dev/null)" = "$old_head" ]; then
                unstage
                problems+=("'git merge --ff-only $upstream' was refused -- the clone is $behind commit(s) behind and was NOT updated")
            else
                # Two sessions started together and the other one moved the
                # clone: the index is now its business.
                notes+=("another process moved the clone while this session was synchronising it -- left as that process put it")
            fi
        fi
    elif [ "$ahead" -gt 0 ]; then
        problems+=("the clone has $ahead local commit(s) not on $upstream -- a mirror should have none")
    fi
fi

# --- 3. notes waiting to be moved into the repository ------------------------
if [ -n "$old_head" ]; then
    if ! waiting_notes; then
        problems+=("could not list the agent memory notes waiting in the clone")
    else
        if [ ${#waiting[@]} -gt 0 ]; then
            what="notes wait"
            [ ${#waiting[@]} -ne 1 ] || what="note waits"
            notes+=("${#waiting[@]} agent memory $what in the clone to be moved into the repository. Review: $(notes_command)")
        fi
        if [ ${#hidden[@]} -gt 0 ]; then
            list="$(printf '%s, ' "${hidden[@]}")"
            problems+=("git ignore rules hide these files in the memory folder, so they are never moved into the repository: ${list%, } -- rename them")
        fi
    fi
fi

# --- 4. drift against the WSL tree's current branch ---------------------------
norm() { awk -F'\t' '{ split($1, a, " "); print $2 "\t" a[3] }' | sort; }

clone_ls="$(g ls-tree -r HEAD -- .claude CLAUDE.md 2>/dev/null | norm)"
if ! command -v wsl.exe >/dev/null 2>&1; then
    problems+=("wsl.exe not found -- drift against the WSL tree was NOT checked")
else
    # Each export is meant to stay inside its own subshell.
    # shellcheck disable=SC2030,SC2031
    tree_ls="$(
        export MSYS_NO_PATHCONV=1 MSYS2_ARG_CONV_EXCL='*'
        wsl.exe -d "$REGISTRO_WSL_DISTRO" -e git -c safe.directory='*' -C "$REGISTRO_WSL_TREE" ls-tree -r HEAD -- .claude CLAUDE.md 2>/dev/null | tr -d '\r' | norm
    )"
    # shellcheck disable=SC2030,SC2031
    tree_branch="$(
        export MSYS_NO_PATHCONV=1 MSYS2_ARG_CONV_EXCL='*'
        wsl.exe -d "$REGISTRO_WSL_DISTRO" -e git -c safe.directory='*' -C "$REGISTRO_WSL_TREE" symbolic-ref --short -q HEAD 2>/dev/null | tr -d '\r'
    )"
    if [ -z "$tree_ls" ]; then
        # An empty listing is "could not read", never "nothing differs".
        problems+=("could not read .claude/ from the WSL tree $REGISTRO_WSL_TREE (distro $REGISTRO_WSL_DISTRO) -- drift was NOT checked")
    elif [ "$tree_branch" != "$branch" ]; then
        # The WSL tree is on another branch (normally a feature branch): its
        # .claude/ legitimately differs, and warning about it every session start
        # would train everyone to ignore this hook. The clone is kept equal to
        # origin by the fast-forward above, which is what matters; the tree is
        # compared only when it is on the same branch as the clone.
        :
    elif [ "$clone_ls" != "$tree_ls" ]; then
        diffs="$(diff <(printf '%s\n' "$clone_ls") <(printf '%s\n' "$tree_ls") | grep '^[<>]' | cut -c3- | cut -f1 | sort -u | head -8 | paste -sd, -)"
        problems+=("the clone's .claude/ + CLAUDE.md differ from the WSL tree (${tree_branch:-detached}): ${diffs}. Claude is reading the CLONE's copy")
    fi
fi

# --- report ------------------------------------------------------------------
[ ${#problems[@]} -gt 0 ] || [ ${#notes[@]} -gt 0 ] || exit 0

msg="Windows clone sync (${clone}):"
for x in "${notes[@]+"${notes[@]}"}"; do [ -n "$x" ] && msg="${msg}"$'\n'"  - ${x}"; done
for x in "${problems[@]+"${problems[@]}"}"; do [ -n "$x" ] && msg="${msg}"$'\n'"  - ${x}"; done
esc="$(hook_json_escape "$msg")"
printf '{"systemMessage":"%s","hookSpecificOutput":{"hookEventName":"SessionStart","additionalContext":"%s"}}\n' "$esc" "$esc"
exit 0
