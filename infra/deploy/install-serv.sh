#!/usr/bin/env bash
# Run on serv from a reviewed checkout. Installs configuration without rolling out PHP.
set -euo pipefail
source_dir=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/../.." && pwd)
runner_dir=$HOME/forgejo-runner
deploy_dir=$HOME/myhealth-deploy
prod=$HOME/MyHealth
forgejo_url=${MYHEALTH_FORGEJO_URL:-}
if [ -z "$forgejo_url" ] && [ -f "$runner_dir/myhealth-ci/.runner" ]; then
  forgejo_url=$(python3 -c 'import json,sys; print(json.load(open(sys.argv[1]))["address"])' "$runner_dir/myhealth-ci/.runner")
fi
: "${forgejo_url:?Set MYHEALTH_FORGEJO_URL to the Forgejo instance URL}"
forgejo_url=${forgejo_url%/}
mkdir -p "$deploy_dir" "$runner_dir/myhealth-deploy" "$runner_dir/myhealth-ci" "$runner_dir/myhealth-gate"
chmod 700 "$deploy_dir" "$runner_dir/myhealth-deploy" "$runner_dir/myhealth-ci" "$runner_dir/myhealth-gate"

# Capture effective current runtime configuration, without printing it. Existing DB credentials
# take precedence over stale dotenv defaults; no production container is recreated here.
if [ ! -f "$prod/.env.production" ]; then
  MYHEALTH_PROD="$prod" python3 - <<'PY'
import json
import os
from pathlib import Path
import re
import subprocess
import urllib.parse

code = r'''
require "/app/vendor/autoload.php";
(new Symfony\Component\Dotenv\Dotenv())->usePutenv()->bootEnv("/app/.env");
$out = [];
foreach (["APP_SECRET", "DATABASE_URL", "DEFAULT_URI", "CORS_ALLOW_ORIGIN"] as $name) {
    $out[$name] = $_ENV[$name] ?? getenv($name);
}
echo json_encode($out, JSON_THROW_ON_ERROR);
'''
values = json.loads(subprocess.check_output(["docker", "exec", "myhealth", "php", "-r", code]))
database = json.loads(subprocess.check_output(["docker", "inspect", "myhealth-database-1"]))[0]
environment = dict(item.split("=", 1) for item in database["Config"]["Env"] if "=" in item)
for name in ["POSTGRES_USER", "POSTGRES_PASSWORD", "POSTGRES_DB"]:
    values[name] = environment[name]
version = subprocess.check_output(["docker", "exec", "myhealth-database-1", "postgres", "--version"], text=True)
major = re.search(r"PostgreSQL\) (\d+)\.", version)[1]
url = urllib.parse.urlsplit(values["DATABASE_URL"])
query = dict(urllib.parse.parse_qsl(url.query))
query["serverVersion"] = major
values["DATABASE_URL"] = urllib.parse.urlunsplit(url._replace(query=urllib.parse.urlencode(query)))
if not values.get("APP_SECRET") or values["APP_SECRET"] == "change-me":
    raise SystemExit("A real production APP_SECRET is required")
if not all(isinstance(value, str) and "\n" not in value and "\r" not in value for value in values.values()):
    raise SystemExit("Invalid production environment value")
def quote(value):
    return "'" + value.replace("'", "\\'") + "'"
path = Path(os.environ["MYHEALTH_PROD"]) / ".env.production"
fd = os.open(path, os.O_WRONLY | os.O_CREAT | os.O_EXCL, 0o600)
with os.fdopen(fd, "w") as output:
    output.write("# Effective settings preserved from the pre-CI production deployment.\n")
    for name, value in values.items():
        output.write(name + "=" + quote(value) + "\n")
PY
fi

install -m 600 "$source_dir/infra/deploy/queue.sh" "$runner_dir/shared-queue.sh"
install -m 700 "$source_dir/infra/deploy/serv-command.sh" "$deploy_dir/serv-command.sh"
# Shared stacks already own the MyHealth services. Keep the overlay only for legacy stacks.
compose_files=(-f compose.yaml)
if docker compose -f "$runner_dir/compose.yaml" config --services | python3 -c 'import sys; sys.exit(not {"myhealth-ci", "myhealth-gate", "myhealth-deploy"}.issubset(sys.stdin.read().split()))'; then
  : # Use the shared compose.yaml without overwriting its compatibility overlay.
else
  install -m 600 "$source_dir/infra/deploy/runners.compose.yaml" "$runner_dir/compose.myhealth.yaml"
  compose_files+=(-f compose.myhealth.yaml)
fi
key=$runner_dir/myhealth-deploy/id_ed25519
if [ ! -f "$key" ]; then ssh-keygen -q -t ed25519 -N '' -C myhealth-deploy -f "$key"; fi
chmod 600 "$key"
awk '{print "172.20.0.1 " $1 " " $2}' /etc/ssh/ssh_host_ed25519_key.pub >"$runner_dir/myhealth-deploy/known_hosts"
cat >"$runner_dir/myhealth-deploy/ssh_config" <<CONFIG
Host myhealth-production
  HostName 172.20.0.1
  User $(id -un)
CONFIG
chmod 600 "$runner_dir/myhealth-deploy/ssh_config"
if ! grep -q ' myhealth-deploy$' "$HOME/.ssh/authorized_keys"; then
  printf 'command="%s",restrict %s\n' "$deploy_dir/serv-command.sh" "$(cat "$key.pub")" >>"$HOME/.ssh/authorized_keys"
fi

cd "$runner_dir"
updated_runners=()
for role in ci gate deploy; do
  label=homelab-bootstrap
  execution=docker://forgejo-ci-job:local
  capacity=1
  memory=512m
  cpus=1
  runner_timeout=10h
  if [ "$role" = gate ]; then label=homelab-gate; capacity=2; memory=256m; cpus=0.5; fi
  if [ "$role" = deploy ]; then label=homelab-deploy; execution=host; runner_timeout=13h; fi
  directory=$runner_dir/myhealth-$role
  file=/data/.runner
  if [ "$role" = deploy ]; then file=/deploy/.runner; fi
  temporary_config=$(mktemp "$directory/config.XXXXXX")
  cat >"$temporary_config" <<CONFIG
log:
  level: info
runner:
  file: $file
  capacity: $capacity
  timeout: $runner_timeout
  shutdown_timeout: 30m
  fetch_interval: 5s
  envs:
    DOCKER_HOST: tcp://172.20.0.2:2375
  labels:
    - $label:$execution
cache:
  enabled: false
container:
  force_pull: false
  docker_host: "-"
  options: --memory=$memory --cpus=$cpus
CONFIG
  chmod 600 "$temporary_config"
  if cmp -s "$temporary_config" "$directory/config.yaml"; then
    rm "$temporary_config"
  else
    if [ -f "$directory/config.yaml" ]; then updated_runners+=("myhealth-$role"); fi
    mv "$temporary_config" "$directory/config.yaml"
  fi
  if [ ! -f "$directory/.runner" ]; then
    token=$(docker exec -u git forgejo forgejo forgejo-cli actions generate-runner-token --scope Leilynne/MyHealth | tail -1)
    docker compose "${compose_files[@]}" run --rm --no-deps -T "myhealth-$role" \
      forgejo-runner register --no-interactive --config "${file%/*}/config.yaml" \
      --instance "$forgejo_url/" --token "$token" \
      --name "serv-myhealth-$role" --labels "$label:$execution" </dev/null
    chmod 600 "$directory/.runner"
  fi
done
docker compose "${compose_files[@]}" config --quiet
docker compose "${compose_files[@]}" up -d --no-deps myhealth-ci myhealth-gate myhealth-deploy
if [ "${#updated_runners[@]}" -gt 0 ]; then
  docker compose "${compose_files[@]}" restart "${updated_runners[@]}"
fi
echo 'MyHealth runners, restricted deploy key and preserved environment installed; production was not restarted.'
