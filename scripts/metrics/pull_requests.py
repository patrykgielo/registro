#!/usr/bin/env python3
"""Pull requests and CI: how many merge per working day, how long they wait, how often CI
repeats, and how long a green one waits for the merge.

By default the input is fetched with the gh CLI (read-only: "gh pr list" and a GET of the
workflow runs) and branch history is read from a local clone. Run it in the clone, or name
it with --repo, and fetch the clone first: a stale one has fewer merge commits.

--save-data DIR keeps what was fetched (prs.json, prs_files.json, runs.tsv); --data DIR reads
it back instead of calling gh. That data and the report stay outside the repository.

Everything is measured on the pull requests merged inside the window (--since, --until, by
merge time); a window without one is an error. A merge day is the UTC date GitHub reports.
With --until, a pull request merged or closed after it counts as still open.

The fetched data and the report refuse to be written inside a git working tree.
"""

import sys

sys.dont_write_bytecode = True

import collections  # noqa: E402
import json  # noqa: E402
import os  # noqa: E402
import re  # noqa: E402
import statistics  # noqa: E402
import subprocess  # noqa: E402
from datetime import timedelta  # noqa: E402

import common  # noqa: E402

PR_FIELDS = (
    "number,createdAt,mergedAt,closedAt,state,additions,deletions,changedFiles,"
    "headRefName,baseRefName,isDraft"
)
RUN_FILTER = (
    ".workflow_runs[] | [.id,.name,.event,.head_branch,.status,.conclusion,.created_at,"
    ".run_started_at,.updated_at,.run_attempt] | @tsv"
)
DATA_FILES = ("prs.json", "prs_files.json", "runs.tsv")

parse = common.parse_time
minutes = lambda delta: delta.total_seconds() / 60  # noqa: E731
median = statistics.median
q = common.percentile


def command(argv, cwd, env=None):
    try:
        done = subprocess.run(argv, cwd=cwd, env=env, capture_output=True, text=True, encoding="utf-8")
    except OSError as error:
        common.die("cannot run %s: %s" % (argv[0], error))
    if done.returncode != 0:
        common.die("%s failed (%d): %s" % (" ".join(argv[:3]), done.returncode, done.stderr.strip()[:600]))
    return done.stdout


def fetch(args, window):
    """The three inputs as text, straight from gh. Read-only calls only."""
    env = dict(os.environ)
    if args.github_repo:
        env["GH_REPO"] = args.github_repo

    def gh(*argv):
        return command(["gh", *argv], args.repo, env)

    def pr_list(state, limit, fields, *extra):
        text = gh("pr", "list", "--state", state, "--limit", str(limit), *extra, "--json", fields)
        try:
            return text, json.loads(text)
        except ValueError:
            common.die("gh pr list did not return JSON")

    prs_text, prs = pr_list("all", args.limit, PR_FIELDS)
    if len(prs) >= args.limit:
        common.die("gh returned %d pull requests, which is --limit: the history may be cut, raise it" % len(prs))
    # With a window, search for the newest pull requests merged inside it: file lists of the
    # whole history in one query make GitHub answer HTTP 502.
    search = []
    if window.since is not None or window.until is not None:
        if window.until is None:
            merged_in = ">=" + window.iso(window.since)
        elif window.since is None:
            merged_in = "<=" + window.iso(window.until)
        else:
            merged_in = window.iso(window.since) + ".." + window.iso(window.until)
        search = ["--search", "sort:created-desc merged:" + merged_in]
    files_text, _ = pr_list("merged", args.files_prs, "number,files", *search)
    runs_text = gh("api", "repos/{owner}/{repo}/actions/runs?per_page=100", "--paginate", "-q", RUN_FILTER)
    return dict(zip(DATA_FILES, (prs_text, files_text, runs_text)))


def load(directory):
    texts = {}
    for name in DATA_FILES:
        try:
            with open(os.path.join(directory, name), encoding="utf-8") as handle:
                texts[name] = handle.read()
        except OSError as error:
            common.die("--data: cannot read %s: %s" % (name, error))
    return texts


def save(directory, texts):
    try:
        os.makedirs(directory, exist_ok=True)
        for name, text in texts.items():
            with open(os.path.join(directory, name), "w", encoding="utf-8") as handle:
                handle.write(text)
    except OSError as error:
        common.die("--save-data: %s" % error)


def as_of(prs, window):
    """The pull requests as they looked at the end of the window."""
    if window.until is None:
        return prs
    later = lambda stamp: stamp and not window.before_end(parse(stamp).timestamp())  # noqa: E731
    seen = []
    for pr in prs:
        if later(pr["createdAt"]):
            continue
        pr = dict(pr)
        if later(pr["mergedAt"]):
            pr.update(mergedAt=None, state="OPEN", closedAt=None)
        elif later(pr.get("closedAt")):
            pr.update(state="OPEN", closedAt=None)
        seen.append(pr)
    return seen


def monthly(merged):
    by_month = collections.defaultdict(list)
    for p in merged:
        by_month[p["createdAt"][:7]].append(p)
    print("month opened: n merged | lead median h | p75 | p90 | median files | median +lines | base develop share")
    for month in sorted(by_month):
        group = by_month[month]
        lead = [(parse(p["mergedAt"]) - parse(p["createdAt"])).total_seconds() / 3600 for p in group]
        print(
            " %s n=%3d med=%6.2fh p75=%6.2f p90=%7.2f files=%4.0f add=%6.0f dev=%d"
            % (
                month, len(group), median(lead), q(lead, 0.75), q(lead, 0.9),
                median([p["changedFiles"] for p in group]), median([p["additions"] for p in group]),
                sum(p["baseRefName"] == "develop" for p in group),
            )
        )


def window_prs(recent, base):
    lead = [minutes(parse(p["mergedAt"]) - parse(p["createdAt"])) for p in recent]
    print(
        "in the window into %s: n %d lead median min %d p75 %d p90 %d max h %.1f"
        % (base, len(recent), round(median(lead)), round(q(lead, 0.75)), round(q(lead, 0.9)), max(lead) / 60)
    )
    print(
        " lead buckets:",
        collections.Counter(
            "<15m" if x < 15 else "15-60m" if x < 60 else "1-4h" if x < 240 else "4-24h" if x < 1440 else ">24h"
            for x in lead
        ),
    )
    files = [p["changedFiles"] for p in recent]
    added = [p["additions"] for p in recent]
    print(" sizes: files med", median(files), "p90", q(files, 0.9), "add med", median(added), "p90", q(added, 0.9))
    days = collections.Counter(p["mergedAt"][:10] for p in recent)
    print(" merge days:", len(days), "PRs/active day med", median(days.values()), "max", max(days.values()))
    print(" by day:", dict(sorted(days.items())))


def branch_history(args, prs_by_number, recent):
    """Commit timing per pull request, from the merge commits on --ref."""

    def git(*argv):
        return command(["git", *argv], args.repo)

    span, commit_to_pr, pr_to_merge, commits_per_pr = [], [], [], []
    found = set()
    # The window is applied through prs_by_number, the same list as everywhere else.
    for line in git("log", args.ref, "--first-parent", "--merges", "--format=%H|%cI|%s", "--").splitlines():
        commit, committed, subject = line.split("|", 2)
        number = re.search(r"#(\d+)", subject)
        if not number:
            continue
        found.add(int(number.group(1)))
        pr = prs_by_number.get(int(number.group(1)))
        if not pr:
            continue
        stamps = git("log", "%s^1..%s^2" % (commit, commit), "--no-merges", "--format=%aI", "--").split()
        if not stamps:
            continue
        times = sorted(parse(s) for s in stamps)
        created = parse(pr["createdAt"])
        span.append(minutes(times[-1] - times[0]))
        commit_to_pr.append(minutes(created - times[-1]))
        pr_to_merge.append(minutes(parse(committed) - created))
        commits_per_pr.append(len(times))
    absent = sum(p["number"] not in found for p in recent)
    if absent:
        common.warn(
            "%d merged pull request(s) of the window have no merge commit on %s (stale clone, or merged another way)"
            % (absent, args.ref)
        )
    print("\nmerge commits analysed:", len(span))
    if not span:
        return
    print(" commits per PR: median", median(commits_per_pr), "p90", q(commits_per_pr, 0.9), "single-commit PRs", sum(n == 1 for n in commits_per_pr))
    print(" first->last commit span min: median", round(median(span)), "p75", round(q(span, 0.75)), "p90", round(q(span, 0.9)))
    print(" last commit->PR created min: median", round(median(commit_to_pr), 1), "p75", round(q(commit_to_pr, 0.75)), "p90", round(q(commit_to_pr, 0.9)))
    print(" PR created->merged min: median", round(median(pr_to_merge)), "p75", round(q(pr_to_merge, 0.75)), "p90", round(q(pr_to_merge, 0.9)))


def ci(args, window, runs_text, recent):
    rows = [line.split("\t") for line in runs_text.splitlines() if line.strip()]
    if any(len(r) < 9 for r in rows):
        common.die("runs.tsv has a line with fewer than 9 tab-separated columns")
    known = [
        r for r in rows
        if r[1] == args.workflow and r[4] == "completed" and window.before_end(parse(r[6]).timestamp())
    ]
    runs = [r for r in known if window.contains(parse(r[6]).timestamp())]
    if not runs:
        print("\nCI '%s': n 0 started in the window (%d run records of all workflows were read)" % (args.workflow, len(rows)))
    else:
        took = [minutes(parse(r[8]) - parse(r[7])) for r in runs]
        print(
            "\nCI '%s': n %d started in the window, range %s %s median min %s p90 %s max %s conclusions %s"
            % (
                args.workflow, len(runs), min(r[6] for r in runs)[:10], max(r[6] for r in runs)[:10],
                round(median(took), 1), round(q(took, 0.9), 1), round(max(took), 1),
                collections.Counter(r[5] for r in runs),
            )
        )
    by_branch = collections.defaultdict(list)
    # Per pull request: all of its runs, also those of one opened before the window.
    for r in known:
        by_branch[r[3]].append(r)
    shared, per_pr = [], []
    for p in recent:
        own = [
            r for r in by_branch.get(p["headRefName"], [])
            if parse(p["createdAt"]) - timedelta(minutes=2) <= parse(r[6]) <= parse(p["mergedAt"])
        ]
        if not own:
            continue
        per_pr.append(len(own))
        last_end = max(parse(r[8]) for r in own)
        shared.append(
            (minutes(parse(p["mergedAt"]) - last_end), minutes(parse(p["mergedAt"]) - parse(p["createdAt"])))
        )
    print(" PRs with CI:", len(shared), "runs per PR", collections.Counter(per_pr))
    if not shared:
        return
    print(" PRs with more than one CI run: %.0f%%" % (100 * sum(n > 1 for n in per_pr) / len(per_pr)))
    waited = [a for a, _ in shared]
    print(
        " CI green -> merged (owner/merge wait) min: median", round(median(waited), 1), "p75", round(q(waited, 0.75)),
        "p90", round(q(waited, 0.9)), "; negative (merged before CI end):", sum(a < 0 for a in waited),
    )
    print(" lead of those PRs median", round(median([b for _, b in shared])))


def open_at_once(recent, window):
    edges = []
    for p in recent:
        opened = parse(p["createdAt"])
        if window.since is not None and opened.timestamp() < window.since:
            opened = parse(window.iso(window.since))
        edges.append((opened, 1))
        edges.append((parse(p["mergedAt"]), -1))
    edges.sort()
    running = highest = 0
    spread = collections.Counter()
    last = None
    for moment, delta in edges:
        if last and running > 0:
            spread[running] += (moment - last).total_seconds()
        running += delta
        highest = max(highest, running)
        last = moment
    total = sum(spread.values())
    if total:
        print(
            "\nopen PRs at once (time share while any open):",
            {k: "%.0f%%" % (100 * v / total) for k, v in sorted(spread.items())}, "max", highest,
        )


def code_area(path):
    if path.startswith(".claude/") or path == "CLAUDE.md":
        return "claude-config"
    if path.startswith(("app/docs/", "docs/", "docs-site/")) or path.endswith(".md"):
        return "docs"
    if path.startswith("tests/"):
        return "tests"
    if path.startswith(("scripts/", "docker", ".github/", "Dockerfile")):
        return "infra"
    if path.startswith(("resources/", "public/", "tailwind", "vite")):
        return "frontend"
    if path.startswith("app/Filament/"):
        return "filament"
    if path.startswith("lang/"):
        return "lang"
    if path.startswith("database/"):
        return "database"
    if path.startswith("app/"):
        return "backend"
    return "other"


def layers(files_text, merged, how_many):
    listed = {entry["number"]: entry["files"] for entry in json.loads(files_text)}
    newest = sorted(merged, key=lambda p: p["createdAt"], reverse=True)[:how_many]
    have = [p["number"] for p in newest if p["number"] in listed]
    kinds = collections.Counter()
    for number in have:
        areas = {code_area(f["path"]) for f in listed[number]}
        code = areas - {"docs", "tests", "lang", "claude-config", "other"}
        other = "claude-config only" if "claude-config" in areas and not areas - {"claude-config", "docs"} else "docs/tests only"
        kinds["+".join(sorted(code)) or other] += 1
    print("\nlast", len(have), "merged PRs of the window by code areas touched:")
    for kind, count in kinds.most_common(14):
        print("  ", count, kind)
    if len(have) < len(newest):
        print("  (%d of the newest %d have no file list in the data and are not counted)" % (len(newest) - len(have), len(newest)))


def main():
    parser = common.parser_for(__doc__)
    common.add_window_args(parser)
    parser.add_argument("--repo", metavar="DIR", default=".", help="local clone to read history from (default: here)")
    parser.add_argument("--ref", default="origin/develop", help="branch whose merge commits are analysed (default: %(default)s)")
    parser.add_argument("--base", default="develop", help="count pull requests into this branch (default: %(default)s)")
    parser.add_argument("--workflow", default="Run Tests", help="CI workflow name (default: %(default)s)")
    parser.add_argument("--github-repo", metavar="OWNER/NAME", help="repository for gh (default: the one of --repo)")
    parser.add_argument("--data", metavar="DIR", help="read saved data instead of calling gh")
    parser.add_argument("--save-data", metavar="DIR", help="keep the fetched data in DIR")
    parser.add_argument("--limit", type=int, default=2000, help="most pull requests to fetch (default: %(default)s)")
    parser.add_argument("--files-prs", type=int, default=90, help="newest merged PRs in the code-area table (default: %(default)s)")
    args = parser.parse_args()
    if args.data and args.save_data:
        common.die("--save-data keeps fetched data; with --data nothing is fetched")
    if not os.path.isdir(args.repo):
        common.die("--repo is not a directory: %s" % args.repo)
    window = common.Window(args.since, args.until)
    read = [os.path.join(args.data, name) for name in DATA_FILES] if args.data else []
    common.check_outputs([("--out", args.out)], read, args.force)
    if args.save_data:
        kept = [("--save-data", os.path.join(args.save_data, name)) for name in DATA_FILES]
        common.check_outputs(kept, force=args.force, create_directories=True)
        common.check_outputs(kept + [("--out", args.out)], force=True, create_directories=True)
    if args.data:
        texts = load(args.data)
    else:
        texts = fetch(args, window)
        if args.save_data:
            save(args.save_data, texts)

    try:
        everything = json.loads(texts["prs.json"])
    except ValueError:
        common.die("prs.json is not JSON")
    prs = as_of(everything, window)
    if not prs:
        common.die("no pull requests up to the end of the window")
    # One list for every table: what was merged inside the window.
    merged = [p for p in prs if p["mergedAt"] and window.contains(parse(p["mergedAt"]).timestamp())]
    recent = [p for p in merged if p["baseRefName"] == args.base]
    if not recent:
        common.die("no pull request was merged into %s in the window (%s)" % (args.base, window.describe()))

    print(window.describe())
    print(
        "merged in the window: %d, of them into %s: %d" % (len(merged), args.base, len(recent))
    )
    print(
        "PRs up to the end of the window:", len(prs), collections.Counter(p["state"] for p in prs),
        "range", min(p["createdAt"] for p in prs)[:10], max(p["createdAt"] for p in prs)[:10],
    )
    monthly(merged)
    window_prs(recent, args.base)
    branch_history(args, {p["number"]: p for p in merged}, recent)
    ci(args, window, texts["runs.tsv"], recent)
    open_at_once(recent, window)
    layers(texts["prs_files.json"], merged, args.files_prs)
    return args.out


if __name__ == "__main__":
    common.run(main)
