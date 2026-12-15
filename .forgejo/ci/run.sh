#!/usr/bin/env bash
# Forgejo CI on serv. Jobs run in the rootless Docker daemon shared with epicly, so they
# take the same epicly-forgejo-ci-lock with the same labels: epicly CI, its host builds
# and maintenance then recognise the owner. Waiters queue fairly (oldest first); the lock
# of a cancelled run (stopped orchestrator) is stale and reaped together with its leftovers.
#
#   run.sh prepare          take the lock, start the tools container, copy sources
#   run.sh exec '<script>'  run a shell script in the copied workspace
#   run.sh cleanup          tear down this job and release the lock it owns
set -euo pipefail

# Shared protocol names stay compatible with installed runners and host tooling.
LOCK=epicly-forgejo-ci-lock
PREFIX=myhealth-ci
TOOLS_IMAGE=docker:29.9.3-cli@sha256:2357639ad1ea7d0194134bf3292622fd4e562483966ed674e5d7c945b5f3b28d
LOCK_WAIT_SECONDS=${CI_LOCK_WAIT_SECONDS:-28800}
LOCK_POLL_SECONDS=${CI_LOCK_POLL_SECONDS:-15}
DIND_ROOT=/home/rootless/.local/share/docker

: "${GITHUB_RUN_ID:?}" "${GITHUB_JOB:?}" "${GITHUB_RUN_ATTEMPT:?}"
[[ "$GITHUB_RUN_ATTEMPT" =~ ^[0-9]+$ ]] || { echo 'Invalid CI run attempt' >&2; exit 1; }
key="$GITHUB_RUN_ID-$GITHUB_JOB-attempt-$GITHUB_RUN_ATTEMPT"
tools="$PREFIX-$key"
workspace="$DIND_ROOT/ci-workspaces/$PREFIX-$key"

# Empty when the lock is gone: it may be released between two inspections.
label() { docker inspect --format "{{index .Config.Labels \"epicly.ci.$1\"}}" "$LOCK" 2>/dev/null || true; }

# Removes everything a job left behind: its Compose project, tools container, workspace.
teardown() {
  local name=$1 project=$2
  if docker inspect "$name" >/dev/null 2>&1; then
    docker stop --time 5 "$name" >/dev/null 2>&1 || true
    docker start "$name" >/dev/null 2>&1 || true
    docker exec "$name" docker compose --project-name "$project" down --volumes --remove-orphans >/dev/null 2>&1 || true
    docker exec "$name" find . -mindepth 1 -maxdepth 1 -exec rm -rf -- {} + 2>/dev/null || true
    docker rm --force "$name" >/dev/null
  fi
  # Compose resources survive a lost tools container; remove them by project label.
  docker ps -aq --filter "label=com.docker.compose.project=$project" | xargs -r docker rm --force >/dev/null
  docker volume ls -q --filter "label=com.docker.compose.project=$project" | xargs -r docker volume rm >/dev/null
  docker network ls -q --filter "label=com.docker.compose.project=$project" | xargs -r docker network rm >/dev/null
  docker image rm "$project-php:latest" "myhealth-ci-prod:$project" >/dev/null 2>&1 || true
}

reap_stale_lock() {
  local run job attempt previous prefix
  run=$(label run); job=$(label job); attempt=$(label attempt)
  [[ "$run" =~ ^[0-9]+$ && "$job" =~ ^[a-zA-Z0-9_-]+$ && "$attempt" =~ ^[0-9]*$ ]] || {
    echo 'Invalid CI lock labels; inspect the isolated daemon' >&2
    exit 1
  }
  previous="$run-$job${attempt:+-attempt-$attempt}"
  echo "Reaping the stale CI lock of run $run ($job)"
  # Keep epicly-ci for legacy MyHealth runs and the Epicly Unstable project.
  for prefix in epicly-ci myhealth-ci everything-ci everything-client-ci; do
    teardown "$prefix-$previous" "$prefix-$previous"
  done
  docker rm forgejo-ci-lock >/dev/null 2>&1 || true
  docker rm "$LOCK" >/dev/null
}

q_docker() { docker "$@"; }
q_reap_stale() { reap_stale_lock; }
# --- Fair queue for forgejo-ci-lock, shared by all serv projects.
CI_SHARED_LOCK_NAME=forgejo-ci-lock
CI_SHARED_LABEL_PREFIX=forgejo.ci
CI_SHARED_TICKET_PREFIX=forgejo-ci-ticket
# Keep these copies identical. The legacy lock and labels are compatibility guards
# for old commits: never create an independent queue during a rolling migration.
# Every waiter registers a ticket: a self-expiring container labelled with the time it
# started waiting and with its owner. Only the oldest live ticket may take a free lock,
# so whoever waited longest goes next instead of whoever polls at the right moment.
# A ticket is live while its container runs and its owner container runs; anything else
# is dropped. Callers define q_docker (Docker CLI for the CI daemon) and q_reap_stale
# (removes a lock whose owner has stopped, with that owner's leftovers).
q_running() { [ "$(q_docker inspect --format '{{.State.Running}}' "$1" 2>/dev/null)" = true ]; }

q_head() {
  local stamp name owner
  while read -r stamp name owner; do
    [ -n "$name" ] || continue
    if [ -n "$owner" ] && q_running "$owner"; then
      echo "$name"
      return
    fi
    q_docker rm -f "$name" >/dev/null 2>&1 || true
  done < <(q_docker ps --filter label=epicly.ci.ticket \
    --format '{{.Label "epicly.ci.ticket"}} {{.Names}} {{.Label "epicly.ci.orchestrator"}}' | sort -n -k1,1 -k2,2)
}

# q_acquire OWNER RUN JOB ATTEMPT WAIT_SECONDS POLL_SECONDS: 0 = lock taken, 1 = gave up.
q_acquire() {
  local owner=$1 run=$2 job=$3 attempt=$4 wait=$5 poll=$6
  local ticket="forgejo-ci-ticket-$owner" deadline=$((SECONDS + wait)) announced=false holder holder_run busy stamp
  q_docker rm -f "$ticket" >/dev/null 2>&1 || true
  stamp=$(date +%s%N)
  q_docker run --detach --rm --name "$ticket" \
    --label "forgejo.ci.ticket=$stamp" --label "forgejo.ci.orchestrator=$owner" \
    --label "epicly.ci.ticket=$stamp" --label "epicly.ci.orchestrator=$owner" busybox:1.37 sleep "$((wait + 600))" >/dev/null
  while :; do
    busy=false
    if q_docker inspect epicly-forgejo-ci-lock >/dev/null 2>&1; then
      holder=$(q_docker inspect --format '{{index .Config.Labels "epicly.ci.orchestrator"}}' epicly-forgejo-ci-lock 2>/dev/null || true)
      holder_run=$(q_docker inspect --format '{{index .Config.Labels "epicly.ci.run"}}' epicly-forgejo-ci-lock 2>/dev/null || true)
      if [ -n "$holder" ] && q_running "$holder"; then
        busy=true
      elif [ "$(q_head)" = "$ticket" ]; then
        q_reap_stale
      else
        busy=true
      fi
    fi
    if [ "$busy" = false ] && [ "$(q_head)" = "$ticket" ] &&
      q_docker create --name epicly-forgejo-ci-lock \
        --label "forgejo.ci.run=$run" --label "forgejo.ci.job=$job" \
        --label "forgejo.ci.attempt=$attempt" --label "forgejo.ci.orchestrator=$owner" \
        --label "epicly.ci.run=$run" --label "epicly.ci.job=$job" \
        --label "epicly.ci.attempt=$attempt" --label "epicly.ci.orchestrator=$owner" \
        busybox:1.37 true >/dev/null 2>&1; then
      # The legacy guard is acquired atomically first, including against old clients.
      # A leftover neutral alias is safe to replace only while we own that guard.
      q_docker rm forgejo-ci-lock >/dev/null 2>&1 || true
      if ! q_docker create --name forgejo-ci-lock \
        --label "forgejo.ci.run=$run" --label "forgejo.ci.job=$job" \
        --label "forgejo.ci.attempt=$attempt" --label "forgejo.ci.orchestrator=$owner" \
        busybox:1.37 true >/dev/null; then
        q_docker rm epicly-forgejo-ci-lock >/dev/null 2>&1 || true
        q_docker rm -f "$ticket" >/dev/null 2>&1 || true
        return 1
      fi
      q_docker rm -f "$ticket" >/dev/null 2>&1 || true
      return 0
    fi
    if [ "$SECONDS" -ge "$deadline" ]; then
      q_docker rm -f "$ticket" >/dev/null 2>&1 || true
      return 1
    fi
    if [ "$announced" = false ] && [ "$busy" = true ]; then
      echo "CI run ${holder_run:-?} owns the CI daemon; waiting in the queue"
      announced=true
    fi
    sleep "$poll"
  done
}
# --- end of the fair queue

prepare() {
  : "${GITHUB_ENV:?}" "${DOCKER_HOST:?The isolated CI Docker daemon is required}"
  # The daemon's published address drops connections after five silent minutes;
  # this job network's gateway does not.
  local gateway
  gateway=$(python3 -c '
import socket, struct
for line in open("/proc/net/route").read().splitlines()[1:]:
    fields = line.split()
    if fields[1] == "00000000":
        print(socket.inet_ntoa(struct.pack("<L", int(fields[2], 16))))
        break
')
  export DOCKER_HOST="tcp://$gateway:2375"
  echo "DOCKER_HOST=$DOCKER_HOST" >>"$GITHUB_ENV"
  local orchestrator
  orchestrator=$(hostname)
  docker inspect "$orchestrator" >/dev/null
  if ! q_acquire "$orchestrator" "$GITHUB_RUN_ID" "$GITHUB_JOB" "$GITHUB_RUN_ATTEMPT" \
    "$LOCK_WAIT_SECONDS" "$LOCK_POLL_SECONDS"; then
    echo "Another CI job owns the daemon after ${LOCK_WAIT_SECONDS}s" >&2
    exit 1
  fi

  # Leftovers of this attempt (a previous crash) go before a fresh start.
  teardown "$tools" "$tools"
  # Sources live on the daemon's filesystem, so Compose bind mounts work unchanged.
  docker run --detach --name "$tools" --network host \
    --mount type=bind,source=/run/user/1000/docker.sock,target=/var/run/docker.sock \
    --volume "$workspace:$workspace" --workdir "$workspace" \
    --env DOCKER_HOST=unix:///var/run/docker.sock \
    --env "COMPOSE_PROJECT_NAME=$tools" \
    --env GIT_CONFIG_COUNT=1 --env GIT_CONFIG_KEY_0=safe.directory --env GIT_CONFIG_VALUE_0=/app \
    --env "COMPOSE_FILE=compose.test.yaml" \
    --entrypoint sleep "$TOOLS_IMAGE" infinity >/dev/null
  docker exec "$tools" docker info >/dev/null
  tar --exclude=.git --exclude=vendor --exclude=var --exclude=.env --exclude=".env.*" -cf - . | docker exec -i "$tools" tar -xf -
  docker cp .env.dist "$tools:$workspace/.env.dist"
}

run_step() {
  docker exec "$tools" sh -ec "$1"
}

cleanup() {
  docker inspect "$LOCK" >/dev/null 2>&1 || exit 0
  [ "$(label run)/$(label job)/$(label attempt)" = "$GITHUB_RUN_ID/$GITHUB_JOB/$GITHUB_RUN_ATTEMPT" ] || exit 0
  teardown "$tools" "$tools"
  docker rm forgejo-ci-lock >/dev/null 2>&1 || true
  docker rm "$LOCK" >/dev/null
}

case "${1:-}" in
  prepare) prepare ;;
  exec) run_step "${2:?script}" ;;
  cleanup) cleanup ;;
  *) echo 'Usage: run.sh prepare | exec <script> | cleanup' >&2; exit 2 ;;
esac
