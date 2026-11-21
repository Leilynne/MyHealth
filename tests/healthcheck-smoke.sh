#!/usr/bin/env bash
# Run only against the disposable compose.test.yaml stack: stops its database.
set -euo pipefail
if [ "${COMPOSE_FILE:-}" != compose.test.yaml ]; then
  echo 'COMPOSE_FILE=compose.test.yaml is required' >&2
  exit 2
fi

probe() {
  docker compose exec -T php curl --silent --show-error --max-time 5 \
    --write-out '\n%{http_code}' http://127.0.0.1/api/health
}

wait_health() {
  local expected=$1 state
  for ((attempt=0; attempt<45; attempt++)); do
    state=$(docker inspect --format '{{.State.Health.Status}}' "$(docker compose ps -q php)")
    if [ "$state" = "$expected" ]; then return 0; fi
    sleep 2
  done
  echo "Expected Docker health $expected, got $state" >&2
  return 1
}

test "$(probe)" = $'{"status":"ok"}\n200'
wait_health healthy
trap 'docker compose start database >/dev/null' EXIT
docker compose stop database
test "$(probe)" = $'{"status":"unavailable"}\n503'
wait_health unhealthy
docker compose start database
wait_health healthy
test "$(probe)" = $'{"status":"ok"}\n200'
# Stopping the disposable database clears its tmpfs; restore the test schema.
docker compose exec -T php php bin/console doctrine:migrations:migrate --no-interaction --all-or-nothing
trap - EXIT
echo 'Healthcheck failure and recovery checks passed.'
