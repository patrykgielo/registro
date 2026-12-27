#!/bin/bash
###############################################################################
# Pins: the WIRING of .github/workflows/test.yml after the PHPUnit suite was
# sharded (case 54 pins the splitter; this pins what the YAML does with it).
#
# THE RISKS, each with its own assertions below:
#   1. The gate. `PHPUnit Tests` is the one name branch protection will
#      require. It must pass only when lint, the migration smoke AND every
#      shard succeeded -- a skipped or cancelled shard is NOT a pass -- and it
#      must be skipped (never red, never green-by-running) on a docs-only PR.
#      The gate's real `run:` script is extracted from the YAML and EXECUTED
#      over the whole truth table; the real `if:` expressions are evaluated
#      over (changes.result x run_tests x cancelled).
#   2. Issue #330's rule, to the letter: tests are skipped ONLY when `changes`
#      succeeded AND said false. Every work job and the gate carry the SAME
#      expression, so no job can run (or skip) on its own terms.
#   3. N cannot disagree with the matrix: the shard divisor is
#      `strategy.job-total` and the position `strategy.job-index`; no number
#      is typed anywhere a shard count could drift from the matrix list.
#   4. Nothing was dropped from the old job: the full suite (no --group /
#      --exclude-group / --testsuite), real MySQL 8.0 (same image tag as
#      docker-compose.prod.yml) and the same env, pinned action SHAs,
#      persist-credentials false, minimal permissions, the concurrency group.
#
# RED-THEN-GREEN: TEST_WORKFLOW_FILE points the checker at a MUTATED copy; the
# last section applies several plausible mistakes and fails the case if any
# survives. Needs python3 with PyYAML (present on the runners and in WSL).
###############################################################################
set -uo pipefail
# shellcheck source=../lib/harness.sh
source "$(dirname "${BASH_SOURCE[0]}")/../lib/harness.sh"
test_start "test.yml: the PHPUnit Tests gate, the #330 skip rule and the shard wiring"
sandbox_init

REAL_WORKFLOW="$REPO_ROOT/.github/workflows/test.yml"
WORKFLOW="${TEST_WORKFLOW_FILE:-$REAL_WORKFLOW}"
COMPOSE_PROD="$REPO_ROOT/docker-compose.prod.yml"
[ -f "$WORKFLOW" ] || fail "workflow not found at $WORKFLOW"
if ! python3 -c 'import yaml' 2>/dev/null; then
    echo "SKIP: python3 with PyYAML is required for this case" >&2
    fail "python3 + PyYAML not available"
    test_finish
    exit $?
fi

cat >"$SANDBOX/check.py" <<'PY'
import os, re, subprocess, sys, yaml

path, compose_path = sys.argv[1], sys.argv[2]
doc = yaml.safe_load(open(path))
# PyYAML reads the bare key `on` as the boolean True.
triggers = doc.get("on", doc.get(True))
jobs = doc["jobs"]
problems = []


def bad(msg):
    problems.append(msg)


CANON = "${{ !cancelled() && (needs.changes.result != 'success' || needs.changes.outputs.run_tests != 'false') }}"
WORK = ["lint", "migrate-smoke", "shards", "tests-gate"]

# --- triggers / concurrency ---------------------------------------------------------
if set(triggers) != {"workflow_dispatch", "pull_request"}:
    bad("triggers changed: %r" % sorted(triggers))
elif (triggers["pull_request"] or {}).get("branches") != ["develop"]:
    bad("pull_request must target develop only: %r" % triggers["pull_request"])
if doc.get("concurrency", {}).get("cancel-in-progress") is not True or \
        "github.event.pull_request.number || github.run_id" not in doc["concurrency"].get("group", ""):
    bad("the concurrency group (keyed on the PR number, falling back to run_id) was changed")

# --- the gate -----------------------------------------------------------------------
gates = [k for k, j in jobs.items() if j.get("name") == "PHPUnit Tests"]
if gates != ["tests-gate"]:
    bad("exactly one job must be named 'PHPUnit Tests' (the required-check name); found %r" % gates)
for k in WORK:
    if k not in jobs:
        bad("job %s is missing" % k)
        continue
    if jobs[k].get("if") != CANON:
        bad("job %s: its `if:` differs from the #330 expression: %r" % (k, jobs[k].get("if")))
gate = jobs.get("tests-gate", {})
if set(gate.get("needs", [])) != {"changes", "lint", "migrate-smoke", "shards"}:
    bad("the gate must need exactly changes, lint, migrate-smoke, shards: %r" % gate.get("needs"))
for k in ("lint", "migrate-smoke", "shards"):
    if jobs.get(k, {}).get("needs") != "changes":
        bad("job %s must `needs: changes` (the skip decision)" % k)


def run_if(changes_result, run_tests, cancelled):
    """Evaluate the real `if:` text of the gate with the three inputs it reads."""
    expr = gate["if"].strip()
    expr = re.sub(r"^\$\{\{|\}\}$", "", expr).strip()
    expr = expr.replace("!cancelled()", "(not CANCELLED)")
    expr = expr.replace("&&", " and ").replace("||", " or ")
    expr = re.sub(r"!=", " != ", expr)
    expr = expr.replace("needs.changes.outputs.run_tests", "RUN_TESTS").replace("needs.changes.result", "CHANGES")
    return bool(eval(expr, {"__builtins__": {}}, {"CANCELLED": cancelled, "CHANGES": changes_result, "RUN_TESTS": run_tests}))


# (changes.result, run_tests output, workflow cancelled) -> does the job run?
TABLE = [
    ("success", "false", False, False),   # docs only -> skipped, exactly as before
    ("success", "true", False, True),
    ("success", "", False, True),         # classifier output unreadable -> run the tests
    ("failure", "", False, True),         # classifier crashed -> run the tests
    ("failure", "false", False, True),    # a failed job's output is never trusted
    ("cancelled", "", False, True),
    ("skipped", "", False, True),
    ("success", "false", True, False),    # workflow cancelled -> nothing starts
    ("success", "true", True, False),
]
for changes_result, run_tests, cancelled, want in TABLE:
    if gate:
        got = run_if(changes_result, run_tests, cancelled)
        if got != want:
            bad("if: (changes=%s run_tests=%r cancelled=%s) -> runs=%s, want %s" % (changes_result, run_tests, cancelled, got, want))

# The gate's own script, executed. (lint, migrate-smoke, shards) -> exit code.
steps = gate.get("steps", [])
script = next((s["run"] for s in steps if "run" in s), None)
if script is None:
    bad("the gate has no run step")
else:
    envmap = {}
    for s in steps:
        for key, val in (s.get("env") or {}).items():
            m = re.fullmatch(r"\$\{\{ needs\.([a-z-]+)\.result \}\}", str(val))
            if m:
                envmap[key] = m.group(1)
    want_jobs = {"lint", "migrate-smoke", "shards"}
    if set(envmap.values()) != want_jobs | {"changes"}:
        bad("the gate script must read the result of changes, lint, migrate-smoke and shards: %r" % envmap)
    results = ["success", "failure", "cancelled", "skipped", ""]
    for lint in results:
        for smoke in results:
            for shards in results:
                env = {"PATH": os.environ["PATH"]}
                given = {"lint": lint, "migrate-smoke": smoke, "shards": shards, "changes": "success"}
                for var, job in envmap.items():
                    env[var] = given[job]
                rc = subprocess.run(["bash", "-c", script], env=env, capture_output=True).returncode
                want_rc = 0 if (lint == smoke == shards == "success") else 1
                if rc != want_rc:
                    bad("gate script: lint=%r smoke=%r shards=%r -> exit %d, want %d" % (lint, smoke, shards, rc, want_rc))
    # a failed or unreadable `changes` job must not, by itself, fail the gate (as before)
    env = {"PATH": os.environ["PATH"]}
    for var, job in envmap.items():
        env[var] = {"changes": "failure"}.get(job, "success")
    if subprocess.run(["bash", "-c", script], env=env, capture_output=True).returncode != 0:
        bad("gate script: a failed `changes` job with green work jobs must still pass (the tests did run)")

# --- the shards -----------------------------------------------------------------------
sh = jobs.get("shards", {})
strategy = sh.get("strategy", {})
if strategy.get("fail-fast") is not False:
    bad("shards: fail-fast must be false (every shard reports)")
matrix = strategy.get("matrix", {})
if list(matrix) != ["shard"] or not isinstance(matrix.get("shard"), list) or len(matrix["shard"]) < 2:
    bad("shards: matrix must be a single `shard:` list of at least two entries: %r" % matrix)
shard_steps = sh.get("steps", [])
for s in shard_steps:
    env = s.get("env") or {}
    if "SHARD_TOTAL" in env and env["SHARD_TOTAL"] != "${{ strategy.job-total }}":
        bad("shards: step %r: SHARD_TOTAL must be ${{ strategy.job-total }}, is %r" % (s.get("name"), env["SHARD_TOTAL"]))
    if "SHARD_JOB_INDEX" in env and env["SHARD_JOB_INDEX"] != "${{ strategy.job-index }}":
        bad("shards: step %r: SHARD_JOB_INDEX must be ${{ strategy.job-index }}, is %r" % (s.get("name"), env["SHARD_JOB_INDEX"]))
    for m in re.finditer(r"test-shards\.sh\s+\w[\w-]*\s+([^\n|;&]*)", s.get("run", "")):
        for tok in m.group(1).split():
            if re.fullmatch(r'"?\d+"?', tok):
                bad("shards: step %r passes a literal number to test-shards.sh: %r" % (s.get("name"), m.group(0)))
with_total = [s.get("name") for s in shard_steps if (s.get("env") or {}).get("SHARD_TOTAL")]
for needed in ("Check the shard split", "Run PHPUnit shard", "Verify this shard ran exactly its files"):
    if needed not in with_total:
        bad("shards: step %r must take SHARD_TOTAL from strategy.job-total" % needed)
if "strategy.job-index" not in str([(s.get("env") or {}) for s in shard_steps]):
    bad("shards: the shard position must come from strategy.job-index")
steps_text = {s.get("name", ""): s for s in sh.get("steps", [])}
run = steps_text.get("Run PHPUnit shard", {})
cmd = run.get("run", "")
if "php artisan test --parallel" not in cmd or "--configuration=phpunit.shard.xml" not in cmd:
    bad("shards: the test command must be `php artisan test --parallel --configuration=phpunit.shard.xml ...`")
for forbidden in ("--exclude-group", "--group", "--testsuite", "--filter"):
    if forbidden in cmd:
        bad("shards: %s would silently shrink the suite (slow tests must run in CI)" % forbidden)
want_env = {"DB_CONNECTION": "mysql", "DB_HOST": "127.0.0.1", "DB_PORT": 3306, "DB_DATABASE": "registro_test",
            "DB_USERNAME": "root", "DB_PASSWORD": "secret", "QUEUE_CONNECTION": "sync", "CACHE_DRIVER": "array",
            "CACHE_STORE": "array", "SESSION_DRIVER": "array", "MAIL_MAILER": "array"}
for k, v in want_env.items():
    if (run.get("env") or {}).get(k) != v:
        bad("shards: env %s must be %r, is %r" % (k, v, (run.get("env") or {}).get(k)))
for needed in ("Check the shard split", "Verify this shard ran exactly its files", "Build frontend assets"):
    if needed not in steps_text:
        bad("shards: step %r is missing" % needed)
# The timing upload is diagnostics only. upload-artifact v4+ is immutable per (run_id, name), and
# "Re-run failed jobs" keeps the run_id: without the attempt in the name a re-run shard 409s, and
# without continue-on-error that turns the shard red for a reason that has nothing to do with tests.
up = steps_text.get("Upload per-file timings", {})
if not up:
    bad("shards: the 'Upload per-file timings' step is missing")
else:
    art = (up.get("with") or {}).get("name", "")
    if "github.run_attempt" not in art or "matrix.shard" not in art:
        bad("shards: the timing artifact name must contain both github.run_attempt and matrix.shard (re-run collision): %r" % art)
    if up.get("continue-on-error") is not True:
        bad("shards: the timing upload must be `continue-on-error: true` (advisory data must never fail a shard)")
names = [s.get("name") for s in shard_steps]
if "Check the shard split" in names and "Run PHPUnit shard" in names and names.index("Check the shard split") > names.index("Run PHPUnit shard"):
    bad("shards: the split must be proven BEFORE the tests run")

# --- engines: the same image tags as production ----------------------------------------
compose = open(compose_path).read()
prod_mysql = re.search(r"^\s{2}mysql:\s*\n(?:\s{4}.*\n)*?\s{4}image:\s*(\S+)", compose, re.M)
prod_redis = re.search(r"^\s{2}redis:\s*\n(?:\s{4}.*\n)*?\s{4}image:\s*(\S+)", compose, re.M)
for k in ("migrate-smoke", "shards"):
    svc = jobs.get(k, {}).get("services", {})
    if prod_mysql and svc.get("mysql", {}).get("image") != prod_mysql.group(1):
        bad("%s: mysql image %r != docker-compose.prod.yml %r" % (k, svc.get("mysql", {}).get("image"), prod_mysql.group(1)))
    # Redis: the migration smoke needs it (.env.example queues on redis); the shards run with
    # CACHE/QUEUE/SESSION array/sync and carry none -- but if one is ever added back it must be
    # production's tag, not a drifted one.
    if k == "migrate-smoke" and "redis" not in svc:
        bad("migrate-smoke: the redis service is missing")
    if prod_redis and "redis" in svc and svc["redis"].get("image") != prod_redis.group(1):
        bad("%s: redis image %r != docker-compose.prod.yml %r" % (k, svc["redis"].get("image"), prod_redis.group(1)))
    if svc.get("mysql", {}).get("env", {}).get("MYSQL_DATABASE") != "registro_test":
        bad("%s: MYSQL_DATABASE must stay registro_test" % k)
if not prod_mysql:
    bad("could not read the mysql image out of docker-compose.prod.yml (test needs updating)")

# --- supply chain / least privilege ------------------------------------------------------
for k, j in jobs.items():
    if "permissions" not in j:
        bad("job %s has no explicit permissions" % k)
    for s in j.get("steps", []):
        u = s.get("uses")
        if u and not re.fullmatch(r"[\w./-]+@[0-9a-f]{40}", u):
            bad("job %s: action not pinned to a full commit SHA: %s" % (k, u))
        if u and u.startswith("actions/checkout") and (s.get("with") or {}).get("persist-credentials") is not False:
            bad("job %s: checkout without persist-credentials: false" % k)
    if j.get("permissions") not in ({}, {"contents": "read"}):
        bad("job %s: permissions wider than contents: read: %r" % (k, j.get("permissions")))
for k in ("lint", "migrate-smoke", "shards", "tests-gate", "changes"):
    if "timeout-minutes" not in jobs.get(k, {}):
        bad("job %s has no timeout-minutes" % k)

print("\n".join(problems))
PY

check_workflow() { python3 "$SANDBOX/check.py" "$1" "$COMPOSE_PROD" 2>&1; }

out="$(check_workflow "$WORKFLOW")"
if [ -n "$out" ]; then
    while IFS= read -r line; do fail "$line"; done <<<"$out"
fi

# --- red-then-green: plausible mistakes must be caught ----------------------------------------
if [ -z "${TEST_WORKFLOW_FILE:-}" ]; then
    survived=()
    mutant() { # NAME SED-EXPR (applied to a copy of the real workflow)
        local name="$1" m="$SANDBOX/mutant-$1.yml"
        sed -e "$2" "$REAL_WORKFLOW" >"$m"
        if cmp -s "$m" "$REAL_WORKFLOW"; then
            fail "mutant $name: the sed expression changed nothing (stale)"
            return
        fi
        local why
        why="$(check_workflow "$m")"
        if [ -z "$why" ]; then
            survived+=("$name")
        elif [ -n "${MUTANT_VERBOSE:-}" ]; then
            echo "mutant $name caught: $(printf '%s\n' "$why" | head -1)" >&2
        fi
    }
    # the gate's own skip rule loosened: docs-only detection now also skips on a FAILED classifier
    mutant skip-on-failed-classifier "/^  tests-gate:/,\$ s|needs.changes.result != 'success' \\|\\| ||"
    # a lint job that runs on its own terms
    mutant lint-own-if "/^  lint:/,/^  migrate-smoke:/ s|^    if: .*|    if: \${{ always() }}|"
    # a skipped / cancelled shard read as OK: the gate script accepts anything but `failure`
    mutant gate-accepts-skipped 's|if \[ "${pair#\*:}" != "success" \]|if [ "${pair#*:}" = "failure" ]|'
    # the gate forgets the migration smoke
    mutant gate-forgets-smoke 's|"lint:${LINT}" "migrate-smoke:${SMOKE}" "shards:${SHARDS}"|"lint:${LINT}" "shards:${SHARDS}"|'
    # one red shard cancels its siblings
    mutant fail-fast-on "/^  shards:/,/^  tests-gate:/ s|fail-fast: false|fail-fast: true|"
    # a typed shard count that can drift from the matrix
    mutant literal-divisor "s|SHARD_TOTAL: \${{ strategy.job-total }}|SHARD_TOTAL: 4|"
    # the slow group quietly excluded
    mutant excludes-slow 's|php artisan test --parallel --configuration=phpunit.shard.xml|php artisan test --parallel --exclude-group=slow --configuration=phpunit.shard.xml|'
    # MariaDB back in (the 2026-08-15 incident)
    mutant mariadb "/^  shards:/,/^  tests-gate:/ s|image: mysql:8.0|image: mariadb:10.11|"
    # the re-run collision: the artifact name loses the attempt, so "Re-run failed jobs" uploads the same name twice
    mutant artifact-without-attempt 's|shard-times-attempt-\${{ github.run_attempt }}-shard-|shard-times-|'
    # a failed diagnostics upload is allowed to fail the shard
    mutant upload-can-fail-shard '/^      - name: Upload per-file timings/,/^  tests-gate:/ {/^        continue-on-error: true$/d}'
    # the smoke job's Redis drifts from production's tag (the shards carry none, so this is the one that is pinned)
    mutant redis-tag-drift "/^  migrate-smoke:/,/^  shards:/ s|image: redis:7.2-alpine|image: redis:7.0-alpine|"
    # a mutable action tag instead of a SHA
    mutant unpinned-action "0,/actions\\/checkout@[0-9a-f]\\{40\\}  # v4.2.2/ s|actions/checkout@[0-9a-f]\\{40\\}  # v4.2.2|actions/checkout@v4|"
    # the gate renamed (branch protection would wait forever for the old name)
    mutant gate-renamed "s|name: PHPUnit Tests|name: PHPUnit Tests (gate)|"
    if [ "${#survived[@]}" -gt 0 ]; then
        fail "mutants that this case did NOT catch (the proof is not red-then-green): ${survived[*]}"
    fi
fi

test_finish
