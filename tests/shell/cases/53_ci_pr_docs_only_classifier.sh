#!/bin/bash
###############################################################################
# Pins: scripts/ci/pr-docs-only.sh decides whether a pull request changed ONLY
# documentation, and so whether test.yml may skip the PHPUnit job.
#
# THE RISK IS ONE-SIDED. A wrong `run_tests=true` costs ten minutes of CI; a
# wrong `run_tests=false` ships application code that no test looked at. So the
# cases below are weighted toward "must still run the tests":
#   - lookalikes of the docs prefixes (docsx/, app/docs2/, sub/README.md);
#   - markdown that is NOT documentation (resources/**, .claude/**);
#   - a rename app/X.php -> docs/X.md (without `--no-renames` git lists only the
#     new path, and the deletion of application code reads as docs);
#   - a merge whose diff is empty, a HEAD that is not a merge commit, and no git
#     repository at all -- "could not tell" must never read as "only docs".
#
# The REAL script runs against a throwaway git repo per case: init, base commit,
# a `pr` branch with the change, the base advanced by one unrelated commit (the
# PR diff is against the base tip GitHub merged, not against the fork point),
# `git merge --no-ff`, then the script with that merge as HEAD -- the same shape
# actions/checkout leaves on a pull_request event. Nothing is faked.
###############################################################################
set -uo pipefail
# shellcheck source=../lib/harness.sh
source "$(dirname "${BASH_SOURCE[0]}")/../lib/harness.sh"
test_start "pr-docs-only.sh: skips tests only when every changed path is documentation; anything doubtful runs them"

SCRIPT="$REPO_ROOT/scripts/ci/pr-docs-only.sh"
[ -f "$SCRIPT" ] || fail "script not found at $SCRIPT"
sandbox_init

# scenario NAME EXPECTED CHANGE -- EXPECTED is true|false (the run_tests value).
# CHANGE is shell run inside the throwaway repo, on the `pr` branch, before the
# commit; empty = an empty PR commit.
scenario() {
    local name="$1" expected="$2" change="${3:-}"
    local d="$SANDBOX/repo-${name//[^A-Za-z0-9]/_}"
    mkdir -p "$d"
    (
        cd "$d" || exit 1
        git init -q
        git config user.email test@example.com
        git config user.name test
        git config commit.gpgsign false
        git config core.fileMode true
        mkdir -p app/docs docs docs-site resources/x .claude/rules docs/archive docs/assets
        echo '<?php' >app/X.php
        : >README.md
        : >docs/index.md
        : >app/docs/a.md
        : >docs-site/mkdocs.yml
        : >resources/x/partial.md
        : >.claude/rules/x.md
        git add -A
        git commit -qm base
        git checkout -q -B base
        git checkout -q -b pr
        eval "$change" || exit 1
        git add -A
        git commit -q --allow-empty -m pr
        git checkout -q base
        echo advance >base-advance.txt
        git add -A
        git commit -qm 'base moves on'
        git merge -q --no-ff pr -m merge
    ) >/dev/null 2>&1 || { fail "$name: could not build the throwaway repo"; return; }
    run_in "$d" "$name" "$expected"
}

# run_in DIR NAME EXPECTED -- run the script with DIR as the working tree.
run_in() {
    local d="$1" name="$2" expected="$3" out rc
    out="$(cd "$d" && bash "$SCRIPT" 2>"$SANDBOX/err")"
    rc=$?
    assert_eq "0" "$rc" "$name: exits 0 (the verdict is on stdout)"
    assert_eq "run_tests=$expected" "$out" "$name: stdout is exactly one run_tests line"
    assert_contains "$(cat "$SANDBOX/err")" "pr-docs-only:" "$name: a reason goes to stderr"
}

# --- documentation only -> skip ------------------------------------------------
scenario docs-top-level false 'echo x >docs/new.md'
scenario docs-nested false 'mkdir -p docs/a/b && echo x >docs/a/b/deep.md'
scenario app-docs false 'echo x >app/docs/new.md'
scenario root-readme false 'echo x >README.md'
scenario docs-site false 'echo x >docs-site/mkdocs.yml'
scenario all-four false 'echo x >docs/n.md; echo x >app/docs/n.md; echo x >README.md; echo x >docs-site/n.md'
scenario docs-delete false 'git rm -q docs/index.md'
scenario docs-non-md-file false 'echo x >docs/diagram.png'
scenario space-in-name false 'echo x >"docs/with a space.md"'
scenario newline-in-name false 'echo x >"docs/with
newline.md"'
scenario root-md-other-name false 'echo x >CHANGELOG.md'
scenario docs-site-mkdocs-yml false 'echo x >>docs-site/mkdocs.yml'
scenario docs-md-mode-only false 'chmod +x docs/index.md'

# --- anything else -> run the tests ---------------------------------------------
scenario docs-plus-code true 'echo x >docs/n.md; echo x >app/Foo.php'
scenario docs-archive-php true 'echo x >docs/archive/x.php'
scenario app-docs-php true 'echo x >app/docs/x.php'
scenario docs-asset-js true 'echo x >docs/assets/x.js'
scenario docs-site-build-sh true 'echo x >docs-site/build.sh'
scenario docs-site-dockerfile true 'echo x >docs-site/Dockerfile'
scenario code-mode-only true 'chmod +x app/X.php'
scenario code-only true 'echo x >app/X.php'
scenario resources-md true 'echo x >resources/x/partial.md'
scenario claude-rules true 'echo x >.claude/rules/x.md'
scenario workflows-md true 'mkdir -p .github/workflows && echo x >.github/workflows/RELEASE_PROCESS.md'
scenario lookalike-docsx true 'mkdir -p docsx && echo x >docsx/a.md'
scenario lookalike-app-docs2 true 'mkdir -p app/docs2 && echo x >app/docs2/a.md'
scenario lookalike-sub-readme true 'mkdir -p sub && echo x >sub/README.md'
scenario lookalike-docs-txt true 'echo x >docs.txt'
scenario md-in-subdir true 'mkdir -p database/data/catalogs && echo x >database/data/catalogs/c.md'
scenario root-non-md true 'echo x >composer.json'
scenario root-uppercase-md-ext true 'echo x >NOTES.MD'
scenario rename-code-into-docs true 'git mv app/X.php docs/X.md'
scenario delete-code true 'git rm -q app/X.php'
scenario empty-pr true ''
scenario newline-in-code-name true 'echo x >"app/evil
::error::injected.php"'

# --- the file name is attacker-chosen: it must not reach stdout/stderr raw ------
d="$SANDBOX/repo-newline_in_code_name"
out="$(cd "$d" && bash "$SCRIPT" 2>"$SANDBOX/err")"
assert_eq "1" "$(printf '%s\n' "$out" | wc -l | tr -d ' ')" "hostile name: stdout is still a single line"
if grep -q '^::' "$SANDBOX/err"; then
    fail "hostile name: stderr has a line starting with :: (would be read as a workflow command)"
fi
assert_eq "1" "$(wc -l <"$SANDBOX/err" | tr -d ' ')" "hostile name: the reason is still a single line"

# --- not a two-parent merge commit -> run the tests ------------------------------
d="$SANDBOX/repo-docs_top_level"
(cd "$d" && git checkout -q pr) >/dev/null || fail "head-is-not-a-merge: could not check out the pr branch"
run_in "$d" "head-is-not-a-merge" true

# --- no git repository at all -> run the tests -----------------------------------
mkdir -p "$SANDBOX/not-a-repo"
out="$(cd "$SANDBOX/not-a-repo" && GIT_CEILING_DIRECTORIES="$SANDBOX" bash "$SCRIPT" 2>"$SANDBOX/err")"
rc=$?
assert_eq "0" "$rc" "no repo: exits 0"
assert_eq "run_tests=true" "$out" "no repo: git failing must not look like docs-only"
assert_contains "$(cat "$SANDBOX/err")" "unexpected failure" "no repo: the reason says the script itself failed"

test_finish
