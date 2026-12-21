#!/usr/bin/env bash
###############################################################################
# scripts/ci/pr-docs-only.sh -- did this pull request change ONLY documentation?
#
#   bash scripts/ci/pr-docs-only.sh
#
# Run by the `changes` job of .github/workflows/test.yml, from a checkout of the
# PR's MERGE commit (refs/pull/N/merge, fetch-depth 2). Prints exactly one line
# on stdout, which the workflow appends to $GITHUB_OUTPUT:
#
#   run_tests=false   every changed path is documentation -> skip PHPUnit
#   run_tests=true    anything else, or anything we could not be sure about
#
# and ONE human-readable reason line on stderr.
#
# WHY IT IS A SCRIPT AND NOT AN `if:` IN THE YAML: the rules below have edge
# cases (renames, lookalike directory names, file names with spaces) that need
# a permanent test -- tests/shell/cases/53_ci_pr_docs_only_classifier.sh runs
# this very file against throwaway git repos. A rule buried in workflow YAML
# cannot be run by anything but a real pull request.
#
# THE DIFF: `git diff HEAD^1 HEAD`. On a pull_request event actions/checkout
# checks out the merge commit; its FIRST parent is the exact base tip GitHub
# merged against, so this is exactly the PR's change -- no SHA from `${{ }}`.
#   --no-renames  is load-bearing. Without it a rename app/X.php -> docs/X.md
#                 lists only the NEW path, and a PR that deleted application
#                 code would read as documentation-only. With it the diff names
#                 both the deleted app/X.php and the added docs/X.md.
#   --ignore-submodules=none  a changed submodule pointer is a change too, whatever
#                 a user/repo config (diff.ignoreSubmodules) says.
#   -z            file names may contain spaces, quotes or newlines; NUL is the
#                 only separator that cannot occur in a path.
#
# DOCUMENTATION means exactly (anything else runs the tests):
#   docs/**  and  app/docs/**   (any depth) -- ONLY files with a documentation
#                               extension: .md .png .jpg .jpeg .gif .svg .webp
#                               .mmd .d2 .txt .pdf
#   docs-site/mkdocs.yml        (plus the same extensions, if any ever appear
#                               there; build.sh, watch.sh, Dockerfile and the
#                               rest of docs-site/ are tooling -> tests run)
#   *.md                        in the repository ROOT only (no slash in the path)
# Why an extension allowlist and not "everything under docs/": those trees also
# hold code -- docs/archive/migration-scripts/*.php, docs/assets/vendor/*.js,
# an archived compose file, docs-site/build.sh. Pint scans docs/ too (no
# pint.json), so a PHP-only change there must NOT skip it.
# Lookalikes (docsx/, app/docs2/, sub/README.md) and other markdown
# (resources/**/*.md blade partials, database/data/catalogs/, .claude/**,
# .github/workflows/RELEASE_PROCESS.md) are NOT documentation here: code or
# tooling reads some of them.
#
# WHAT A SKIP COSTS: it drops the whole `test` job, not only PHPUnit -- also
# Pint, the Vite build, composer audit and the migration/seeder smoke on MySQL.
# That is fine for the allowlisted types: none of them is read by Pint (php
# only), Vite, composer, a migration or any test (checked: tests/Unit +
# tests/Feature mention docs paths only in comments; the one scanner that walks
# app/ -- TranslationKeyCoverageTest -- takes *.php only and skips app/docs/).
# It is also NOT a security boundary: a fork PR runs its own copy of this script
# and of test.yml. The control for that is review (CODEOWNERS), not this file.
#
# FAIL TOWARD TESTING. Skipping is the only dangerous answer, so it is only
# printed when the diff was read completely and every path matched. Not a
# two-parent merge commit, empty diff, git error, any unexpected failure ->
# run_tests=true. "I could not tell" must never look like "it is only docs".
# The script exits 0 in all those cases, with the verdict on stdout.
###############################################################################
set -euo pipefail

EMITTED=0
TMP_DIFF=""

# emit VERDICT REASON -- the only place that prints.
emit() {
    printf 'run_tests=%s\n' "$1"
    printf 'pr-docs-only: %s\n' "$2" >&2
    EMITTED=1
}

# Any death before a verdict (set -e on a failed git, a signal) still ends in a
# verdict: run the tests.
# shellcheck disable=SC2329  # invoked by the EXIT trap below
on_exit() {
    local rc=$?
    [ -z "$TMP_DIFF" ] || rm -f "$TMP_DIFF"
    if [ "$EMITTED" -eq 0 ]; then
        emit true "unexpected failure (exit ${rc}) -- running the full suite"
        exit 0
    fi
}
trap on_exit EXIT

# has_doc_extension PATH -- exit 0 for the documentation extensions (header).
has_doc_extension() {
    case "$1" in
        *.md | *.png | *.jpg | *.jpeg | *.gif | *.svg | *.webp | *.mmd | *.d2 | *.txt | *.pdf) return 0 ;;
        *) return 1 ;;
    esac
}

# is_docs PATH -- exit 0 when PATH is documentation (see the header).
is_docs() {
    case "$1" in
        docs-site/mkdocs.yml) return 0 ;;
        docs/?* | app/docs/?* | docs-site/?*) has_doc_extension "$1" ;;
        */*) return 1 ;; # any other path with a directory part
        ?*.md) return 0 ;; # root-level markdown
        *) return 1 ;;
    esac
}

# A merge commit has exactly two parents: `<sha> <p1> <p2>`.
parents_line="$(git rev-list --parents -n 1 HEAD)"
read -r -a parts <<<"$parents_line"
if [ "${#parts[@]}" -ne 3 ]; then
    emit true "HEAD has $((${#parts[@]} - 1)) parent(s), not 2 -- not a pull request merge commit, cannot tell what changed; running the full suite"
    exit 0
fi

TMP_DIFF="$(mktemp)"
git diff -z --no-renames --ignore-submodules=none --name-only HEAD^1 HEAD >"$TMP_DIFF"

total=0
docs=0
first_other=""
while IFS= read -r -d '' path; do
    total=$((total + 1))
    if is_docs "$path"; then
        docs=$((docs + 1))
    elif [ -z "$first_other" ]; then
        first_other="$path"
    fi
done <"$TMP_DIFF"

if [ "$total" -eq 0 ]; then
    emit true "the diff against the first parent is empty -- cannot tell what changed; running the full suite"
    exit 0
fi

if [ -z "$first_other" ]; then
    emit false "all ${total} changed file(s) are documentation -- skipping PHPUnit"
    exit 0
fi

# File names are chosen by whoever opens the PR (forks too): %q escapes control
# characters and newlines, and the line is prefixed, so a name can neither start
# a `::workflow-command::` nor break the line.
printf -v shown '%q' "${first_other:0:120}"
emit true "$((total - docs)) of ${total} changed file(s) are not documentation, first: ${shown} -- running the full suite"
exit 0
