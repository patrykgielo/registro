#!/bin/bash
###############################################################################
# Pins: scripts/clickup.py returns ALL tasks and ALL comments, not the first
# page, and `api` never sends the token to a host given on the command line.
#
# THE FAILURE (2026-12-30): `tasks <list>` printed the first 100 of 294 tasks
# and nothing said so; several "the roadmap matches ClickUp" reports were built
# on a third of the list. A fake API stands in for ClickUp: no network, no token.
###############################################################################
set -uo pipefail
source "$(dirname "${BASH_SOURCE[0]}")/../lib/harness.sh"
test_start "clickup.py: tasks, search and comments read every page; api stays on the ClickUp host"

sandbox_init

cat >"$SANDBOX/drive.py" <<'PY'
import importlib.util, sys
sys.dont_write_bytecode = True
spec = importlib.util.spec_from_file_location("clickup", sys.argv[1])
cu = importlib.util.module_from_spec(spec)
spec.loader.exec_module(cu)

TASKS = [{"id": f"t{i}", "name": f"Task {i}", "url": "u", "status": {"status": "open"}} for i in range(350)]
# 60 comments, newest first; comment 7 has two replies
COMMENTS = [{"id": str(i), "date": str(1000 * i), "comment_text": f"comment {i}", "user": {"username": "A"},
             "reply_count": "2" if i == 7 else "0"} for i in range(60, 0, -1)]
CALLS = []


def fake(method, path, body=None, query=None):
    query = query or {}
    CALLS.append((method, path, body))
    if path == "/team":
        return {"teams": [{"id": "1", "name": "w"}]}
    if path.endswith("/task") and method == "GET":
        n = query.get("page", 0)
        return {"tasks": TASKS[n * 100:n * 100 + 100], "last_page": n == 3}
    if path == "/comment/7/reply":
        return {"comments": [{"id": "r2", "date": "7002", "comment_text": "reply two", "user": {"username": "B"}},
                             {"id": "r1", "date": "7001", "comment_text": "reply one", "user": {"username": "B"}}]}
    if path.endswith("/comment"):
        older = [c for c in COMMENTS if "start" not in query or int(c["date"]) < int(query["start"])]
        return {"comments": older[:25]}
    return {"ok": True}


cu.request = fake
sys.argv = ["clickup.py"] + sys.argv[2:]
rc = cu.main()
print("CALLS", CALLS)
sys.exit(rc)
PY

run() { OUT="$(python3 "$SANDBOX/drive.py" "$REPO_ROOT/scripts/clickup.py" "$@" 2>&1)"; RC=$?; }

run tasks 9
assert_eq "350" "$(grep -c '^t[0-9]' <<<"$OUT")" "tasks: all four pages"
assert_contains "$OUT" "350 task(s)" "tasks: says how many"

# Page 4: `search` used to stop after three and answer "no open task matches".
run search "task 349"
assert_contains "$OUT" "t349" "search: finds a task on the last page"
run search "task 349" --pages 1
assert_not_contains "$OUT" "t349 " "search --pages 1: stops"
assert_contains "$OUT" "there are more tasks" "...and says the answer is not complete"
assert_contains "$OUT" "in the first 1 page(s)" "...also in the answer itself"

run comments x
assert_eq "60" "$(grep -c '^  comment ' <<<"$OUT")" "comments: all 60, across pages of 25"
assert_eq "comment 1" "$(grep -m1 -o 'comment [0-9]*' <<<"$OUT")" "comments: oldest first"
assert_eq "reply one reply two" "$(grep -o 'reply \(one\|two\)' <<<"$OUT" | paste -sd' ')" "comments: replies included, in order"

run api post /task/a/link/b
assert_eq "0" "$RC" "api: a plain call works"
assert_contains "$OUT" "('POST', '/task/a/link/b', None)" "api: method and path as given"
run api PUT /task/a --data '{"parent": "b"}'
assert_contains "$OUT" "('PUT', '/task/a', {'parent': 'b'})" "api: JSON body"
for bad in "GET https://evil.example/x" "GET evil.example/x" "DELETE /task/a" "GET /task/a --data {}" "POST /task/a --data {bad" \
    "POST /team/1/webhook --data {}" "PUT /webhook/a --data {}" "POST /team/1/guest" "POST /team/1/user" "PUT /group/a" \
    "DELETE /list/a --yes" "DELETE /folder/a/ --yes" "DELETE /space/a?x=1 --yes" "DELETE /list//a --yes" \
    "DELETE /task/../list/a --yes" "DELETE /%6cist/a --yes" "GET //evil.example/x"; do
    # shellcheck disable=SC2086  # split into arguments on purpose
    run api $bad
    assert_eq "1" "$RC" "api $bad: refused"
    assert_contains "$OUT" "CALLS []" "api $bad: before any request"
done
run api DELETE /task/a/link/b --yes
assert_contains "$OUT" "('DELETE', '/task/a/link/b', None)" "api: DELETE with --yes"
run api DELETE /list/a/task/b --yes
assert_eq "0" "$RC" "api: taking a task off a list is not deleting the list"
run api GET /team/1/webhook
assert_eq "0" "$RC" "api: reading webhooks is fine"
run api GET "/team/1/task?statuses[]=w toku"
assert_contains "$OUT" "/team/1/task?statuses[]=w%20toku" "api: a space in a filter is encoded"

# An id is part of the URL: one that carries a path must not reach another object.
for bad in "delete ../list/9? --yes" "delete a/../../list/9 --yes" "task ../list/9" "comments a?x=1" "tasks ../space/9" \
    "update ../list/9 --name x" "comment ../list/9 x" "tag a/.. x" "tags --space ../team" "create 9 n --parent ../x"; do
    # shellcheck disable=SC2086  # split into arguments on purpose
    run $bad
    assert_eq "2" "$RC" "$bad: refused"
    assert_contains "$OUT" "not a ClickUp id" "$bad: names the reason"
done
run tag a .. --remove
assert_eq "1" "$RC" "tag '..': refused"
run tag a "x/../y ż" --remove
assert_contains "$OUT" "'/task/a/tag/x%2F..%2Fy%20%C5%BC'" "tag: the name is one encoded segment"

# The real request(): host, and the token kept off a redirected request.
OUT="$(CLICKUP_API_TOKEN=fake python3 - "$REPO_ROOT/scripts/clickup.py" <<'PY'
import importlib.util, io, sys, urllib.parse, urllib.request
sys.dont_write_bytecode = True
spec = importlib.util.spec_from_file_location("clickup", sys.argv[1])
cu = importlib.util.module_from_spec(spec)
spec.loader.exec_module(cu)


class Reply(io.BytesIO):
    headers = {}


def opened(req, timeout):
    print(urllib.parse.urlsplit(req.full_url).netloc, "Authorization" in req.headers,
          req.unredirected_hdrs.get("Authorization"))
    return Reply(b"{}")


urllib.request.urlopen = opened
cu.request("GET", "//evil.example/x")
PY
)"
assert_eq "api.clickup.com False fake" "$OUT" "request: ClickUp's host only, token not repeated on a redirect"

test_finish
