#!/bin/bash
# scripts/metrics/*.py on tiny synthetic inputs: fake transcripts, a fake pull-request list
# served by a fake `gh`, and throwaway git repositories. Every number asserted here can be
# worked out by hand from the fixtures below. Nothing real is read and nothing leaves the box.

source "$(dirname "${BASH_SOURCE[0]}")/../lib/harness.sh"

test_start "metrics scripts compute the expected values on synthetic data"
sandbox_init

METRICS="$REPO_ROOT/scripts/metrics"
export TZ=UTC GIT_CONFIG_GLOBAL=/dev/null GIT_CONFIG_NOSYSTEM=1
FIX="$SANDBOX/fix"
T="$SANDBOX/transcripts"
export FIX
mkdir -p "$FIX" "$T" "$SANDBOX/empty"

# ---------------------------------------------------------------- transcripts
# Session aaaaaaaa, 10 January (UTC):
#   implementation agent 10:00-10:54 (three 18-minute shell calls: tests, sleep, ls)
#   review agent         10:36-10:54
#   then nothing until a person writes again at 11:12 (18-minute wait), work to 11:18
#   plus one 40-minute hung call, and on 12 January one "fix round" agent (10:00-10:18)
# Session bbbbbbbb, 11 January: one research agent, 10:00-10:18.
python3 - "$T" <<'PY'
import json, os, sys
from datetime import datetime, timezone
root = sys.argv[1]

def at(day, clock):
    return "2026-01-%02dT%s:00Z" % (day, clock)

def person(day, clock, text):
    return {"type": "user", "timestamp": at(day, clock), "message": {"content": text}}

def agent(day, clock, msg, *blocks, **usage):
    message = {"id": msg, "model": "m", "content": list(blocks) or [{"type": "text", "text": "ok"}]}
    if usage:
        message["usage"] = usage
    return {"type": "assistant", "timestamp": at(day, clock), "message": message}

def call(key, command):
    return {"type": "tool_use", "id": key, "name": "Bash", "input": {"command": command, "description": key}}

def result(day, clock, key):
    return {"type": "user", "timestamp": at(day, clock), "message": {"content": [{"type": "tool_result", "tool_use_id": key}]}}

def cost(usd):
    start = int(datetime(2026, 1, 10, 10, tzinfo=timezone.utc).timestamp() * 1000)
    return {"type": "cost-state", "startTime": start, "totalCostUSD": usd}

def write(path, records):
    os.makedirs(os.path.dirname(path), exist_ok=True)
    with open(path, "w") as handle:
        for record in records:
            handle.write(json.dumps(record) + "\n")

def sub(session, name, agent_type, description, records):
    write("%s/%s/subagents/agent-%s.jsonl" % (root, session, name), records)
    with open("%s/%s/subagents/agent-%s.meta.json" % (root, session, name), "w") as handle:
        json.dump({"agentType": agent_type, "description": description}, handle)

def steady(day):
    return [person(day, "10:00", "go")] + [agent(day, "10:%02d" % m, "s%d" % m) for m in range(3, 19, 3)]

write(root + "/aaaaaaaa-1.jsonl", [
    person(10, "10:00", "start the work"),
    agent(10, "10:01", "m1"),
    cost(5.0),
    person(10, "10:02", "<system-reminder>written by the harness</system-reminder>"),
    person(10, "11:12", "carry on"),
    agent(10, "11:15", "m2"),
    agent(10, "11:18", "m3"),
    person(12, "10:00", "later"),
    agent(12, "10:03", "m4"),
    cost(9.0),
])
sub("aaaaaaaa-1", "a1", "laravel-senior-architect", "build the thing", [
    person(10, "10:00", "build it"),
    agent(10, "10:00", "a1", call("t1", "docker compose exec -T app php artisan test"), output_tokens=1000000),
    result(10, "10:18", "t1"),
    agent(10, "10:18", "a2", call("t2", "sleep 60")),
    result(10, "10:36", "t2"),
    agent(10, "10:36", "a3", call("t3", "ls")),
    result(10, "10:54", "t3"),
    agent(10, "10:54", "a4", call("t4", "cat big")),
    result(10, "11:34", "t4"),
])
sub("aaaaaaaa-1", "b2", "code-reviewer", "review it",
    [person(10, "10:36", "review")] + [agent(10, "10:%02d" % m, "b%d" % m) for m in range(39, 55, 3)])
sub("aaaaaaaa-1", "c3", "laravel-senior-architect", "fix round 2", steady(12))
write(root + "/bbbbbbbb-2.jsonl", [person(11, "10:00", "look something up")])
sub("bbbbbbbb-2", "d4", "Explore", "find it", steady(11))
PY

ONE=(--transcripts "$T" --exclude-session bbbbbbbb)

# every read-only review role counts as review, the current ones and the retired ones
for role in code-reviewer ui-quality-reviewer agent-security-audit-specialist devops-engineer frontend-quality-auditor; do
    got="$(METRICS_DIR="$METRICS" ROLE="$role" python3 -c 'import os, sys; sys.path.insert(0, os.environ["METRICS_DIR"]); import sessions; print(sessions.subagent_category(os.environ["ROLE"], "", ""))' 2>&1)"
    assert_eq "review" "$got" "category of $role"
done

out="$(python3 "$METRICS/agent_time.py" "${ONE[@]}" --until 2026-01-11 2>/dev/null)" || fail "agent_time.py failed"
assert_contains "$out" "subagent runs: 2 busy sum h: 1.2" "subagent runs and busy time"
assert_contains "$out" "implementation   n=  1 busy=   0.9h  75.0%" "implementation share"
assert_contains "$out" "out= 1.00M" "output tokens"
assert_contains "$out" "sub laravel-senior-architect 40 min Bash" "hung call reported as anomaly"
assert_contains "$out" "tests/gates    0.3h n=   1" "long test call"
assert_contains "$out" "== concurrency, all sessions together: {1: '0.6h 67%', 2: '0.3h 33%'} avg 1.33" "concurrency"
assert_contains "$out" "owner gaps <1h: n 1 sum h 0.3 median min 18.0" "wait ended by a person"
assert_contains "$out" "2026-01-10 busy=  1.0" "per-day busy time"
assert_contains "$out" "own<1h= 0.3" "per-day wait for a decision"
assert_contains "$out" "agents working at once, average: 1.33 (one agent: 67% of the time)" "indicator: concurrency"
assert_contains "$out" "share of subagent time waiting for tests: 50%" "indicator: waiting for tests"
assert_contains "$out" "short waits for a decision: 18 min per hour of work" "indicator: waiting for a decision"
assert_contains "$out" 'cost total $ 5' "cost as of the cut-off"

out="$(python3 "$METRICS/agent_time.py" "${ONE[@]}" 2>/dev/null)" || fail "agent_time.py without --until failed"
assert_contains "$out" "subagent runs: 3 busy sum h: 1.5" "without --until the later agent counts"
assert_contains "$out" "fix_round        n=  1" "fix round recognised from the description"
assert_contains "$out" 'cost total $ 9' "without --until the later cost counts"

out="$(python3 "$METRICS/agent_time.py" "${ONE[@]}" --since 2026-01-12 2>/dev/null)" || fail "agent_time.py --since failed"
assert_contains "$out" "subagent runs: 1 busy sum h: 0.3" "--since drops what came before"
assert_contains "$out" "cost total n/a" "cost cannot be cut at --since"

out="$(python3 "$METRICS/agent_time.py" --transcripts "$T" --until 2026-01-11 2>/dev/null)"
assert_contains "$out" "subagent runs: 3 busy sum h: 1.5" "both sessions when nothing is excluded"

out="$(python3 "$METRICS/sessions.py" "${ONE[@]}" --until 2026-01-11 --json-out "$SANDBOX/data.json" 2>/dev/null)" || fail "sessions.py failed"
assert_contains "$out" "aaaaaaaa 2026-01-10..2026-01-10 prompts=   2 subs=  2 main_busy=    0.1h all_busy=    1.0h sub_sum=    1.2h sub_union=    0.9h cost=\$5" "session line"
from_data="$(python3 "$METRICS/agent_time.py" --data "$SANDBOX/data.json" 2>/dev/null)"
direct="$(python3 "$METRICS/agent_time.py" "${ONE[@]}" --until 2026-01-11 2>/dev/null)"
assert_eq "$direct" "$from_data" "--data gives the same report as --transcripts"

# "I could not tell" must not look like an empty result.
for bad in "--transcripts $SANDBOX/empty" "--transcripts $SANDBOX/nowhere" "--transcripts $T --exclude-session zzzz" "--transcripts $T --since 2030-01-01"; do
    # shellcheck disable=SC2086
    out="$(python3 "$METRICS/agent_time.py" $bad --out "$SANDBOX/never.txt" 2>&1)"
    assert_eq "2" "$?" "exit code for: ${bad##*/}"
    assert_contains "$out" "error:" "message for: ${bad##*/}"
done
[ ! -e "$SANDBOX/never.txt" ] || fail "--out was written although the script failed"

out="$(python3 "$METRICS/agent_time.py" "${ONE[@]}" --out "$SANDBOX/report.txt" 2>/dev/null)"
assert_eq "" "$out" "stdout is empty with --out"
assert_contains "$(cat "$SANDBOX/report.txt" 2>/dev/null)" "subagent runs: 3" "--out file"

# ---------------------------------------------------------------- git fixtures
# merge_pr REPO NUMBER MERGED_AT "AUTHORED_AT ..." FILE... -- one branch, one commit per
# author date (the files go into the first), merged with a merge commit dated MERGED_AT.
merge_pr() {
    local repo="$1" number="$2" merged="$3" dates="$4" when n=0 f
    shift 4
    git -C "$repo" checkout -q -b "b$number"
    for when in $dates; do
        n=$((n + 1))
        if [ "$n" -eq 1 ]; then
            for f in "$@"; do
                mkdir -p "$repo/$(dirname "$f")"
                echo "$number" >"$repo/$f"
                git -C "$repo" add "$f"
            done
        fi
        GIT_AUTHOR_DATE="$when" GIT_COMMITTER_DATE="$when" git -C "$repo" commit -q --allow-empty -m "work $n"
    done
    git -C "$repo" checkout -q develop
    GIT_AUTHOR_DATE="$merged" GIT_COMMITTER_DATE="$merged" \
        git -C "$repo" merge -q --no-ff "b$number" -m "Merge pull request #$number from x/b$number"
}
start_repo() {
    git init -q "$1"
    git -C "$1" checkout -q -b develop
    git -C "$1" config user.email test@example.com
    git -C "$1" config user.name test
    echo readme >"$1/README.md"
    git -C "$1" add README.md
    GIT_AUTHOR_DATE=2025-12-01T00:00:00Z GIT_COMMITTER_DATE=2025-12-01T00:00:00Z git -C "$1" commit -qm init
}

# ---------------------------------------------------------------- pull requests
PRR="$SANDBOX/prrepo"
start_repo "$PRR"
merge_pr "$PRR" 1 2026-01-05T10:00:00Z "2026-01-05T08:00:00Z 2026-01-05T08:30:00Z" one.txt
merge_pr "$PRR" 2 2026-01-05T13:00:00Z "2026-01-05T10:00:00Z" two.txt

# 1-4 merged by 10 January; 5 is opened before and merged after it; 6 is opened after it.
python3 - "$FIX" <<'PY'
import json, sys
fix = sys.argv[1]

def pr(number, head, created, merged):
    return {"number": number, "createdAt": "2026-01-%sZ" % created, "mergedAt": "2026-01-%sZ" % merged,
            "closedAt": "2026-01-%sZ" % merged, "state": "MERGED", "additions": 10, "deletions": 1,
            "changedFiles": 2, "headRefName": head, "baseRefName": "develop", "isDraft": False}

json.dump([
    pr(6, "feature/f", "15T09:00:00", "15T10:00:00"),
    pr(5, "feature/e", "07T09:00:00", "20T10:00:00"),
    pr(4, "feature/d", "06T09:00:00", "06T09:10:00"),
    pr(3, "feature/c", "05T12:00:00", "05T12:30:00"),
    pr(2, "feature/b", "05T11:00:00", "05T13:00:00"),
    pr(1, "feature/a", "05T09:00:00", "05T10:00:00"),
], open(fix + "/prs.json", "w"))

files = {1: ["app/Http/A.php", "app/Filament/B.php"], 2: ["app/docs/a.md"], 3: ["lang/en/a.php"],
         4: ["scripts/a.sh"], 5: ["app/Models/C.php"]}
json.dump([{"number": n, "files": [{"path": p} for p in paths]} for n, paths in files.items()],
          open(fix + "/prs_files.json", "w"))

def run(workflow, branch, status, conclusion, start, end):
    return "\t".join(["1", workflow, "pull_request", branch, status, conclusion,
                      "2026-01-%sZ" % start, "2026-01-%sZ" % start, "2026-01-%sZ" % end, "1"])

open(fix + "/runs.tsv", "w").write("\n".join([
    run("Run Tests", "feature/a", "completed", "failure", "05T09:05:00", "05T09:10:00"),
    run("Run Tests", "feature/a", "completed", "success", "05T09:30:00", "05T09:40:00"),
    run("Run Tests", "feature/b", "completed", "success", "05T11:05:00", "05T11:15:00"),
    run("Run Tests", "feature/b", "in_progress", "", "05T11:20:00", "05T11:21:00"),
    run("Deploy", "feature/a", "completed", "success", "05T09:45:00", "05T09:50:00"),
    run("Run Tests", "feature/e", "completed", "success", "12T09:00:00", "12T09:30:00"),
]) + "\n")
PY

fake_exe gh <<'EOS'
if [ -n "${FAKE_GH_FAIL:-}" ]; then echo "HTTP 502: Bad Gateway" >&2; exit 1; fi
case "$1 $2" in
    "pr list") case "$*" in *"--state merged"*) cat "$FIX/prs_files.json" ;; *) cat "$FIX/prs.json" ;; esac ;;
    "api repos/"*) cat "$FIX/runs.tsv" ;;
    *) echo "unexpected gh call: $*" >&2; exit 9 ;;
esac
EOS

PR=(--repo "$PRR" --ref develop --since 2026-01-01)
out="$(python3 "$METRICS/pull_requests.py" "${PR[@]}" --until 2026-01-10 --save-data "$SANDBOX/saved" 2>"$SANDBOX/pr.err")" ||
    fail "pull_requests.py failed: $(cat "$SANDBOX/pr.err")"
assert_contains "$out" "PRs up to the end of the window: 5 Counter({'MERGED': 4, 'OPEN': 1})" "merged after --until counts as open"
assert_contains "$out" "in the window into develop: n 4 lead median min 45 p75 120 p90 120" "lead time"
assert_contains "$out" "merge days: 2 PRs/active day med 2.0 max 3" "pull requests per day"
assert_contains "$out" "merge commits analysed: 2" "branch history"
assert_contains "$out" "commits per PR: median 1.5" "commits per pull request"
assert_contains "$out" "first->last commit span min: median 15" "commit span"
assert_contains "$out" "last commit->PR created min: median 45.0" "last commit to pull request"
assert_contains "$out" "CI 'Run Tests': n 3 " "only completed runs of that workflow, up to --until"
assert_contains "$out" "median min 10.0" "CI duration"
assert_contains "$out" "PRs with CI: 2 runs per PR Counter({1: 1, 2: 1})" "repeated CI runs"
assert_contains "$out" "PRs with more than one CI run: 50%" "share with repeated CI"
assert_contains "$out" "CI green -> merged (owner/merge wait) min: median 62.5" "green CI to merge"
assert_contains "$out" "open PRs at once (time share while any open): {1: '84%', 2: '16%'} max 2" "open at once"
assert_contains "$out" "last 4 merged PRs of the window by code areas touched:" "code areas"
assert_contains "$out" "1 backend+filament" "code areas: layers"
assert_contains "$(cat "$SANDBOX/pr.err")" "2 merged pull request(s) of the window have no merge commit" "stale clone warning"

assert_contains "$(cat "$CALL_LOG")" "merged:2026-01-01T00:00:00+00:00..2026-01-10T23:59:59+00:00" "file lists searched inside the window"
# Only reading calls, ever.
assert_eq "" "$(grep -Ev '^gh (pr list |api repos/)' "$CALL_LOG")" "gh calls other than pr list and api"
assert_eq "" "$(grep -E ' (-X|--method|-f|-F|--field|--input)( |$)' "$CALL_LOG")" "gh api calls that write"

saved="$(python3 "$METRICS/pull_requests.py" "${PR[@]}" --until 2026-01-10 --data "$SANDBOX/saved" 2>/dev/null)"
assert_eq "$out" "$saved" "--data gives the same report as fetching"

out="$(python3 "$METRICS/pull_requests.py" "${PR[@]}" --data "$SANDBOX/saved" 2>/dev/null)"
assert_contains "$out" "merge days: 4 PRs/active day med 1.0 max 3" "without --until later merges count"

: >"$CALL_LOG"
out="$(python3 "$METRICS/pull_requests.py" "${PR[@]}" --limit 6 2>&1)"
assert_eq "2" "$?" "a list cut at --limit is refused"
assert_contains "$out" "which is --limit" "truncation message"

out="$(FAKE_GH_FAIL=1 python3 "$METRICS/pull_requests.py" "${PR[@]}" --out "$SANDBOX/pr-never.txt" 2>&1)"
assert_eq "2" "$?" "gh failure is an error"
assert_contains "$out" "HTTP 502" "gh error is shown"
[ ! -e "$SANDBOX/pr-never.txt" ] || fail "a report was written although gh failed"

# ---------------------------------------------------------------- co-change
CO="$SANDBOX/corepo"
start_repo "$CO"
merge_pr "$CO" 1 2026-01-05T12:00:00Z 2026-01-05T11:00:00Z app/Services/Cart/a.php app/Services/Cart/b.php lang/en/x.php
# Thirty seconds after midnight: a bare date handed to git would mean "today's time of day".
merge_pr "$CO" 2 2026-01-06T00:00:30Z 2026-01-06T00:00:10Z app/Services/Cart/c.php app/Services/Cart/e.php app/Models/Order.php app/Models/OrderNote.php
merge_pr "$CO" 3 2026-01-07T12:00:00Z 2026-01-07T11:00:00Z app/docs/x.md
merge_pr "$CO" 4 2026-01-20T12:00:00Z 2026-01-20T11:00:00Z app/Services/Cart/d.php

out="$(python3 "$METRICS/cochange.py" --repo "$CO" --ref develop --until 2026-01-10 --json-out "$SANDBOX/co.json" 2>&1)" || fail "cochange.py failed: $out"
assert_contains "$out" "PR merges analysed: 3" "merges up to --until"
assert_contains "$out" "PRs touching product areas: 2  docs/infra/config-only: 1" "product and other pull requests"
assert_contains "$out" "STRICT (area needs >=2 files and >=15% of PR's product files): {1: 1, 2: 1}  1 area: 50 %" "areas per pull request"
assert_contains "$out" "cart+checkout+payment            2 |    4 | 1" "area row: touched, files at the cut-off, solo"
assert_contains "$out" " 1  cart+checkout+payment  <->  orders+rental-lifecycle" "co-change pair"
assert_contains "$(cat "$SANDBOX/co.json" 2>/dev/null)" '["cart+checkout+payment", "orders+rental-lifecycle", 1]' "--json-out"

out="$(python3 "$METRICS/cochange.py" --repo "$CO" --ref develop --since 2026-01-06 2>&1)"
assert_contains "$out" "PR merges analysed: 3" "--since starts at midnight"

out="$(python3 "$METRICS/cochange.py" --repo "$CO" --ref no-such-branch 2>&1)"
assert_eq "2" "$?" "a missing ref is an error, not an empty result"

# ---------------------------------------------------------------- window of pull requests
# --since is inclusive and counts by MERGE time: 11 was opened before it and merged inside,
# 12 was merged before it, 13 was merged at exactly that second.
mkdir -p "$SANDBOX/since"
python3 - "$SANDBOX/since" <<'PY'
import json, sys
fix = sys.argv[1]

def pr(number, head, created, merged):
    return {"number": number, "createdAt": "2026-01-%sZ" % created, "mergedAt": "2026-01-%sZ" % merged,
            "closedAt": "2026-01-%sZ" % merged, "state": "MERGED", "additions": 10, "deletions": 1,
            "changedFiles": 2, "headRefName": head, "baseRefName": "develop", "isDraft": False}

json.dump([pr(13, "feature/y", "06T09:00:00", "06T09:10:00"), pr(11, "feature/x", "04T10:00:00", "06T12:00:00"),
           pr(12, "feature/old", "04T08:00:00", "05T08:00:00")], open(fix + "/prs.json", "w"))
files = {11: ["scripts/a.sh"], 12: ["app/Models/C.php"], 13: ["app/docs/a.md"]}
json.dump([{"number": n, "files": [{"path": p} for p in paths]} for n, paths in files.items()],
          open(fix + "/prs_files.json", "w"))

def run(branch, conclusion, start, end):
    return "\t".join(["1", "Run Tests", "pull_request", branch, "completed", conclusion,
                      "2026-01-%sZ" % start, "2026-01-%sZ" % start, "2026-01-%sZ" % end, "1"])

open(fix + "/runs.tsv", "w").write("\n".join([
    run("feature/x", "failure", "04T11:00:00", "04T11:05:00"),
    run("feature/x", "success", "06T11:00:00", "06T11:20:00"),
    run("feature/old", "success", "04T09:00:00", "04T09:10:00"),
]) + "\n")
PY

out="$(python3 "$METRICS/pull_requests.py" --repo "$PRR" --ref develop --data "$SANDBOX/since" \
    --since 2026-01-06T09:10:00Z --until 2026-01-10 2>/dev/null)" || fail "pull_requests.py --since failed"
assert_contains "$out" "merged in the window: 2, of them into develop: 2" "merged by --since"
assert_contains "$out" " 2026-01 n=  2 med=" "monthly table follows --since"
assert_contains "$out" "in the window into develop: n 2 lead median min 1505" "opened before the window, merged inside"
assert_contains "$out" "merge days: 1 PRs/active day med 2 max 2" "merge days follow --since"
assert_contains "$out" "CI 'Run Tests': n 1 started in the window" "CI block follows --since"
assert_contains "$out" "PRs with CI: 1 runs per PR Counter({2: 1})" "all runs of a pull request count"
assert_contains "$out" "median 40.0" "green to merge"
assert_contains "$out" "{1: '100%'} max 1" "open-at-once starts at --since"
assert_contains "$out" "last 2 merged PRs of the window by code areas touched:" "code areas follow --since"
assert_not_contains "$out" "backend" "a pull request merged before --since is in no table"

out="$(python3 "$METRICS/pull_requests.py" "${PR[@]}" --since 2026-01-05T13:00:00Z --until 2026-01-10 --data "$SANDBOX/saved" 2>/dev/null)"
assert_contains "$out" "merge commits analysed: 1" "branch history follows the same list"

out="$(python3 "$METRICS/pull_requests.py" "${PR[@]}" --since 2026-02-01 --data "$SANDBOX/saved" 2>&1)"
assert_eq "2" "$?" "a window without a merged pull request is an error"
assert_contains "$out" "no pull request was merged into develop in the window" "empty window message"

# ---------------------------------------------------------------- what counts as work and waiting
# Seconds after 10:00 on 2 February. Session s1: a compaction summary at 1000 (not a person),
# a 40-minute question at 2000 (an agent works until 3800: 600 s of waiting), a 2-minute one
# at 7000, a 40-minute agent call at 8000, a person again at 12000. Its agents: one with
# pauses of 170, 180 and 400 s and calls of 1800 and 1801 s; one whose descriptions only look
# like tests, then tests and a sleep in parallel. Session s2: an agent at the same time as
# the second one, and six lines nobody can read.
T2="$SANDBOX/t2"
python3 - "$T2" <<'PY'
import json, os, sys
from datetime import datetime, timedelta, timezone
root = sys.argv[1]

def at(sec):
    return (datetime(2026, 2, 2, 10, tzinfo=timezone.utc) + timedelta(seconds=sec)).strftime("%Y-%m-%dT%H:%M:%SZ")

def person(sec, text, **flags):
    return dict(type="user", timestamp=at(sec), message={"content": text}, **flags)

def agent(sec, *blocks):
    return {"type": "assistant", "timestamp": at(sec), "message": {"id": "m%d" % sec, "content": list(blocks)}}

def use(key, name, command=None, description=None):
    return {"type": "tool_use", "id": key, "name": name, "input": {"command": command, "description": description}}

def done(sec, *keys):
    return {"type": "user", "timestamp": at(sec), "message": {"content": [{"type": "tool_result", "tool_use_id": k} for k in keys]}}

def write(path, records):
    os.makedirs(os.path.dirname(path), exist_ok=True)
    with open(path, "w") as handle:
        for record in records:
            handle.write((record if isinstance(record, str) else json.dumps(record)) + "\n")

def sub(session, name, agent_type, records):
    write("%s/%s/subagents/agent-%s.jsonl" % (root, session, name), records)
    with open("%s/%s/subagents/agent-%s.meta.json" % (root, session, name), "w") as handle:
        json.dump({"agentType": agent_type, "description": "work"}, handle)

write(root + "/s1aaaaaa-1.jsonl", [
    person(0, "PRIVATE-START"), agent(60),
    person(1000, "PRIVATE-SUMMARY", isCompactSummary=True, isVisibleInTranscriptOnly=True), agent(1060),
    agent(2000, use("q1", "AskUserQuestion")), done(4400, "q1"),
    agent(6940), agent(7000, use("q2", "AskUserQuestion")), done(7120, "q2"), agent(7180),
    agent(8000, use("g1", "Agent")), done(10400, "g1"),
    person(12000, "PRIVATE-NEXT"), agent(12060),
])
sub("s1aaaaaa-1", "x1", "laravel-senior-architect", [
    person(0, "PRIVATE-BRIEF"), agent(170), agent(350), agent(750),
    agent(2000, use("c1", "Bash", "make all", "make all")), done(3800, "c1"),
    agent(5000, use("c2", "Bash", "make more", "make more")), done(6801, "c2"),
])
sub("s1aaaaaa-1", "y2", "registro-devops-engineer", [
    person(10000, "PRIVATE-BRIEF"),
    agent(10000, use("a", "Bash", "cat latest.log", "investigate")), done(10100, "a"),
    agent(10100, use("b", "Bash", "ls --until=1", "history")), done(10200, "b"),
    agent(10200, use("c", "Bash", "php artisan test", "suite"), use("d", "Bash", "sleep 60", "pause")),
    done(10500, "c", "d"),
])
write(root + "/s2bbbbbb-2.jsonl", [
    person(10000, "PRIVATE-OTHER"),
    "this is not json", "[1, 2]", "\"only a string\"",
    {"type": "user", "timestamp": None, "message": {"content": "x"}},
    {"type": "assistant", "timestamp": "yesterday", "message": {}},
    {"type": "user", "timestamp": at(10000), "message": "not an object"},
])
sub("s2bbbbbb-2", "z3", "frontend-ui-architect", [person(10000, "PRIVATE-BRIEF"), agent(10180), agent(10360), agent(10500)])
PY

out="$(python3 "$METRICS/sessions.py" --transcripts "$T2" --json-out "$SANDBOX/t2.json" 2>"$SANDBOX/t2.err")" ||
    fail "sessions.py on the second fixture failed: $(cat "$SANDBOX/t2.err")"
assert_contains "$(cat "$SANDBOX/t2.err")" "warning: 6 unreadable lines" "unreadable lines are counted"
assert_not_contains "$(cat "$SANDBOX/t2.json")" "PRIVATE-" "message texts are not stored"
exact="$(python3 - "$SANDBOX/t2.json" <<'PY'
import json, sys
s = {x["sid"]: x for x in json.load(open(sys.argv[1]))["sessions"]}["s1aaaaaa"]
print("main", int(s["main_busy"]), "all", int(s["all_busy"]), "prompts", s["prompts"])
print("agents", sorted(int(a["busy"]) for a in s["subs"]))
print("hung", [int(a[0]) for x in s["subs"] for a in x["anomalies"]])
print("pauses", [[int(g[0]), g[1]] for g in s["gaps"]])
print("questions", [int(q[0]) for q in s["questions"]])
PY
)"
assert_eq "main 2700 all 4890 prompts 2
agents [500, 2150]
hung [1801]
pauses [[650, False], [940, False], [2540, False], [820, False], [1500, True]]
questions [600, 120]" "$exact" "exact seconds"

out="$(python3 "$METRICS/agent_time.py" --data "$SANDBOX/t2.json" 2>&1)" || fail "agent_time.py on the second fixture failed: $out"
assert_contains "$out" "share of subagent time waiting for tests: 10%" "whole words only, parallel calls once"
assert_contains "$out" "== concurrency, all sessions together: {1: '0.6h 81%', 2: '0.1h 19%'} avg 1.19" "across sessions"
assert_contains "$out" "(the old baseline): {1: '0.9h 100%'} avg 1.0" "inside each session"
assert_contains "$out" "agents working at once, average: 1.19 (one agent: 81% of the time) -- all sessions together" "indicator across sessions"
assert_contains "$out" "the same counted inside each session: 1.00 (one agent: 100%)" "indicator per session"
assert_contains "$out" "short waits for a decision: 25 min per hour of work (17 before a prompt, 8 on a question" "both kinds of wait"
assert_contains "$out" "question waits <1h: n 2 sum h 0.2 median min 6.0" "question waits"
assert_contains "$out" "owner gaps <1h: n 1 sum h 0.4 median min 25.0" "a compaction summary ends no wait"
assert_contains "$out" "AskUserQuestion all n= 2 median min= 21.0 <30min n= 1" "a long question is kept"
assert_not_contains "$out" "min AskUserQuestion" "a question is not an anomaly"

# Both edges of the window are inclusive.
out="$(python3 "$METRICS/sessions.py" --transcripts "$T2" --since 2026-02-02T10:00:00 --until 2026-02-02T13:20:00 2>/dev/null)"
assert_contains "$out" "s1aaaaaa 2026-02-02..2026-02-02 prompts=   2" "events exactly on the edges"

# Per-day rows of two years stay in order.
python3 - "$SANDBOX/t3" <<'PY'
import json, os, sys
os.makedirs(sys.argv[1])
with open(sys.argv[1] + "/cccccccc-3.jsonl", "w") as handle:
    for day in ("2025-12-30", "2026-01-02"):
        for minute in range(0, 31, 3):
            handle.write(json.dumps({"type": "assistant", "timestamp": "%sT10:%02d:00Z" % (day, minute), "message": {}}) + "\n")
PY
out="$(python3 "$METRICS/agent_time.py" --transcripts "$SANDBOX/t3" 2>/dev/null)"
assert_eq "2025-12-30 2026-01-02 " "$(printf '%s\n' "$out" | sed -n 's/^  \([0-9-]*\) busy=.*/\1/p' | tr '\n' ' ')" "order of days"

# A bare date is a local day, also on the day the clocks change (not TZ=UTC here).
python3 - "$SANDBOX/t4" <<'PY'
import json, os, sys
os.makedirs(sys.argv[1])
with open(sys.argv[1] + "/dddddddd-4.jsonl", "w") as handle:
    for stamp in ("28T22:30", "28T23:30", "28T23:45", "29T21:30", "29T22:30"):
        handle.write(json.dumps({"type": "user", "timestamp": "2026-03-%s:00Z" % stamp, "message": {"content": "x"}}) + "\n")
PY
for day in 2026-03-29 20260329; do
    out="$(TZ=Europe/Warsaw python3 "$METRICS/sessions.py" --transcripts "$SANDBOX/t4" --since "$day" --until "$day" 2>/dev/null)"
    assert_contains "$out" "window: 2026-03-29T00:00:00+01:00 .. 2026-03-29T23:59:59+02:00" "local day $day"
    assert_contains "$out" "prompts=   3" "events of the local day $day"
done

out="$(cd "$METRICS" && PYTHONDONTWRITEBYTECODE=1 python3 -c 'import common
v = [7, 1, 10, 3, 5, 2, 9, 4, 8, 6]
print(*[common.percentile(v, f) for f in (0.5, 0.75, 0.9, 1)])')"
assert_eq "6 8 10 10" "$out" "percentile index"

# ---------------------------------------------------------------- where output may go
mkdir -p "$SANDBOX/wt/sub"
echo "gitdir: elsewhere" >"$SANDBOX/wt/.git"
ln -s "$PRR" "$SANDBOX/link"
: >"$CALL_LOG"

# refused MESSAGE COMMAND...
refused() {
    local expected="$1" got rc
    shift
    got="$("$@" 2>&1)"
    rc=$?
    [ "$rc" -eq 2 ] || fail "not refused (exit $rc): ${*: -3}"
    assert_contains "$got" "$expected" "refusal of: ${*: -3}"
}
AT=(python3 "$METRICS/agent_time.py" --transcripts "$T")
SE=(python3 "$METRICS/sessions.py" --transcripts "$T")
CC=(python3 "$METRICS/cochange.py" --repo "$CO" --ref develop)
refused "inside the git working tree" "${AT[@]}" --out "$PRR/report.txt"
refused "inside the git working tree" "${AT[@]}" --force --out "$PRR/report.txt"
refused "inside the git working tree" "${AT[@]}" --out "$SANDBOX/wt/sub/report.txt"
refused "inside the git working tree" "${AT[@]}" --out "$SANDBOX/link/report.txt"
refused "inside the git working tree" "${SE[@]}" --json-out "$PRR/new/data.json"
refused "inside the git working tree" "${CC[@]}" --out "$CO/report.txt"
refused "inside the git working tree" python3 "$METRICS/pull_requests.py" "${PR[@]}" --save-data "$PRR/data"
assert_eq "" "$(cat "$CALL_LOG")" "gh is not called before the output is checked"
for left in "$PRR/report.txt" "$PRR/data" "$PRR/new" "$CO/report.txt" "$SANDBOX/wt/sub/report.txt"; do
    [ ! -e "$left" ] || fail "written inside a git tree: $left"
done

echo keep >"$SANDBOX/old.txt"
refused "already exists" "${AT[@]}" --out "$SANDBOX/old.txt"
refused "already exists" "${CC[@]}" --json-out "$SANDBOX/old.txt"
refused "already exists" python3 "$METRICS/pull_requests.py" "${PR[@]}" --save-data "$SANDBOX/saved"
assert_eq "keep" "$(cat "$SANDBOX/old.txt")" "an existing file is left alone"
"${AT[@]}" --force --out "$SANDBOX/old.txt" 2>/dev/null || fail "--force did not overwrite"
assert_contains "$(cat "$SANDBOX/old.txt")" "subagent runs:" "--force overwrites"
python3 "$METRICS/pull_requests.py" "${PR[@]}" --save-data "$SANDBOX/saved" --force >/dev/null 2>&1 || fail "--save-data --force failed"

cp "$SANDBOX/data.json" "$SANDBOX/data.copy"
cp "$T/aaaaaaaa-1.jsonl" "$SANDBOX/transcript.copy"
cp "$SANDBOX/saved/prs.json" "$SANDBOX/prs.copy"
refused "one of the input files" python3 "$METRICS/agent_time.py" --data "$SANDBOX/data.json" --force --out "$SANDBOX/data.json"
refused "one of the input files" "${SE[@]}" --force --json-out "$T/aaaaaaaa-1.jsonl"
refused "one of the input files" python3 "$METRICS/pull_requests.py" "${PR[@]}" --data "$SANDBOX/saved" --force --out "$SANDBOX/saved/prs.json"
refused "name the same file" "${SE[@]}" --out "$SANDBOX/both" --json-out "$SANDBOX/both"
cmp -s "$SANDBOX/data.json" "$SANDBOX/data.copy" || fail "--data was overwritten"
cmp -s "$T/aaaaaaaa-1.jsonl" "$SANDBOX/transcript.copy" || fail "a transcript was overwritten"
cmp -s "$SANDBOX/saved/prs.json" "$SANDBOX/prs.copy" || fail "saved input was overwritten"

# ---------------------------------------------------------------- all scripts
for script in sessions agent_time pull_requests cochange; do
    out="$(python3 "$METRICS/$script.py" --help 2>&1)"
    assert_eq "0" "$?" "$script.py --help exit code"
    assert_contains "$out" "usage: $script.py" "$script.py --help"
    assert_contains "$out" "--until" "$script.py has a date cut-off"
    assert_contains "$out" "--force" "$script.py knows --force"
    [ -x "$METRICS/$script.py" ] || fail "$script.py is not executable"
done
# The repository is public: no path of any particular computer.
assert_eq "" "$(grep -rnE '/mnt/|/var/www|/home/|/Users/|[A-Za-z]:\\\\|wsl\.localhost' "$METRICS" --include='*.py')" "machine paths in scripts/metrics"

test_finish
