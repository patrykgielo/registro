#!/bin/bash
###############################################################################
# Pins: a ClickUp connector call is refused with a command that WORKS, what the
# script cannot do is asked about, and nothing else is touched.
#
# THE FAILURE: the connector allows 100 calls a day for the whole account. It
# ran out on 2026-12-21 (twice) and on 2026-12-31 although a written note already
# preferred scripts/clickup.py: each session judged its own few calls to be fine.
# A note cannot see the other sessions' calls; a hook does not have to.
#
# The first version of this case matched substrings of the refusal and stayed
# green while the printed command lost its JSON to shell quoting (found in
# review). So the printed text is EXECUTED here, not looked at.
###############################################################################
set -uo pipefail
source "$(dirname "${BASH_SOURCE[0]}")/../lib/harness.sh"
test_start "clickup-connector.sh: connector calls are refused with a working script command, other tools pass"

HOOK="$REPO_ROOT/.claude/hooks/clickup-connector.sh"
SETTINGS="$REPO_ROOT/.claude/settings.json"
sandbox_init
# Commands printed by the hook are run below. Should the stand-in ever be missed, the real
# script must find no token: neither in the environment nor in a profile (see execute).
unset CLICKUP_API_TOKEN
unset REGISTRO_HOOK_ORIGIN REGISTRO_HOOK_ASSUME_WINDOWS REGISTRO_WSL_DISTRO REGISTRO_WSL_TREE

# --- wiring: the exact command of settings.json is what every check below runs ---------------
WIRED="$(python3 - "$SETTINGS" <<'PY'
import json, re, sys
hits = [e for e in json.load(open(sys.argv[1], encoding="utf-8"))["hooks"]["PreToolUse"]
        if any("clickup-connector" in h["command"] for h in e["hooks"])]
assert len(hits) == 1 and len(hits[0]["hooks"]) == 1, "wired %d times" % len(hits)
m = hits[0]["matcher"]
# Letters, digits, _ - , | and spaces only = compared as an exact string, matching no tool.
assert not re.fullmatch(r"[\w\- ,|]*", m), "matcher is an exact string, not a pattern"
for name, want in (("mcp__1a2b-3c__clickup_get_task", True), ("mcp__plugin_a_b__clickup_search", True),
                   ("Bash", False), ("mcp__mail__send_message", False), ("Edit", False)):
    assert bool(re.search(m, name)) == want, "%s vs %s" % (m, name)
print(hits[0]["hooks"][0]["command"])
PY
)" || fail "settings.json wiring is wrong"

ask_hook() { # RAW-JSON [ENV=VALUE...] -> VERDICT, REASON, RUN (the printed command)
    local json="$1"
    shift
    RAW="$(printf '%s' "$json" | env CLAUDE_PROJECT_DIR="$REPO_ROOT" "$@" bash -c "$WIRED" 2>/dev/null)"
    RC=$?
    VERDICT="$(decision_of "$RAW")"
    REASON="$(reason_of "$RAW")"
    RUN="$(grep -m1 'bash -ic ' <<<"$REASON")"
}
call() { # OPERATION [TOOL-INPUT-JSON] [ENV=VALUE...]
    local op="$1" input="${2:-}"
    [ $# -lt 2 ] && shift || shift 2
    ask_hook "{\"hook_event_name\":\"PreToolUse\",\"tool_name\":\"mcp__00000000-aaaa__clickup_$op\",\"tool_input\":${input:-{\}}}" "$@"
}

# A stand-in for the network: the real script parses its real arguments and the
# first request is printed instead of sent.
mkdir -p "$SANDBOX/work"
cat >"$SANDBOX/drive.py" <<PY
import importlib.util, sys
sys.dont_write_bytecode = True
spec = importlib.util.spec_from_file_location("clickup", "$REPO_ROOT/scripts/clickup.py")
cu = importlib.util.module_from_spec(spec)
spec.loader.exec_module(cu)
def stop(method, path, body=None, query=None):
    print("SENT", method, path, body)
    sys.exit(0)
cu.request = stop
sys.exit(cu.main())
PY
echo "text" >"$SANDBOX/work/file.md"
echo "text" >"$SANDBOX/work/text.md"
echo '{"name": "n"}' >"$SANDBOX/work/body.json"

execute() { # COMMAND [SCRIPT-PATH-IN-IT] -> OUT, RC. -i is dropped: a test has no profile to read.
    local cmd="${1/bash -ic/bash -c}"
    cmd="${cmd/"${2:-$REPO_ROOT/scripts/clickup.py}"/$SANDBOX/drive.py}"
    if [ $# -lt 2 ] && [[ "$cmd" != *"$SANDBOX/drive.py"* ]]; then
        OUT="NOT RUN: the stand-in did not replace the script" RC=99
        return
    fi
    cmd="$(sed -E 's/<([a-z_]+)>/\1/g' <<<"$cmd")" # <task_id> would be a redirection
    OUT="$(cd "$SANDBOX/work" && HOME="$SANDBOX/work" bash -c "$cmd" 2>&1 </dev/null)"
    RC=$?
}

# --- 1. every operation the hook answers for: refused, and the printed command runs -----------
OPS="$(sed -n '/^case "\$op" in/,/^esac/p' "$HOOK" | grep -oE '^    [a-z_ |]+\)' | tr -d ' )' | tr '|' '\n' | grep -vE '^(execute|get)_operators?$')"
[ "$(wc -l <<<"$OPS")" -ge 40 ] || fail "only $(wc -l <<<"$OPS") operations read from the hook: this loop checks too little"
while read -r op; do
    call "$op"
    [ "$VERDICT" = deny ] || { fail "$op: expected deny, got $VERDICT"; continue; }
    assert_not_contains "$RUN" "--yes" "$op: never a ready-to-run delete"
    execute "$RUN"
    if [[ "$RUN" == *" api DELETE "* ]]; then
        # Two steps: as printed it sends nothing, with --yes it works.
        [ "$RC" -eq 1 ] && [[ "$OUT" == *"would DELETE"* && "$OUT" != *"SENT "* ]] || fail "$op: deletes at once [$RUN]: $OUT"
        assert_contains "$REASON" "repeat it with --yes" "$op: says what the second step is"
        execute "$RUN --yes"
    fi
    [ "$RC" -eq 0 ] && [[ "$OUT" == *"SENT "* ]] || fail "$op: the printed command does not work [$RUN]: $OUT"
done <<<"$OPS"

# The answer has to fit the question, not only parse.
while IFS='|' read -r op want; do
    call "$op"
    [[ "$RUN" == *" api DELETE "* ]] && RUN+=" --yes"
    execute "$RUN"
    assert_contains "$OUT" "SENT $want" "$op: sends the matching request"
done <<'EOF'
get_task|GET /task/task_id
get_task_comments|GET /task/task_id/comment
get_threaded_comments|GET /comment/comment_id/reply
create_task|POST /list/list_id/task {'name': 'name', 'markdown_content': 'text
update_task|PUT /task/task_id {'markdown_content': 'text
create_task_comment|POST /task/task_id/comment
add_task_dependency|POST /task/task_id/dependency {'depends_on': 'other_task_id'}
remove_task_dependency|DELETE /task/task_id/dependency?depends_on=other_task_id
remove_task_link|DELETE /task/task_id/link/other_task_id
remove_task_from_list|DELETE /list/list_id/task/task_id
delete_comment|DELETE /comment/comment_id
delete_task|GET /task/task_id
filter_tasks|GET /team/team_id/task?space_ids[]=space_id&subtasks=true&
get_time_entries|GET /team/team_id/time_entries?space_id=space_id&
EOF

# What a suggestion leaves out has to be said: a closed ticket that a search does not
# show becomes a second ticket.
call search
assert_contains "$RUN" "--closed" "search: closed tasks included"
assert_contains "$REASON" "--all-spaces" "search: says that it covers one space"
call filter_tasks
assert_contains "$REASON" "include_closed=true" "filter_tasks: says how to get closed tasks"
call get_task
assert_contains "$REASON" "--json" "get_task: says how to see the fields it does not print"
call update_task
assert_contains "$REASON" "--md replaces the whole description" "update_task: warns before a description is overwritten"

# One connector tool, three targets.
while IFS='|' read -r input want; do
    call create_comment "$input"
    execute "$RUN"
    assert_contains "$OUT" "SENT POST $want" "create_comment $input"
done <<'EOF'
{"entity_type":"task","entity_id":"9","comment_text":"x"}|/task/task_id/comment
{"entity_type":"list","entity_id":"9","comment_text":"x"}|/list/list_id/comment
{"entity_type":"view","entity_id":"9","comment_text":"x"}|/view/view_id/comment
{"entity_type":"list","entity_id":"9","comment_text":"x","reply_to_id":"7"}|/comment/comment_id/reply
EOF

ask_hook '{"tool_name":"mcp__plugin_productivity_clickup__clickup_get_task","tool_input":{}}'
assert_eq "deny" "$VERDICT" "a plugin-bundled ClickUp server is the same budget"

# --- 2. the way to run it fits the machine ----------------------------------------------------
call get_task
assert_contains "$RUN" "bash -ic " "interactive bash, so ~/.bashrc and its token are read"
assert_not_contains "$REASON" "wsl.exe" "Linux: no wsl.exe"
call get_task '{}' REGISTRO_HOOK_ASSUME_WINDOWS=1
assert_eq "deny" "$VERDICT" "Windows: refused without a round trip to WSL"
assert_contains "$RUN" "MSYS_NO_PATHCONV=1 wsl.exe -d Ubuntu-24.04 -e bash -ic " "Windows: through WSL"

# A clone on a Windows drive, in a directory with a space: the command names the
# script of the SAME checkout, by the path WSL sees, and survives the space.
CLONE="$SANDBOX/C:/my clone"
mkdir -p "$CLONE/.claude" "$CLONE/scripts"
cp -r "$REPO_ROOT/.claude/hooks" "$CLONE/.claude/hooks"
RAW="$(cd "$SANDBOX" && echo '{"tool_name":"mcp__x__clickup_get_task"}' |
    REGISTRO_HOOK_ASSUME_WINDOWS=1 bash "C:/my clone/.claude/hooks/clickup-connector.sh")"
assert_contains "$(reason_of "$RAW")" '/mnt/c/my\ clone/scripts/clickup.py task ' "Windows clone: translated and quoted path"
RAW="$(echo '{"tool_name":"mcp__x__clickup_get_task"}' | bash "$CLONE/.claude/hooks/clickup-connector.sh")"
echo 'import sys; print("RAN", sys.argv[1:])' >"$CLONE/scripts/clickup.py"
execute "$(reason_of "$RAW" | grep -m1 'bash -ic ')" "nothing to replace"
assert_contains "$OUT" "RAN ['task', 'task_id', '--full']" "a checkout with a space in its path: the printed command runs"

# --- 3. what the script cannot do stays possible: the owner is asked -----------------------------
for op in create_document send_chat_message create_reminder ask_brain some_future_tool; do
    call "$op"
    assert_eq "ask" "$VERDICT" "$op: the owner is asked, not refused"
    assert_contains "$REASON" "100 calls a day" "$op: the prompt says what it costs"
done
call search '{"keywords":"x","filters":{"asset_types":["doc"]}}'
assert_eq "ask" "$VERDICT" "search for documents: the script finds tasks only, so ask"
call search '{"keywords":"specification document"}'
assert_eq "deny" "$VERDICT" "search with no type: refused"
assert_contains "$REASON" 'asset_types ["doc"]' "...and says how to reach a document"
call search '{"keywords":"doc chat","filters":{"asset_types":["task"]}}'
assert_eq "deny" "$VERDICT" "search for tasks: refused"
# A batch on tasks is a loop over the script, with the command for THAT operator: a
# read must not turn into a write (it did: every one of them printed `update`).
while IFS='|' read -r operator want; do
    for input in "{\"model\":\"task\",\"operator\":\"$operator\",\"body\":{}}" "{\"model_operators\":[\"task.$operator\"]}"; do
        op=execute_operator
        [[ "$input" == *model_operators* ]] && op=get_operators
        call "$op" "$input"
        assert_eq "deny" "$VERDICT" "$op task.$operator: refused"
        execute "$RUN"
        assert_contains "$OUT" "SENT $want" "$op task.$operator: sends the matching request"
    done
done <<'EOF'
create_many|POST /list/list_id/task
update_many|PUT /task/task_id {'markdown_content'
get_many|GET /task/task_id None
archive|PUT /task/task_id {'archived': True}
unarchive|PUT /task/task_id {'archived': False}
EOF
call get_operators '{"model_operators":["task.create_many", "task.get_many"]}'
assert_eq "deny" "$VERDICT" "get_operators, only task batches: refused"
execute "$RUN"
assert_contains "$OUT" "SENT POST /list/list_id/task" "...the first command runs"
assert_contains "$REASON" "task.create_many: create <list_id>" "...the first operator is named"
assert_contains "$REASON" "task.get_many: task <task_id> --full" "...and so is the second: a read must not get lost behind a write"
call execute_operator '{"model":"task","operator":"update_many","body":{}}'
assert_contains "$REASON" "api PUT /task/<task_id> --data JSON" "update_many: says how to change the fields update has no option for"
for input in '{"model_operators":["task.create_many","view.create"]}' '{"model_operators":["view.create","task.create_many"]}' \
    '{"model_operators":["task.duplicate"]}' '{"model_operators":[]}' '{}'; do
    call get_operators "$input"
    assert_eq "ask" "$VERDICT" "get_operators $input: ask"
done
call execute_operator '{"model":"task","operator":"duplicate","body":{}}'
assert_eq "ask" "$VERDICT" "a task operator the script has no form of: ask"
call execute_operator '{"model":"view","operator":"create","body":{}}'
assert_eq "ask" "$VERDICT" "another operator: ask"
ask_hook 'not json'
assert_eq "ask" "$VERDICT" "unreadable input on a selected call: asked, never silently passed"

# A hook that dies exits 1, which Claude Code reads as "no objection".
for lib in wsl-forward.sh json.sh; do
    mv "$CLONE/.claude/hooks/lib/$lib" "$SANDBOX/kept"
    RAW="$(echo '{"tool_name":"mcp__x__clickup_get_task"}' | bash "$CLONE/.claude/hooks/clickup-connector.sh" 2>/dev/null)"
    assert_eq "0 ask" "$? $(decision_of "$RAW")" "lib/$lib missing: asks"
    mv "$SANDBOX/kept" "$CLONE/.claude/hooks/lib/$lib"
done

# --- 4. every other tool passes, also one that merely mentions ClickUp ---------------------------
for tool in Bash Read Edit PowerShell mcp__mail__send_message mcp__x__list_clickup_like; do
    ask_hook "{\"tool_name\":\"$tool\",\"tool_input\":{}}"
    assert_eq "pass" "$VERDICT" "$tool passes"
done
ask_hook '{"tool_name":"Bash","tool_input":{"command":"echo \"tool_name\":\"mcp__x__clickup_get_task\""}}'
assert_eq "pass" "$VERDICT" "a connector name inside a command is not a connector call"

# --- 5. no connector id in the hook or its wiring -------------------------------------------------
if grep -qE '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}' "$HOOK" "$SETTINGS"; then
    fail "an account id is written into the hook or the settings"
fi

test_finish
