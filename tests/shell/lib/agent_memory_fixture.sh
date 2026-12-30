# shellcheck shell=bash
###############################################################################
# Shared fixture for the cases about agent memory notes in the session start
# folder (cases 56-62). Sourced after harness.sh.
#
# REAL git throughout: a bare "origin", the "clone" (the session start folder)
# and a second "tree" (the WSL work tree). Only wsl.exe is faked, the same way
# case 43 does it.
###############################################################################

M=.claude/agent-memory/dev

memory_fixture() {
    sandbox_init

    fake_exe wsl.exe <<'EOS'
while [ $# -gt 0 ]; do
    case "$1" in
        -d) shift 2 ;;
        -e) shift; break ;;
        *) shift ;;
    esac
done
exec "$@"
EOS

    # The identity and configuration of whoever runs the suite must not decide
    # the outcome (merge.autoStash, core.excludesFile, hooks...).
    export GIT_CONFIG_GLOBAL="$SANDBOX/gitconfig" GIT_CONFIG_NOSYSTEM=1
    git config --global user.email t@e.st
    git config --global user.name t
    git config --global init.defaultBranch develop

    ORIGIN="$SANDBOX/origin.git"
    SEED="$SANDBOX/seed"
    CLONE="$SANDBOX/clone"
    TREE="$SANDBOX/tree"
    git init -q --bare -b develop "$ORIGIN"
    new_repo "$SEED" develop
    mkdir -p "$SEED/.claude/hooks" "$SEED/.claude/rules" "$SEED/scripts/local" "$SEED/$M"
    cp -r "$REPO_ROOT/.claude/hooks/lib" "$SEED/.claude/hooks/lib"
    cp "$REPO_ROOT/.claude/hooks/session-sync.sh" "$SEED/.claude/hooks/"
    cp "$REPO_ROOT/.gitattributes" "$SEED/"
    if [ -f "$REPO_ROOT/scripts/local/agent-memory-pr.sh" ]; then
        cp "$REPO_ROOT/scripts/local/agent-memory-pr.sh" "$SEED/scripts/local/"
    fi
    printf 'rule one\n' >"$SEED/.claude/rules/one.md"
    printf '# CLAUDE\n' >"$SEED/CLAUDE.md"
    printf '<?php\n' >"$SEED/code.php"
    printf -- '- [a](a.md)\n- [b](b.md)\n' >"$SEED/$M/MEMORY.md"
    printf 'note a\nsecond line\n' >"$SEED/$M/a.md"
    printf 'note b\n' >"$SEED/$M/b.md"
    git -C "$SEED" add -A && git -C "$SEED" commit -qm seed >/dev/null
    git -C "$SEED" remote add origin "$ORIGIN"
    git -C "$SEED" push -q -u origin develop 2>/dev/null
    SEED_START="$(git -C "$SEED" rev-parse HEAD)"
}

# fresh -- a new start folder and a new WSL tree, both current. The tree sits on
# a feature branch, as it normally does, so the hook's drift report stays quiet.
fresh() {
    rm -rf "$CLONE" "$TREE"
    # Sandbox only: rewind the throwaway origin so that no scenario inherits what
    # an earlier one published.
    git -C "$SEED" reset -q --hard "$SEED_START"
    git -C "$SEED" clean -qfdx
    git -C "$SEED" push -qf origin develop 2>/dev/null
    git clone -q "$ORIGIN" "$CLONE" 2>/dev/null
    git clone -q "$ORIGIN" "$TREE" 2>/dev/null
    git -C "$TREE" checkout -q -b feature/work
}

# publish -- commit whatever is in the seed repo and put it on origin/develop.
publish() {
    git -C "$SEED" add -A -f
    # A scenario whose "upstream moved" did not move proves nothing.
    git -C "$SEED" commit -qm advance >/dev/null || fail "fixture: nothing to publish"
    git -C "$SEED" push -q origin develop 2>/dev/null || fail "fixture: publishing to the sandbox origin failed"
}

# upstream_write PATH CONTENT -- exact content (printf %b), then publish.
upstream_write() {
    mkdir -p "$(dirname "$SEED/$1")"
    printf '%b' "$2" >"$SEED/$1"
    publish
}

# clone_write PATH CONTENT
clone_write() {
    mkdir -p "$(dirname "$CLONE/$1")"
    printf '%b' "$2" >"$CLONE/$1"
}

# shellcheck disable=SC2034 # OUT and RC are read by the cases
sync_hook() { # [env assignments...] -> $OUT, $RC
    OUT="$(printf '%s' '{"source":"startup"}' | env -u REGISTRO_HOOK_ORIGIN REGISTRO_HOOK_ASSUME_WINDOWS=1 \
        REGISTRO_WSL_TREE="$TREE" "$@" bash "$CLONE/.claude/hooks/session-sync.sh" 2>"$SANDBOX/stderr")"
    RC=$?
}

head_of() { git -C "$1" rev-parse HEAD; }
origin_head() { git -C "$ORIGIN" rev-parse develop; }
sum_of() { sha256sum "$1" 2>/dev/null | cut -d' ' -f1; }
status_of() { git -C "$1" status --porcelain --untracked-files=all; }
index_of() { git -C "$1" ls-files -s; }
