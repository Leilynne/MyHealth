#!/usr/bin/env bash
# Installed trust anchor of the restricted deploy key. No shell access is granted.
set -euo pipefail
serv_home=${MYHEALTH_SERV_HOME:-/home/hellsingoff}
repo=$serv_home/forgejo/data/git/repositories/leilynne/myhealth.git
deploy_dir=$serv_home/myhealth-deploy
ci_daemon=${MYHEALTH_CI_DAEMON:-forgejo-runner-docker}
command_line=${SSH_ORIGINAL_COMMAND:-${1:-}}
if ! [[ "$command_line" =~ ^deploy\ ([0-9a-f]{40})$ ]]; then
  echo 'Expected deploy <40-character commit SHA>' >&2
  exit 2
fi
sha=${BASH_REMATCH[1]}
main_revision=$(git --git-dir="$repo" rev-parse refs/heads/main)
git --git-dir="$repo" merge-base --is-ancestor "$sha" "$main_revision" || {
  echo 'Target commit must belong to Forgejo main' >&2; exit 1;
}

tooling=$(mktemp -d "$deploy_dir/tooling.XXXXXX")
ci_holder=
ci_docker() { docker exec -e DOCKER_HOST=tcp://127.0.0.1:2375 "$ci_daemon" docker "$@"; }
cleanup() {
  if [ -n "$ci_holder" ]; then
    owner=$(ci_docker inspect --format '{{index .Config.Labels "epicly.ci.orchestrator"}}' epicly-forgejo-ci-lock 2>/dev/null || true)
    if [ "$owner" = "$ci_holder" ]; then
      ci_docker rm epicly-forgejo-ci-lock >/dev/null 2>&1 || true
    fi
    ci_docker rm -f "$ci_holder" >/dev/null 2>&1 || true
  fi
  rm -rf -- "$tooling"
}
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
for path in queue.sh assert-ci.py serv-deploy.sh; do
  git --git-dir="$repo" show "$main_revision:infra/deploy/$path" >"$tooling/$path"
done
python3 "$tooling/assert-ci.py" "$sha"

# Same host flock and FIFO queue as Epicly Unstable: a host build must not overlap CI.
mkdir -p "$serv_home/.local/state"
exec 8>"$serv_home/.local/state/serv-heavy.lock"
flock -w 3600 8 || { echo 'Timed out waiting for the serv heavy-job slot' >&2; exit 1; }
q_docker() { ci_docker "$@"; }
q_reap_stale() {
  local run job attempt previous project resource
  run=$(q_docker inspect --format '{{index .Config.Labels "epicly.ci.run"}}' epicly-forgejo-ci-lock)
  job=$(q_docker inspect --format '{{index .Config.Labels "epicly.ci.job"}}' epicly-forgejo-ci-lock)
  attempt=$(q_docker inspect --format '{{index .Config.Labels "epicly.ci.attempt"}}' epicly-forgejo-ci-lock)
  [[ "$run" =~ ^[0-9]+$ && "$job" =~ ^[a-zA-Z0-9_-]+$ && "$attempt" =~ ^[0-9]*$ ]] || {
    echo 'Unknown stale lock labels; inspect the CI daemon' >&2; exit 1;
  }
  previous="$run-$job${attempt:+-attempt-$attempt}"
  for prefix in epicly-ci everything-ci everything-client-ci; do
    project="$prefix-$previous"
    if q_docker inspect "$project" >/dev/null 2>&1; then
      q_docker stop --time 5 "$project" >/dev/null 2>&1 || true
      q_docker start "$project" >/dev/null
      q_docker exec "$project" docker compose --project-name "$project" down --volumes --remove-orphans
      q_docker exec "$project" find . -mindepth 1 -maxdepth 1 -exec rm -rf -- {} +
      q_docker rm -f "$project" >/dev/null
    fi
    while IFS= read -r resource; do q_docker rm -f "$resource" >/dev/null; done < <(q_docker ps -aq --filter "label=com.docker.compose.project=$project")
    while IFS= read -r resource; do q_docker volume rm "$resource" >/dev/null; done < <(q_docker volume ls -q --filter "label=com.docker.compose.project=$project")
    while IFS= read -r resource; do q_docker network rm "$resource" >/dev/null; done < <(q_docker network ls -q --filter "label=com.docker.compose.project=$project")
    q_docker image rm "$project-php:latest" "myhealth-ci-prod:$project" >/dev/null 2>&1 || true
  done
  q_docker rm epicly-forgejo-ci-lock >/dev/null
}
# shellcheck source=/dev/null
source "$tooling/queue.sh"
ci_holder="serv-myhealth-job-$$"
ci_docker run --detach --rm --name "$ci_holder" busybox:1.37 sleep 13200 >/dev/null
q_acquire "$ci_holder" 0 serv-host "" 2400 20 || {
  echo 'Timed out waiting in the shared CI queue' >&2; exit 1;
}
# A new CI retry while we were queued supersedes the earlier result.
python3 "$tooling/assert-ci.py" "$sha"
bash "$tooling/serv-deploy.sh" "$sha"
