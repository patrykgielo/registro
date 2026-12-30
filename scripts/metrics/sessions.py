#!/usr/bin/env python3
"""One line per Claude Code session: how long the main thread and the subagents worked.

Input is a directory of session transcripts: <DIR>/<session>.jsonl, with the subagent
transcripts of a session in <DIR>/<session>/subagents/*.jsonl (and *.meta.json).

"Busy" time is the union of (a) stretches between consecutive events no more than 3 minutes
apart and (b) tool calls, from the call to its result. A single tool call longer than 30
minutes is treated as a hang: it is listed as an anomaly and left out. Two kinds of call are
different. A question to the owner (AskUserQuestion) is a wait, never work, however long.
A call of another agent (Agent, Task) has no such limit.

--json-out writes the parsed data for agent_time.py. The report and that file are private:
they carry session titles, agent descriptions, the commands and descriptions of long or
hung tool calls, and costs. The text of the owner's messages is not stored, only their
times. Both refuse to be written inside a git working tree.
"""

import sys

sys.dont_write_bytecode = True

import collections  # noqa: E402
import glob  # noqa: E402
import json  # noqa: E402
import os  # noqa: E402
import re  # noqa: E402
from datetime import datetime  # noqa: E402

import common  # noqa: E402

CAP = 1800  # a single tool call longer than this is a hang, not work
IDLE_GAP = 180  # events further apart than this do not count as continuous work
HOUR = 3600.0
DATA_FORMAT = 2  # of --json-out; raise it when the meaning of a field changes

# A "user" message that starts like this was written by the harness, not by a person.
AUTO = (
    "<task-notification", "[SYSTEM NOTIFICATION", "<system-reminder", "<local-command",
    "<side-sessions-event", "<ci-monitor-event", "<command-name", "<agent-message",
    "[Request interrupted", "<user-prompt-submit-hook", "Caveat:", "<bash-", "<teammate-message",
)
REVIEW = {
    "code-reviewer", "devops-engineer", "agent-security-audit-specialist",
    "ui-quality-reviewer",
    # retired 2026-12-30; kept so that older sessions are still categorised
    "frontend-quality-auditor", "design-system-guardian",
}
RESEARCH = {
    "Explore", "web-research-specialist", "general-purpose", "claude-code-guide", "Plan",
    "web-fetch", "claude",
}
IMPL = {
    "laravel-senior-architect", "frontend-ui-architect", "registro-devops-engineer",
    "project-coordinator",
}
FIXRE = re.compile(
    r"findings|review found|code review|reviewer|po review|fix round|round 2|second round"
    r"|re-review|uwag[ia] z review|review comments",
    re.I,
)


def tool_category(name, inp):
    if name in ("Bash", "PowerShell"):
        command = str(inp.get("command") or "")
        if re.search(r"artisan test|phpunit|pint|tests/shell|paratest", command):
            return "tests_lint"
        if "npm run build" in command or "vite build" in command:
            return "build"
        if re.search(r"gh pr checks|gh run (watch|view|list)|--watch", command):
            return "ci_wait"
        if re.search(r"\bsleep \d", command):
            return "sleep_poll"
        if re.search(r"\bgh |\bgit ", command):
            return "git_gh"
        return "shell_other"
    if name in ("Agent", "Task"):
        return "agent_call"
    if "chrome" in name or "Claude_Browser" in name or "computer-use" in name:
        return "browser"
    if "clickup" in name.lower():
        return "clickup"
    if name == "AskUserQuestion":
        return "ask_user"
    if name in ("Read", "Grep", "Glob", "Edit", "Write", "NotebookEdit"):
        return "files"
    return "other_tool"


def parse(path, window, stats):
    """Read one transcript line by line, keeping only what falls inside the window."""
    events = []
    uses = {}  # tool_use id -> (time, name, input)
    tooldur = collections.Counter()
    toolcnt = collections.Counter()
    pairs = []
    usage = {}  # message id -> (model, usage)
    prompts = []
    asks = []
    costs = {}
    title = None
    first_prompt = None
    anomalies = []
    longcalls = []
    last_time = None
    with open(path, encoding="utf-8", errors="replace") as handle:
        for line in handle:
            head = line[:80]
            if '"type":"api-request' in head or '"type": "api-request' in head or "file-history" in head:
                continue
            try:
                record = json.loads(line)
            except ValueError:
                record = None
            if not isinstance(record, dict):
                stats["unreadable lines"] += 1
                continue
            kind = record.get("type")
            if kind == "cost-state":
                # A cost record carries no timestamp of its own, only the start of the process.
                # It is a running total, so the last one written before the cut-off counts.
                started = record.get("startTime") or 0
                if not isinstance(started, (int, float)) or not isinstance(record.get("totalCostUSD", 0), (int, float)):
                    stats["unreadable lines"] += 1
                    continue
                started /= 1000
                if window.before_end(started) and (last_time is None or window.before_end(last_time)):
                    costs[record.get("startTime")] = record
                continue
            if kind == "custom-title":
                title = record.get("customTitle")
                continue
            if kind not in ("user", "assistant") or "timestamp" not in record:
                continue
            try:
                moment = common.parse_time(record["timestamp"]).timestamp()
            except (AttributeError, TypeError, ValueError):
                stats["unreadable lines"] += 1
                continue
            last_time = moment
            if not window.contains(moment):
                continue
            message = record.get("message") or {}
            if not isinstance(message, dict):
                stats["unreadable lines"] += 1
                continue
            content = message.get("content")
            events.append(moment)
            if kind == "assistant":
                if message.get("id") and isinstance(message.get("usage"), dict):
                    usage[message["id"]] = (message.get("model"), message["usage"])
                for block in content if isinstance(content, list) else []:
                    if isinstance(block, dict) and block.get("type") == "tool_use" and block.get("id"):
                        inp = block.get("input")
                        uses[block["id"]] = (moment, str(block.get("name")), inp if isinstance(inp, dict) else {})
            elif isinstance(content, list) and any(
                isinstance(b, dict) and b.get("type") == "tool_result" for b in content
            ):
                for block in content:
                    if not (isinstance(block, dict) and block.get("type") == "tool_result"):
                        continue
                    use = uses.get(block.get("tool_use_id"))
                    if not use:
                        continue
                    started, name, inp = use
                    duration = moment - started
                    category = tool_category(name, inp)
                    if category == "ask_user":
                        asks.append((started, moment))  # a wait for a person, not work
                        continue
                    if duration > CAP and category != "agent_call":
                        anomalies.append(
                            (duration, name, str(inp.get("description") or inp.get("command") or "")[:100])
                        )
                        continue
                    tooldur[category] += duration
                    toolcnt[category] += 1
                    pairs.append((started, moment))
                    if duration >= 20 and name in ("Bash", "PowerShell"):
                        longcalls.append(
                            (
                                round(duration),
                                category,
                                str(inp.get("description") or "")[:90],
                                str(inp.get("command") or "")[:160],
                                started,
                                moment,
                            )
                        )
            elif not record.get("isMeta") and not record.get("isCompactSummary"):
                if isinstance(content, str):
                    text = content
                else:
                    text = " ".join(
                        str(b.get("text", ""))
                        for b in (content if isinstance(content, list) else [])
                        if isinstance(b, dict) and b.get("type") == "text"
                    )
                text = text.strip()
                if text and not text.startswith(AUTO):
                    prompts.append(moment)  # the time only: the text is not kept
                if first_prompt is None:
                    first_prompt = text[:1500]
    return dict(
        anomalies=anomalies, longcalls=longcalls, ev=sorted(events), pairs=pairs, tooldur=tooldur,
        toolcnt=toolcnt, usage=usage, prompts=prompts, asks=asks, costs=costs, title=title,
        first_prompt=first_prompt,
    )


def merge(intervals):
    merged = []
    for start, end in sorted(intervals):
        if merged and start <= merged[-1][1]:
            merged[-1] = (merged[-1][0], max(merged[-1][1], end))
        else:
            merged.append((start, end))
    return merged


def subtract(intervals, holes):
    """The parts of intervals that no hole covers."""
    holes = merge(holes)
    left = []
    for start, end in intervals:
        over = [(a, b) for a, b in holes if a < end and b > start]
        if not over:
            left.append((start, end))
            continue
        for a, b in over:
            if a > start:
                left.append((start, a))
            start = max(start, b)
        if start < end:
            left.append((start, end))
    return left


def busy_intervals(events, pairs, questions):
    close = [(a, b) for a, b in zip(events, events[1:]) if b - a <= IDLE_GAP]
    # A quickly answered question leaves events close together; it is still not work.
    return merge(subtract(merge(close), questions) + pairs)


def total(intervals):
    return sum(end - start for start, end in intervals)


def output_tokens(usage):
    return sum(u.get("output_tokens", 0) for _, u in usage.values())


def context_tokens(usage):
    return sum(
        u.get("input_tokens", 0)
        + u.get("cache_read_input_tokens", 0)
        + u.get("cache_creation_input_tokens", 0)
        for _, u in usage.values()
    )


def subagent_category(agent_type, first_prompt, description):
    if agent_type in REVIEW:
        return "review"
    if agent_type in RESEARCH:
        return "research"
    if agent_type == "test-engineer":
        return "tests_authoring"
    if agent_type in IMPL:
        if FIXRE.search(first_prompt[:1500]) or FIXRE.search(description):
            return "fix_round"
        return "implementation"
    if agent_type == "clickup-task-manager":
        return "clickup"
    return "other"


def read_subagents(directory, window, stats):
    subagents = []
    pattern = os.path.join(glob.escape(directory), "subagents", "*.jsonl")
    for path in sorted(glob.glob(pattern)):
        meta = {}
        try:
            with open(path[:-6] + ".meta.json", encoding="utf-8") as handle:
                meta = json.load(handle)
        except (OSError, ValueError):
            meta = None
        if not isinstance(meta, dict):
            meta = {}
            stats["subagent transcripts without readable meta.json"] += 1
        data = parse(path, window, stats)
        if not data["ev"]:
            continue
        agent_type = str(meta.get("agentType") or "?")
        description = str(meta.get("description") or "")
        intervals = busy_intervals(data["ev"], data["pairs"], data["asks"])
        subagents.append(
            dict(
                id=os.path.basename(path)[6:-6], type=agent_type,
                cat=subagent_category(agent_type, data["first_prompt"] or "", description),
                desc=description, t0=data["ev"][0], t1=data["ev"][-1], busy=total(intervals),
                iv=intervals, tooldur=dict(data["tooldur"]), toolcnt=dict(data["toolcnt"]),
                anomalies=data["anomalies"], longcalls=data["longcalls"],
                out=output_tokens(data["usage"]), ctx=context_tokens(data["usage"]),
                turns=len(data["usage"]), questions=data["asks"],
            )
        )
    return subagents


def input_files(directory):
    """Every file under DIRECTORY that reading it would open."""
    top = glob.escape(directory)
    patterns = ("*.jsonl", os.path.join("*", "subagents", "*.jsonl"), os.path.join("*", "subagents", "*.meta.json"))
    return [path for pattern in patterns for path in glob.glob(os.path.join(top, pattern))]


def read_sessions(directory, window, excluded=()):
    """Parse every session transcript under DIRECTORY. Returns a list of dicts."""
    if not os.path.isdir(directory):
        common.die("transcript directory does not exist: %s" % directory)
    files = sorted(glob.glob(os.path.join(glob.escape(directory), "*.jsonl")))
    if not files:
        common.die("no *.jsonl transcripts in %s" % directory)
    for prefix in excluded:
        if not any(os.path.basename(f).startswith(prefix) for f in files):
            common.die("--exclude-session %s matches no transcript" % prefix)

    stats = collections.Counter()
    sessions = []
    for path in files:
        session_id = os.path.basename(path)[:-6]
        if any(session_id.startswith(prefix) for prefix in excluded):
            continue
        main = parse(path, window, stats)
        subagents = read_subagents(path[:-6], window, stats)
        if not main["ev"] and not subagents:
            continue
        main_iv = busy_intervals(main["ev"], main["pairs"], main["asks"])
        sub_iv = [i for s in subagents for i in s["iv"]]
        all_iv = merge(main_iv + sub_iv)
        first = main["ev"][0] if main["ev"] else min(s["t0"] for s in subagents)
        last = max(([main["ev"][-1]] if main["ev"] else []) + [s["t1"] for s in subagents])
        asked = main["asks"] + [q for s in subagents for q in s["questions"]]
        # Waiting on a question is time in which no agent worked until the answer came.
        questions = [(total(subtract([q], all_iv)), q[0]) for q in sorted(asked)]
        occupied = merge(all_iv + asked)  # so that a question is not also counted as a pause
        gaps = []  # (seconds, ended by a person's prompt, began, ended)
        for (_, end), (start, _) in zip(occupied, occupied[1:]):
            by_user = any(abs(moment - start) < 5 for moment in main["prompts"])
            gaps.append((start - end, by_user, end, start))
        sessions.append(
            dict(
                sid=session_id[:8], title=main["title"], t0=first, t1=last,
                prompts=len(main["prompts"]), main_busy=total(main_iv), all_busy=total(all_iv),
                sub_busy_sum=sum(s["busy"] for s in subagents), sub_union=total(merge(sub_iv)),
                nsub=len(subagents), gaps=gaps, miv=main_iv, alliv=all_iv, ptimes=main["prompts"],
                anomalies=main["anomalies"], longcalls=main["longcalls"],
                tooldur=dict(main["tooldur"]), toolcnt=dict(main["toolcnt"]),
                asks=[end - start for start, end in asked], questions=questions,
                cost=sum(c.get("totalCostUSD", 0) for c in main["costs"].values()),
                main_out=output_tokens(main["usage"]), main_ctx=context_tokens(main["usage"]),
                subs=[{k: v for k, v in s.items() if k != "iv"} for s in subagents],
                subiv=[(s["cat"], s["type"], s["iv"]) for s in subagents],
            )
        )
        print("parsed %s: %d subagent(s)" % (session_id[:8], len(subagents)), file=sys.stderr)
    for what, count in stats.items():
        common.warn("%d %s" % (count, what))
    if not sessions:
        common.die("no events in the window; check --transcripts, --since and --until")
    return sessions


def add_transcript_args(parser, required_group=None):
    target = parser if required_group is None else required_group
    target.add_argument(
        "--transcripts", metavar="DIR", required=required_group is None,
        help="directory with the session transcripts (*.jsonl)",
    )
    parser.add_argument(
        "--exclude-session", metavar="ID_PREFIX", action="append", default=[],
        help="leave this session out, for example the one doing the measuring (repeatable)",
    )
    common.add_window_args(parser)


def day_of(epoch):
    return datetime.fromtimestamp(epoch).strftime("%Y-%m-%d")


def main():
    parser = common.parser_for(__doc__)
    add_transcript_args(parser)
    parser.add_argument("--json-out", metavar="FILE", help="also write the parsed data, for agent_time.py --data")
    args = parser.parse_args()
    window = common.Window(args.since, args.until)
    common.check_outputs(
        [("--out", args.out), ("--json-out", args.json_out)], input_files(args.transcripts), args.force
    )
    sessions = read_sessions(args.transcripts, window, args.exclude_session)
    if args.json_out:
        try:
            with open(args.json_out, "w", encoding="utf-8") as handle:
                json.dump(
                    dict(format=DATA_FORMAT, window=window.describe(), has_since=window.since is not None, sessions=sessions),
                    handle,
                )
        except OSError as error:
            common.die("cannot write --json-out: %s" % error)

    print(window.describe())
    print("\n== SESSIONS")
    for s in sessions:
        # A running total cannot be cut at the start, so --since leaves the cost unknown.
        cost = "n/a" if window.since is not None else "$%.0f" % s["cost"]
        print(
            "%s %s..%s prompts=%4d subs=%3d main_busy=%7.1fh all_busy=%7.1fh sub_sum=%7.1fh "
            "sub_union=%7.1fh cost=%s | %s"
            % (
                s["sid"], day_of(s["t0"]), day_of(s["t1"]), s["prompts"], s["nsub"],
                s["main_busy"] / HOUR, s["all_busy"] / HOUR, s["sub_busy_sum"] / HOUR,
                s["sub_union"] / HOUR, cost, s["title"],
            )
        )
    return args.out


if __name__ == "__main__":
    common.run(main)
