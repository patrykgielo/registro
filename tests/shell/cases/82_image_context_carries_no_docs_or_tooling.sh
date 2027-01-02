#!/bin/bash
###############################################################################
# The application image runs on customers' machines. Pins what .dockerignore
# lets through: no documentation, tooling or example configuration, none of our
# own machine names -- and still every path the Dockerfile copies.
#
# Asks BuildKit itself (`FROM scratch` + `COPY . .`, exported to a directory),
# because .dockerignore has its own pattern rules. No image is created.
###############################################################################
set -uo pipefail
source "$(dirname "${BASH_SOURCE[0]}")/../lib/harness.sh"
test_start ".dockerignore: no docs, tooling or own names in the image; build inputs stay"
sandbox_init

# What a build from a clean checkout would see: no vendor, no local .env.
CTX="$SANDBOX/context"
mkdir -p "$CTX"
(cd "$REPO_ROOT" && git ls-files -z --cached --others --exclude-standard \
    | while IFS= read -r -d '' f; do [ ! -f "$f" ] || printf '%s\0' "$f"; done \
    | tar --null -T - -cf -) | tar -x -C "$CTX"
# ... and files a developer's checkout does have.
echo "APP_KEY=local" >"$CTX/.env"
mkdir -p "$CTX/app/nested" "$CTX/.local-setup" "$CTX/storage/app/public"
echo "TOKEN=x" | tee "$CTX/app/nested/.env" "$CTX/auth.json" "$CTX/.local-setup/x" "$CTX/storage/app/public/upload.jpg" "$CTX/bootstrap/cache/config.php" >/dev/null
mkdir -p "$CTX/.git" && echo "url = https://example.com/repo" >"$CTX/.git/config"
printf 'FROM scratch\nCOPY . .\n' >"$SANDBOX/Dockerfile.list"
IMAGE="$SANDBOX/image"
OUT="$(DOCKER_BUILDKIT=1 docker build -q -f "$SANDBOX/Dockerfile.list" --output "type=local,dest=$IMAGE" "$CTX" 2>&1)" \
    || fail "docker build failed: ${OUT}"

for path in app/nested/.env auth.json .local-setup storage/app/public/upload.jpg bootstrap/cache/config.php \
        app/docs docs docs-site scripts tests .claude .github .githooks .git .env README.md CLAUDE.md \
        .env.example .env.production.example .env.staging.example docker/nginx docker-compose.prod.yml; do
    [ ! -e "$IMAGE/$path" ] || fail "${path} is in the image"
done
assert_eq "" "$(cd "$IMAGE" && find . -name '*.md')" "markdown files in the image"
LEAKS="$(cd "$IMAGE" && grep -rnIiE 'srv[0-9]+\.hstgr|registrolabs|registroapps' . | cut -c1-200)"
assert_eq "" "$LEAKS" "own machine or domain names in the image"

# Every COPY source in the Dockerfile (except from another stage) still exists.
SOURCES="$(awk '$1 == "COPY" && $2 !~ /^--from/ { for (i = 2; i < NF; i++) if ($i !~ /^--/) print $i }' "$REPO_ROOT/Dockerfile")"
[ -n "$SOURCES" ] || fail "no COPY lines found in the Dockerfile -- this check is not checking anything"
for src in $SOURCES; do
    compgen -G "$IMAGE/$src" >/dev/null || fail "the Dockerfile copies ${src}, which .dockerignore now hides"
done
for path in storage/app/public storage/framework/views bootstrap/cache artisan app/helpers.php bootstrap/app.php config/app.php database/migrations public/index.php \
        public/robots.txt resources/views routes/web.php lang/pl; do
    [ ! -e "$CTX/$path" ] || [ -e "$IMAGE/$path" ] || fail "${path} is missing from the image"
done

test_finish
