#!/usr/bin/env bash
# Run on serv from a reviewed checkout. Installs configuration without rolling out PHP.
set -euo pipefail
source_dir=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/../.." && pwd)
runner_dir=$HOME/forgejo-runner
deploy_dir=$HOME/myhealth-deploy
prod=$HOME/MyHealth
automation_user=${MYHEALTH_FORGEJO_AUTOMATION_USER:-$(id -un)}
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
import subprocess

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
values["POSTGRES_VERSION"] = "16"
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

install -m 700 "$source_dir/infra/deploy/serv-command.sh" "$deploy_dir/serv-command.sh"
install -m 600 "$source_dir/infra/deploy/runners.compose.yaml" "$runner_dir/compose.myhealth.yaml"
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

# The host alone can read commit statuses. This read-only token is not mounted into runners.
# CLI tokens cover the automation user's accessible repositories; the forced command
# and status verifier below fix all deployment operations to Leilynne/MyHealth.
validate_read_token() {
  MYHEALTH_TOKEN_FILE="$1" MYHEALTH_FORGEJO_URL="$forgejo_url" python3 - <<'PY'
import json
import os
from pathlib import Path
import subprocess
from urllib.request import Request, urlopen

try:
    token = Path(os.environ["MYHEALTH_TOKEN_FILE"]).read_text().strip()
    if not token:
        raise ValueError("Empty token")
    repo = Path.home() / "forgejo/data/git/repositories/leilynne/myhealth.git"
    sha = subprocess.check_output(["git", "--git-dir=" + str(repo), "rev-parse", "refs/heads/main"], text=True).strip()
    base = os.environ["MYHEALTH_FORGEJO_URL"].rstrip("/")
    request = Request(base + "/api/v1/repos/Leilynne/MyHealth/commits/" + sha + "/statuses?limit=1")
    request.add_header("Authorization", "token " + token)
    with urlopen(request, timeout=30) as response:
        if not isinstance(json.load(response), list):
            raise ValueError("Unexpected status response")
except Exception:
    raise SystemExit("Deployment token cannot read MyHealth commit statuses") from None
PY
}
if ! validate_read_token "$deploy_dir/read-token" >/dev/null 2>&1; then
  umask 077
  temporary_token=$(mktemp "$deploy_dir/read-token.XXXXXX")
  if docker exec -u git forgejo forgejo admin user generate-access-token --username "$automation_user" \
    --token-name "myhealth-deploy-read-$(date -u +%Y%m%dT%H%M%SZ)" --scopes read:repository --raw >"$temporary_token" &&
    validate_read_token "$temporary_token"; then
    mv "$temporary_token" "$deploy_dir/read-token"
  else
    rm -f "$temporary_token"
    echo 'Could not install the deployment read-only token' >&2
    exit 1
  fi
fi
printf '%s\n' "$forgejo_url" >"$deploy_dir/forgejo-url"
chmod 600 "$deploy_dir/forgejo-url"

cd "$runner_dir"
updated_runners=()
for role in ci gate deploy; do
  label=homelab-bootstrap
  execution=docker://epicly-ci-job:local
  capacity=1
  memory=512m
  cpus=1
  if [ "$role" = gate ]; then label=homelab-gate; capacity=2; memory=256m; cpus=0.5; fi
  if [ "$role" = deploy ]; then label=homelab-deploy; execution=host; fi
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
  timeout: 2h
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
    docker compose -f compose.yaml -f compose.myhealth.yaml run --rm --no-deps -T "myhealth-$role" \
      forgejo-runner register --no-interactive --config "${file%/*}/config.yaml" \
      --instance "$forgejo_url/" --token "$token" \
      --name "serv-myhealth-$role" --labels "$label:$execution" </dev/null
    chmod 600 "$directory/.runner"
  fi
done
docker compose -f compose.yaml -f compose.myhealth.yaml config --quiet
docker compose -f compose.yaml -f compose.myhealth.yaml up -d --no-deps myhealth-ci myhealth-gate myhealth-deploy
if [ "${#updated_runners[@]}" -gt 0 ]; then
  docker compose -f compose.yaml -f compose.myhealth.yaml restart "${updated_runners[@]}"
fi
echo 'MyHealth runners, restricted deploy key and preserved environment installed; production was not restarted.'
