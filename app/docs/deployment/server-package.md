# Server package

**Scope:** `scripts/release/build-server-package.sh`, `scripts/server/package.manifest`,
`scripts/server/install-release.sh`, `scripts/server/place-release-files.sh`.
**State:** tested locally only (`tests/shell/cases/77`–`82`). Never run on a real server.

A server gets one archive per release: compose files, nginx configuration and operator scripts,
all from the same tag. It does not get a git clone. A machine belongs to its customer, who has
root on it, so it should hold what it needs to run and nothing else: no history, no application
source (that is in the image), no documentation, no repository address, no credential.

## What is inside

`scripts/server/package.manifest` is the only list. A new file that a server needs is added there
in the same change; case `77` fails when a script in `scripts/server/` or a file mounted by the
server compose files is missing from it.

| Class | Goes to | Changes when |
|---|---|---|
| `tool` | `/opt/registro/` (root) | a newer release is installed |
| `control` | `/var/www/registro/` (deploy), the edge's files | a newer release is installed |
| `stack` | `/opt/stacks/<slug>/` (deploy), copied by `apply.sh` | the tenant moves to that release |
| `shared` | `/opt/registro/deploy.sh` | with `--shared-stack`, or when it is already there |
| `setup` | stays in the package | |

Every package also has `RELEASE` (the tag) and `SHA256SUMS`.

## Building

```bash
bash scripts/release/build-server-package.sh vX.Y.Z /tmp
```

It needs git and GNU tar, and knows nothing about the service that hosts the repository, so it runs
on a laptop or on any CI runner. Files come from the tag, never from the working tree. The same tag
always gives the same archive, so its checksum can be compared between machines. It refuses to
build when a listed file is missing, or when a file contains the name of one of our own machines,
domains or the repository.

It prints the commands for the server, with the checksum filled in.

## Installing

| Situation | Command, as root, from the unpacked package |
|---|---|
| New machine | `scripts/setup-production-server.sh` (calls the installer itself) |
| Machine already set up | `scripts/server/install-release.sh` |
| Machine that also runs the shared stack | add `--shared-stack` to either |
| Edge-only machine whose `/var/www/registro` is a git clone | `install-release.sh --replace-clone` |
| Check only | `install-release.sh --verify-only` |

Then, as `deploy`: `/opt/registro/apply.sh <slug> <tag> <hosts>`.

Things that are true by construction, each pinned by a test:

- **All or nothing.** Checksums, the manifest and the machine are checked before the first write, on
  a copy only root can change.
- **Two checksums, two jobs.** `SHA256SUMS` inside the package finds damage and missing files. It
  says nothing about who made the package: that is the checksum of the archive, printed by the build
  and compared before unpacking. Do not skip that line.
- **The release directory comes last.** `apply.sh` reads `/opt/registro/releases/<tag>/` and refuses
  a tag without one (exit 2 with `--foreground`, otherwise in `apply-status`). A tenant therefore cannot move to a release whose scripts are not
  installed yet, which is what used to happen when scripts were copied by hand.
- **The version of the scripts can be read:** `cat /opt/registro/TOOLS_VERSION`.
- **Scripts never go backwards.** A package older than `TOOLS_VERSION` adds its release directory
  and leaves scripts and edge files alone. After an installation that broke half-way, the same or a
  newer package has to finish it before an older one is accepted.
- **A released version does not change.** The same tag with different content is refused.

## Going back to an older release

`apply.sh <slug> <older tag>` works whenever that release's directory is on the server. If it is
not, build and install its package first.

Tags from before the package existed (`v0.13.0-rc10` to `v0.13.0-rc48`; older ones cannot run as a
tenant stack) have no manifest. Their package holds
the `stack` files only and no scripts, so it is installed with the script already on the server:

```bash
/opt/registro/install-release.sh /root/registro-server-v0.13.0-rc48
```

Migrations are not undone by going back; see `tenant-apply.md`.

## Machines installed from a git clone

- **Tenant stacks** convert by themselves on the next `apply.sh`.
- **The control directory** is left alone until `--replace-clone` is given. The flag is refused when
  its `.env` has an `APP_KEY` or does not exist: that may be the shared stack, and `deploy.sh` needs the
  clone.

The conversion removes the files git tracks and `.git`. Everything git does not track (`.env`,
`.env.secrets`, `.env.bak-manual`, rendered nginx files, tenant vhosts) is not even rewritten.
Edits somebody made by hand in tracked files are saved first as
`local-changes-before-package.patch`. Local commits, staged files, stashes and files marked with
`--assume-unchanged` stop the conversion before anything changes: move them out by hand. New files are written first and `.git` goes last, so an
interrupted conversion is finished by running the same command again.

The shared stack keeps its clone and `deploy.sh` on purpose: it is not installed on customers'
machines.

## The image

`.dockerignore` keeps documentation, scripts, agent and CI configuration, `.env*` files and example
server configuration out of the application image, and local data out of an image built on a
developer's machine. Case `82` asks BuildKit what the build context
contains. The `Dockerfile` no longer copies `scripts/` into the frontend stage: `npm run build` is
`vite build` and reads nothing from there.
