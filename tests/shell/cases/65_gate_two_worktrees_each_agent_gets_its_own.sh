#!/bin/bash
###############################################################################
# Pins: two changed worktrees are not confused -- each stopping subagent gets
# the directory IT wrote to.
#
# THE BUG: the gate took the worktree with the NEWEST changes. With two agents
# in two worktrees, agent A's gate checked agent B's directory: B's half-written
# code blocked A, and A's own change went unchecked. The hook's `cwd` does not
# help -- every subagent of one session reports the session's directory -- so the
# directory is read from the subagent's own transcript (agent_transcript_path).
#
# Both agents below belong to ONE session (same session_id, same cwd). The
# transcripts use the path spellings real ones use from the Windows app: UNC
# paths for the file tools, shell scripts written to a scratch folder, and
# C:\ working directories. `docker` is faked; git, the gate and python are real.
###############################################################################
set -uo pipefail
source "$(dirname "${BASH_SOURCE[0]}")/../lib/harness.sh"
test_start "subagent-quality-gate.sh: two changed worktrees, each agent's own transcript picks its own directory"

HOOK="$REPO_ROOT/.claude/hooks/subagent-quality-gate.sh"
sandbox_init
SANDBOX="$(cd "$SANDBOX" && pwd -P)"

M="$SANDBOX/app"
A="$SANDBOX/app-one"
B="$SANDBOX/app-two"
new_repo "$M" develop
git -C "$M" worktree add -q -b feature/one "$A" >/dev/null 2>&1
git -C "$M" worktree add -q -b feature/two "$B" >/dev/null 2>&1

name_of() { printf 'gatewt-%s-%s' "${1##*/}" "$(printf '%s' "$1" | sha1sum | cut -c1-8)"; }
NM="$(name_of "$M")" NA="$(name_of "$A")" NB="$(name_of "$B")"
export NM NA NB M A B

fake_exe docker <<'EOS'
[ -z "${DOCKER_DOWN:-}" ] || { echo "Cannot connect to the Docker daemon" >&2; exit 1; }
case "$1" in
    inspect)
        case "$2" in "$NM") d="$M" ;; "$NA") d="$A" ;; "$NB") d="$B" ;; *) exit 1 ;; esac
        echo "true|$d|" ;;
    exec)
        case "$*" in
            *"artisan test"*)
                if [ "$4" = "${FAKE_FAIL:-}" ]; then
                    printf '  FAILED  Tests\\Feature\\HalfWrittenTest\n  Tests:    1 failed, 2 passed (5 assertions)\n'
                    exit 1
                fi
                echo "  Tests:    3 passed (5 assertions)" ;;
        esac ;;
esac
exit 0
EOS

# transcript FILE -- a subagent transcript; the python on stdin calls
# use(tool, input, result_delay) for every tool call, in order.
transcript() {
    python3 -c '
import datetime, json, sys, time
out = open(sys.argv[1], "w")
n = [0]
cwd = ["C:\\clone"]
def stamp(t):
    return datetime.datetime.fromtimestamp(t, datetime.timezone.utc).isoformat().replace("+00:00", "Z")
def line(kind, content, t):
    out.write(json.dumps({"type": kind, "cwd": cwd[0], "timestamp": stamp(t),
                          "message": {"role": kind, "content": content}}) + "\n")
def use(tool, data, start=0, end=1):
    n[0] += 1
    i = "toolu_%d" % n[0]
    line("assistant", [{"type": "tool_use", "id": i, "name": tool, "input": data}], time.time() + start)
    line("user", [{"type": "tool_result", "tool_use_id": i, "content": "ok"}], time.time() + end)
def say(text):
    line("assistant", [{"type": "text", "text": text}], time.time())
def unc(p):
    return "\\\\wsl.localhost\\Ubuntu-24.04" + p.replace("/", "\\")
line("user", "Work in %s. Do not touch %s or %s." % (sys.argv[2], sys.argv[3], sys.argv[4]), time.time() - 900)
exec(sys.stdin.read())
' "$1" "$M" "$A" "$B"
}

gate() { # TRANSCRIPT -- the forwarded shape; both agents share session and cwd
    printf '{"session_id":"one-session","cwd":"C:\\\\clone","stop_hook_active":false,"agent_type":"laravel-senior-architect","agent_transcript_path":"%s"}' "$1" |
        env -u REGISTRO_HOOK_ASSUME_WINDOWS -u REGISTRO_TESTS -u REGISTRO_APP_CONTAINER \
            REGISTRO_HOOK_ORIGIN=windows REGISTRO_WSL_TREE="$M" CLAUDE_PROJECT_DIR="$M" \
            bash "$HOOK" >"$SANDBOX/stdout" 2>"$SANDBOX/stderr"
    RC=$?
}
containers() { grep '^docker exec ' "$CALL_LOG" | awk '{print $5}' | sort -u | paste -sd' ' -; }
only() { # CONTAINER LABEL
    assert_eq "$1" "$(containers)" "$2"
}
change() { # FILE [AGE_SECONDS]
    mkdir -p "$(dirname "$1")"
    echo '<?php // x' >"$1"
    [ -z "${2:-}" ] || touch -d "@$(($(date +%s) - $2))" "$1"
}
reset() {
    local t
    for t in "$M" "$A" "$B"; do git -C "$t" reset -q --hard && git -C "$t" clean -fdq; done
    : >"$CALL_LOG"
}

# --- 1. A wrote with the Edit tool; B's change is newer ------------------------
reset
change "$A/app/One.php" 300
change "$B/app/Two.php"
transcript "$SANDBOX/a.jsonl" <<PY
use("Edit", {"file_path": unc("$A/app/One.php"), "old_string": "a", "new_string": "see $B for the other"})
PY
transcript "$SANDBOX/b.jsonl" <<PY
use("Write", {"file_path": unc("$B/app/Two.php"), "content": "<?php"})
PY
: >"$CALL_LOG"
gate "$SANDBOX/a.jsonl"
assert_eq "0" "$RC" "agent A passes"
only "$NA" "agent A: its own directory, although B's change is newer"
assert_contains "$(cat "$SANDBOX/stderr")" "$A" "the gate says which directory"
assert_contains "$(cat "$SANDBOX/stderr")" "wrote" "...and why"
: >"$CALL_LOG"
gate "$SANDBOX/b.jsonl"
only "$NB" "agent B, stopping right after: its own directory"

# --- 2. writes through shell scripts, while also READING the other directory ----
reset
change "$A/app/One.php"
change "$B/app/Two.php" 3600
transcript "$SANDBOX/b.jsonl" <<PY
use("Write", {"file_path": "C:\\\\scratch\\\\r.sh", "content": "cd $B\npython3 - <<E\nopen('app/Two.php','w')\nE\ncat $A/app/One.php\n"}, -3605, -3604)
use("Bash", {"command": "wsl.exe -d Ubuntu-24.04 -- bash /mnt/c/scratch/r.sh"}, -3602, -3598)
PY
gate "$SANDBOX/b.jsonl"
both="$(printf '%s\n%s\n' "$NA" "$NB" | sort | paste -sd' ' -)"
only "$both" "a script file does the writing: no one command ties file, tree and time, so both are checked"
assert_not_contains "$(cat "$SANDBOX/stderr")" "was modified while that command ran" "...and neither is claimed as observed"

# --- 3. 'app' is not found inside 'app-one' -------------------------------------
reset
change "$M/app/Main.php"
change "$A/app/One.php"
transcript "$SANDBOX/a.jsonl" <<PY
use("Bash", {"command": "cd //wsl.localhost/Ubuntu-24.04$A && sed -i s/a/b/ app/One.php"}, -5, 5)
PY
gate "$SANDBOX/a.jsonl"
only "$NA" "a path under app-one is not also a path under app"

# --- 4. a shell variable in front of the directory name -------------------------
reset
change "$A/app/One.php" 300
change "$B/app/Two.php"
transcript "$SANDBOX/a.jsonl" <<'PY'
use("Bash", {"command": "R=/srv/x; cd \"$R/app-one\" && ls"})
PY
gate "$SANDBOX/a.jsonl"
only "$NA" "\$R/app-one names the worktree"
assert_contains "$(cat "$SANDBOX/stderr")" "nothing shows that it wrote there" "...and says it is weaker evidence"

# --- 5. two named, no sign of a write: check both, never pick one silently ------
reset
change "$A/app/One.php" 3600
change "$B/app/Two.php" 3600
transcript "$SANDBOX/a.jsonl" <<PY
use("Bash", {"command": "ls $A $B"})
PY
gate "$SANDBOX/a.jsonl"
only "$(printf '%s\n%s\n' "$NA" "$NB" | sort | paste -sd' ' -)" "both directories are checked"

# --- 6. it wrote in both: both checked, a failure in one still blocks -----------
reset
change "$A/app/One.php"
change "$B/app/Two.php"
transcript "$SANDBOX/a.jsonl" <<PY
use("Write", {"file_path": unc("$A/app/One.php"), "content": "x"})
use("Write", {"file_path": unc("$B/app/Two.php"), "content": "x"})
PY
gate "$SANDBOX/a.jsonl"
only "$(printf '%s\n%s\n' "$NA" "$NB" | sort | paste -sd' ' -)" "both written directories are checked"

# --- 7. the agent's directory has nothing uncommitted: not somebody else's ------
reset
change "$B/app/Two.php"
transcript "$SANDBOX/a.jsonl" <<PY
use("Write", {"file_path": unc("$A/app/One.php"), "content": "x"})
use("Bash", {"command": "cd $A && ls"})
PY
gate "$SANDBOX/a.jsonl"
assert_eq "0" "$RC" "nothing to check is not a block"
assert_eq "" "$(containers)" "B's directory is NOT checked on A's behalf"
assert_contains "$(cat "$SANDBOX/stdout")" "SKIPPED" "...and the user is told"
assert_contains "$(cat "$SANDBOX/stdout")" "$A, which has no uncommitted change" "...which directory was the agent's"
assert_contains "$(cat "$SANDBOX/stdout")" "$B" "...and what else is changed and unchecked"

# --- 8. no answer from the transcript: today's rule (newest), and it says so ----
reset
change "$A/app/One.php" 300
change "$B/app/Two.php"
for t in "$SANDBOX/does-not-exist.jsonl" "$SANDBOX/silent.jsonl"; do
    transcript "$SANDBOX/silent.jsonl" <<PY
use("Read", {"file_path": unc("$A/app/One.php")})
PY
    : >"$CALL_LOG"
    gate "$t"
    only "$NB" "fallback takes the newest change (${t##*/})"
    assert_contains "$(cat "$SANDBOX/stdout")" "FALLBACK" "fallback is visible to the user (${t##*/})"
    assert_contains "$(cat "$SANDBOX/stdout")" "$B" "...with the directory it checked (${t##*/})"
done
assert_contains "$(cat "$SANDBOX/stdout")" "names no working tree" "...and why"

# =============================================================================
# HOW SURE the gate is. Only an Edit/Write call into a tree is strong evidence.
both="$(printf '%s\n%s\n' "$NA" "$NB" | sort | paste -sd' ' -)"
out() { cat "$SANDBOX/stdout"; }
err() { cat "$SANDBOX/stderr"; }

# --- 9. A lists its own tree and cats a file B's agent is writing -------------
# Was: "wrote app-two" -- A blocked on B's half-written code, A's own unchecked.
reset
change "$A/app/One.php" 3600
change "$B/app/Two.php"
transcript "$SANDBOX/a.jsonl" <<PY
use("Bash", {"command": "cd //wsl.localhost/Ubuntu-24.04$A && ls; cat $B/app/Two.php | head -5 2>/dev/null"}, -5, 5)
PY
FAKE_FAIL="$NB" gate "$SANDBOX/a.jsonl"
only "$both" "a read is not a write: A's own tree is checked too"
assert_not_contains "$(err)" "was modified while that command ran" "cat does not count as writing"
assert_eq "2" "$RC" "a real failure on indirect evidence still blocks"
assert_contains "$(err)" "New test failures detected in $B" "...naming the tree"
assert_contains "$(err)" "$B was chosen on INDIRECT evidence" "...saying how it was chosen"
assert_contains "$(err)" "Do not edit files you did not write" "...and not to repair it blindly"
assert_contains "$(err)" "say so in your report and stop" "...but to report it"
gate "$SANDBOX/a.jsonl"
assert_contains "$(out)" "$B was chosen on INDIRECT evidence" "a pass on indirect evidence says so to the user"
assert_contains "$(out)" "$A was chosen on INDIRECT evidence" "...for each such tree"

# --- 10. tree, file and time must come from ONE command ------------------------
reset
change "$B/app/Two.php"
transcript "$SANDBOX/b.jsonl" <<PY
use("Bash", {"command": "sed -n 1p $B/app/Two.php > /dev/null; python3 notes.py $B app/Two.php"}, -900, -899)
use("Bash", {"command": "python3 unrelated.py"}, -5, 5)
PY
gate "$SANDBOX/b.jsonl"
only "$NB" "still checked, on the mention"
assert_contains "$(err)" "nothing shows that it wrote there" "another command's time window proves nothing"
# the same command that names tree and file was running when the file changed
transcript "$SANDBOX/b.jsonl" <<PY
use("Bash", {"command": "cd $B && python3 - <<E\nopen('app/Two.php','w')\nE"}, -5, 5)
PY
gate "$SANDBOX/b.jsonl"
assert_contains "$(err)" "was modified while that command ran" "one command with all three is recognised"
assert_contains "$(err)" "Quality gate passed" "...and the gate ran"
assert_contains "$(out)" "INDIRECT" "...and it is still indirect evidence"

# --- 11. a file-tool write anywhere: indirect evidence elsewhere is ignored ----
reset
change "$A/app/One.php"
change "$B/app/Two.php"
transcript "$SANDBOX/a.jsonl" <<PY
use("Edit", {"file_path": unc("$A/app/One.php"), "old_string": "a", "new_string": "b"}, -5, 5)
use("Bash", {"command": "cd $B && python3 check.py app/Two.php"}, -5, 5)
PY
gate "$SANDBOX/a.jsonl"
only "$NA" "strong evidence for A: B is not checked"
assert_not_contains "$(out)" "INDIRECT" "...and a pass on strong evidence is not called indirect"
FAKE_FAIL="$NA" gate "$SANDBOX/a.jsonl"
assert_eq "2" "$RC" "a failure on strong evidence blocks"
assert_not_contains "$(err)" "Do not edit" "...without telling the author to leave his own code alone"

# --- 12. a memory note is not the agent's place of work ------------------------
reset
change "$A/app/One.php"
transcript "$SANDBOX/a.jsonl" <<PY
use("Write", {"file_path": unc("$M/.claude/agent-memory/x/note.md"), "content": "n"})
use("Bash", {"command": "cd $A && sed -i s/a/b/ app/One.php"}, -5, 5)
PY
gate "$SANDBOX/a.jsonl"
only "$NA" "a note written into the main checkout does not hide the work in app-one"

# --- 13. the agent's text is not evidence ----------------------------------------
reset
change "$A/app/One.php" 3600
change "$B/app/Two.php" 3600
transcript "$SANDBOX/a.jsonl" <<PY
use("Bash", {"command": "cd $A && ls"})
say("I will not touch $B/app/Two.php")
PY
gate "$SANDBOX/a.jsonl"
only "$NA" "a directory quoted in the agent's text is not checked"

# --- 14. a worktree as working directory counts beside a mention ----------------
reset
change "$A/app/One.php" 3600
change "$B/app/Two.php" 3600
transcript "$SANDBOX/a.jsonl" <<PY
cwd[0] = "$A"
use("Bash", {"command": "sed -i s/a/b/ app/One.php"})
use("Bash", {"command": "cat $B/app/Two.php"})
PY
gate "$SANDBOX/a.jsonl"
only "$both" "relative writes in its own worktree are not lost because it also read another"

# --- 15. a transcript line whose message is a string ----------------------------
reset
change "$A/app/One.php" 300
change "$B/app/Two.php"
transcript "$SANDBOX/a.jsonl" <<PY
out.write(json.dumps({"type": "system", "message": "compacted"}) + "\n")
use("Edit", {"file_path": unc("$A/app/One.php"), "old_string": "a", "new_string": "b"})
PY
gate "$SANDBOX/a.jsonl"
only "$NA" "a string message is skipped, not a crash into the fallback"

# --- 16. chose a tree, ran nothing: always visible ------------------------------
reset
echo note >"$A/README.md"
gate "$SANDBOX/does-not-exist.jsonl"
assert_eq "0" "$RC" "no PHP: not a block"
assert_eq "" "$(containers)" "nothing ran"
assert_contains "$(out)" "skipped: no uncommitted PHP in $A" "fallback: the user sees that nothing ran"
transcript "$SANDBOX/a.jsonl" <<PY
use("Write", {"file_path": unc("$A/README.md"), "content": "x"})
PY
gate "$SANDBOX/a.jsonl"
assert_contains "$(out)" "skipped: no uncommitted PHP in $A" "strong evidence: the same"

# --- 17. a cached configuration overrides the test environment -------------------
reset
change "$A/app/One.php"
change "$A/bootstrap/cache/config.php"
gate "$SANDBOX/a.jsonl"
assert_eq "0" "$RC" "not a block"
assert_eq "" "$(containers)" "NOTHING runs: the tests could reach a real database"
assert_contains "$(out)" "cached configuration" "...and the user is told why"
assert_contains "$(out)" "rm $A/bootstrap/cache/config.php" "...and how to remove it"

# --- 18. Docker down is not 'there is no container' ------------------------------
reset
change "$A/app/One.php"
DOCKER_DOWN=1 gate "$SANDBOX/a.jsonl"
assert_contains "$(out)" "Docker daemon cannot be reached" "the real reason"
assert_not_contains "$(out)" "no container 'registro-app'" "...not an absence nobody observed"
assert_not_contains "$(out)" "worktree-stack.sh up" "...and no useless start command"

# --- 19. which commands count as pure reading -----------------------------------
while IFS='|' read -r want cmd; do
    got="$(python3 -c 'import sys; sys.dont_write_bytecode = True; sys.path.insert(0, sys.argv[1]); import agent_tree; print("read" if agent_tree.reader_only(sys.argv[2].replace("<NL>", chr(10)).replace("<PIPE>", "|")) else "other")' \
        "$REPO_ROOT/.claude/hooks/lib" "$cmd" 2>/dev/null || echo error)"
    assert_eq "$want" "$got" "reader_only: $cmd"
done <<'CMDS'
read|cd /x && ls -la; cat a b <PIPE> head -5
read|grep -rn 'a > b' docs 2>/dev/null <PIPE> wc -l
read|git -C /x diff --stat && git -C /x status
read|find . -name '*.php'<NL>tail -3 f 2>&1
read|MSYS_NO_PATHCONV=1 wsl.exe -d Ubuntu-24.04 -- cat /x
other|cat a > b
other|cat a >> b
other|find . -name x -delete
other|find . -exec rm {} ;
other|git diff --output=x
other|git checkout f
other|ls # list<NL>rm f
other|cat $(rm f)
other|sed -i s/a/b/ f
other|bash r.sh
other|cat <<E<NL>x<NL>E
CMDS

test_finish
