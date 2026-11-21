# Forgejo CI and production deployment

The reference is Epicly Unstable on `serv`. MyHealth uses its own repository-scoped
runners and restricted SSH key while sharing the existing rootless CI Docker daemon.
Production remains in `/home/hellsingoff/MyHealth`, Compose project `myhealth`;
the existing PostgreSQL 16 container, data volume and Caddy network are preserved.

## Checks before merge

`MyHealth CI` runs for pull requests and for `main` pushes. A plain feature-branch
push does not start a run. The main-push run validates the exact merge commit that
the deploy button will use. The CI workflow also has a manual retry button.

The heavy job runs in this order:

1. Deployment admission and FIFO queue tests.
2. Acquire the shared CI queue slot and copy tracked sources into isolated DinD storage.
3. Build and start the disposable PHP/PostgreSQL stack, applying migrations to an empty DB.
4. `composer check`, including Rector, PHP-CS-Fixer, PHP/YAML lint and container validation.
5. Locked dependency audit, migration state and Doctrine schema validation.
6. HTTP registration/login, persistence, validation and worker user-isolation smoke checks.
7. Build the production image from public defaults.
8. Always remove this run's containers, volumes, network, workspace and image tags.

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
bash infra/deploy/install-serv.sh
```

The installer creates three repository-scoped runners under `~/forgejo-runner/myhealth-*`
and `compose.myhealth.yaml`, captures the effective existing application/DB settings
in the private untracked `~/MyHealth/.env.production`, and installs the restricted key.
It does not restart or deploy the application or database. Never commit that dotenv
file or the runner directories. The read-only Forgejo token stays in
`~/myhealth-deploy/read-token`, outside all runner mounts.
The installer uses the active `hellsingoff` automation account by default;
`MYHEALTH_FORGEJO_AUTOMATION_USER` selects another account whose API access works.
Its `read:repository` scope covers repositories accessible to that account, while
the installed command and status verifier target only `Leilynne/MyHealth`.
The installer validates API access before retaining or replacing a token.

The installed trust anchor is `~/myhealth-deploy/serv-command.sh`. It accepts only
`deploy <full lowercase SHA>`, requires that SHA to belong to Forgejo `main`, and
loads orchestration from the current `main`. It requires the latest
`MyHealth CI / CI · Required checks (push)` status for that exact SHA to be successful,
then checks it again after waiting in the queue. Missing, pending and failed results
all refuse deployment. A manual CI retry does not replace the main-push status.

## Deploy button

After the workflows reach `main`, open Forgejo **Actions → Deploy to production →
Run workflow**. Leave SHA empty for the selected branch head, or enter a complete
checked SHA from `main`. Selecting an unmerged branch is refused on the server.

The server builds from a Git archive without server secrets before stopping anything,
creates a mode-0600 PostgreSQL dump under `~/backups/myhealth/predeploy` and preserves
the running image as `myhealth-php:previous`. It then stops PHP, applies transactional
migrations, starts the immutable SHA-tagged production image, and performs read-only
migration/schema/OpenAPI/unauthorized-request checks. The fixture-producing runtime
smoke script is used only in isolated CI, never against production.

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

On `serv`, `.env.production` selects `MYHEALTH_DB_BIND_IP=192.168.31.100` and
`MYHEALTH_DB_PORT=32770`. The production overlay defaults to loopback for other
hosts. Persisted `pg_hba.conf` additionally permits `myhealth_app` into database
`app` only from `192.168.31.0/24` and the application network `172.23.0.0/16`, using
SCRAM authentication. Other IPv4 and all IPv6 TCP sources are rejected. Review
this policy if the application network changes. The initial server rollout used
the private `~/myhealth-deploy/database-network.compose.yaml` overlay; after this
repository change is merged, the same mapping is part of `compose.deploy.yaml`.

The host also has `myhealth-db-firewall.service`: its DOCKER-USER rule drops
connections to the published port from outside `192.168.31.0/24`, before Docker
SNAT can hide their source from PostgreSQL. Direct application-network connections
are unaffected. The service reapplies the rule on boot and Docker service restart.
It is already installed on `serv`; for a new host, install the reviewed files:

```sh
sudo install -m 755 infra/deploy/myhealth-db-firewall.sh /usr/local/sbin/myhealth-db-firewall
sudo install -m 644 infra/deploy/myhealth-db-firewall.service /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable --now myhealth-db-firewall.service
```

Update both the firewall rule and Compose environment when changing the LAN IP
or debug port. Do not remove the source-address firewall restriction while the
debug port is published.

Debug connection: host `192.168.31.100`, port `32770`, database `app`, user
`myhealth_app`. Retrieve the generated password privately:

```sh
ssh serv 'cat ~/myhealth-deploy/database-credentials.json'
```

To rotate the application password without recreating the database, install the
reviewed helper on `serv` (already installed during hardening) and run:

```sh
# Interactive: the password is hidden, repeated, and never passed in arguments.
ssh -t serv 'python3 ~/myhealth-deploy/rotate-db-password.py'
# Or generate a fresh random password and save it in the private credentials file.
ssh serv 'python3 ~/myhealth-deploy/rotate-db-password.py --generate'
```

The helper takes the host deployment lock, saves the old environment privately,
briefly stops PHP, changes the PostgreSQL role password, atomically updates
`DATABASE_URL` in `.env.production`, and recreates only PHP using the same image.
It verifies a database query and attempts to restore the old password/environment
if rollout fails. This causes a short application interruption. It does not
reinitialize the data volume or change the administrator password. Old environment
copies under `~/myhealth-deploy/password-rotation-*` contain secrets; retain only
as long as needed for recovery. Never commit them. Merely changing
`POSTGRES_PASSWORD` in Compose does not change a password in an existing cluster.

The nightly host backup script uses `myhealth_admin` over the Unix socket; its
MyHealth entry must keep this role rather than the disabled bootstrap `app`.
Initial database, globals, HBA and configuration backups are private under
`~/backups/myhealth/hardening-*`. SSH/Docker access on the host is required for
local administrator access.
