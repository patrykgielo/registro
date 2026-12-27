#!/usr/bin/env bash
###############################################################################
# scripts/ci/test-shards.sh -- split the PHPUnit suite into balanced, DISJOINT shards
#
#   bash scripts/ci/test-shards.sh all              every test file of the default suite
#   bash scripts/ci/test-shards.sh files K N        the files of shard K of N (1-based)
#   bash scripts/ci/test-shards.sh check N          prove N shards are disjoint and cover `all`
#   bash scripts/ci/test-shards.sh summary N        per shard: file count + estimated seconds
#   bash scripts/ci/test-shards.sh config K N [OUT] write a phpunit config running ONLY shard K
#   bash scripts/ci/test-shards.sh verify K N JUNIT the JUnit log of a run covers exactly shard K
#   bash scripts/ci/test-shards.sh times JUNIT      per-file seconds from a JUnit log (weights format)
#   bash scripts/ci/test-shards.sh vs-phpunit FILE  the universe == the classes in `artisan test --list-tests`
#
# Used by the `PHPUnit shard K/N` matrix jobs of .github/workflows/test.yml. Each shard runs
# `php artisan test --parallel --configuration=<OUT>`: sharding BETWEEN runners, ParaTest
# workers INSIDE one.
#
# WHY NOT `pest --shard=K/N`: verified on the installed Pest 4.3.2 (src/Plugins/Shard.php).
# It chunks the class list by COUNT (no timing, so the heavy `slow` files can land together),
# and it feeds the chunk back as `--filter 'Tests\A|Tests\B|...'`, a regex that matches by
# SUBSTRING (class `FooTest` would also select `FooTestExtra`). It also shells out to a bare
# `php` for the listing. A time-balanced, file-exact split needs neither of those.
#
# THE UNIVERSE is every `*Test.php` under tests/Unit and tests/Feature -- exactly what
# phpunit.xml's defaultTestSuite ("Unit,Feature") discovers. Browser and Concurrency are NOT
# in it and must never run implicitly. The `lint` job of test.yml cross-checks this list
# against PHPUnit's own `--list-tests`, so a new suite added to phpunit.xml cannot go
# unnoticed here.
#
# THE SPLIT is a pure function of (universe, weights file, N): greedy longest-processing-time
# -- heaviest file first, each onto the currently lightest shard, ties broken by path and by
# lower shard number. Every shard recomputes the WHOLE assignment itself, so there is no state
# to share and no way for two shards to disagree if they run the same commit.
#
# ORDER INSIDE A SHARD: `config` writes the <file> entries heaviest first. ParaTest hands files to
# its workers in suite order, so the slowest file starts at t=0 instead of whenever alphabetical
# order reaches it -- on the old single run that tail effect alone cost minutes.
#
# WEIGHTS: scripts/ci/test-shard-weights.tsv, `<seconds><TAB><path>` per line (`#` = comment),
# produced by `test-shards.sh times` from the JUnit log of a real run. A file without an entry (a
# new test file) is given the MEAN of the weights of the files that exist now (entries for deleted
# files do not count); a missing/empty weights file degrades to plain count-balancing and says so
# on stderr. Stale weights cost balance, never coverage: coverage is decided by the universe
# alone. See ci-cd-troubleshooting.md (2026-12-22) for how to refresh them.
#
# FAIL-SAFE: anything that cannot be determined (no test files, a path that would break the
# XML/TSV, K outside 1..N, phpunit.xml in an unexpected shape) is an ERROR with a non-zero
# exit -- never an empty shard that quietly runs nothing and reports green.
###############################################################################
set -euo pipefail
export LC_ALL=C

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ROOT="${TEST_SHARD_ROOT:-$(cd "$SCRIPT_DIR/../.." && pwd)}"
DIRS="${TEST_SHARD_DIRS:-tests/Unit tests/Feature}"
WEIGHTS="${TEST_SHARD_WEIGHTS:-$SCRIPT_DIR/test-shard-weights.tsv}"
SELF="${BASH_SOURCE[0]}"

die() {
    echo "test-shards: $*" >&2
    exit 1
}

usage() {
    sed -n '3,12p' "$SELF" | sed 's/^# \{0,1\}//' >&2
    exit 2
}

# The default suite's files, sorted bytewise, one per line.
universe() {
    local d out
    for d in $DIRS; do
        [ -d "$ROOT/$d" ] || die "test directory not found: $d (in $ROOT)"
    done
    # shellcheck disable=SC2086  # DIRS is a space-separated list of directories on purpose
    out="$(cd "$ROOT" && find $DIRS -type f -name '*Test.php' | sort)" || die "find failed"
    [ -n "$out" ] || die "no *Test.php files under: $DIRS -- refusing to report an empty suite"
    # A path with whitespace or XML metacharacters would corrupt the TSV and the generated XML.
    if printf '%s\n' "$out" | grep -q '[[:space:]<>&"'"'"']'; then
        die "a test file name contains whitespace or one of < > & \" ' -- rename it: $(printf '%s\n' "$out" | grep '[[:space:]<>&"'"'"']' | head -1)"
    fi
    printf '%s\n' "$out"
}

need_int() {
    case "$1" in
        '' | *[!0-9]*) die "not a positive integer: '$1'" ;;
    esac
    [ "$1" -ge 1 ] || die "not a positive integer: '$1'"
}

# assign N -> stdout "<shard>\t<path>\t<weight>" for every file of the universe.
assign() {
    local n="$1" files
    need_int "$n"
    files="$(universe)"
    if [ ! -s "$WEIGHTS" ]; then
        echo "test-shards: no weights ($WEIGHTS) -- balancing by file count only" >&2
    fi
    {
        if [ -s "$WEIGHTS" ]; then
            grep -v '^[[:space:]]*#' "$WEIGHTS" | grep -v '^[[:space:]]*$' | sed 's/^/W\t/' || true
        fi
        printf '%s\n' "$files" | sed 's/^/F\t/'
    } | awk -F'\t' -v n="$n" '
        $1 == "W" {
            # W <seconds> <path>; anything malformed is ignored (weights are advisory)
            if ($2 ~ /^[0-9]+(\.[0-9]+)?$/ && $3 != "") w[$3] = $2 + 0
            next
        }
        $1 == "F" { f[++nf] = $2; inu[$2] = 1 }
        END {
            # The mean given to a file with no weight is taken over the weights of files that EXIST in
            # the universe. Entries for deleted or renamed files are ignored: a heavy stale entry must
            # not inflate what every new test file is assumed to cost.
            for (p in w) if (p in inu && w[p] > 0) { sum += w[p]; cnt++ }
            mean = (cnt > 0) ? sum / cnt : 1
            if (mean <= 0) mean = 1
            for (i = 1; i <= nf; i++) {
                wt[i] = ((f[i] in w) && w[f[i]] > 0) ? w[f[i]] : mean
                ord[i] = i
            }
            # insertion sort of the indices: weight descending, then path ascending
            for (i = 2; i <= nf; i++) {
                v = ord[i]; j = i - 1
                while (j >= 1 && (wt[ord[j]] < wt[v] || (wt[ord[j]] == wt[v] && f[ord[j]] > f[v]))) {
                    ord[j + 1] = ord[j]; j--
                }
                ord[j + 1] = v
            }
            for (s = 1; s <= n; s++) load[s] = 0
            for (k = 1; k <= nf; k++) {
                i = ord[k]; best = 1
                for (s = 2; s <= n; s++) if (load[s] < load[best]) best = s
                load[best] += wt[i]
                printf "%d\t%s\t%.3f\n", best, f[i], wt[i]
            }
        }'
}

cmd_all() { universe; }

# Shard K's files in ASSIGNMENT order (heaviest first), one per line.
ordered_files() {
    local k="$1" n="$2" out
    need_int "$k"
    need_int "$n"
    [ "$k" -le "$n" ] || die "shard $k is outside 1..$n"
    out="$(assign "$n" | awk -F'\t' -v k="$k" '$1 == k { print $2 }')"
    [ -n "$out" ] || die "shard $k of $n would be EMPTY (fewer test files than shards?)"
    printf '%s\n' "$out"
}

# Same set, sorted bytewise -- what the proofs and the tests compare.
cmd_files() {
    ordered_files "$1" "$2" | sort
}

cmd_summary() {
    local n="$1"
    need_int "$n"
    assign "$n" | awk -F'\t' '{ c[$1]++; t[$1] += $3 } END { for (s in c) printf "shard %s: %d files, ~%.0f s of test time\n", s, c[s], t[s] }' | sort -k2,2n
}

# The proof: through the SAME `files` entry point CI uses, the shards must be pairwise
# disjoint and their union must be exactly `all`.
cmd_check() {
    local n="$1" k all got dup missing extra
    need_int "$n"
    all="$(universe)"
    got=""
    for k in $(seq 1 "$n"); do
        got+="$(cmd_files "$k" "$n")"$'\n'
    done
    got="$(printf '%s' "$got" | sed '/^$/d' | sort)"
    dup="$(printf '%s\n' "$got" | uniq -d)"
    [ -z "$dup" ] || die "shards overlap (a file would run twice): $(printf '%s\n' "$dup" | head -3 | tr '\n' ' ')"
    missing="$(comm -23 <(printf '%s\n' "$all") <(printf '%s\n' "$got"))"
    [ -z "$missing" ] || die "files in NO shard (would never run): $(printf '%s\n' "$missing" | head -3 | tr '\n' ' ')"
    extra="$(comm -13 <(printf '%s\n' "$all") <(printf '%s\n' "$got"))"
    [ -z "$extra" ] || die "shards contain files outside the suite: $(printf '%s\n' "$extra" | head -3 | tr '\n' ' ')"
    echo "test-shards: OK -- $n shards, $(printf '%s\n' "$all" | wc -l | tr -d ' ') files, disjoint, union == suite"
}

# config K N [OUT]: phpunit.xml with its <testsuites> replaced by ONE suite listing shard K's
# files, and defaultTestSuite pointed at it. OUT defaults to phpunit.shard.xml in the repo
# root, NOT a temp dir: PHPUnit resolves `bootstrap=` and every <file> relative to the config.
cmd_config() {
    local k="$1" n="$2" out="${3:-$ROOT/phpunit.shard.xml}" list src="$ROOT/phpunit.xml"
    [ -f "$src" ] || die "phpunit.xml not found in $ROOT"
    list="$(ordered_files "$k" "$n")"
    printf '%s\n' "$list" | awk -v src="$src" -v out="$out" '
        { files[++nf] = $0 }
        END {
            skipping = 0; opens = 0; closes = 0; dflt = 0
            while ((getline line < src) > 0) {
                if (skipping) {
                    if (line ~ /^[[:space:]]*<\/testsuites>[[:space:]]*$/) { skipping = 0; closes++ }
                    continue
                }
                if (line ~ /^[[:space:]]*<testsuites>[[:space:]]*$/) {
                    opens++; skipping = 1
                    print "    <testsuites>" > out
                    print "        <testsuite name=\"Shard\">" > out
                    for (i = 1; i <= nf; i++) print "            <file>" files[i] "</file>" > out
                    print "        </testsuite>" > out
                    print "    </testsuites>" > out
                    continue
                }
                # the ATTRIBUTE line only: phpunit.xml also quotes it inside a comment, followed by prose
                if (line ~ /^[[:space:]]*defaultTestSuite="[^"]*"[[:space:]]*>?[[:space:]]*$/) {
                    sub(/defaultTestSuite="[^"]*"/, "defaultTestSuite=\"Shard\"", line); dflt++
                }
                print line > out
            }
            if (opens != 1 || closes != 1 || dflt != 1) {
                printf "test-shards: phpunit.xml has an unexpected shape (testsuites open=%d close=%d, defaultTestSuite=%d)\n", opens, closes, dflt > "/dev/stderr"
                exit 3
            }
        }' || { rm -f "$out"; die "could not generate $out"; }
    echo "test-shards: wrote $out (shard $k/$n: $(printf '%s\n' "$list" | wc -l | tr -d ' ') files)" >&2
}

# vs-phpunit FILE: FILE is the output of `php artisan test --list-tests`. The set of test CLASSES
# in it (PSR-4: Tests\Feature\FooTest -> tests/Feature/FooTest.php) must equal the universe in
# both directions. Our `find` and PHPUnit's discovery are two implementations of one rule; this
# is what stops them drifting apart in silence.
cmd_vs_phpunit() {
    local list="$1" all listed only_find only_phpunit
    [ -s "$list" ] || die "PHPUnit listing missing or empty: $list"
    all="$(universe)"
    listed="$(grep -oE '^ - (P\\)?Tests\\[^:]+::' "$list" | sed -E 's/^ - (P\\)?//; s/::$//; s#^Tests\\#tests/#; s#\\#/#g; s#$#.php#' | sort -u || true)"
    [ -n "$listed" ] || die "no test classes found in the PHPUnit listing $list -- format changed?"
    only_find="$(comm -23 <(printf '%s\n' "$all") <(printf '%s\n' "$listed"))"
    [ -z "$only_find" ] || die "in the shard universe but NOT in PHPUnit's list (file without tests, or suffix rule drifted): $(printf '%s\n' "$only_find" | head -3 | tr '\n' ' ')"
    only_phpunit="$(comm -13 <(printf '%s\n' "$all") <(printf '%s\n' "$listed"))"
    [ -z "$only_phpunit" ] || die "PHPUnit runs these but NO shard would: $(printf '%s\n' "$only_phpunit" | head -3 | tr '\n' ' ')"
    echo "test-shards: OK -- the shard universe ($(printf '%s\n' "$all" | wc -l | tr -d ' ') files) is exactly PHPUnit's default suite"
}

# JUnit log -> "<seconds>\t<path>" per test FILE, slowest first. The file is derived from the
# testcase's `class` attribute (PSR-4: Tests\Feature\FooTest -> tests/Feature/FooTest.php);
# the `file` attribute is NOT usable -- PHPUnit/Pest put a display name in it.
junit_times() {
    local junit="$1"
    [ -s "$junit" ] || die "JUnit log missing or empty: $junit"
    awk '
        /<testcase / {
            if (!match($0, / class="[^"]*"/)) next
            c = substr($0, RSTART + 8, RLENGTH - 9)
            t = 0
            if (match($0, / time="[^"]*"/)) t = substr($0, RSTART + 7, RLENGTH - 8) + 0
            gsub(/\\/, "/", c); sub(/^P\//, "", c); sub(/^Tests\//, "tests/", c)
            sum[c ".php"] += t
        }
        END { for (p in sum) printf "%.3f\t%s\n", sum[p], p }' "$junit" | sort -t"$(printf '\t')" -k1,1nr -k2,2
}

cmd_times() {
    [ -n "${1:-}" ] || usage
    local out
    out="$(junit_times "$1")"
    [ -n "$out" ] || die "no <testcase class=...> found in $1"
    printf '%s\n' "$out"
}

# verify K N JUNIT: what a shard ACTUALLY ran (JUnit) must equal what it was ASSIGNED, as sets
# of files. A file assigned but absent = silently dropped; present but unassigned = the shards
# overlap or the config was ignored (the whole suite ran). Either is an error.
cmd_verify() {
    local k="$1" n="$2" junit="$3" want ran missing extra
    want="$(cmd_files "$k" "$n")"
    ran="$(junit_times "$junit" | cut -f2 | sort)"
    [ -n "$ran" ] || die "the JUnit log of shard $k/$n lists no test file at all"
    missing="$(comm -23 <(printf '%s\n' "$want") <(printf '%s\n' "$ran"))"
    [ -z "$missing" ] || die "shard $k/$n: assigned but NOT run: $(printf '%s\n' "$missing" | head -3 | tr '\n' ' ')"
    extra="$(comm -13 <(printf '%s\n' "$want") <(printf '%s\n' "$ran"))"
    [ -z "$extra" ] || die "shard $k/$n: ran but NOT assigned: $(printf '%s\n' "$extra" | head -3 | tr '\n' ' ')"
    echo "test-shards: shard $k/$n OK -- $(printf '%s\n' "$want" | wc -l | tr -d ' ') files assigned, the same $(printf '%s\n' "$ran" | wc -l | tr -d ' ') ran"
}

main() {
    local sub="${1:-}"
    case "$sub" in
        all) cmd_all ;;
        files) [ $# -eq 3 ] || usage; cmd_files "$2" "$3" ;;
        check) [ $# -eq 2 ] || usage; cmd_check "$2" ;;
        summary) [ $# -eq 2 ] || usage; cmd_summary "$2" ;;
        vs-phpunit) [ $# -eq 2 ] || usage; cmd_vs_phpunit "$2" ;;
        times) [ $# -eq 2 ] || usage; cmd_times "$2" ;;
        verify) [ $# -eq 4 ] || usage; cmd_verify "$2" "$3" "$4" ;;
        config) [ $# -ge 3 ] && [ $# -le 4 ] || usage; cmd_config "$2" "$3" "${4:-}" ;;
        *) usage ;;
    esac
}

main "$@"
