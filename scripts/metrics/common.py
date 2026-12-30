"""Shared pieces of scripts/metrics: the date window, output safety, --out, percentiles.

Not a script. The measurement scripts import it from their own directory.
"""

import argparse
import contextlib
import io
import os
import re
import sys
from datetime import datetime, timedelta


def die(message):
    """Stop without a report. "I could not tell" must never look like "nothing there"."""
    print("error: " + message, file=sys.stderr)
    sys.exit(2)


def warn(message):
    print("warning: " + message, file=sys.stderr)


def parse_time(text):
    """An ISO timestamp from a data file or from git, as an aware datetime."""
    return datetime.fromisoformat(text.replace("Z", "+00:00"))


def _bound(text, end_of_day):
    try:
        if re.fullmatch(r"\d{4}-\d{2}-\d{2}|\d{8}", text):
            moment = datetime.strptime(text.replace("-", ""), "%Y%m%d")
            if end_of_day:
                moment += timedelta(days=1, microseconds=-1)
        else:
            moment = parse_time(text)
        # A value without an offset is local time (the TZ variable decides).
        return moment.timestamp()
    except ValueError:
        die("not a date or ISO timestamp: %r" % text)


class Window:
    """Inclusive time window. A missing bound is open."""

    def __init__(self, since=None, until=None):
        self.since = None if since is None else _bound(since, False)
        self.until = None if until is None else _bound(until, True)
        if self.since is not None and self.until is not None and self.since > self.until:
            die("--since is later than --until")

    def contains(self, epoch):
        if self.since is not None and epoch < self.since:
            return False
        return self.until is None or epoch <= self.until

    def before_end(self, epoch):
        return self.until is None or epoch <= self.until

    @staticmethod
    def iso(epoch):
        return datetime.fromtimestamp(epoch).astimezone().isoformat(timespec="seconds")

    def describe(self):
        start = "the beginning" if self.since is None else self.iso(self.since)
        end = "the end of the data" if self.until is None else self.iso(self.until)
        return "window: %s .. %s" % (start, end)


def add_window_args(parser):
    parser.add_argument(
        "--since",
        metavar="WHEN",
        help="ignore what happened before WHEN: YYYY-MM-DD (from 00:00) or an ISO timestamp; "
        "local time unless an offset is given (TZ decides what local is)",
    )
    parser.add_argument(
        "--until",
        metavar="WHEN",
        help="ignore what happened after WHEN: YYYY-MM-DD (to the end of that day) or an ISO "
        "timestamp. Use it to repeat a past measurement",
    )


def parser_for(doc):
    parser = argparse.ArgumentParser(
        description=doc, formatter_class=argparse.RawDescriptionHelpFormatter
    )
    parser.add_argument("--out", metavar="FILE", help="write the report to FILE instead of stdout")
    parser.add_argument(
        "--force",
        action="store_true",
        help="overwrite existing output files (never inside a git working tree, never an input)",
    )
    return parser


def percentile(values, fraction):
    """The value at index int(fraction * n) of the sorted values, capped at the last one.

    Not the textbook nearest rank: when fraction * n is a whole number this gives the next
    value up. Kept as the original measurement computed it.
    """
    ordered = sorted(values)
    return ordered[min(len(ordered) - 1, int(fraction * len(ordered)))]


def git_tree_of(path):
    """The git working tree that PATH would lie in, or None. A .git file (worktree) counts."""
    current = os.path.realpath(path)
    while True:
        if os.path.lexists(os.path.join(current, ".git")):
            return current
        parent = os.path.dirname(current)
        if parent == current:
            return None
        current = parent


def _same(a, b):
    if a == b:
        return True
    return os.path.exists(a) and os.path.exists(b) and os.path.samefile(a, b)


def check_outputs(targets, inputs=(), force=False, create_directories=False):
    """Refuse unsafe output files. Call it before any work, with every file to be written.

    targets is a list of (option name, path or None); inputs are the files being read.
    """
    read = [os.path.realpath(p) for p in inputs]
    chosen = []
    for option, path in targets:
        if path is None:
            continue
        real = os.path.realpath(path)
        tree = git_tree_of(real)
        if tree:
            die("%s would write inside the git working tree %s; results stay outside the repository" % (option, tree))
        if any(_same(real, other) for other in read):
            die("%s is one of the input files: %s" % (option, path))
        for other_option, other in chosen:
            if _same(real, other):
                die("%s and %s name the same file" % (other_option, option))
        chosen.append((option, real))
        if os.path.isdir(real):
            die("%s is a directory: %s" % (option, path))
        if os.path.isfile(real) and not force:
            die("%s: %s already exists; pass --force to overwrite it" % (option, path))
        if not create_directories and not os.path.isdir(os.path.dirname(real)):
            die("%s: the directory of %s does not exist" % (option, path))


def run(main):
    """Run main(args-less) and honour --out. Nothing is written if main stops with an error."""
    buffer = io.StringIO()
    with contextlib.redirect_stdout(buffer):
        try:
            out = main()
        except SystemExit as stop:
            if stop.code == 0:  # --help
                sys.__stdout__.write(buffer.getvalue())
            raise
    if out:
        try:
            with open(out, "w", encoding="utf-8") as handle:
                handle.write(buffer.getvalue())
        except OSError as error:
            die("cannot write --out: %s" % error)
    else:
        sys.stdout.write(buffer.getvalue())
