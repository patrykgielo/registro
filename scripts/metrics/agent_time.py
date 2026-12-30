#!/usr/bin/env python3
"""Where agent time goes: by role, by kind of shell call, how many agents work at once,
how long the pauses are and who ends them.

Input is either the transcripts themselves (--transcripts DIR, see sessions.py) or the data
file that "sessions.py --json-out" wrote (--data FILE). The report ends with the pilot
indicators it can derive.

The report is private: it lists commands and descriptions of long or hung tool calls, and
costs. It refuses to be written inside a git working tree.
"""

import sys

sys.dont_write_bytecode = True

import collections  # noqa: E402
import json  # noqa: E402
import re  # noqa: E402
import statistics  # noqa: E402

import common  # noqa: E402
import sessions as transcripts  # noqa: E402

HOUR = 3600.0
# Whole words only ("latest" is not "test"); "_", "/" and digits still separate words.
TEST = re.compile(
    r"(?<![a-z])(tests?|testing|testsuite|pint|phpunit|paratest|suites?|gates?|shards?|lint(ing)?)(?![a-z])", re.I
)
WAIT = re.compile(
    r"(?<![a-z])(sleep(s|ing)?|wait(s|ed|ing)?|poll(s|ed|ing)?|(?<!--)until|(po|za)?czeka[a-ząćęłńóśźż]*)(?![a-z])", re.I
)
BUILD = re.compile(r"build|vite|npm|composer", re.I)
SHELL = ("shell_other", "tests_lint", "sleep_poll", "build", "git_gh", "ci_wait")


def long_call_kind(category, description, command):
    text = description + " " + command
    if category == "tests_lint" or TEST.search(text):
        return "tests/gates"
    if category == "sleep_poll" or WAIT.search(text):
        return "wait/poll"
    if category == "build" or BUILD.search(text):
        return "build/deps"
    if re.search(r"docker|container|mysql|migrat|snapshot|dump", text, re.I):
        return "docker/db"
    if re.search(r"chrome|screenshot|browser|curl|http", text, re.I):
        return "http/browser"
    return "other"


def share(part, whole):
    return 100 * part / whole if whole else 0.0


def covered(calls):
    """Seconds covered by long calls; calls of one agent that overlap count once."""
    return transcripts.total(transcripts.merge([(call[4], call[5]) for call in calls]))


def kind_of(call):
    return long_call_kind(call[1], call[2], call[3])


def concurrency(subagent_intervals):
    """Seconds spent with N of these subagents working at the same time."""
    edges = []
    for _, _, intervals in subagent_intervals:
        for start, end in intervals:
            edges.append((start, 1))
            edges.append((end, -1))
    edges.sort()
    running = 0
    last = None
    spread = collections.Counter()
    for moment, delta in edges:
        if last is not None and running > 0:
            spread[running] += moment - last
        running += delta
        last = moment
    return spread


def bucket(seconds):
    if seconds < 300:
        return "<5m"
    if seconds < 900:
        return "5-15m"
    if seconds < 3600:
        return "15-60m"
    if seconds < 14400:
        return "1-4h"
    return ">4h"


def spread_summary(spread):
    """(seconds with anyone working, average, share of it with exactly one agent)."""
    running = sum(spread.values())
    if not running:
        return 0, None, None
    return running, sum(k * v for k, v in spread.items()) / running, share(spread[1], running)


def waits(lengths):
    number = collections.Counter(bucket(d) for d in lengths)
    seconds = collections.Counter()
    for d in lengths:
        seconds[bucket(d)] += d
    return {b: "n=%d %.1fh" % (number[b], seconds[b] / HOUR) for b in ["<5m", "5-15m", "15-60m", "1-4h", ">4h"]}


def short_line(name, lengths):
    if not lengths:
        print("%s <1h: n 0" % name)
        return
    print(
        "%s <1h: n" % name, len(lengths), "sum h", round(sum(lengths) / HOUR, 1),
        "median min", round(statistics.median(lengths) / 60, 1),
    )


def report(data, has_since):
    subs = [dict(s, sid=x["sid"]) for x in data for s in x["subs"]]
    tot = sum(s["busy"] for s in subs)
    print("subagent runs: %d busy sum h: %.1f" % (len(subs), tot / HOUR))
    print("anomalies (>30min single tool call, excluded):")
    for x in data:
        for a in x["anomalies"]:
            print("  main", x["sid"], round(a[0] / 60), "min", a[1], a[2][:70])
        for s in x["subs"]:
            for a in s["anomalies"]:
                print("  sub", s["type"], round(a[0] / 60), "min", a[1], a[2][:70])

    print("\n== by category")
    by_cat = collections.defaultdict(list)
    for s in subs:
        by_cat[s["cat"]].append(s)
    for cat, group in sorted(by_cat.items(), key=lambda kv: (-sum(s["busy"] for s in kv[1]), kv[0])):
        busy = [s["busy"] for s in group]
        print(
            "%-16s n=%3d busy=%6.1fh %5.1f%% med=%5.1fm p90=%5.1fm out=%5.2fM"
            % (
                cat, len(group), sum(busy) / HOUR, share(sum(busy), tot), statistics.median(busy) / 60,
                common.percentile(busy, 0.9) / 60, sum(s["out"] for s in group) / 1e6,
            )
        )

    print("\n== by type")
    for agent_type, _ in collections.Counter(s["type"] for s in subs).most_common(9):
        busy = [s["busy"] for s in subs if s["type"] == agent_type]
        print(
            "%-34s n=%3d busy=%6.1fh med=%5.1fm max=%5.0fm"
            % (agent_type, len(busy), sum(busy) / HOUR, statistics.median(busy) / 60, max(busy) / 60)
        )

    totals = collections.Counter()
    summed = collections.Counter()
    counts = collections.Counter()
    examples = collections.defaultdict(list)
    waiting = 0
    shell_seconds = 0
    shell_calls = 0
    for s in subs:
        shell_seconds += sum(v for k, v in s["tooldur"].items() if k in SHELL)
        shell_calls += sum(v for k, v in s["toolcnt"].items() if k in SHELL)
        of_kind = collections.defaultdict(list)
        for call in s["longcalls"]:
            duration, _, description, command = call[:4]
            kind = kind_of(call)
            of_kind[kind].append(call)
            summed[kind] += duration
            counts[kind] += 1
            if len(examples[kind]) < 6 and duration > 90:
                examples[kind].append((duration, description[:70] or command[:70]))
        for kind, calls in of_kind.items():
            totals[kind] += covered(calls)
        waiting += covered(of_kind["tests/gates"] + of_kind["wait/poll"])
    print(
        "\n== subagent shell time total %.1fh in %d calls (parallel calls double-count); long calls (>=20s), "
        "hours with overlapping calls of one agent counted once:" % (shell_seconds / HOUR, shell_calls)
    )
    for kind, seconds in totals.most_common():
        print(
            "  %-12s %5.1fh n=%4d avg=%5.0fs  %4.1f%% of subagent busy"
            % (kind, seconds / HOUR, counts[kind], summed[kind] / counts[kind], share(seconds, tot))
        )
    for kind, found in examples.items():
        print("   ex", kind, found[:5])
    for cat in ("implementation", "review", "tests_authoring", "fix_round"):
        group = by_cat.get(cat, [])
        held = sum(covered([c for c in s["longcalls"] if kind_of(c) in ("tests/gates", "wait/poll")]) for s in group)
        print(
            "  %s: tests+wait long calls %.1fh of busy %.1fh"
            % (cat, held / HOUR, sum(s["busy"] for s in group) / HOUR)
        )

    print("\n== main thread")
    main_busy = sum(x["main_busy"] for x in data)
    all_busy = sum(x["all_busy"] for x in data)
    tool_seconds = collections.Counter()
    tool_calls = collections.Counter()
    for x in data:
        for k, v in x["tooldur"].items():
            tool_seconds[k] += v
            tool_calls[k] += x["toolcnt"][k]
    print(
        "  main_busy h: %.1f all_busy h: %.1f sub union h: %.1f"
        % (main_busy / HOUR, all_busy / HOUR, sum(x["sub_union"] for x in data) / HOUR)
    )
    for k, v in tool_seconds.most_common():
        print("   %-12s %5.1fh n=%d" % (k, v / HOUR, tool_calls[k]))
    main_long = collections.Counter()
    for x in data:
        for call in x["longcalls"]:
            main_long[kind_of(call)] += call[0]
    print("  main long calls:", {k: round(v / HOUR, 1) for k, v in main_long.items()})
    asks = [a for x in data for a in x["asks"]]
    if asks:
        print(
            "  AskUserQuestion all n=", len(asks), "median min=", round(statistics.median(asks) / 60, 1),
            "<30min n=", sum(a < 1800 for a in asks), "sum<30min h=",
            round(sum(a for a in asks if a < 1800) / HOUR, 1), sorted(round(a / 60) for a in asks),
        )
    else:
        print("  AskUserQuestion all n= 0")

    together = concurrency([entry for x in data for entry in x["subiv"]])
    per_session = collections.Counter()
    for x in data:
        per_session.update(concurrency(x["subiv"]))
    running, average, alone = spread_summary(together)
    _, session_average, session_alone = spread_summary(per_session)
    for label, spread, mean in (
        ("all sessions together", together, average),
        ("inside each session, then added up (the old baseline)", per_session, session_average),
    ):
        total = sum(spread.values())
        shares = {k: "%.1fh %.0f%%" % (v / HOUR, share(v, total)) for k, v in sorted(spread.items())}
        print("\n== concurrency, %s:" % label, shares, "avg", "n/a" if mean is None else round(mean, 2))

    gaps = [g for x in data for g in x["gaps"]]
    for by_user, name in ((True, "owner prompt ends gap"), (False, "other ends gap")):
        print(name, waits([g[0] for g in gaps if g[1] == by_user]))
    asked = [seconds for x in data for seconds, _ in x["questions"] if seconds > 0]
    print("question to the owner, no agent working", waits(asked))
    short_line("owner gaps", [g[0] for g in gaps if g[1] and g[0] < 3600])
    short_line("question waits", [seconds for seconds in asked if seconds < 3600])

    days = collections.defaultdict(collections.Counter)
    day = transcripts.day_of
    for x in data:
        for a, b in x["alliv"]:
            days[day(a)]["busy"] += b - a
        for a, b in x["miv"]:
            days[day(a)]["main"] += b - a
        for cat, _, intervals in x["subiv"]:
            for a, b in intervals:
                days[day(a)]["sub_" + cat] += b - a
        for gap in x["gaps"]:
            length, by_user, began = gap[0], gap[1], gap[-2]  # filed under the day it began
            if by_user and length < 3600:
                days[day(began)]["owner<1h"] += length
            elif by_user and length < 14400:
                days[day(began)]["owner1-4h"] += length
            elif not by_user and length < 900:
                days[day(began)]["auto<15m"] += length
        for seconds, began in x["questions"]:
            if seconds < 3600:
                days[day(began)]["ask<1h"] += seconds
            elif seconds < 14400:
                days[day(began)]["ask1-4h"] += seconds
        for moment in x["ptimes"]:
            days[day(moment)]["prompts"] += 1
    print(
        "\n== per day (h): busy | main | impl | review | tests | fix | prompt<1h | prompt1-4h | "
        "question<1h | question1-4h | auto-gap<15m | prompts"
    )
    for d in sorted(days):
        v = days[d]
        if v["busy"] < 1800:
            continue
        print(
            "  %s busy=%5.1f main=%4.1f impl=%4.1f rev=%4.1f test=%4.1f fix=%4.1f own<1h=%4.1f "
            "own1-4h=%4.1f ask<1h=%4.1f ask1-4h=%4.1f auto=%4.1f prompts=%d"
            % (
                d, v["busy"] / HOUR, v["main"] / HOUR, v["sub_implementation"] / HOUR,
                v["sub_review"] / HOUR, v["sub_tests_authoring"] / HOUR, v["sub_fix_round"] / HOUR,
                v["owner<1h"] / HOUR, v["owner1-4h"] / HOUR, v["ask<1h"] / HOUR, v["ask1-4h"] / HOUR,
                v["auto<15m"] / HOUR, v["prompts"],
            )
        )
    busy_total = sum(v["busy"] for v in days.values())
    owner_short = sum(v["owner<1h"] for v in days.values())
    ask_short = sum(v["ask<1h"] for v in days.values())
    print(
        "  totals: busy %.1f owner<1h %.1f owner1-4h %.1f question<1h %.1f question1-4h %.1f auto<15m %.1f"
        % (
            busy_total / HOUR, owner_short / HOUR, sum(v["owner1-4h"] for v in days.values()) / HOUR,
            ask_short / HOUR, sum(v["ask1-4h"] for v in days.values()) / HOUR,
            sum(v["auto<15m"] for v in days.values()) / HOUR,
        )
    )
    if has_since:
        print("cost total n/a (a running total cannot be cut at --since)")
    else:
        print("cost total $", round(sum(x["cost"] for x in data)))

    print("\n== pilot indicators")
    if average is None:
        print("agents working at once: n/a (no subagent time)")
        print("share of subagent time waiting for tests: n/a (no subagent time)")
    else:
        print("agents working at once, average: %.2f (one agent: %.0f%% of the time) -- all sessions together" % (average, alone))
        print("  the same counted inside each session: %.2f (one agent: %.0f%%) -- compare with the old baseline only" % (session_average, session_alone))
        print("share of subagent time waiting for tests: %.0f%% (long test, gate and polling calls)" % share(waiting, tot))
    if busy_total:
        per_hour = lambda seconds: seconds / busy_total * 60  # noqa: E731
        print(
            "short waits for a decision: %.0f min per hour of work (%.0f before a prompt, %.0f on a question; pauses under 1h)"
            % (per_hour(owner_short + ask_short), per_hour(owner_short), per_hour(ask_short))
        )
    else:
        print("short waits for a decision: n/a (no work time)")


def main():
    parser = common.parser_for(__doc__)
    source = parser.add_mutually_exclusive_group(required=True)
    source.add_argument("--data", metavar="FILE", help="parsed data written by sessions.py --json-out")
    transcripts.add_transcript_args(parser, source)
    args = parser.parse_args()
    read = [args.data] if args.data else transcripts.input_files(args.transcripts)
    common.check_outputs([("--out", args.out)], read, args.force)
    if args.data:
        if args.since or args.until or args.exclude_session:
            common.die("--since, --until and --exclude-session act on transcripts; --data is already cut")
        try:
            with open(args.data, encoding="utf-8") as handle:
                loaded = json.load(handle)
        except (OSError, ValueError) as error:
            common.die("cannot read --data: %s" % error)
        if not isinstance(loaded, dict) or loaded.get("format") != transcripts.DATA_FORMAT:
            common.die("--data was not written by this version of sessions.py; write it again")
        data, header, has_since = loaded["sessions"], loaded["window"], loaded["has_since"]
    else:
        window = common.Window(args.since, args.until)
        data = transcripts.read_sessions(args.transcripts, window, args.exclude_session)
        header, has_since = window.describe(), window.since is not None
    if not data:
        common.die("the data file holds no sessions")
    print(header)
    report(data, has_since)
    return args.out


if __name__ == "__main__":
    common.run(main)
