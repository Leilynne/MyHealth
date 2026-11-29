# Forgejo CI and production deployment

The reference is Epicly Unstable on `serv`. MyHealth uses its own repository-scoped
runners and restricted SSH key while sharing the existing rootless CI Docker daemon.
Production remains in `~/MyHealth`, Compose project `myhealth`;
the Caddy/application networks are preserved. PostgreSQL is pinned by Compose;
major upgrades use the explicit [database maintenance procedure](postgres19.md),
while normal PHP deployments retain the current database container and volume.

## Checks before merge

`MyHealth CI` runs for pull requests. Pushes to `main` do not repeat the checks
after merge; a feature-branch push without a PR does not start a run either.
The CI workflow also has a manual retry button.

The heavy job runs in this order:

1. Deployment admission and FIFO queue tests.
2. Acquire the shared CI queue slot and copy tracked sources into isolated DinD storage.
3. Build and start the disposable PHP/PostgreSQL stack, applying migrations to an empty DB.
4. `composer check`, including Rector, PHP-CS-Fixer, PHP/YAML lint and container validation.
5. Locked dependency audit, migration state and Doctrine schema validation.
6. Healthcheck failure and recovery with the disposable database stopped and restarted,
   then explicit schema initialization (stopping this database clears its tmpfs).
   PHPUnit API tests for registration/login, persistence, validation and worker user isolation.
7. Build the production image from public defaults.
8. Always remove this run's containers, volumes, network, workspace and image tags.

The locked dependency audit makes up to three attempts for transient transport
failures (connection/DNS/timeouts, HTTP 429 and 5xx), waiting 10 then 20 seconds.
Audit findings and other errors fail immediately; exhausting the retries also
fails CI. The required PR check blocks merging when the audit fails.

`CI · Required checks` runs on the separate light `homelab-gate` runner with
`if: always()`. Failure, cancellation or a skipped heavy job fails this final gate.
Protect `main` with the actual observed context
`MyHealth CI / CI · Required checks (pull_request)`; disable direct and force pushes
and require an up-to-date branch. The context must be confirmed from the first PR run.

## Shared queue and cancellation

Heavy CI and host deployment jobs use the same FIFO ticket algorithm and
`epicly-forgejo-ci-lock` as Epicly Unstable and Everything. The oldest live ticket
runs next. Cancelled owners lose their place; stale CI owners are cleaned by their
exact run/job/attempt and Compose labels. Unknown lock metadata blocks execution.
There is no global Docker pruning. The queue algorithm is identical in the CI
adapter and deployment helper, enforced by a test.

Host deployment also takes `~/.local/state/serv-heavy.lock`. That lock coordinates
across repositories, whereas a workflow concurrency group is repository-local.
Only the isolated rootless Docker socket is exposed to PR CI. The deployment
runner has no Docker socket and can only call the forced SSH command.

## One-time configuration on serv

From a reviewed checkout on `serv`, run:

```sh
MYHEALTH_FORGEJO_URL=https://forgejo.example.com bash infra/deploy/install-serv.sh
```

The installer creates three repository-scoped runners under `~/forgejo-runner/myhealth-*`
and `compose.myhealth.yaml`, captures the effective existing application/DB settings
in the private untracked `~/MyHealth/.env.production`, and installs the restricted key.
It does not restart or deploy the application or database. Never commit that dotenv
file or the runner directories. No Forgejo API token is required for deployment.
On an existing installation, the installer can read the instance URL from the
registered CI runner; otherwise set `MYHEALTH_FORGEJO_URL` to the real instance URL.
The deployment runner
reads its SSH username from the private `~/forgejo-runner/myhealth-deploy/ssh_config`.
Run the installer before using the updated deployment workflow. Production also
requires `DEFAULT_URI` in `.env.production`; local development defaults to localhost.

The installed trust anchor is `~/myhealth-deploy/serv-command.sh`. It accepts only
`deploy <full lowercase SHA>`, requires that SHA to belong to Forgejo `main`, and
loads orchestration from the current `main`. Deployment does not query CI statuses;
merge protection is responsible for requiring successful checks before code reaches `main`.

For an existing installation, update the installed command from the reviewed checkout
on `serv` before using this deployment flow:

```sh
install -m 700 infra/deploy/serv-command.sh ~/myhealth-deploy/serv-command.sh
```

This only updates the SSH command; it does not deploy or restart production.
The old `~/myhealth-deploy/read-token` and `forgejo-url` files are no longer used.
The old `myhealth-deploy-read-*` API token can be revoked in Forgejo account settings.

## Deploy button

The first PostgreSQL 19 rollout requires the [PostgreSQL 16 to 19 maintenance
procedure](postgres19.md). The deploy button refuses a database major mismatch;
it does not copy or upgrade a PostgreSQL data directory automatically.

After the workflows reach `main`, open Forgejo **Actions → Deploy to production →
Run workflow**. Leave SHA empty for the selected branch head, or enter a complete
SHA from `main`. Selecting an unmerged branch is refused on the server.

The server builds from a Git archive without server secrets before stopping anything,
creates a mode-0600 PostgreSQL dump under `~/backups/myhealth/predeploy` and preserves
the running image as `myhealth-php:previous`. It then stops PHP, applies transactional
migrations, starts the immutable SHA-tagged production image, and performs read-only
migration/schema/OpenAPI/unauthorized-request checks. The PHPUnit API suite, which creates test data, runs only against the disposable test environment, never against production.

The container healthcheck calls `GET /api/health` through the HTTP application.
The Symfony handler runs read-only `SELECT 1` using the application DB connection;
it returns 200 on success and a generic 503 on failure, without database details.
Responses are not cached. The probe has a four-second HTTP deadline and Docker
marks the container unhealthy after three failures at ten-second intervals,
following a sixty-second startup grace period.

Normal container startup waits for the database but never applies migrations.
Production migrations run only in the explicit deployment step before PHP starts.
For local development, apply them explicitly with
`docker compose exec php php bin/console doctrine:migrations:migrate --no-interaction --all-or-nothing`.
The disposable CI stack retains its own explicit empty-database initialization.

Both application and PostgreSQL containers use `json-file` rotation with `max-size=10m`
and `max-file=3`. These settings apply when containers are recreated. The deployment
script recreates PHP only; applying rotation to an existing PostgreSQL container
requires a separate maintenance restart with container recreation, preserving its
data volume. A plain container restart does not apply new logging options.

Successful releases are recorded in `~/myhealth-deploy/deployed-sha` and `history.log`.
Five predeploy dumps are retained. Build/preparation failures leave the previous
release running. After a schema attempt, the deployment never restores the DB or
old application automatically; retry the same SHA or a forward fix. Successful
deployments also retain their SHA as a schema checkpoint, so an older release is
refused before any Docker command runs. A rollback to
an older schema requires a separately verified manual restore and clearing the
`schema-attempt` marker and updating `deployed-sha` to the restored release.
No rollout is part of installing this configuration.

## Production database access

The existing database was preserved during the November 2026 hardening. The
application now uses `myhealth_app`, which owns database `app` and its public
schema/tables, but has no SUPERUSER, CREATEDB, CREATEROLE, REPLICATION or BYPASSRLS
attributes. Schema ownership is retained for the existing migration workflow;
this is not yet a separation between a DML-only runtime role and a migration role.
The bootstrap role `app` cannot lose SUPERUSER (PostgreSQL requires it for the
bootstrap user); it has NOLOGIN and no password. `myhealth_admin` is reserved for
local maintenance and backups. It is rejected over TCP by `pg_hba.conf`.

On `serv`, `.env.production` selects `MYHEALTH_DB_PORT=32770`. The production
overlay publishes this port only on `127.0.0.1`; database clients connect through
SSH rather than directly over the LAN. Persisted `pg_hba.conf` additionally permits
`myhealth_app` into database `app` only from loopback and the application network
`172.23.0.0/16`, using SCRAM authentication. Docker may present host-local tunnel
connections as the bridge gateway address. Other IPv4 and all IPv6 TCP sources
are rejected. Review
this policy if the application network changes. The initial server rollout used
the private `~/myhealth-deploy/database-network.compose.yaml` overlay; after this
repository change is merged, the same mapping is part of `compose.deploy.yaml`.

No dedicated database firewall service or DOCKER-USER rule is installed.
In PhpStorm or DBeaver, enable the built-in SSH tunnel: SSH server
your `serv` host on port 22, your server account, authentication with your SSH key.
Set the database host (as seen from the SSH server) to `127.0.0.1`, port `32770`,
database `app`, user `myhealth_app`. Retrieve the generated password privately:

```sh
ssh serv 'cat ~/myhealth-deploy/database-credentials.json'
```

Alternatively, open a manual tunnel and point the database client to
`127.0.0.1:15432` on your computer:

```sh
ssh -N -L 127.0.0.1:15432:127.0.0.1:32770 serv
```

The nightly host backup script uses `myhealth_admin` over the Unix socket; its
MyHealth entry must keep this role rather than the disabled bootstrap `app`.
Initial database, globals, HBA and configuration backups are private under
`~/backups/myhealth/hardening-*`. SSH/Docker access on the host is required for
local administrator access.
