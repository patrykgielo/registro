#!/usr/bin/env python3
"""
ClickUp REST v2 client.

This is THE way to reach ClickUp from this project, for a single read as much as
for a bulk run. The claude.ai connector (MCP) allows 100 calls a day for the
whole account (the limit it returned on 2026-12-31), shared by every session and
agent, and reads count; a personal token against the REST API gets 100 requests
a minute. .claude/hooks/clickup-connector.sh turns connector calls away and
names the command to use here. Guide: app/docs/guides/clickup.md

Auth is the personal token in $CLICKUP_API_TOKEN. It is never echoed, not even
in error output.

Descriptions go through `markdown_content`. Verified against the live API:
markdown tables are converted into native ClickUp table widgets, but markdown
checkboxes (`- [ ] item`) are flattened into plain bullets -- a task
description cannot hold them, so anything that needs ticking belongs in a
ClickUp checklist instead. Reads come back as `markdown_description`.

This project is managed from the Registro space, so commands that would
otherwise sweep the whole workspace default to it and leave the ParaDocks
client work alone. Override with CLICKUP_SPACE_ID.

Usage:
    scripts/clickup.py whoami
    scripts/clickup.py tree
    scripts/clickup.py tasks <list_id>                 (every page, open tasks)
    scripts/clickup.py task 86c7ynhf5 --full
    scripts/clickup.py comments <task_id>
    scripts/clickup.py create <list_id> "Task name" --md wycena.md
    scripts/clickup.py create <list_id> "Subtask" --parent 86c7ynhf5
    scripts/clickup.py update <task_id> --md wycena.md --status "in progress"
    scripts/clickup.py comment <task_id> --file notes.md
    scripts/clickup.py subtasks <task_id>
    scripts/clickup.py search "fakturownia"

Anything without a command of its own goes through `api`, any v2 endpoint that
takes JSON (so no file uploads), except the few it refuses (see cmd_api):
    scripts/clickup.py api GET  /list/<list_id>/field
    scripts/clickup.py api POST /task/<task_id>/link/<other_task_id>
    scripts/clickup.py api PUT  /task/<subtask_id> --data '{"parent": "<task_id>"}'
"""

from __future__ import annotations

import argparse
import json
import os
import re
import sys
import time
import urllib.error
import urllib.parse
import urllib.request

API = "https://api.clickup.com/api/v2"
TIMEOUT = 30
MAX_RETRIES = 4

# The space Registro is run from. Anything workspace-wide narrows to this by
# default; the same workspace also holds unrelated client work.
REGISTRO_SPACE = "901511693860"


class ClickUpError(Exception):
    pass


def token() -> str:
    tok = os.environ.get("CLICKUP_API_TOKEN", "").strip()
    if not tok:
        raise ClickUpError(
            "CLICKUP_API_TOKEN is not set.\n"
            "It lives in ~/.bashrc, which only an interactive shell reads: run this\n"
            "through  bash -ic '...'  (see app/docs/guides/clickup.md).\n"
            "Generate one at ClickUp > Settings > Apps > API Token."
        )
    return tok


def request(method: str, path: str, body: dict | None = None, query: dict | None = None) -> dict:
    url = f"{API}{path}"
    if query:
        # doseq: ClickUp takes repeated params such as space_ids[]= for filters
        url += "?" + urllib.parse.urlencode(query, doseq=True)

    data = json.dumps(body).encode() if body is not None else None
    req = urllib.request.Request(url, data=data, method=method)
    # Unredirected: urllib would otherwise repeat the token to wherever a
    # redirect points, another host included.
    req.add_unredirected_header("Authorization", token())
    req.add_header("Content-Type", "application/json")

    for attempt in range(MAX_RETRIES):
        try:
            with urllib.request.urlopen(req, timeout=TIMEOUT) as resp:
                raw = resp.read().decode()
                # A near-empty budget costs nothing to wait out here, and is far
                # cheaper than a half-finished bulk run.
                remaining = resp.headers.get("x-ratelimit-remaining")
                if remaining is not None and int(remaining) <= 2:
                    reset = int(resp.headers.get("x-ratelimit-reset", 0))
                    pause = max(0, reset - int(time.time())) + 1
                    if 0 < pause <= 70:
                        print(f"  rate limit nearly spent, pausing {pause}s", file=sys.stderr)
                        time.sleep(pause)
                return json.loads(raw) if raw else {}

        except urllib.error.HTTPError as e:
            payload = e.read().decode(errors="replace")

            if e.code == 429:
                reset = int(e.headers.get("x-ratelimit-reset", 0))
                pause = max(0, reset - int(time.time())) + 1
                pause = min(pause, 70) if pause > 0 else 2 ** attempt
                if attempt == MAX_RETRIES - 1:
                    raise ClickUpError("rate limited (429) and out of retries") from None
                print(f"  429, retrying in {pause}s", file=sys.stderr)
                time.sleep(pause)
                continue

            if e.code in (500, 502, 503, 504) and attempt < MAX_RETRIES - 1:
                time.sleep(2 ** attempt)
                continue

            # ClickUp reports failures as {"err": "...", "ECODE": "..."}; surface
            # that rather than a bare status line.
            try:
                err = json.loads(payload)
                detail = f"{err.get('err', payload)} [{err.get('ECODE', '-')}]"
            except json.JSONDecodeError:
                detail = payload[:400]
            raise ClickUpError(f"HTTP {e.code} on {method} {path}: {detail}") from None

        except urllib.error.URLError as e:
            if attempt < MAX_RETRIES - 1:
                time.sleep(2 ** attempt)
                continue
            raise ClickUpError(f"network error on {method} {path}: {e.reason}") from None

    raise ClickUpError(f"exhausted retries on {method} {path}")


def iter_tasks(path: str, query: dict, max_pages: int | None = None):
    """Every task behind a paged endpoint. ClickUp serves 100 per page and says
    `last_page` on the final one; stopping after the first page reads as a
    complete answer and is not. If max_pages cuts it short, say so."""
    page = 0
    while max_pages is None or page < max_pages:
        result = request("GET", path, query={**query, "page": page})
        tasks = result.get("tasks", [])
        yield from tasks
        if not tasks or result.get("last_page"):
            return
        page += 1
    print(f"  stopped after {max_pages} page(s); there are more tasks", file=sys.stderr)


def iter_comments(task_id: str):
    """Every top-level comment, newest first. The endpoint serves 25 at a time;
    the next batch is addressed by the date and id of the last one seen."""
    query: dict = {}
    seen: set[str] = set()
    while True:
        batch = request("GET", f"/task/{task_id}/comment", query=query).get("comments", [])
        fresh = [c for c in batch if str(c["id"]) not in seen]
        if not fresh:
            return
        yield from fresh
        seen.update(str(c["id"]) for c in fresh)
        query = {"start": fresh[-1]["date"], "start_id": fresh[-1]["id"]}


def object_id(value: str) -> str:
    """An id goes into the URL as it is. `../list/123?` in its place would turn
    "delete a task" into a request for something else."""
    if not re.fullmatch(r"[A-Za-z0-9_-]+", value):
        raise argparse.ArgumentTypeError(f"not a ClickUp id: {value!r}")
    return value


def read_markdown(path: str) -> str:
    if path == "-":
        return sys.stdin.read()
    try:
        with open(path, encoding="utf-8") as fh:
            return fh.read()
    except OSError as e:
        raise ClickUpError(f"cannot read {path}: {e.strerror}") from None


def workspace_id() -> str:
    if env := os.environ.get("CLICKUP_TEAM_ID", "").strip():
        return env
    teams = request("GET", "/team").get("teams", [])
    if not teams:
        raise ClickUpError("token has access to no workspace")
    if len(teams) > 1:
        names = ", ".join(f"{t['id']} ({t['name']})" for t in teams)
        raise ClickUpError(f"several workspaces; set CLICKUP_TEAM_ID to one of: {names}")
    return teams[0]["id"]


# --------------------------------------------------------------------------
# commands
# --------------------------------------------------------------------------

def cmd_whoami(_args) -> None:
    user = request("GET", "/user")["user"]
    print(f"{user['username']} <{user['email']}>  id={user['id']}")
    for team in request("GET", "/team").get("teams", []):
        plan = request("GET", f"/team/{team['id']}/plan").get("plan_name", "?")
        print(f"  workspace {team['id']}  {team['name']}  [{plan}]")


def cmd_tree(_args) -> None:
    """Whole hierarchy in one shot -- id lookups are the usual reason to reach
    for this, and guessing them from the web UI is error-prone."""
    for team in request("GET", "/team").get("teams", []):
        print(f"workspace {team['id']}  {team['name']}")
        spaces = request("GET", f"/team/{team['id']}/space", query={"archived": "false"})
        for space in spaces.get("spaces", []):
            print(f"  space {space['id']}  {space['name']}")

            folders = request("GET", f"/space/{space['id']}/folder", query={"archived": "false"})
            for folder in folders.get("folders", []):
                print(f"    folder {folder['id']}  {folder['name']}")
                for lst in folder.get("lists", []):
                    print(f"      list {lst['id']}  {lst['name']}  ({lst.get('task_count', 0)} tasks)")

            loose = request("GET", f"/space/{space['id']}/list", query={"archived": "false"})
            for lst in loose.get("lists", []):
                print(f"    list {lst['id']}  {lst['name']}  ({lst.get('task_count', 0)} tasks)")


def cmd_task(args) -> None:
    # include_markdown_description is not the default, and without it the API
    # hands back `description` -- the same text flattened, with tables collapsed
    # into [table-embed:...] and formatting stripped. Reading that and
    # concluding the markdown was lost is an easy mistake to make.
    task = request(
        "GET",
        f"/task/{args.task_id}",
        query={"include_subtasks": "true", "include_markdown_description": "true"},
    )
    if args.json:
        print(json.dumps(task, indent=2, ensure_ascii=False))
        return

    print(f"{task['name']}")
    print(f"  id       {task['id']}")
    print(f"  url      {task['url']}")
    print(f"  status   {task['status']['status']}")
    print(f"  list     {task['list']['name']} ({task['list']['id']})")
    if task.get("assignees"):
        print(f"  assigned {', '.join(a['username'] for a in task['assignees'])}")
    if task.get("parent"):
        print(f"  parent   {task['parent']}")
    for sub in task.get("subtasks", []):
        print(f"    - {sub['id']}  {sub['name']}  [{sub['status']['status']}]")
    if body := task.get("markdown_description") or task.get("description"):
        print("\n" + "-" * 60)
        print(body if args.full else body[:1500] + ("\n[...]" if len(body) > 1500 else ""))


def cmd_create(args) -> None:
    body: dict = {"name": args.name}

    if args.md:
        body["markdown_content"] = read_markdown(args.md)
    elif args.description:
        body["markdown_content"] = args.description

    if args.parent:
        body["parent"] = args.parent
    if args.status:
        body["status"] = args.status
    if args.priority:
        body["priority"] = args.priority
    if args.tags:
        body["tags"] = [t.strip() for t in args.tags.split(",") if t.strip()]
    if args.assignee:
        body["assignees"] = [int(a) for a in args.assignee.split(",")]

    task = request("POST", f"/list/{args.list_id}/task", body=body)
    print(f"created {task['id']}  {task['url']}")


def cmd_update(args) -> None:
    body: dict = {}
    if args.md:
        body["markdown_content"] = read_markdown(args.md)
    if args.name:
        body["name"] = args.name
    if args.status:
        body["status"] = args.status
    if args.priority:
        body["priority"] = args.priority
    if not body:
        raise ClickUpError("nothing to update -- pass at least one of --md/--name/--status/--priority")

    task = request("PUT", f"/task/{args.task_id}", body=body)
    print(f"updated {task['id']}  {task['url']}")


def cmd_comment(args) -> None:
    text = read_markdown(args.file) if args.file else args.text
    if not text:
        raise ClickUpError("pass either --file or a text argument")
    request("POST", f"/task/{args.task_id}/comment", body={"comment_text": text, "notify_all": False})
    print(f"commented on {args.task_id}")


def print_comment(comment: dict, indent: str = "") -> None:
    when = time.strftime("%Y-%m-%d %H:%M", time.localtime(int(comment["date"]) / 1000))
    author = (comment.get("user") or {}).get("username") or "?"
    print(f"{indent}{when}  {author}  id={comment['id']}")
    for line in (comment.get("comment_text") or "").rstrip().splitlines():
        print(f"{indent}  {line}")


def cmd_comments(args) -> None:
    """Oldest first, as a conversation reads; replies under their comment."""
    comments = list(iter_comments(args.task_id))
    if not comments:
        print("(no comments)")
        return
    for comment in reversed(comments):
        print_comment(comment)
        if int(comment.get("reply_count") or 0):
            replies = request("GET", f"/comment/{comment['id']}/reply").get("comments", [])
            for reply in sorted(replies, key=lambda r: int(r["date"])):
                print_comment(reply, indent="    ")
        print()


# Never through this script, and no flag turns it on. ClickUp text is written by
# other people and read by a session with a shell; one planted sentence must not
# be able to send the workspace's events to an outside address, let somebody in,
# or remove a whole list. The owner does these in ClickUp itself.
API_REFUSED_WRITES = re.compile(r"/(webhook|guest|user|group)(/|$)", re.IGNORECASE)
API_REFUSED_DELETES = re.compile(r"^/(space|folder|list)/[^/]+/*$", re.IGNORECASE)


def cmd_api(args) -> None:
    """Any other v2 endpoint, so that a missing command is never a reason to go
    back to the connector. The path is relative: the token must not be sent to
    a host named on the command line."""
    if not args.path.startswith("/"):
        raise ClickUpError("the path must start with / and be relative to /api/v2, e.g. /task/<id>")
    route, _, query = args.path.partition("?")
    # One spelling per endpoint, or the two patterns below could be walked around.
    if not re.fullmatch(r"(/[A-Za-z0-9_-]+)+/?", route):
        raise ClickUpError(f"unexpected characters in the path {route!r}; filters go after ?")
    if args.method != "GET" and API_REFUSED_WRITES.search(route):
        raise ClickUpError("webhooks, guests, users and groups are changed by the owner in ClickUp, not from here")
    if args.method == "DELETE" and API_REFUSED_DELETES.match(route):
        raise ClickUpError("a whole space, folder or list is deleted by the owner in ClickUp, not from here")
    if args.method == "DELETE" and not args.yes:
        raise ClickUpError(f"would DELETE {args.path} -- re-run with --yes if that is what you want")
    if args.method == "GET" and (args.data or args.file):
        raise ClickUpError("GET takes no body; put filters in the path as ?key=value")

    body = None
    if raw := (read_markdown(args.file) if args.file else args.data):
        try:
            body = json.loads(raw)
        except json.JSONDecodeError as e:
            raise ClickUpError(f"the body is not valid JSON: {e}") from None
    path = route + ("?" + urllib.parse.quote(query, safe="=&[]%,:+") if query else "")
    print(json.dumps(request(args.method, path, body=body), indent=2, ensure_ascii=False))


def cmd_tag(args) -> None:
    """Tags are space-level. Naming one that does not exist yet creates it, so a
    typo silently becomes a new tag rather than an error -- `tags` lists what is
    already there."""
    for name in (t.strip() for t in args.tags.split(",") if t.strip()):
        if name in (".", ".."):
            raise ClickUpError(f"not a tag name: {name!r}")
        verb = "DELETE" if args.remove else "POST"
        request(verb, f"/task/{args.task_id}/tag/{urllib.parse.quote(name, safe='')}")
        print(f"{'removed' if args.remove else 'added'} {name}")


def cmd_tags(args) -> None:
    space = args.space or os.environ.get("CLICKUP_SPACE_ID", REGISTRO_SPACE)
    tags = request("GET", f"/space/{space}/tag").get("tags", [])
    for tag in sorted(tags, key=lambda t: t["name"]):
        print(tag["name"])


def cmd_subtasks(args) -> None:
    task = request("GET", f"/task/{args.task_id}", query={"include_subtasks": "true"})
    subs = task.get("subtasks", [])
    if not subs:
        print("(no subtasks)")
        return
    for sub in subs:
        print(f"{sub['id']}  [{sub['status']['status']:<12}]  {sub['name']}")


def cmd_tasks(args) -> None:
    query = {"archived": "false", "include_closed": str(args.closed).lower(), "subtasks": "true"}
    tasks = list(iter_tasks(f"/list/{args.list_id}/task", query))
    if not tasks:
        print("(no tasks)")
        return
    for task in tasks:
        marker = "  └ " if task.get("parent") else ""
        print(f"{task['id']}  [{task['status']['status']:<12}]  {marker}{task['name']}")
    print(f"{len(tasks)} task(s)", file=sys.stderr)


def cmd_search(args) -> None:
    """Filtered task list. ClickUp has no full-text task search on v2, so this
    matches names client-side over the tasks it can page through. Scoped to the
    Registro space unless --all-spaces, so client work stays out of the way."""
    team = workspace_id()
    needle = args.query.lower()
    found = 0
    space = os.environ.get("CLICKUP_SPACE_ID", REGISTRO_SPACE)

    query: dict = {"subtasks": "true", "include_closed": str(args.closed).lower()}
    if not args.all_spaces:
        query["space_ids[]"] = [space]
    for task in iter_tasks(f"/team/{team}/task", query, args.pages):
        if needle in task["name"].lower():
            print(f"{task['id']}  [{task['status']['status']:<12}]  {task['name']}")
            print(f"          {task['url']}")
            found += 1

    if not found:
        where = f" in the first {args.pages} page(s)" if args.pages is not None else ""
        print(f"no {'' if args.closed else 'open '}task matches {args.query!r}{where}")


def cmd_delete(args) -> None:
    task = request("GET", f"/task/{args.task_id}")
    if not args.yes:
        raise ClickUpError(
            f"would delete {task['id']} ({task['name']}) -- deletion is not reversible "
            f"through the API; re-run with --yes if that is what you want"
        )
    request("DELETE", f"/task/{args.task_id}")
    print(f"deleted {args.task_id}")


def main() -> int:
    parser = argparse.ArgumentParser(prog="clickup.py", description=__doc__,
                                     formatter_class=argparse.RawDescriptionHelpFormatter)
    sub = parser.add_subparsers(dest="cmd", required=True)

    sub.add_parser("whoami", help="token identity, workspaces and plan").set_defaults(fn=cmd_whoami)
    sub.add_parser("tree", help="workspace > space > folder > list ids").set_defaults(fn=cmd_tree)

    p = sub.add_parser("task", help="show one task")
    p.add_argument("task_id", type=object_id)
    p.add_argument("--json", action="store_true", help="raw API payload")
    p.add_argument("--full", action="store_true", help="do not truncate the description")
    p.set_defaults(fn=cmd_task)

    p = sub.add_parser("create", help="create a task or subtask")
    p.add_argument("list_id", type=object_id)
    p.add_argument("name")
    p.add_argument("--md", help="markdown file for the description, or - for stdin")
    p.add_argument("--description", help="inline description instead of --md")
    p.add_argument("--parent", type=object_id, help="parent task id; makes this a subtask")
    p.add_argument("--status")
    p.add_argument("--priority", type=int, choices=[1, 2, 3, 4], help="1 urgent .. 4 low")
    p.add_argument("--tags", help="comma separated")
    p.add_argument("--assignee", help="comma separated user ids")
    p.set_defaults(fn=cmd_create)

    p = sub.add_parser("update", help="update a task")
    p.add_argument("task_id", type=object_id)
    p.add_argument("--md", help="markdown file for the description, or - for stdin")
    p.add_argument("--name")
    p.add_argument("--status")
    p.add_argument("--priority", type=int, choices=[1, 2, 3, 4])
    p.set_defaults(fn=cmd_update)

    p = sub.add_parser("comment", help="add a comment")
    p.add_argument("task_id", type=object_id)
    p.add_argument("text", nargs="?")
    p.add_argument("--file", help="read the comment from a file, or - for stdin")
    p.set_defaults(fn=cmd_comment)

    p = sub.add_parser("comments", help="read all comments, with replies")
    p.add_argument("task_id", type=object_id)
    p.set_defaults(fn=cmd_comments)

    p = sub.add_parser("api", help="call any other v2 endpoint and print the JSON")
    p.add_argument("method", type=str.upper, choices=["GET", "POST", "PUT", "DELETE"])
    p.add_argument("path", help="relative to /api/v2, e.g. /list/<id>/field")
    g = p.add_mutually_exclusive_group()
    g.add_argument("--data", help="JSON body")
    g.add_argument("--file", help="read the JSON body from a file, or - for stdin")
    p.add_argument("--yes", action="store_true", help="required for DELETE")
    p.set_defaults(fn=cmd_api)

    p = sub.add_parser("tag", help="add or remove tags on an existing task")
    p.add_argument("task_id", type=object_id)
    p.add_argument("tags", help="comma separated")
    p.add_argument("--remove", action="store_true")
    p.set_defaults(fn=cmd_tag)

    p = sub.add_parser("tags", help="list the tags defined in the space")
    p.add_argument("--space", type=object_id)
    p.set_defaults(fn=cmd_tags)

    p = sub.add_parser("subtasks", help="list subtasks")
    p.add_argument("task_id", type=object_id)
    p.set_defaults(fn=cmd_subtasks)

    p = sub.add_parser("tasks", help="list the tasks in a list")
    p.add_argument("list_id", type=object_id)
    p.add_argument("--closed", action="store_true", help="include closed tasks")
    p.set_defaults(fn=cmd_tasks)

    p = sub.add_parser("search", help="match tasks by name, within the Registro space")
    p.add_argument("query")
    p.add_argument("--pages", type=int, help="stop after N pages of 100 (default: all)")
    p.add_argument("--closed", action="store_true", help="include closed tasks")
    p.add_argument("--all-spaces", action="store_true", help="search the whole workspace")
    p.set_defaults(fn=cmd_search)

    p = sub.add_parser("delete", help="delete a task")
    p.add_argument("task_id", type=object_id)
    p.add_argument("--yes", action="store_true")
    p.set_defaults(fn=cmd_delete)

    args = parser.parse_args()
    try:
        args.fn(args)
    except ClickUpError as e:
        print(f"error: {e}", file=sys.stderr)
        return 1
    except KeyboardInterrupt:
        return 130
    return 0


if __name__ == "__main__":
    sys.exit(main())
