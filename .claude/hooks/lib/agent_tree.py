#!/usr/bin/env python3
"""Which working tree did the stopping subagent change?

subagent-quality-gate.sh calls this with the subagent's own transcript
(`agent_transcript_path` in the SubagentStop input). The hook's `cwd` cannot
answer the question: every subagent of one coordinating session reports the
session's directory, whichever worktree it works in.

usage: agent_tree.py TRANSCRIPT < lines
  stdin:  T<TAB>tree            every worktree of the repository, main first
          C<TAB>tree<TAB>path   one changed file of that tree
  stdout: line 1 = result, following lines = evidence<TAB>tree
    strong  the agent wrote to these changed trees with a file tool
    weak    nothing of that kind anywhere; these changed trees are pointed at
            indirectly, best evidence first
    clean   the trees the evidence points at have no change    -> check nothing
    none    the transcript does not say
  evidence:
    wrote   Edit / Write / NotebookEdit into the tree (strong)
    shell   a command names the tree and a changed file in it, and that file was
            modified while that same command ran (weak)
    named   a command, or a script written outside every tree, names it (weak)
    cwd     only the transcript's working directory points at it (weak)
  exit 1: the transcript could not be read

Only the inputs of shell and file tools count. The prompt, the agent's text, what
it read with Read / Grep / Glob and its handback do not. A report written to a
file with Write is an input like any other: what it quotes is weak evidence.
"""
import datetime
import json
import os
import re
import shlex
import sys

FILE_TOOLS = ("Edit", "MultiEdit", "Write", "NotebookEdit")
SHELL_TOOLS = ("Bash", "PowerShell")
# Clock slack between a transcript timestamp and a file's mtime, seconds.
SLACK = 5.0
# An agent's own memory notes: written by every agent, wherever its work is.
MEMORY_DIR = "/.claude/agent-memory/"

# Commands that write nothing (`cd` only moves). A call made of nothing else
# cannot be what modified a file. Deliberately short: anything not here counts.
READERS = frozenset("cat head tail less grep rg ls find wc diff stat file cd".split())
GIT_READERS = frozenset("show diff status log blame ls-files".split())
FIND_ACTIONS = frozenset("-delete -exec -execdir -ok -okdir -fprint -fprint0 -fprintf -fls".split())


def reads_only(words):
    """One simple command, as words."""
    while words and re.match(r"[A-Za-z_]\w*=", words[0]):
        words = words[1:]
    if words and os.path.basename(words[0]) in ("wsl", "wsl.exe"):
        words = words[1:]
        while words and words[0] in ("-d", "--distribution", "--cd"):
            words = words[2:]
        if words and words[0] in ("--", "-e", "--exec"):
            words = words[1:]
        return bool(words) and reads_only(words)
    if not words:
        return True
    name = os.path.basename(words[0])
    if name == "git":
        rest = words[1:]
        while rest and rest[0].startswith("-"):
            rest = rest[2:] if rest[0] in ("-C", "-c", "--git-dir", "--work-tree") else rest[1:]
        return bool(rest) and rest[0] in GIT_READERS and not any(w.startswith("--output") for w in rest)
    if name == "find":
        return not FIND_ACTIONS.intersection(words)
    return name in READERS


def reader_only(command):
    """True when EVERY simple command in the line is a known reader."""
    command = re.sub(r"[0-9&]?>>?\s*/dev/null\b|[0-9]?>&[0-9]", " ", command)
    if "`" in command or "$(" in command:
        return False
    lexer = shlex.shlex(command, posix=True, punctuation_chars="();<>|&\n")
    lexer.whitespace = " \t\r"
    lexer.whitespace_split = True
    lexer.commenters = ""
    try:
        tokens = list(lexer)
    except ValueError:
        return False
    words = []
    for token in tokens + [";"]:
        if token and set(token) <= set("();<>|&\n"):
            if ">" in token or "<<" in token:
                return False  # writes a file, or feeds a here-document to something
            if token == "<":
                continue
            if not reads_only(words):
                return False
            words = []
        else:
            words.append(token)
    return True


def normalise(text):
    """One spelling for the ways a tool input can name the same Linux path."""
    text = text.replace("\\", "/")
    text = re.sub(r"/{2,}", "/", text)
    text = re.sub(r"/wsl(?:\.localhost|\$)/[^/\s\"']+(?=/)", "", text)
    text = re.sub(
        r"(?<![A-Za-z0-9_])([A-Za-z]):/",
        lambda m: "/mnt/%s/" % m.group(1).lower(),
        text,
    )
    return re.sub(r"(?<![A-Za-z0-9_./:~$}-])/([a-z])/", r"/mnt/\1/", text)


def strings(value):
    if isinstance(value, str):
        yield value
    elif isinstance(value, dict):
        for item in value.values():
            yield from strings(item)
    elif isinstance(value, list):
        for item in value:
            yield from strings(item)


def epoch(stamp):
    try:
        return datetime.datetime.fromisoformat(stamp.replace("Z", "+00:00")).timestamp()
    except (AttributeError, ValueError):
        return None


class Trees:
    def __init__(self, trees):
        self.by_norm = {normalise(t).rstrip("/"): t for t in trees}
        # Longest first: a worktree may live inside another one.
        alternatives = sorted(self.by_norm, key=len, reverse=True)
        # `app` must not match inside `app-gate` or `app.bak`.
        self.end = r"(?![A-Za-z0-9_-]|\.[A-Za-z0-9_])"
        self.full = re.compile(
            r"(?<![A-Za-z0-9_.-])(%s)%s" % ("|".join(map(re.escape, alternatives)), self.end)
        )
        # `$ROOT/app-x` or `../app-x`: only for names that cannot be an ordinary
        # directory inside the project (`app/Models` is not the tree `app`).
        self.relative = []
        for norm, tree in self.by_norm.items():
            name = os.path.basename(norm)
            if "-" in name:
                self.relative.append(
                    (
                        re.compile(
                            r"(?:\$\{?[A-Za-z_]\w*\}?[\"']?|\.\.)/%s%s" % (re.escape(name), self.end)
                        ),
                        tree,
                    )
                )

    def named_in(self, text):
        found = {self.by_norm[m.group(1)] for m in self.full.finditer(text)}
        found.update(tree for pattern, tree in self.relative if pattern.search(text))
        return found

    def holding(self, path):
        match = self.full.match(path)
        return self.by_norm[match.group(1)] if match else None


def names_file(text, path):
    return re.search(r"(?<![A-Za-z0-9_.-])%s(?![A-Za-z0-9_-])" % re.escape(path), text) is not None


def modified_between(tree, path, low, high):
    try:
        return low <= os.path.getmtime(os.path.join(tree, path)) <= high
    except OSError:
        return False


def read_calls(transcript):
    """[(tool, input, started, finished)] plus the working directories seen."""
    calls, finished, cwds = [], {}, set()
    parsed = 0
    with open(transcript, encoding="utf-8", errors="replace") as handle:
        for line in handle:
            try:
                entry = json.loads(line)
            except ValueError:
                continue  # a line still being written
            if not isinstance(entry, dict):
                continue
            parsed += 1
            if isinstance(entry.get("cwd"), str):
                cwds.add(entry["cwd"])
            message = entry.get("message")
            if not isinstance(message, dict):
                continue  # e.g. a plain string
            content = message.get("content")
            if not isinstance(content, list):
                continue
            for block in content:
                if not isinstance(block, dict):
                    continue
                if block.get("type") == "tool_use" and isinstance(block.get("input"), dict):
                    calls.append(
                        (block.get("name"), block["input"], epoch(entry.get("timestamp")), block.get("id"))
                    )
                elif block.get("type") == "tool_result":
                    finished[block.get("tool_use_id")] = epoch(entry.get("timestamp"))
    if not parsed:
        raise ValueError("no transcript entries")
    return [(n, i, s, finished.get(k)) for n, i, s, k in calls], cwds


def main():
    changes, all_trees = {}, []
    for line in sys.stdin.read().split("\n"):
        parts = line.split("\t")
        if parts[0] == "T" and len(parts) == 2:
            all_trees.append(parts[1])
        elif parts[0] == "C" and len(parts) == 3:
            changes.setdefault(parts[1], []).append(parts[2])
    if not all_trees:
        return 1
    trees = Trees(all_trees)
    calls, cwds = read_calls(sys.argv[1])

    wrote, named, shell = set(), set(), set()
    for tool, data, started, ended in calls:
        if tool not in FILE_TOOLS and tool not in SHELL_TOOLS:
            continue
        text = normalise("\n".join(strings(data)))
        target = data.get("file_path") or data.get("notebook_path")
        if tool in FILE_TOOLS and isinstance(target, str):
            path = normalise(target)
            tree = trees.holding(path)
            if tree:
                # A file written INTO a tree: what it says about other
                # directories is its content, not where the agent worked.
                if MEMORY_DIR not in path:
                    wrote.add(tree)
                continue
        mentioned = trees.named_in(text)
        named |= mentioned
        # Writes made through a shell leave no file_path. Tree, file name and
        # modification time must all come from the SAME command.
        command = data.get("command")
        if tool not in SHELL_TOOLS or started is None or not isinstance(command, str):
            continue
        if reader_only(command):
            continue
        low = started - SLACK
        high = (ended if ended is not None else started + 600) + SLACK
        for tree in mentioned:
            if any(names_file(text, p) and modified_between(tree, p, low, high) for p in changes.get(tree, [])):
                shell.add(tree)

    changed = set(changes)
    here = {trees.holding(normalise(c)) for c in cwds} - {None}
    found = {}  # tree -> evidence, best first
    if wrote:
        # A file tool wrote somewhere: indirect evidence about other trees
        # does not count against that.
        found = {tree: "wrote" for tree in all_trees if tree in wrote}
    else:
        # The main checkout is every session's default directory; another tree
        # as the working directory is a choice somebody made.
        worked_in = here - {all_trees[0]}
        for evidence, group in (("shell", shell), ("named", named), ("cwd", worked_in)):
            for tree in all_trees:
                if tree in group:
                    found.setdefault(tree, evidence)
        if not found:
            found = {tree: "cwd" for tree in all_trees if tree in here & changed}

    hits = [(evidence, tree) for tree, evidence in found.items() if tree in changed]
    if hits:
        result = "strong" if wrote else "weak"
    elif found:
        result, hits = "clean", [(evidence, tree) for tree, evidence in found.items()]
    else:
        result = "none"
    print(result)
    for evidence, tree in hits:
        print("%s\t%s" % (evidence, tree))
    return 0


if __name__ == "__main__":
    try:
        sys.exit(main())
    except (OSError, ValueError, IndexError):
        sys.exit(1)
