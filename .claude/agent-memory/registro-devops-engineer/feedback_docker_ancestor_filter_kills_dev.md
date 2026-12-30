---
name: docker-ancestor-filter-kills-dev-containers
description: never remove containers by `--filter ancestor=app-app` or any image filter; the dev stack and preview containers all run the same app-app image; `docker ps -q --format` ignores --format
metadata:
  type: feedback
---

Never `docker rm -f $(docker ps -q --filter ancestor=app-app:latest ...)` (or any image/ancestor filter) to clean up your own test container. Remove by the exact name you gave it (`--name ci-shard-x` then `docker rm -f ci-shard-x`).

**Why:** 2026-12-22, while measuring CI shards I did exactly that and `-q` silently discarded my `--format`/grep, so `docker rm -f` removed `registro-app` (the dev site), `offer-php` and `offerhook-app-1` along with my own container. All three use the same `app-app` image. Recovery was possible only because named volumes and the sibling containers survived.

**How to apply:** give every throwaway container a unique `--name` and clean up by that name only. If a dev container is lost, recreate it exactly as it was made (do not guess its env):
- `registro-app`: `cd /var/www/projects/registro/app && docker compose up -d --no-deps app` (compose project `app`).
- `offer-php`: the `docker run` in `preview-db.sh` (note `-e DB_HOST=offer-mysql`; the plain `preview-up.sh` version points the preview at the DEV MySQL, which is wrong), then `docker exec offer-nginx nginx -s reload` because nginx caches the upstream IP.
- `offerhook-app-1`: `docker compose -p offerhook -f <scratchpad>/hook-compose.yml up -d`.
Verify from outside afterwards (curl :8444 and :8445), not by `docker ps`.

Related: bind-mounting a host path that does not exist as a *nested* mountpoint (e.g. `-v shared/vendor:/work/vendor:ro` over a worktree) makes Docker create it as a root-owned empty directory in the worktree; remove with a throwaway `docker run ... rmdir`.
