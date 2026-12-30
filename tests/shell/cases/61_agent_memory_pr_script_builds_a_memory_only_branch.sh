#!/bin/bash
###############################################################################
# Pins: scripts/local/agent-memory-pr.sh -- turns the agent memory notes waiting
# in the session start folder into a branch ready for a pull request.
#
# What must hold: the branch holds ONLY changes under .claude/agent-memory/;
# every new or changed note is printed; a note with a machine path, an e-mail
# address or a tracker link is never recorded (the repository is public); a
# note upstream changed too is never silently overwritten; the start folder is
# never written to; --check writes nothing anywhere; nothing is published.
###############################################################################
set -uo pipefail
source "$(dirname "${BASH_SOURCE[0]}")/../lib/harness.sh"
source "$(dirname "${BASH_SOURCE[0]}")/../lib/agent_memory_fixture.sh"
test_start "agent-memory-pr.sh: a memory-only branch from the waiting notes, refuses private data and conflicts, never touches the start folder"
memory_fixture

SCRIPT="$REPO_ROOT/scripts/local/agent-memory-pr.sh"
REAL_GIT="$(command -v git)"
export REAL_GIT

run_pr() { # args... -> $OUT, $RC
    OUT="$(env REGISTRO_WIN_CLONE="$CLONE" AGENT_MEMORY_BRANCH=feature/notes bash "$SCRIPT" "$@" 2>&1)"
    RC=$?
}
# every byte and every modification time, .git included
snapshot() { (cd "$1" && find . -type f -print0 | LC_ALL=C sort -z | xargs -0 stat -c '%n %s %Y' && find . -type f -print0 | LC_ALL=C sort -z | xargs -0 sha256sum); }
has_branch() { git -C "$TREE" rev-parse -q --verify refs/heads/feature/notes >/dev/null 2>&1; }
branch_files() { git -C "$TREE" diff-tree -r --no-commit-id --name-status origin/develop feature/notes; }

waiting_set() { # one changed, one new (with a space), one removed
    clone_write "$M/a.md" 'note a\nsecond line\nlearned today\n'
    clone_write "$M/new note.md" 'a brand new note\n'
    rm "$CLONE/$M/b.md"
}

# --- --check: shows everything, writes nothing -------------------------------
fresh
waiting_set
sleep 1 # so that any rewrite would move a modification time
clone_before="$(snapshot "$CLONE")"
tree_before="$(snapshot "$TREE")"
run_pr --check "$TREE"
assert_eq "0" "$RC" "check: exit status"
assert_contains "$OUT" "+learned today" "check: the change is shown"
assert_contains "$OUT" "a brand new note" "check: the new note is printed"
assert_contains "$OUT" "$M/b.md" "check: the removed note is named"
assert_contains "$OUT" "CHECK ONLY" "check: says it changed nothing"
assert_eq "$clone_before" "$(snapshot "$CLONE")" "check: start folder untouched, .git included"
assert_eq "$tree_before" "$(snapshot "$TREE")" "check: tree untouched, .git included"

# --- real run ----------------------------------------------------------------
fresh
waiting_set
upstream_write "code.php" '<?php // moved on\n' # the tree has not fetched this
fake_exe git <<'EOS'
printf '%s\n' "$*" >>"$SANDBOX/git-argv.log"
exec "$REAL_GIT" "$@"
EOS
fake_exe gh <<'EOS'
exit 0
EOS
: >"$SANDBOX/git-argv.log"
: >"$CALL_LOG"
clone_before="$(snapshot "$CLONE")"
tree_head="$(head_of "$TREE")"
tree_branch="$(git -C "$TREE" symbolic-ref --short HEAD)"
origin_refs="$(git -C "$ORIGIN" for-each-ref)"
run_pr "$TREE"
rm "$FAKEBIN/git"
assert_eq "0" "$RC" "record: exit status (${OUT})"
has_branch || fail "record: the branch was not created"
assert_eq "$(origin_head)" "$(git -C "$TREE" rev-parse 'feature/notes^')" "record: cut from the freshly fetched upstream"
assert_eq "$(printf 'M\t%s/a.md\nD\t%s/b.md\nA\t%s/new note.md' "$M" "$M" "$M")" "$(branch_files)" "record: exactly the three notes"
assert_eq "$(cat "$CLONE/$M/a.md")" "$(git -C "$TREE" show "feature/notes:$M/a.md")" "record: content of the changed note"
assert_contains "$OUT" "a brand new note" "record: notes are printed"
assert_eq "$clone_before" "$(snapshot "$CLONE")" "record: start folder untouched, .git included"
assert_eq "$tree_head" "$(head_of "$TREE")" "record: tree HEAD not moved"
assert_eq "$tree_branch" "$(git -C "$TREE" symbolic-ref --short HEAD)" "record: tree branch not switched"
assert_eq "" "$(status_of "$TREE")" "record: tree stays clean"
assert_eq "$origin_refs" "$(git -C "$ORIGIN" for-each-ref)" "record: origin has no new or moved ref"
assert_eq "" "$(grep -E -- '-C [^ ]+ (-c [^ ]+ )*push( |$)' "$SANDBOX/git-argv.log" || true)" "record: never publishes"
assert_not_contains "$(cat "$CALL_LOG")" "gh " "record: never opens a pull request"

# an existing branch is never moved
tip="$(git -C "$TREE" rev-parse feature/notes)"
clone_write "$M/a.md" 'other text\n'
run_pr "$TREE"
assert_eq "2" "$RC" "existing branch: refused"
assert_eq "$tip" "$(git -C "$TREE" rev-parse feature/notes)" "existing branch: not moved"

# --- the loop closes: merged branch -> the start folder updates itself --------
fresh
waiting_set
run_pr "$TREE"
git -C "$TREE" push -q origin feature/notes:develop 2>/dev/null
sync_hook X=1
assert_eq "$(origin_head)" "$(head_of "$CLONE")" "after the merge the start folder fast-forwards"
assert_eq "" "$(status_of "$CLONE")" "after the merge nothing waits"

# --- private data is refused, naming file and line ----------------------------
refused() { # LABEL LINE
    fresh
    clone_write "$M/p.md" "harmless first line\n"
    printf '%s\n' "$2" >>"$CLONE/$M/p.md"
    run_pr "$TREE"
    assert_eq "1" "$RC" "$1: refused (${2})"
    assert_contains "$OUT" "$M/p.md:2:" "$1: names file and line"
    has_branch && fail "$1: a branch was created"
    return 0
}
refused "drive path, backslash" 'see C:\work\thing'
refused "drive path, slash" 'see D:/work/thing'
refused "WSL mount path" 'see /mnt/c/work'
refused "linux home" 'key lives in /home/someone/.ssh'
refused "mac home" 'cd /Users/someone/x'
refused "Git Bash home" 'cd /c/Users/someone/x'
refused "root home" 'ls /root/.ssh'
refused "UNC home" '\\wsl.localhost\Distro\home\someone'
refused "e-mail" 'ask someone@company.pl'
refused "ClickUp link" 'https://app.clickup.com/t/abc123'
refused "Linear link" 'https://linear.app/team/issue/X-1'
refused "Jira link" 'https://x.atlassian.net/browse/AB-1'

# the same check also covers a line added to an existing note, and --check
fresh
printf 'mail someone@company.pl\n' >>"$CLONE/$M/a.md"
run_pr --check "$TREE"
assert_eq "1" "$RC" "check mode reports the refusal too"
assert_contains "$OUT" "$M/a.md:3:" "...with the line number in the changed file"

# one bad note blocks the whole run: no half branch
fresh
clone_write "$M/good.md" 'fine\n'
clone_write "$M/p.md" '/mnt/d/x\n'
run_pr "$TREE"
assert_eq "1" "$RC" "one bad note among good ones: refused"
has_branch && fail "one bad note: a partial branch was created"

# things that only look similar pass
fresh
clone_write "$M/ok.md" 'https://example.org/a/b\napp/Filament/Resources/Users/UserResource.php\nApp\\Filament\\Resources\\Users\\UserResource\ncomposer@2 and @types/node\nUserController@index\n~/.claude/plans/x.md\nfile:///dev/null\nratio 3:/4\n'
run_pr "$TREE"
assert_eq "0" "$RC" "look-alikes are not refused (${OUT})"

# a line already published in that note does not block editing the note
fresh
printf 'contact someone@company.pl\n' >>"$SEED/$M/a.md"
publish
git -C "$CLONE" pull -q
printf 'one more\n' >>"$CLONE/$M/a.md"
run_pr "$TREE"
assert_eq "0" "$RC" "already-published line: not this script's business (${OUT})"

# a UTF-16 file would slip past every pattern
fresh
printf 'C\000:\000\\\000x\000\n\000' >"$CLONE/$M/u.md"
run_pr "$TREE"
assert_eq "1" "$RC" "a file with NUL bytes is refused"
assert_contains "$OUT" "contains NUL bytes" "...as unreadable, not by luck of a pattern"
has_branch && fail "NUL bytes: a branch was created"

# a symlink would publish whatever it points at
fresh
echo secret >"$SANDBOX/outside-secret"
ln -s "$SANDBOX/outside-secret" "$CLONE/$M/link.md"
run_pr "$TREE"
assert_eq "2" "$RC" "a symlink is refused"
has_branch && fail "symlink: a branch was created"

# --- upstream changed the note too ------------------------------------------
fresh
upstream_write "$M/a.md" 'upstream text\n'
clone_write "$M/a.md" 'local text\n'
run_pr "$TREE"
assert_eq "1" "$RC" "conflict: refused"
assert_contains "$OUT" "$M/a.md" "conflict: named"
assert_contains "$OUT" "-upstream text" "conflict: the difference is shown"
assert_contains "$OUT" "--take-clone" "conflict: the way out is named"
has_branch && fail "conflict: a branch was created"
run_pr --take-clone "$M/a.md" "$TREE"
assert_eq "0" "$RC" "conflict resolved by hand: recorded with --take-clone (${OUT})"
assert_eq "local text" "$(git -C "$TREE" show "feature/notes:$M/a.md")" "--take-clone: the start folder's version"

fresh
clone_write "$M/a.md" 'x\n'
run_pr --take-clone "$M/typo.md" "$TREE"
assert_eq "2" "$RC" "--take-clone with a path that is not waiting is an error"

# already upstream: nothing to record, and not reverted
fresh
upstream_write "$M/a.md" 'same\n'
clone_write "$M/a.md" 'same\n'
run_pr "$TREE"
assert_eq "0" "$RC" "already upstream: fine"
assert_contains "$OUT" "Nothing to record" "already upstream: says so"
has_branch && fail "already upstream: a branch was created"

fresh
run_pr "$TREE"
assert_eq "0" "$RC" "no notes: fine"
assert_contains "$OUT" "Nothing to record" "no notes: says so"

# --- wrong inputs stop before anything happens --------------------------------
fresh
clone_write "$M/a.md" 'x\n'
run_pr "$CLONE"
assert_eq "2" "$RC" "the start folder itself as the tree: refused"
git -C "$CLONE" worktree add -q "$SANDBOX/clone-wt" -b feature/wt 2>/dev/null
run_pr "$SANDBOX/clone-wt"
assert_eq "2" "$RC" "a worktree of the start folder: refused (same repository)"
rm -rf "$SANDBOX/clone-wt"
run_pr "$SANDBOX/nowhere"
assert_eq "2" "$RC" "a missing tree: refused"
run_pr --branch develop "$TREE"
assert_eq "2" "$RC" "never records onto develop"

fresh
clone_write "$M/a.md" 'x\n'
git -C "$TREE" remote set-url origin "$SANDBOX/gone.git"
run_pr "$TREE"
assert_eq "2" "$RC" "fetch failure: no branch cut from a stale upstream"
has_branch && fail "fetch failure: a branch was created"

# A tree nobody has fetched: --check reads what the start folder fetched, so it
# works right after a session start, and still writes nothing.
fresh
upstream_write "$M/a.md" 'newer upstream\n'
git -C "$CLONE" pull -q
clone_write "$M/a.md" 'newer upstream\nplus local\n'
tree_before="$(snapshot "$TREE")"
run_pr --check "$TREE"
assert_eq "0" "$RC" "stale tree in --check: works (${OUT})"
assert_eq "$tree_before" "$(snapshot "$TREE")" "stale tree in --check: the tree is not written to"
run_pr "$TREE"
assert_eq "0" "$RC" "the real run fetches first (${OUT})"

# commits of its own in the start folder: what would be compared is unclear
fresh
git -C "$CLONE" commit -q --allow-empty -m local
clone_write "$M/a.md" 'x\n'
run_pr --check "$TREE"
assert_eq "2" "$RC" "local commits in the start folder: --check stops"
run_pr "$TREE"
assert_eq "2" "$RC" "local commits in the start folder: recording stops"
has_branch && fail "local commits: a branch was created"

fresh
rm -rf "$CLONE/.claude/agent-memory"
run_pr "$TREE"
assert_eq "2" "$RC" "a vanished memory folder is not 'every note was deleted'"
has_branch && fail "vanished folder: a branch was created"

test_finish
