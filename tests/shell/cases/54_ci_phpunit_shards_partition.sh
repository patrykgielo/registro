#!/bin/bash
###############################################################################
# Pins: scripts/ci/test-shards.sh splits the PHPUnit suite across the matrix
# shards of .github/workflows/test.yml. THE RISK IS ONE-SIDED, as in case 53:
# a slow split costs minutes, but a shard list that LOSES a test file means CI
# is green on a suite nobody ran. So the cases weigh toward "every file runs
# exactly once, and anything doubtful stops loudly instead of shrinking":
#   - the REAL tree (the actual tests/ of this repo): for N = 1..8 the shards
#     are disjoint and their union is exactly an INDEPENDENT `find` -- the
#     comparison is not made with the script's own `all`;
#   - a synthetic tree with the shapes that break naive splitters: a class
#     name that is a prefix of another (`FooTest` / `FooTestExtraTest`, which
#     is exactly what Pest's `--filter` based --shard confuses), nested dirs,
#     helpers that are not `*Test.php`, a file with no weight entry;
#   - fail-safe: K outside 1..N, more shards than files, no tests at all, a
#     name that would corrupt the XML, a phpunit.xml of unexpected shape ->
#     non-zero, never an empty shard that quietly runs nothing;
#   - the generated phpunit config: heaviest file first, ONE suite, Browser
#     and Concurrency never in it;
#   - `verify` (what ran == what was assigned) and `vs-phpunit` (the universe
#     == PHPUnit's own listing) against canned logs, in both directions.
#
# RED-THEN-GREEN: TEST_SHARDS_SCRIPT points the whole case at a MUTATED copy
# of the script. The mutations the last section applies (drop the last file of
# the last shard, send a file to two shards, include Browser, skip the
# `defaultTestSuite` rewrite, count stale weights in the mean, ...) must each turn at least one assertion red
# -- that section fails the case if a mutant survives.
###############################################################################
set -uo pipefail
# shellcheck source=../lib/harness.sh
source "$(dirname "${BASH_SOURCE[0]}")/../lib/harness.sh"
test_start "test-shards.sh: shards are disjoint, cover exactly the suite, balance by weight, and refuse to guess"

REAL_SCRIPT="$REPO_ROOT/scripts/ci/test-shards.sh"
SCRIPT="${TEST_SHARDS_SCRIPT:-$REAL_SCRIPT}"
[ -f "$SCRIPT" ] || fail "script not found at $SCRIPT"
sandbox_init

# --- the REAL tree ----------------------------------------------------------------
# Independent of the script: the suite is every *Test.php under Unit and Feature.
want="$(cd "$REPO_ROOT" && find tests/Unit tests/Feature -type f -name '*Test.php' | LC_ALL=C sort)"
[ -n "$want" ] || fail "real tree: found no test files at all"
want_n="$(printf '%s\n' "$want" | wc -l | tr -d ' ')"
assert_eq "$want" "$(bash "$SCRIPT" all)" "real tree: 'all' is exactly the *Test.php files under tests/Unit and tests/Feature"

for n in 1 2 3 4 5 6 7 8; do
    got=""
    sizes=""
    for k in $(seq 1 "$n"); do
        part="$(bash "$SCRIPT" files "$k" "$n")" || { fail "real tree N=$n: shard $k failed"; continue; }
        got+="$part"$'\n'
        sizes+="$(printf '%s\n' "$part" | wc -l | tr -d ' ') "
    done
    union="$(printf '%s' "$got" | sed '/^$/d' | LC_ALL=C sort)"
    assert_eq "$want" "$union" "real tree N=$n: union of the shards == the suite (nothing dropped, nothing invented)"
    assert_eq "$want_n" "$(printf '%s\n' "$union" | sort -u | wc -l | tr -d ' ')" "real tree N=$n: no file in two shards"
    assert_eq "$want_n" "$(printf '%s' "$got" | sed '/^$/d' | wc -l | tr -d ' ')" "real tree N=$n: sizes add up to the suite ($sizes)"
    if ! bash "$SCRIPT" check "$n" >/dev/null 2>"$SANDBOX/err"; then
        fail "real tree N=$n: 'check' failed: $(cat "$SANDBOX/err")"
    fi
done

# Deterministic: two runs, and a run from another working directory, agree.
a="$(bash "$SCRIPT" files 2 4)"
b="$(cd / && bash "$SCRIPT" files 2 4)"
assert_eq "$a" "$b" "real tree: the same shard from two working directories is identical (shards share no state)"

# --- a synthetic tree ---------------------------------------------------------------
T="$SANDBOX/tree"
mkdir -p "$T/tests/Unit/Sub" "$T/tests/Feature/Deep/er" "$T/tests/Browser" "$T/tests/Concurrency"
for f in Unit/AlphaTest Unit/Sub/BetaTest Feature/FooTest Feature/FooTestExtraTest Feature/Deep/er/HeavyTest \
    Feature/ZuluTest Feature/Deep/MidTest Feature/NewlyAddedTest Unit/TinyTest Unit/Tiny2Test; do
    echo '<?php' >"$T/tests/$f.php"
done
echo '<?php' >"$T/tests/Feature/Helper.php"             # not *Test.php -> not a test file
echo '<?php' >"$T/tests/Feature/TestCaseBase.php"        # ends in Base.php
echo '<?php' >"$T/tests/Browser/LoginTest.php"           # another suite: must NEVER be sharded
echo '<?php' >"$T/tests/Concurrency/RaceTest.php"
cat >"$T/phpunit.xml" <<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<phpunit xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
         bootstrap="vendor/autoload.php"
         defaultTestSuite="Unit,Feature"
>
    <!--
        defaultTestSuite="Unit,Feature" (above), quoted in a comment as the real file does
    -->
    <testsuites>
        <testsuite name="Unit">
            <directory>tests/Unit</directory>
        </testsuite>
        <testsuite name="Feature">
            <directory>tests/Feature</directory>
        </testsuite>
        <testsuite name="Browser">
            <directory>tests/Browser</directory>
        </testsuite>
    </testsuites>
    <php>
        <env name="APP_ENV" value="testing"/>
    </php>
</phpunit>
XML
printf '# a comment\n\n100\ttests/Feature/Deep/er/HeavyTest.php\n30\ttests/Feature/Deep/MidTest.php\n4\ttests/Feature/FooTest.php\n4\ttests/Feature/FooTestExtraTest.php\n3\ttests/Unit/AlphaTest.php\n3\ttests/Unit/Sub/BetaTest.php\n2\ttests/Feature/ZuluTest.php\n1\ttests/Unit/TinyTest.php\nnot-a-number\ttests/Unit/Tiny2Test.php\n900\tstale/path/GoneTest.php\n' >"$T/weights.tsv"

syn() { TEST_SHARD_ROOT="$T" TEST_SHARD_WEIGHTS="$T/weights.tsv" bash "$SCRIPT" "$@"; }

want_syn="$(printf '%s\n' tests/Feature/Deep/MidTest.php tests/Feature/Deep/er/HeavyTest.php tests/Feature/FooTest.php \
    tests/Feature/FooTestExtraTest.php tests/Feature/NewlyAddedTest.php tests/Feature/ZuluTest.php tests/Unit/AlphaTest.php \
    tests/Unit/Sub/BetaTest.php tests/Unit/Tiny2Test.php tests/Unit/TinyTest.php | LC_ALL=C sort)"
assert_eq "$want_syn" "$(syn all)" "synthetic: only *Test.php under Unit/Feature (no helpers, no Browser, no Concurrency)"
for n in 1 2 3 4 5; do
    got="$(for k in $(seq 1 "$n"); do syn files "$k" "$n"; done | LC_ALL=C sort)"
    assert_eq "$want_syn" "$got" "synthetic N=$n: union == suite; FooTest and FooTestExtraTest each exactly once"
    syn check "$n" >/dev/null 2>&1 || fail "synthetic N=$n: check failed"
done
# Balance: the heavy file (100) runs ALONE in its shard when N=2 (the other eight files weigh far less);
# the file with no weight and the malformed weight line are still assigned.
assert_eq "tests/Feature/Deep/er/HeavyTest.php" "$(syn files 1 2 | head -1)" "synthetic N=2: shard 1 holds the heaviest file"
heavy_shard_files="$(syn files 1 2 | wc -l | tr -d ' ')"
[ "$heavy_shard_files" -le 3 ] || fail "synthetic N=2: the heavy shard also took $heavy_shard_files files -- LPT would give it at most 3"
assert_contains "$(syn files 1 2; syn files 2 2)" "tests/Feature/NewlyAddedTest.php" "synthetic: a file with no weight entry is still assigned"
assert_contains "$(syn files 1 2; syn files 2 2)" "tests/Unit/Tiny2Test.php" "synthetic: a malformed weight line does not drop the file"
syn summary 3 >"$SANDBOX/summary" 2>&1 || fail "synthetic: summary failed"
assert_eq "3" "$(grep -c '^shard ' "$SANDBOX/summary")" "synthetic N=3: summary reports every shard"

# The mean given to the two unweighted files (NewlyAddedTest, and Tiny2Test whose weight line is malformed) is
# taken over the weights of files that EXIST: (100+30+4+4+3+3+2+1)/8 = 18.375 each, so the ten files total 183.75
# -> "184". The stale 900 s entry for a deleted file must not count; if it did, the mean would be 116.3 and the
# total ~380. N=1 puts every file in one shard, so `summary 1` prints exactly that total.
assert_eq "shard 1: 10 files, ~184 s of test time" "$(syn summary 1 2>&1)" "synthetic: the weight of an unweighted file is the mean over files that exist (a stale entry for a deleted file does not shift it)"

# No weights file at all: still a valid partition (by count), and it says so.
out="$(TEST_SHARD_ROOT="$T" TEST_SHARD_WEIGHTS="$SANDBOX/nope.tsv" bash "$SCRIPT" check 3 2>&1)" || fail "no weights: check failed: $out"
assert_contains "$out" "balancing by file count only" "no weights: says it is balancing by count"

# --- the generated phpunit config ---------------------------------------------------
cfg="$SANDBOX/phpunit.shard.xml"
syn config 1 2 "$cfg" 2>/dev/null || fail "synthetic: config 1/2 failed"
assert_contains "$(cat "$cfg")" 'defaultTestSuite="Shard"' "config: defaultTestSuite points at the shard suite"
assert_eq "1" "$(grep -c 'defaultTestSuite="Unit,Feature"' "$cfg" | tr -d ' ')" "config: only the prose quote of the old value remains (inside the comment)"
assert_eq "1" "$(grep -c '<testsuite ' "$cfg" | tr -d ' ')" "config: exactly one <testsuite>"
assert_not_contains "$(cat "$cfg")" "Browser" "config: the Browser suite is gone"
assert_not_contains "$(cat "$cfg")" "tests/Concurrency" "config: Concurrency is never in a shard"
assert_contains "$(cat "$cfg")" '<env name="APP_ENV" value="testing"/>' "config: the <php> env block survives"
assert_eq "tests/Feature/Deep/er/HeavyTest.php" "$(grep -o '<file>[^<]*' "$cfg" | head -1 | sed 's/<file>//')" "config: heaviest file first (ParaTest starts files in suite order)"
assert_eq "$(syn files 1 2 | wc -l | tr -d ' ')" "$(grep -c '<file>' "$cfg" | tr -d ' ')" "config: one <file> per assigned file"
if command -v python3 >/dev/null 2>&1; then
    python3 -c 'import sys, xml.dom.minidom as m; m.parse(sys.argv[1])' "$cfg" 2>"$SANDBOX/xmlerr" || fail "config: not well-formed XML: $(cat "$SANDBOX/xmlerr")"
fi

# --- refusing to guess ----------------------------------------------------------------
refuses() { # NAME -- ARGS... : must exit non-zero and say something
    local name="$1"
    shift
    local out rc
    out="$("$@" 2>&1)"
    rc=$?
    [ "$rc" -ne 0 ] || fail "$name: expected a non-zero exit, got 0 (output: $out)"
    [ -n "$out" ] || fail "$name: failed silently"
}
refuses "K above N" syn files 3 2
refuses "K zero" syn files 0 2
refuses "N zero" syn files 1 0
refuses "K not a number" syn files x 2
refuses "N not a number" syn check 2x
refuses "more shards than files (the last shard is empty)" syn files 11 11
refuses "check with more shards than files" syn check 11
refuses "unknown subcommand" syn frobnicate
refuses "no tests under the directories" env TEST_SHARD_ROOT="$SANDBOX" TEST_SHARD_DIRS="nowhere" bash "$SCRIPT" all
mkdir -p "$SANDBOX/emptytree/tests/Unit"
refuses "a tree with no test files" env TEST_SHARD_ROOT="$SANDBOX/emptytree" TEST_SHARD_DIRS="tests/Unit" bash "$SCRIPT" all
mkdir -p "$SANDBOX/badname/tests/Unit"
echo '<?php' >"$SANDBOX/badname/tests/Unit/Has Space Test.php"
refuses "a file name with whitespace" env TEST_SHARD_ROOT="$SANDBOX/badname" TEST_SHARD_DIRS="tests/Unit" bash "$SCRIPT" all
mkdir -p "$SANDBOX/badname2/tests/Unit"
echo '<?php' >"$SANDBOX/badname2/tests/Unit/A&BTest.php"
refuses "a file name with an XML metacharacter" env TEST_SHARD_ROOT="$SANDBOX/badname2" TEST_SHARD_DIRS="tests/Unit" bash "$SCRIPT" all

# phpunit.xml in a shape we do not recognise: config must fail AND leave no half-written file.
cp -r "$T" "$SANDBOX/oddtree"
sed -i 's#<testsuites>#<testsuites foo="1">#' "$SANDBOX/oddtree/phpunit.xml"
out="$(TEST_SHARD_ROOT="$SANDBOX/oddtree" TEST_SHARD_WEIGHTS="$T/weights.tsv" bash "$SCRIPT" config 1 2 "$SANDBOX/odd.xml" 2>&1)" && fail "odd phpunit.xml: config succeeded"
[ ! -e "$SANDBOX/odd.xml" ] || fail "odd phpunit.xml: a half-written config was left behind"
assert_contains "$out" "unexpected shape" "odd phpunit.xml: says why"

# --- verify: what RAN == what was ASSIGNED ----------------------------------------------
mkjunit() { # OUT FILE... : a minimal JUnit log with one testcase per class
    local out="$1"
    shift
    {
        echo '<?xml version="1.0"?><testsuites><testsuite name="">'
        local f cls
        for f in "$@"; do
            cls="$(printf '%s' "${f%.php}" | sed 's#^tests/#Tests\\#; s#/#\\#g')"
            printf '  <testcase name="test_x" class="%s" classname="x" file="Display Name" line="0" assertions="1" time="1.500"/>\n' "$cls"
        done
        echo '</testsuite></testsuites>'
    } >"$out"
}
# shard 2 of 2 holds nine files; shard 1 holds only the heavy one (dropping "one of one" would leave
# an empty log, which is refused for another reason and would hide a blind `missing` check).
mapfile -t shard2 < <(syn files 2 2)
[ "${#shard2[@]}" -ge 3 ] || fail "fixture: shard 2/2 has only ${#shard2[@]} files"
mkjunit "$SANDBOX/ok.xml" "${shard2[@]}"
out="$(syn verify 2 2 "$SANDBOX/ok.xml" 2>&1)" || fail "verify: a log matching the assignment was rejected: $out"
mkjunit "$SANDBOX/short.xml" "${shard2[@]:1}"
refuses "verify: an assigned file that never ran" syn verify 2 2 "$SANDBOX/short.xml"
mkjunit "$SANDBOX/over.xml" "${shard2[@]}" tests/Feature/Deep/er/HeavyTest.php
refuses "verify: a file ran that belongs to another shard (config ignored / shards overlap)" syn verify 2 2 "$SANDBOX/over.xml"
refuses "verify: a missing log" syn verify 2 2 "$SANDBOX/does-not-exist.xml"
echo '<testsuites></testsuites>' >"$SANDBOX/emptylog.xml"
refuses "verify: a log with no testcases" syn verify 2 2 "$SANDBOX/emptylog.xml"
# `times` aggregates per file and sorts slowest first (the weights file format).
{
    echo '<testsuites>'
    echo '<testcase name="a" class="Tests\Feature\SlowTest" time="2.000"/>'
    echo '<testcase name="b" class="Tests\Feature\SlowTest" time="3.000"/>'
    echo '<testcase name="c" class="Tests\Unit\QuickTest" time="0.500"/>'
    echo '</testsuites>'
} >"$SANDBOX/times.xml"
assert_eq "$(printf '5.000\ttests/Feature/SlowTest.php\n0.500\ttests/Unit/QuickTest.php')" "$(syn times "$SANDBOX/times.xml")" "times: seconds summed per file, slowest first, class -> path"

# --- vs-phpunit: the universe == PHPUnit's own listing -----------------------------------
mklist() { # OUT FILE... : looks like `php artisan test --list-tests`
    local out="$1"
    shift
    {
        echo
        echo "  The following tests are available:"
        echo
        local f cls
        for f in "$@"; do
            cls="$(printf '%s' "${f%.php}" | sed 's#^tests/#Tests\\#; s#/#\\#g')"
            printf ' - %s::test_one\n - %s::test_two\n' "$cls" "$cls"
        done
    } >"$out"
}
mapfile -t all_syn < <(syn all)
mklist "$SANDBOX/list-ok.txt" "${all_syn[@]}"
out="$(syn vs-phpunit "$SANDBOX/list-ok.txt" 2>&1)" || fail "vs-phpunit: an identical listing was rejected: $out"
mklist "$SANDBOX/list-missing.txt" "${all_syn[@]:1}"
refuses "vs-phpunit: a file the shards would run but PHPUnit does not list" syn vs-phpunit "$SANDBOX/list-missing.txt"
mklist "$SANDBOX/list-extra.txt" "${all_syn[@]}" tests/Feature/SurpriseTest.php
refuses "vs-phpunit: a class PHPUnit runs that no shard would" syn vs-phpunit "$SANDBOX/list-extra.txt"
refuses "vs-phpunit: an empty listing" syn vs-phpunit "$SANDBOX/does-not-exist.txt"
echo 'nothing useful' >"$SANDBOX/list-junk.txt"
refuses "vs-phpunit: a listing in a format we cannot read" syn vs-phpunit "$SANDBOX/list-junk.txt"

# --- `check` itself must notice a fault in the splitter -----------------------------------
# `check` is the in-CI proof (every shard runs it before spending minutes). A check that cannot
# fail proves nothing, so build faulty copies of THIS script and require `check` to refuse them.
DROP_SED='s|out="$(assign "$n" \| awk -F.\\t. -v k="$k" .$1 == k { print $2 }.)"|&; [ "$k" -eq "$n" ] \&\& out="$(printf "%s\\n" "$out" \| head -n -1)"|'
OVERLAP_SED='s|printf "%d\\t%s\\t%.3f\\n", best, f\[i\], wt\[i\]|printf "%d\\t%s\\t%.3f\\n", best, f[i], wt[i]; if (best != 1 \&\& !dup++) printf "1\\t%s\\t%.3f\\n", f[i], wt[i]|'
make_fault() { # NAME SED-EXPR -> $SANDBOX/fault-NAME.sh (must differ from the script, must parse)
    sed -e "$2" "$SCRIPT" >"$SANDBOX/fault-$1.sh"
    cmp -s "$SANDBOX/fault-$1.sh" "$SCRIPT" && fail "fault $1: the sed expression changed nothing (stale)"
    bash -n "$SANDBOX/fault-$1.sh" 2>/dev/null || fail "fault $1: does not parse"
}
faulty_check() { TEST_SHARD_ROOT="$REPO_ROOT" TEST_SHARD_WEIGHTS="$REPO_ROOT/scripts/ci/test-shard-weights.tsv" bash "$SANDBOX/fault-$1.sh" check 3 2>&1; }
make_fault drop "$DROP_SED"
out="$(faulty_check drop)" && fail "check passed a splitter that DROPS the last file of the last shard: $out"
assert_contains "$out" "NO shard" "check names a dropped file"
make_fault overlap "$OVERLAP_SED"
out="$(faulty_check overlap)" && fail "check passed a splitter that sends a file to TWO shards: $out"
assert_contains "$out" "overlap" "check names an overlap"

# --- red-then-green: mutants of the script must be caught ---------------------------------
# Only when running against the real script (a mutant run must not spawn further mutants).
# Equivalent mutants are deliberately absent: dropping `K <= N` changes nothing, because the
# EMPTY-shard guard fires on the same input.
if [ -z "${TEST_SHARDS_SCRIPT:-}" ]; then
    survived=()
    run_mutant() { # NAME SED-EXPR
        local name="$1" expr="$2" m="$SANDBOX/mutant-$1.sh"
        sed -e "$expr" "$REAL_SCRIPT" >"$m"
        if cmp -s "$m" "$REAL_SCRIPT"; then
            fail "mutant $name: the sed expression changed nothing (stale mutation)"
            return
        fi
        if ! bash -n "$m" 2>/dev/null; then
            fail "mutant $name: does not even parse (a mutation must be a plausible bug, not a syntax error)"
            return
        fi
        # the mutant lives in the sandbox, so point it at the real tree and weights explicitly
        if TEST_SHARDS_SCRIPT="$m" TEST_SHARD_ROOT="$REPO_ROOT" TEST_SHARD_WEIGHTS="$REPO_ROOT/scripts/ci/test-shard-weights.tsv" bash "${BASH_SOURCE[0]}" >/dev/null 2>&1; then
            survived+=("$name")
        fi
    }
    run_mutant drops-last-file "$DROP_SED"                       # the last shard silently loses its last file
    run_mutant overlap "$OVERLAP_SED"                            # a file is also handed to shard 1
    run_mutant includes-browser 's|DIRS="${TEST_SHARD_DIRS:-tests/Unit tests/Feature}"|DIRS="${TEST_SHARD_DIRS:-tests/Unit tests/Feature tests/Browser}"|'
    run_mutant widens-suffix "s|-name '\*Test.php'|-name '*.php'|"   # helpers become "tests"
    run_mutant keeps-default-suite 's|sub(/defaultTestSuite="\[^"\]\*"/, "defaultTestSuite=\\"Shard\\"", line); dflt++|dflt++|'
    run_mutant check-blind '/^cmd_check() {/,/^}/ s|\[ -z "$missing" \] \|\| die|true \|\| die|'   # `check` stops looking for lost files
    run_mutant mean-counts-stale-entries 's/if (p in inu && w\[p\] > 0)/if (w[p] > 0)/'   # a deleted file's weight inflates the mean
    run_mutant empty-shard-ok 's|\[ -n "$out" \] \|\| die "shard $k of $n would be EMPTY[^"]*"|true|'
    run_mutant verify-ignores-extra 's|\[ -z "$extra" \] \|\| die "shard $k/$n: ran but NOT assigned|true \|\| die "shard $k/$n: ran but NOT assigned|'
    run_mutant verify-ignores-missing 's|\[ -z "$missing" \] \|\| die "shard $k/$n: assigned but NOT run|true \|\| die "shard $k/$n: assigned but NOT run|'
    run_mutant vs-phpunit-one-way 's|\[ -z "$only_phpunit" \] \|\| die|true \|\| die|'
    run_mutant vs-phpunit-other-way 's|\[ -z "$only_find" \] \|\| die|true \|\| die|'
    if [ "${#survived[@]}" -gt 0 ]; then
        fail "mutants that this case did NOT catch (the proof is not red-then-green): ${survived[*]}"
    fi
fi

test_finish
