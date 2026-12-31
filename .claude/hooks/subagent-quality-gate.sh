#!/usr/bin/env bash
# SubagentStop hook — quality gate for implementation agents
# Runs Pint + tests after laravel-senior-architect or frontend-ui-architect finishes
# Exit 0 = OK, Exit 2 = block (agent must fix issues)
#
# Runs inside WSL even when Claude Code runs from Windows (lib/wsl-forward.sh):
# `docker` does not exist on the Windows side.
#
# WHICH directory: the one the stopping agent wrote to, read from its own
# transcript (lib/agent_tree.py). Several subagents of one session work in
# several git worktrees at once; "the newest change anywhere" hands one agent
# another agent's code. That rule remains only as the fallback for a transcript
# that does not say, and the gate then says it is falling back.
#
# HOW SURE: only an Edit/Write call of the agent into a tree is strong evidence.
# Everything else (a shell command, a mention, the fallback) is indirect: its
# failures still block, but the agent is told not to repair files it did not
# write. A block is exit 2, where Claude Code reads stderr only; the
# systemMessage carries the same on every other outcome.
#
# WHERE: a running container whose /var/www IS that directory (its worktree
# stack, scripts/local/worktree-stack.sh, or the main stack's app container).
# Pint and tests in any other container would check different files and "pass"
# without having looked at the change -- exactly the success this project
# refuses to report. With no such container the gate says SKIPPED, loudly,
# and prints the command that starts one.

set -euo pipefail

_HOOKS="${BASH_SOURCE[0]%/*}"
# shellcheck source=lib/wsl-forward.sh
source "$_HOOKS/lib/wsl-forward.sh"
registro_wsl_forward "${BASH_SOURCE[0]}" "$@"
# shellcheck source=lib/tree.sh
source "$_HOOKS/lib/tree.sh"
# shellcheck source=lib/worktree-stack.sh
source "$_HOOKS/lib/worktree-stack.sh"

hook_read_input

# --- The log -------------------------------------------------------------------
# record TEXT -- a line in a file the coordinating session can read. On exit 0 a
# SubagentStop hook's stderr reaches nobody and its systemMessage reaches only
# the person at the screen, so the session that delegated the work could not
# tell "passed" from "never ran". One file for every worktree, in the main
# checkout (`git worktree list` names it first), and only where storage/logs/
# already exists there (it is gitignored): nothing is created, and a failed
# write never changes the gate's result.
# A stop that is killed from outside, or a hook that never starts, leaves NO
# line -- so a reader compares the line's time with the time the agent started.
GATE_LOG=""
gate_log_find() {
    local from="${CLAUDE_PROJECT_DIR:-.}" main
    if [ "${REGISTRO_HOOK_ORIGIN:-}" = windows ]; then
        from="$REGISTRO_WSL_TREE"
    fi
    main="$(registro_git "$from" worktree list --porcelain 2>/dev/null | sed -n '1s/^worktree //p')" || main=""
    if [ -n "$main" ] && [ -d "$main/storage/logs" ]; then
        GATE_LOG="$main/storage/logs/subagent-quality-gate.log"
    fi
}
record() {
    [ -n "$GATE_LOG" ] || return 0
    { printf '%s %s\n' "$(date '+%Y-%m-%dT%H:%M:%S%z')" "$1" >>"$GATE_LOG"; } 2>/dev/null || true
}
gate_log_find

# Already continuing because of a stop hook: never block twice in a row. Said in
# the log, or the PASSED of an earlier stop would read as the verdict on this one.
if [[ "$HOOK_INPUT" =~ \"stop_hook_active\"[[:space:]]*:[[:space:]]*true ]]; then
    record "NOT VERIFIED -- second stop after a block: nothing was checked again, in any directory; an earlier pass of this agent no longer describes its final state"
    exit 0
fi

REGISTRO_APP_CONTAINER="${REGISTRO_APP_CONTAINER:-registro-app}"

# --- Time budget --------------------------------------------------------------
# settings.json gives this hook 600 s, and Claude Code treats a hook it had to
# kill as "no decision" -- a PASS, silently. So the gate must stop itself first,
# and say so. ONE knob: the total seconds for Pint + tests together, kept below
# that limit (the rest is the kill grace and the WSL shim). Pint takes what it
# needs out of it; the tests get what is left. REGISTRO_GATE_BUDGET_S overrides
# it (tests of the gate itself use a few seconds); a non-number is ignored.
GATE_BUDGET_S=540
case "${REGISTRO_GATE_BUDGET_S:-}" in
    ""|*[!0-9]*) ;;
    *) GATE_BUDGET_S="$REGISTRO_GATE_BUDGET_S" ;;
esac

# --- Which tests run ---------------------------------------------------------
# The full Unit+Feature suite takes ~300 s even with --parallel (~600 s without),
# and 9 classes tagged #[Group('slow')] (the product form ServiceForm*,
# PanelWalkthroughTest, CatalogImportFormParityTest) are a large part of it.
# They only matter when the code they exercise changes, so the default run
# leaves them out (`--exclude-group=slow`) and the FULL run is chosen when a
# changed path matches this list. Keep it explicit; add a path here when a slow
# class starts covering it. Paths are git-relative (ERE, anchored). "Changed"
# includes what the branch has already committed since origin/develop
# (lib/tree.sh), not only the working tree.
#   app/Filament/                  Filament resources/pages -- the product form lives here
#   app/Models/                    PanelWalkthroughTest touches ~25 models; the form edits Service
#   app/Policies/                  the walkthrough exercises every resource's authorisation
#   app/Providers/Filament/        panel registration
#   app/Support/Catalog/           catalog importer building blocks (CatalogProductValidator, ...)
#   app/Actions/Catalog/           ImportCatalog / RevertCatalogImport
#   app/Actions/Inventory/         inventory actions the form / walkthrough run
#   app/Actions/Onboarding/        onboarding actions the walkthrough sets up through
#   resources/views/components/ios/  service-card, rendered by the form's tile preview
#   resources/views/filament/      Filament view overrides
#   database/migrations/           schema the slow classes build
#   database/factories/            the state the slow classes create
#   tests/Feature/Filament/        the slow classes themselves
#   tests/Feature/Catalog/         CatalogImportFormParityTest
# lang/** is deliberately NOT here: the Localisation parity tests that guard it
# are not slow, so they run in the default scope anyway.
# Override per run: REGISTRO_TESTS=full | fast (anything else is ignored, loudly).
SLOW_TRIGGERS_RE='^(app/Filament/|app/Models/|app/Policies/|app/Providers/Filament/|app/Support/Catalog/|app/Actions/(Catalog|Inventory|Onboarding)/|resources/views/(components/ios|filament)/|database/(migrations|factories)/|tests/Feature/(Filament|Catalog)/)'

# A hook's stdout is ONE JSON object, so everything the user must see is
# collected and printed once, by finish().
NOTES=()
BLOCKED=0

# note TEXT -- for the user (systemMessage), for stderr and for the log.
note() {
    NOTES+=("$1")
    echo "subagent-quality-gate: $1" >&2
    record "$1"
}

skipped() {
    note "SKIPPED -- $1. Pint and tests did NOT run for this change."
}

# not_verified MESSAGE -- the check could not reach a verdict. Same exit as
# skipped() (0 + a systemMessage the user sees) but a different word: skipped()
# means "did not run", this means "ran and did not finish". It is deliberately
# not a block: the agent cannot fix a timeout, a second stop passes silently
# anyway (stop_hook_active), and blocking would only buy another full run. What
# matters is that it can never read as a pass.
not_verified() {
    note "NOT VERIFIED -- $1. This is NOT a pass: the change was not checked."
}

finish() {
    local text="" n
    [ "$BLOCKED" -eq 0 ] || exit 2
    for n in ${NOTES[@]+"${NOTES[@]}"}; do
        text="${text:+$text
}subagent-quality-gate: $n"
    done
    [ -z "$text" ] || printf '{"systemMessage":"%s"}\n' "$(hook_json_escape "$text")"
    exit 0
}

# run_limited SECONDS CMD... -- CMD in $TREE under `timeout` (TERM at the limit,
# KILL 5 s later), stdin closed. Sets LIMITED_OUT (stdout+stderr), LIMITED_RC and
# LIMITED_TIMED_OUT=1 only when the TIME LIMIT ended it: 124, or 137 after the
# limit had elapsed -- a 137 that arrives early is something else (an OOM kill)
# and stays an ordinary failure. Not a $(...) function: it sets variables.
LIMITED_OUT="" LIMITED_RC=0 LIMITED_TIMED_OUT=0
run_limited() {
    local limit="$1" started="$SECONDS"
    shift
    # `timeout 0` means NO limit -- the exact failure this exists to prevent.
    [ "$limit" -ge 1 ] || limit=1
    LIMITED_RC=0
    LIMITED_TIMED_OUT=0
    LIMITED_OUT="$(cd "$TREE" && timeout -k 5 "$limit" "$@" </dev/null 2>&1)" || LIMITED_RC=$?
    if [ "$LIMITED_RC" -eq 124 ] || { [ "$LIMITED_RC" -eq 137 ] && [ $((SECONDS - started)) -ge "$limit" ]; }; then
        LIMITED_TIMED_OUT=1
    fi
}

# --- Which directory -----------------------------------------------------------
# every_tree -- all worktrees of the repository, native sessions included.
every_tree() {
    local from="${CLAUDE_PROJECT_DIR:-.}"
    [ "${REGISTRO_HOOK_ORIGIN:-}" = windows ] && from="$REGISTRO_WSL_TREE"
    registro_git "$from" worktree list --porcelain 2>/dev/null | sed -n 's/^worktree //p'
}

# attribution_input -- lib/agent_tree.py's stdin; also fills CHANGED_TREES.
CHANGED_TREES=()
ALL_TREES=()
attribution_input=""
while IFS= read -r tree; do
    [ -n "$tree" ] && [ -d "$tree" ] || continue
    ALL_TREES+=("$tree")
    attribution_input+="T	$tree
"
    changes="$(registro_tree_changes "$tree")" || changes=""
    [ -n "$changes" ] || continue
    CHANGED_TREES+=("$tree")
    while IFS= read -r f; do
        attribution_input+="C	$tree	$f
"
    done <<<"$changes"
done < <(every_tree)

if [ "${#ALL_TREES[@]}" -eq 0 ]; then
    skipped "no git work tree found to inspect (REGISTRO_WSL_TREE=${REGISTRO_WSL_TREE:-unset})"
    finish
fi
if [ "${#CHANGED_TREES[@]}" -eq 0 ]; then
    echo "No changes in any tree — skipping quality gate." >&2
    record "nothing to check -- no work tree has an uncommitted change"
    exit 0
fi

# attribute -- sets METHOD, TARGETS and EVIDENCE (one per target) from the
# agent's transcript; non-zero with FALLBACK_WHY when the transcript cannot say.
METHOD=""
TARGETS=()
EVIDENCE=()
FALLBACK_WHY=""
attribute() {
    local AGENT_TRANSCRIPT="" out evidence tree
    hook_parse AGENT_TRANSCRIPT:agent_transcript_path || {
        FALLBACK_WHY="the hook input could not be parsed"
        return 1
    }
    [ -n "$AGENT_TRANSCRIPT" ] || {
        FALLBACK_WHY="the hook input names no agent transcript"
        return 1
    }
    case "$AGENT_TRANSCRIPT" in \~/*) AGENT_TRANSCRIPT="$HOME/${AGENT_TRANSCRIPT#\~/}" ;; esac
    hook_to_wsl_path "$AGENT_TRANSCRIPT"
    out="$(printf '%s' "$attribution_input" | "$HOOK_PYTHON" -X utf8 "$_HOOKS/lib/agent_tree.py" "$HOOK_WSL_PATH")" || {
        FALLBACK_WHY="the agent's transcript could not be read ($HOOK_WSL_PATH)"
        return 1
    }
    METHOD="${out%%$'\n'*}"
    while IFS=$'\t' read -r evidence tree; do
        [ -n "$tree" ] || continue
        EVIDENCE+=("$evidence")
        TARGETS+=("$tree")
    done <<<"${out#"$METHOD"}"
    if [ "$METHOD" = none ]; then
        FALLBACK_WHY="the agent's transcript names no working tree"
        return 1
    fi
    [ "${#TARGETS[@]}" -gt 0 ] || {
        FALLBACK_WHY="the transcript gave no directory"
        return 1
    }
}

if attribute; then
    if [ "$METHOD" = clean ]; then
        others=""
        for tree in "${CHANGED_TREES[@]}"; do others="${others:+$others, }$tree"; done
        skipped "the agent's transcript points at $(printf '%s, ' "${TARGETS[@]}" | sed 's/, $//'), which has no uncommitted change. Changes elsewhere are not attributed to this agent and were not checked: $others"
        finish
    fi
else
    # The behaviour from before the transcript was read: the newest change.
    if ! registro_active_tree; then
        skipped "$FALLBACK_WHY, and the session's own directory has no change. Changed elsewhere: $(printf '%s, ' "${CHANGED_TREES[@]}" | sed 's/, $//')"
        finish
    fi
    TARGETS=("$REGISTRO_ACTIVE_TREE")
    EVIDENCE=(fallback)
fi

# why_of EVIDENCE -- the reason a directory was chosen, in words.
why_of() {
    case "$1" in
        wrote) echo "the agent wrote there" ;;
        shell) echo "a file that a command of the agent names was modified while that command ran" ;;
        named) echo "the agent's commands name it; nothing shows that it wrote there" ;;
        cwd) echo "it is the working directory in the agent's transcript" ;;
        fallback) echo "FALLBACK to the newest changes, because $FALLBACK_WHY" ;;
        *) echo "unknown evidence '$1'" ;;
    esac
}

# blocked REASON -- this directory fails the gate. On indirect evidence the agent
# must not go and repair somebody else's half-written work.
blocked() {
    BLOCKED=1
    record "BLOCKED -- $TREE: $1"
    [ "$WEAK" -eq 1 ] || return 0
    echo "NOTE: $TREE was chosen on INDIRECT evidence ($WHY), not because you are known to have written there." >&2
    echo "Do not edit files you did not write. If these failures are not from your work, say so in your report and stop." >&2
}

# gate_tree TREE EVIDENCE -- Pint and tests for one directory. Sets BLOCKED or a
# note; never exits, so a second directory still gets its check.
gate_tree() {
TREE="$1"
local changes changed_php cached
WHY="$(why_of "$2")"
WEAK=0
if [ "$2" != wrote ]; then
    WEAK=1
    note "$TREE was chosen on INDIRECT evidence -- $WHY"
fi
changes="$(registro_tree_changes "$TREE")"
changed_php=$(printf '%s\n' "$changes" | grep -c '\.php$' || true)
if [ "$changed_php" -eq 0 ]; then
    note "skipped: no uncommitted PHP in $TREE -- Pint and tests did not run there."
    return 0
fi
# A cached configuration outranks the container's environment AND .env.testing:
# a test run would use whatever database it was built with.
cached="$TREE/bootstrap/cache/config.php"
if [ -e "$cached" ]; then
    skipped "$TREE has a cached configuration (bootstrap/cache/config.php), which overrides the test environment, so a test run could write to a real database. Remove it: rm $(printf '%q' "$cached")"
    return 0
fi
if ! registro_container_for "$TREE"; then
    if [ "$REGISTRO_DOCKER_DOWN" -eq 1 ]; then
        skipped "the changes are in $TREE and $REGISTRO_CONTAINER_WHY. Start Docker"
    else
        skipped "the changes are in $TREE and no running container mounts it ($REGISTRO_CONTAINER_WHY), so Pint/tests elsewhere would check different files. Start one with: $(registro_stack_command "$TREE" "$_HOOKS/../..")"
    fi
    return 0
fi
if [ $((GATE_BUDGET_S - SECONDS)) -lt 1 ]; then
    not_verified "the ${GATE_BUDGET_S} s budget was used up before $TREE, so it was not checked"
    return 0
fi

echo "Quality gate on $TREE in container '$REGISTRO_CONTAINER' -- $WHY" >&2

# Run Pint check
echo "Running Pint style check..." >&2
run_limited "$((GATE_BUDGET_S - SECONDS))" docker exec -w /var/www "$REGISTRO_CONTAINER" ./vendor/bin/pint --test
if [ "$LIMITED_TIMED_OUT" -eq 1 ]; then
    not_verified "Pint did not finish within the ${GATE_BUDGET_S} s budget and was killed ($TREE)"
    return 0
fi
if [ "$LIMITED_RC" -ne 0 ]; then
    echo "BLOCKED: Pint style check failed in $TREE." >&2
    echo "$LIMITED_OUT" | tail -20 >&2
    echo "" >&2
    echo "Fix style issues before completing." >&2
    blocked "Pint style check failed"
    return 0
fi

echo "Pint: OK" >&2

# Pick the test scope (see SLOW_TRIGGERS_RE at the top), and say which and why.
TEST_ARGS=(--parallel --exclude-group=slow)
SCOPE="fast (excluding group 'slow')"
SLOW_HIT="$(registro_tree_scope_changes "$TREE" | grep -E "$SLOW_TRIGGERS_RE" | head -3 | paste -sd, - || true)"
if [ -n "$SLOW_HIT" ]; then
    TEST_ARGS=(--parallel)
    SCOPE="full (including group 'slow')"
    SCOPE_WHY="changed: $SLOW_HIT"
else
    SCOPE_WHY="no changed path touches an area the slow classes exercise"
fi
case "${REGISTRO_TESTS:-}" in
    "") ;;
    full)
        TEST_ARGS=(--parallel)
        SCOPE="full (including group 'slow')"
        SCOPE_WHY="REGISTRO_TESTS=full"
        ;;
    fast)
        TEST_ARGS=(--parallel --exclude-group=slow)
        SCOPE="fast (excluding group 'slow')"
        SCOPE_WHY="REGISTRO_TESTS=fast"
        ;;
    *)
        echo "subagent-quality-gate: WARNING: ignoring REGISTRO_TESTS='${REGISTRO_TESTS}' (expected 'full' or 'fast'); using the automatic scope." >&2
        ;;
esac

# Run tests
echo "Running PHPUnit tests: $SCOPE -- $SCOPE_WHY" >&2
TEST_LIMIT=$((GATE_BUDGET_S - SECONDS))
if [ "$TEST_LIMIT" -lt 1 ]; then
    not_verified "Pint used up the whole ${GATE_BUDGET_S} s budget, so the tests of $TREE were not started"
    return 0
fi
run_limited "$TEST_LIMIT" docker exec -w /var/www "$REGISTRO_CONTAINER" php artisan test "${TEST_ARGS[@]}"
TEST_RC="$LIMITED_RC"
TEST_RESULT="$LIMITED_OUT"
if [ "$LIMITED_TIMED_OUT" -eq 1 ]; then
    # Killing the docker client does not stop the process it started inside the
    # container, so the suite may still be running there.
    printf '%s\n' "$TEST_RESULT" | sed 's/\x1b\[[0-9;]*[A-Za-z]//g' | tail -5 >&2
    not_verified "tests exceeded ${TEST_LIMIT} s on $TREE (scope: ${SCOPE}) and were killed; the result is unknown, and the run may still be going inside the container"
    return 0
fi

# "Tests passed" needs POSITIVE evidence the suite ran to completion: the summary
# line (`Tests:  12 passed ...`). It used to count the word FAILED, so a suite that
# never started -- container error, fatal PHP error, missing autoload -- printed no
# FAILED line at all and went through as "Tests: OK".
CLEAN=$(printf '%s\n' "$TEST_RESULT" | sed 's/\x1b\[[0-9;]*[A-Za-z]//g')
SUMMARY=$(printf '%s\n' "$CLEAN" | grep -E '^[[:space:]]*Tests:[[:space:]]+[0-9]+' | tail -1 || true)

if [ -z "$SUMMARY" ]; then
    echo "BLOCKED: the test suite of $TREE did not report a result (exit $TEST_RC, no 'Tests: N ...' summary) -- it crashed or never started. NOT counted as a pass." >&2
    printf '%s\n' "$CLEAN" | tail -20 >&2
    blocked "the test suite reported no result (exit $TEST_RC)"
    return 0
fi

if [ "$TEST_RC" -ne 0 ]; then
    # Failing tests are the lines that carry the FAILED marker. There is no list of
    # excused failures: the 2026-03 one was deleted on 2026-12-29, when all of its
    # tests passed. Every failure blocks.
    FAILING=$(printf '%s\n' "$CLEAN" | grep -E '(^|[[:space:]])(FAILED|⨯)[[:space:]]' || true)
    if [ -z "$FAILING" ]; then
        echo "BLOCKED: the suite of $TREE exited $TEST_RC but no failing test was identified ('$SUMMARY'). NOT counted as a pass." >&2
        printf '%s\n' "$CLEAN" | tail -20 >&2
        blocked "the suite exited $TEST_RC with no failing test identified ($SUMMARY)"
        return 0
    fi
    echo "BLOCKED: New test failures detected in $TREE ($SUMMARY)." >&2
    printf '%s\n' "$FAILING" >&2
    echo "" >&2
    echo "Fix new test failures before completing." >&2
    blocked "test failures ($SUMMARY)"
    return 0
else
    # Name the scope: a pass of the fast scope is not a pass of the group it left out.
    echo "Tests: OK, $SCOPE ($SUMMARY)" >&2
fi
echo "Quality gate passed." >&2
record "PASSED -- $TREE in '$REGISTRO_CONTAINER': Pint OK; tests $SCOPE ($(printf '%s' "$SUMMARY" | sed 's/^[[:space:]]*//'))"
if registro_lock_differs "$TREE" "$REGISTRO_CONTAINER_VENDOR"; then
    note "PASSED WITH A RESERVATION for $TREE -- its composer.lock differs from the one vendor/ in '$REGISTRO_CONTAINER' was installed from, so the tests ran against other packages"
fi
}

command -v docker >/dev/null 2>&1 || {
    skipped "docker is not available in this environment"
    finish
}
command -v timeout >/dev/null 2>&1 || {
    skipped "timeout (coreutils) is not available, so the gate cannot bound the test run"
    finish
}

for i in "${!TARGETS[@]}"; do
    gate_tree "${TARGETS[$i]}" "${EVIDENCE[$i]}"
done
finish
