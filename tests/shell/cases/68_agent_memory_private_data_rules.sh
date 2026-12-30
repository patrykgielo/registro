#!/bin/bash
###############################################################################
# Pins: the private-data check of scripts/local/agent-memory-pr.sh.
#
# THE BUG: eight ordinary spellings of private data walked straight through
# (a home path without a drive, in lower case, as a project-folder name or
# percent-encoded, a Git Bash drive path, ~name/, a token, an address with a
# private IP), while git@github.com, logo@2x.png, user@example.com and the
# server's /home/deploy blocked honest notes, with no way out but editing them.
#
# The tokens below are assembled at run time so that no scanner reads this file
# as holding a real one.
###############################################################################
set -uo pipefail
source "$(dirname "${BASH_SOURCE[0]}")/../lib/harness.sh"
source "$(dirname "${BASH_SOURCE[0]}")/../lib/agent_memory_fixture.sh"
test_start "agent-memory-pr.sh: refuses the usual spellings of private data, lets public ones pass, and can be overruled per file"
memory_fixture

run_pr() {
    OUT="$(env REGISTRO_WIN_CLONE="$CLONE" AGENT_MEMORY_BRANCH=feature/notes \
        bash "$REPO_ROOT/scripts/local/agent-memory-pr.sh" "$@" 2>&1)"
    RC=$?
}
fresh
# verdict LINE -- "refused" or "passed" for a note holding just that line.
verdict() {
    printf '%s\n' "$1" >"$CLONE/$M/p.md"
    run_pr --check "$TREE"
    case "$RC:$OUT" in
        1:*"REFUSED $M/p.md:1: "*) echo refused ;;
        0:*) echo passed ;;
        *) echo "rc=$RC" ;;
    esac
}
refused() { assert_eq "refused" "$(verdict "$1")" "must be refused: $1"; }
passed() { assert_eq "passed" "$(verdict "$1")" "must pass: $1"; }

# the eight from the review
refused '\Users\jsmith\notes'
refused '/c/users/jsmith/x'
refused 'C--Users-jsmith--claude'
refused '/c/projects/registro'
refused '~jsmith/x'
refused "token ghp""_0123456789abcdefABCDEF0123456789abcd"
refused 'jsmith@192.168.1.20'
refused 'C%3A%5CUsers%5Cjsmith'

# their neighbours
refused '\home\jsmith'
refused '/USERS/JSmith/x'
refused 'file%3a%2f%2f%2fc%3a%2fusers%2fjsmith'
refused 'projects/-home-jsmith-app/memory'
refused '-Users-jsmith-code'
refused 'server at 10.0.0.5'
refused 'bridge 172.18.0.1'
refused "github""_pat_11ABCDEFG0123456789_abcdef"
refused "key sk""-proj-0123456789abcdef0123"
refused "AKIA""IOSFODNN7EXAMPLE"
refused "-----BEGIN OPENSSH PRIVATE ""KEY-----"
refused 'user@example.company.pl'
refused '/home/deployer/x'
refused 'git@git.company.pl:team/repo.git'
refused 'jsmith@github.com'

# the four false positives from the review
passed 'git@github.com:org/repo.git'
passed '![logo](logo@2x.png)'
passed 'log in as user@example.com'
passed 'the key is in /home/deploy/.ssh/id_ed25519'

# and other things that only look similar
passed 'admin@tenant.test'
passed 'app/Filament/Resources/Users/UserResource.php'
passed 'App\Filament\Resources\Users\UserResource'
passed 'resources/views/users/index.blade.php'
passed 'public address 203.0.113.7 and version 1.10.4.2'
# shellcheck disable=SC2088 # the tilde is the text under test
passed '~/.claude/plans, ~10/day, ~~struck/through~~'
passed 'the ghp_ prefix, a task-runner-with-a-long-name'
passed 'sed s/a/b/ and the route /e/{slug}'
passed 'see https://example.org/home'

# --- the way out: --allow PATH, which shows what it lets through ----------------
fresh
clone_write "$M/p.md" 'first\nGET /users/create returns the form\n'
clone_write "$M/q.md" 'ask someone@company.pl\n'
run_pr "$TREE"
assert_eq "1" "$RC" "both refused"
assert_contains "$OUT" "--allow" "the refusal names the way out"
run_pr --allow "$M/p.md" "$TREE"
assert_eq "1" "$RC" "--allow is per file: the other note still blocks"
git -C "$TREE" rev-parse -q --verify refs/heads/feature/notes >/dev/null && fail "a branch was created despite a refusal"
run_pr --allow "$M/p.md" --allow "$M/q.md" "$TREE"
assert_eq "0" "$RC" "both allowed: recorded (${OUT})"
assert_contains "$OUT" "ALLOWED by --allow $M/p.md:2: home-directory path: GET /users/create returns the form" "prints file, line, rule and text"
assert_contains "$OUT" "ALLOWED by --allow $M/q.md:1: e-mail address: ask someone@company.pl" "...for each of them"
run_pr --allow "$M/nope.md" "$TREE"
assert_eq "2" "$RC" "--allow with a path that is not waiting is an error"

# a secret is never let through, and its text is never printed
fresh
clone_write "$M/s.md" "token ghp""_0123456789abcdefABCDEF0123456789abcd\n"
run_pr --allow "$M/s.md" "$TREE"
assert_eq "1" "$RC" "--allow does not let a secret through"
assert_contains "$OUT" "REFUSED $M/s.md:1: secret or private key (--allow does not cover secrets" "...it is refused, with the reason"
assert_not_contains "$OUT" "ALLOWED by --allow $M/s.md" "...and is not reported as allowed"
assert_not_contains "$(grep -E '^(REFUSED|ALLOWED)' <<<"$OUT")" "0123456789abcdefABCDEF" "...and no verdict line repeats the secret"
git -C "$TREE" rev-parse -q --verify refs/heads/feature/notes >/dev/null && fail "a branch was created although a secret was refused"

# a file that cannot be read at all cannot be allowed through
fresh
printf 'a\000b\n' >"$CLONE/$M/u.md"
run_pr --allow "$M/u.md" "$TREE"
assert_eq "1" "$RC" "NUL bytes: --allow does not apply"

test_finish
