#!/bin/bash
###############################################################################
# Pins: an agent with `memory:` and a read-only `tools:` allowlist must deny
# Write and Edit explicitly (cc-doctor 3d).
#
# THE FAILURE (2026-12-30): agent-security-audit-specialist was rewritten as a
# read-only reviewer: `tools: Read, Grep, Glob, Bash, WebSearch, WebFetch` and
# `memory: project`. Turning memory on adds Write and Edit to an agent whatever
# its allowlist says, and not only inside the memory directory, so the reviewer
# could rewrite the repository while its file read as read-only. An independent
# review caught it; nothing automatic did. web-research-specialist carried the
# same combination.
#
# Proved in both directions:
#   * the agents shipped in this repo are clean;
#   * memory + an allowlist without Write and Edit is flagged, by agent name,
#     also when only one of the two is denied, also in YAML list form;
#   * a writing agent with memory, a read-only agent without memory, and a
#     read-only agent that denies both are not flagged;
#   * every YAML spelling of the lists is read the same way: block lists
#     (indented and at column zero), flow lists, quotes, comments, blank lines.
#
# The first version of the check piped printf into `grep -q` under pipefail and
# flagged a writing agent at random; section 3 runs the clean set repeatedly.
###############################################################################
set -uo pipefail
source "$(dirname "${BASH_SOURCE[0]}")/../lib/harness.sh"
test_start "cc-doctor.sh: memory on an agent with a read-only tools list must come with disallowedTools"

sandbox_init

P="$SANDBOX/proj"
USERDIR="$SANDBOX/userdir"
HOMEDIR="$SANDBOX/home"
mkdir -p "$USERDIR" "$HOMEDIR"

build() { # a fresh, committed project carrying THIS repo's real agents
    rm -rf "$P" "$HOMEDIR/.claude.json"
    mkdir -p "$P/scripts" "$P/.claude/hooks" "$P/.claude/agents"
    new_repo "$P" develop
    cp -r "$REPO_ROOT/.claude/hooks/." "$P/.claude/hooks/"
    cp "$REPO_ROOT/.claude/settings.json" "$P/.claude/settings.json"
    cp "$REPO_ROOT/.claude/agents/"*.md "$P/.claude/agents/"
    cp "$REPO_ROOT/scripts/cc-doctor.sh" "$P/scripts/cc-doctor.sh"
    chmod +x "$P"/.claude/hooks/*.sh "$P"/.claude/hooks/lib/*.sh "$P"/scripts/cc-doctor.sh
    git -C "$P" add -A && git -C "$P" commit -qm project >/dev/null
    touch "$P/.claude/.cc-doctor-mcp-stamp" # MCP health is checked weekly; not what this tests
}

doctor() { # -> OUT, RC
    OUT="$(env -u REGISTRO_HOOK_ORIGIN -u REGISTRO_HOOK_ASSUME_WINDOWS HOME="$HOMEDIR" \
        CLAUDE_CONFIG_DIR="$USERDIR" REGISTRO_WIN_CLONE= bash "$P/scripts/cc-doctor.sh" 2>&1)"
    RC=$?
}

AG="$P/.claude/agents"
MARK="has 'memory:' and a 'tools:' allowlist without Write and Edit"

write_agent() { # NAME FRONTMATTER-LINES
    printf -- '---\nname: %s\ndescription: fixture\nmodel: sonnet\n%s\n---\n\n# %s\n\nBody.\n' \
        "$1" "$2" "$1" >"$AG/$1.md"
}

# --- 0. the agents shipped in this repo are clean ------------------------------------------
build
doctor
assert_not_contains "$OUT" "$MARK" "shipped agents: no memory finding"
assert_eq "0" "$RC" "shipped agents: exit 0"
assert_contains "$OUT" "cc-doctor: clean" "shipped agents: reported clean"

# --- 1. the mistake is flagged ---------------------------------------------------------------
build
write_agent fixture-reader $'tools: Read, Grep, Glob, Bash\nmemory: project'
doctor
assert_eq "1" "$RC" "memory on a read-only allowlist: findings"
assert_contains "$OUT" "agent fixture-reader $MARK" "...the agent is named"
assert_contains "$OUT" "not denied: Write Edit" "...and both tools are listed as not denied"
assert_contains "$OUT" "memory adds both back" "...and the finding says why"

# only one of the two taken back
build
write_agent fixture-half $'tools: Read, Grep\ndisallowedTools: Write\nmemory: user'
doctor
assert_eq "1" "$RC" "only Write denied: findings"
assert_contains "$OUT" "agent fixture-half $MARK" "...the agent is named"
assert_contains "$OUT" "not denied: Edit)" "...and only Edit is listed"

# a scoped entry is not the plain tool name
build
write_agent fixture-scoped $'tools: Read, Grep\ndisallowedTools: Write(docs/**), Edit\nmemory: project'
doctor
assert_contains "$OUT" "agent fixture-scoped $MARK" "a scoped Write(...) entry does not count as denying Write"

# YAML list form
build
write_agent fixture-list $'tools:\n  - Read\n  - Grep\nmemory: project'
doctor
assert_contains "$OUT" "agent fixture-list $MARK" "allowlist written as a YAML list: flagged"

# every spelling of the lists that hides the mistake from a careless parser
build
write_agent fixture-col0 $'tools:\n- Read\n- Grep\nmemory: project'
write_agent fixture-flow $'tools: [Read, Grep]\nmemory: project'
write_agent fixture-quoted $'tools: ["Read", \'Grep\']\nmemory: project'
write_agent fixture-comment $'tools: Read, Grep # no Write, Edit, on purpose\nmemory: project'
write_agent fixture-deny-comment $'tools: Read\ndisallowedTools: Bash # later add, Write, Edit, here\nmemory: project'
write_agent fixture-blank $'tools:\n\n  - Read\n  - Grep\nmemory: project'
write_agent fixture-hash $'tools:\n# only reading\n  - Read\nmemory: project'
doctor
assert_eq "1" "$RC" "list spellings: findings"
for a in col0 flow quoted comment deny-comment blank hash; do
    assert_contains "$OUT" "agent fixture-$a $MARK" "fixture-$a is flagged"
done

# the original state, put back on the real agent
build
sed -i '/^disallowedTools:/d' "$AG/agent-security-audit-specialist.md"
doctor
assert_eq "1" "$RC" "the security agent without disallowedTools: findings"
assert_contains "$OUT" "agent agent-security-audit-specialist $MARK" "...flagged on the real agent file"

# --- 2. what must not be flagged ---------------------------------------------------------------
build
write_agent fixture-writer $'tools: Read, Write, Edit, Grep\nmemory: project'
write_agent fixture-denied $'tools: Read, Grep, Glob\ndisallowedTools: Write, Edit\nmemory: project'
write_agent fixture-denied-list $'tools: Read, Grep\ndisallowedTools:\n  - Edit\n  - Write\nmemory: project'
write_agent fixture-no-memory 'tools: Read, Grep, Glob, Bash'
write_agent fixture-inherits 'memory: project'
write_agent fixture-denied-col0 $'tools: Read\ndisallowedTools:\n- Write\n- Edit\nmemory: project'
write_agent fixture-denied-quoted $'tools: Read\ndisallowedTools: ["Write", \'Edit\']\nmemory: project'
write_agent fixture-denied-comment $'tools: Read, Grep\ndisallowedTools: Write, Edit # on purpose\nmemory: project'
write_agent fixture-denied-blank $'tools: Read\ndisallowedTools:\n  - Write\n\n  - Edit\nmemory: project'
write_agent fixture-writer-comment $'tools: Read, Write # writes reports\nmemory: project'
write_agent fixture-empty-memory $'tools: Read, Grep\nmemory:'
doctor
assert_not_contains "$OUT" "$MARK" "writer, denied (both forms), no memory, no allowlist: no memory finding"
assert_eq "0" "$RC" "...and exit 0"
assert_contains "$OUT" "cc-doctor: clean" "...reported clean"

# the word in the body is not frontmatter
build
printf -- '---\nname: fixture-body\ndescription: fixture\nmodel: sonnet\ntools: Read, Grep\n---\n\nmemory: project is described here.\n' \
    >"$AG/fixture-body.md"
doctor
assert_not_contains "$OUT" "fixture-body" "memory: only in the body: no finding"

# --- 3. the answer does not depend on timing ------------------------------------------------------
# Same clean set as section 2, asked again and again: a lookup that races would flag one at random.
BAD=0
for _ in 1 2 3 4 5 6 7 8 9 10 11 12; do
    doctor
    [ "$RC" = "0" ] || BAD=$((BAD + 1))
done
assert_eq "0" "$BAD" "the clean set stays clean over 12 runs (fixture-body is not flagged either)"

test_finish
