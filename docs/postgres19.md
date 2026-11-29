# PostgreSQL 16 to 19 maintenance

The reviewed production and test images are literal, digest-pinned PostgreSQL 19 tags.
Dependabot scans both Compose files. PostgreSQL 19 stores its cluster under
`/var/lib/postgresql/19/docker`; the volume must cover `/var/lib/postgresql`.
Production uses the new `myhealth_database_data_pg19` volume. The existing
`myhealth_database_data` PostgreSQL 16 volume is retained for recovery.

Changing the image does not migrate the data. The PHP deploy script refuses a
database major mismatch before building or stopping the application. A normal
deploy continues to recreate PHP only; use this maintenance procedure once first.

## One-command maintenance on serv

Use a reviewed checkout based on the current Forgejo main. The target image comes
from its `compose.yaml`; no version is selected by host environment variables.
Keep the production checkout clean and retain the existing `.env.production`.

```sh
sha=FULL_REVIEWED_MAIN_SHA
repo="$HOME/forgejo/data/git/repositories/leilynne/myhealth.git"
git --git-dir="$repo" merge-base --is-ancestor "$sha" refs/heads/main
upgrade=$(mktemp -d "$HOME/myhealth-deploy/postgres19-source.XXXXXX")
git --git-dir="$repo" archive "$sha" | tar -x -C "$upgrade"
backup="$HOME/backups/myhealth/postgres19/$(date -u +%Y%m%dT%H%M%SZ)"
python3 "$upgrade/infra/deploy/upgrade-postgres19.py" --backup-dir "$backup"
```

This is an explicit maintenance operation, including a short application outage.
The wrapper holds the same host deployment lock throughout preparation and
cutover. It passes the inherited lock descriptor to the preparation helper; a
separate deploy cannot enter between backup and switching. Another active host
job causes maintenance to stop before touching the application. Retry once that
job has finished; do not remove another job's lock.

The helper first pulls the pinned image, then stops PHP, fences application DB
connections, terminates remaining sessions and creates a consistent logical copy.
The mode-0700 backup directory contains mode-0600 originals of container settings,
production environment, roles/password hashes, authentication configuration and
ALTER SYSTEM settings, plus the custom-format DB dump. Treat the directory as
sensitive and retain it outside the checkout. `prepared.json` records the dump
SHA-256 and comparison fingerprints; `tables.snapshot`, `sequences.snapshot` and
`roles.snapshot` record the verification evidence privately.

The copy is restored into a fresh named volume and a PostgreSQL 19 container with
no network. Every user table's row count/content checksum, sequence values and
role attributes/password hashes must match before cutover. The original HBA,
identity and ALTER SYSTEM files are installed and local administrator access is
checked after a target restart. Additional databases or custom configuration file
paths cause a refusal and require a separate migration plan.

Cutover retains an offline PostgreSQL 16 recovery container under a timestamped
`myhealth-database-pre19-*` name and tags its image. The recovery container has no Compose service labels,
no network and no restart policy: renaming a Compose-managed container alone
does not preserve it during reconciliation. Its original volume
`myhealth_database_data` is never removed. The verified PostgreSQL 19 volume is
adopted by Compose, using the project's image, network and loopback-only port.
Non-superuser connections to the target stay fenced while its port is exposed,
including clients using an existing SSH tunnel. The fence is lifted only after
the journal records that the new cluster is authoritative. The environment is replaced atomically with the prepared version, preserving
credentials and changing `serverVersion` to 19. The previous PHP image is then
recreated using this environment; its HTTP healthcheck must pass.

`cutover.json` records the phase and retained source container. Failure before PHP
is exposed restores the original container, connection limit and environment and
starts the old PHP container. Once starting PHP has been attempted, the new cluster
is authoritative: there is no automatic rollback to a source that might miss new
writes. Forward recovery is required, using the journal and private error log.
SIGKILL/host failure also requires inspection of this journal before any retry.
Targets/volumes left by a failed preparation are deliberately retained; do not
blindly delete them to retry.

After successful cutover, run the normal Forgejo deployment for the reviewed main
SHA. This applies application migrations and deploys the current PHP release;
maintenance itself does not apply application migrations or change deployment
schema checkpoints. Verify `doctrine:migrations:up-to-date`,
`doctrine:schema:validate`, HTTP health, protected API responses and the configured
PostgreSQL image/version. Check that administrator TCP login is still rejected,
application-role access works and port 32770 is bound only to loopback.

Do not delete the migration backup, old volume or pre-19 image after cutover.
Returning to the old volume after application writes needs a separately verified
recovery decision. For a preparation-only copy or a custom rehearsal, use
`prepare-postgres19.py` directly with `--source`, `--target`, `--volume` and
`--backup-dir`; production preparation additionally requires `--application myhealth`
and `--env-file "$HOME/MyHealth/.env.production"`.

## Local rehearsal

The same helper accepts `--source`, `--target` and `--volume` for disposable
containers. The source must have an `app` database, a local `myhealth_admin`
superuser, and the original bootstrap role `app`. Use different container/volume
names and a fresh private backup directory; never point the rehearsal at
`myhealth-database-1`. A rehearsal source remains fenced on success, just like
production. It can then be discarded along with its explicitly named test volumes.

The November 2026 rehearsal used PostgreSQL 16.11 and 19.0 with a NOLOGIN bootstrap
role, restricted application role, SCRAM HBA policy, UTF-8 text, fractional numeric
values, JSONB and a non-default sequence value. The app's API suite and schema
checks also run against PostgreSQL 19 in `compose.test.yaml`.

References: [PostgreSQL upgrade documentation](https://www.postgresql.org/docs/19/upgrading.html)
and the [official Docker image storage layout](https://hub.docker.com/_/postgres).

## Verified serv cutover — 29 November 2026

The production database was migrated from PostgreSQL 16.11 to the exact image
pinned in `compose.yaml`: PostgreSQL 19.0, digest
`sha256:cac45fb483caee3668946088a1c0532db89d5285c28dbfeac889b4068296e06f`.
The logical backup was restored and 14 tables / 13 sequences compared before
exposing the new cluster. Roles/password hashes and HBA configuration matched;
bootstrap `app` remains NOLOGIN, `myhealth_app` remains non-superuser,
`myhealth_admin` remains rejected over TCP. The DB port remains loopback-only
on `127.0.0.1:32770`; public `/api/health` returned 200 after cutover.

Private backups are on serv under
`~/backups/myhealth/postgres19/20261129T171021Z/`; the old stopped container is
`myhealth-database-pre19-20261129T171021Z`, with its PostgreSQL 16 volume retained.
These UTC identifiers are recovery artifacts, not source files to commit.
The same procedure was first rehearsed with a disposable PostgreSQL 16 cluster
containing fractional numeric/JSONB/UTF-8 data and a non-default sequence value.

The subsequent normal deployment of Forgejo main
`2fa56225a93d9ecc08765a8b5d6a7ce49b5a1bc9` completed successfully, including the
fractional target-weight migration, Doctrine migration/schema checks and HTTP
checks (health 200; protected documentation/current-user endpoints 401 without
authorization). The production checkout is clean; deployment failure/schema-attempt
markers were cleared by the normal deployment script. Infrastructure tests cover
lock sharing, preservation outside Compose, fencing and recovery boundaries.
