#!/usr/bin/env bash
set -euo pipefail
umask 077
sha=${1:?full commit SHA required}
[[ "$sha" =~ ^[0-9a-f]{40}$ ]] || exit 2
serv_home=${MYHEALTH_SERV_HOME:-$HOME}
repo=$serv_home/forgejo/data/git/repositories/leilynne/myhealth.git
prod=$serv_home/MyHealth
state=$serv_home/myhealth-deploy
backups=$serv_home/backups/myhealth/predeploy
env_file=$prod/.env.production
export MYHEALTH_PHP_IMAGE="myhealth-php:$sha"
export COMPOSE_PROJECT_NAME=myhealth
# SSH starts in the home directory; Compose resolves COMPOSE_FILE before applying
# --project-directory, so every file must be anchored to the production checkout.
export COMPOSE_FILE="$prod/compose.yaml:$prod/compose.deploy.yaml"

compose() { docker compose --project-directory "$prod" --env-file "$env_file" "$@"; }
test -f "$env_file" || { echo 'Install the production environment first' >&2; exit 1; }
test -z "$(git -C "$prod" status --porcelain --untracked-files=no)" || {
  echo 'Production checkout has tracked local changes; deployment refused' >&2; exit 1;
}
for checkpoint in deployed-sha schema-attempt; do
  if [ -f "$state/$checkpoint" ]; then
    previous_schema=$(cat "$state/$checkpoint")
    git --git-dir="$repo" merge-base --is-ancestor "$previous_schema" "$sha" || {
      echo 'The deployed schema or a previous schema attempt requires a forward retry or a verified manual restore' >&2; exit 1;
    }
  fi
done

build_dir=$(mktemp -d "$state/build.XXXXXX")
previous=$(git -C "$prod" rev-parse HEAD)
phase=building
dump_tmp=
recover() {
  status=$?
  trap - EXIT
  rm -rf -- "$build_dir"
  if [ -n "$dump_tmp" ]; then rm -f -- "$dump_tmp"; fi
  if [ "$status" -ne 0 ]; then
    printf '%s %s\n' "$sha" "$phase" >"$state/failed-rollout"
    if [ "$phase" = building ] || [ "$phase" = stopping ]; then
      git -C "$prod" checkout --quiet --detach "$previous" || true
      if [ "$phase" = stopping ]; then docker start myhealth >/dev/null || true; fi
      echo 'Build/preparation failed; the running release was left in place' >&2
    else
      echo 'Migration or rollout was attempted. Retry this SHA or a forward fix; DB is never restored automatically.' >&2
    fi
  fi
  exit "$status"
}
trap recover EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

# Export tracked sources only. Server dotenv files and credentials never enter the build.
git --git-dir="$repo" archive "$sha" | tar -x -C "$build_dir"
# A database major upgrade is an explicit maintenance operation, never an image-only rollout.
target_major=$(python3 - "$build_dir/compose.yaml" <<'PY'
import pathlib, re, sys
images = re.findall(r'^\s+image: postgres:(\d+)\.[^\s]+$', pathlib.Path(sys.argv[1]).read_text(), re.M)
if len(images) != 1:
    raise SystemExit('Expected one explicit PostgreSQL image in the target checkout')
print(images[0])
PY
)
running_major=$(docker exec myhealth-database-1 postgres --version | python3 -c 'import re,sys; print(re.search(r"PostgreSQL\) (\d+)\.", sys.stdin.read())[1])')
if [ "$running_major" != "$target_major" ]; then
  echo "PostgreSQL major mismatch ($running_major -> $target_major). Complete docs/postgres19.md before deploying PHP." >&2
  exit 1
fi
docker build --pull --target frankenphp_prod --tag "$MYHEALTH_PHP_IMAGE" "$build_dir"

echo 'Back up the database and preserve the running image'
mkdir -p "$backups"
chmod 700 "$backups"
dump="$backups/$(date -u +%Y%m%dT%H%M%SZ)-${sha:0:8}.dump"
dump_tmp="$dump.tmp"
docker exec myhealth-database-1 sh -ec 'exec pg_dump -U myhealth_admin -d "$POSTGRES_DB" -Fc' >"$dump_tmp"
test -s "$dump_tmp"
mv "$dump_tmp" "$dump"
dump_tmp=
chmod 600 "$dump"
docker tag "$(docker inspect -f '{{.Image}}' myhealth)" myhealth-php:previous

git -C "$prod" fetch --quiet "$repo" refs/heads/main
git -C "$prod" checkout --quiet --detach "$sha"
compose config --quiet
# Keep the existing PostgreSQL container, data volume and network. Only the PHP app rolls out.
phase=stopping
compose stop php
phase=migrating
printf '%s\n' "$sha" >"$state/schema-attempt"
compose run --rm --no-deps --entrypoint php php bin/console doctrine:migrations:migrate --no-interaction --all-or-nothing
phase=starting
compose up -d --no-build --no-deps --renew-anon-volumes --wait --wait-timeout 180 php

phase=checking
echo 'Read-only post-deploy checks'
compose exec -T php php bin/console doctrine:migrations:up-to-date
compose exec -T php php bin/console doctrine:schema:validate
check_http() {
  local path=$1 expected=$2 code status
  code=$(compose exec -T php curl --silent --show-error --connect-timeout 5 --max-time 15 \
    --output /dev/null --write-out '%{http_code}' "http://127.0.0.1$path") || {
    status=$?
    printf 'HTTP check failed: GET %s, curl exit %s\n' "$path" "$status" >&2
    return "$status"
  }
  if [ "$code" != "$expected" ]; then
    printf 'HTTP check failed: GET %s, expected %s, got %s\n' "$path" "$expected" "$code" >&2
    return 1
  fi
  printf 'HTTP check OK: GET %s → %s\n' "$path" "$code"
}
check_http /api/health 200
# Documentation is protected by the same firewall as the rest of the API.
check_http /api/docs.jsonopenapi 401
check_http /api/user/current 401
printf '%s\n' "$sha" >"$state/deployed-sha"
printf '%s %s\n' "$(date -u +%FT%TZ)" "$sha" >>"$state/history.log"
rm -f "$state/schema-attempt" "$state/failed-rollout"
# Retain the newest five successful predeploy dumps; never prune unrelated backups.
find "$backups" -maxdepth 1 -name '*.dump' -type f -printf '%f\n' | sort -r |
  tail -n +6 | while IFS= read -r old; do rm -f -- "$backups/$old"; done
echo "Deployed $sha"
