# PostgreSQL 16 to 19 maintenance

The reviewed production and test images are literal, digest-pinned PostgreSQL 19 tags.
Dependabot scans both Compose files. PostgreSQL 19 stores its cluster under
`/var/lib/postgresql/19/docker`; the volume must cover `/var/lib/postgresql`.
Production uses the new `myhealth_database_data_pg19` volume. The existing
`myhealth_database_data` PostgreSQL 16 volume is retained for recovery.

Changing the image does not migrate the data. The PHP deploy script refuses a
database major mismatch before building or stopping the application. A normal
deploy continues to recreate PHP only; use this maintenance procedure once first.

## Preparation on serv

Merge the reviewed branch into Forgejo main and use its full commit SHA. Choose
a maintenance window: preparation stops PHP, blocks non-superuser connections to
the source database and terminates its remaining sessions. Keep other host
administrators from changing the database until the maintenance ends.

```sh
sha=FULL_REVIEWED_MAIN_SHA
repo="$HOME/forgejo/data/git/repositories/leilynne/myhealth.git"
git --git-dir="$repo" merge-base --is-ancestor "$sha" refs/heads/main
upgrade=$(mktemp -d "$HOME/myhealth-deploy/postgres19-source.XXXXXX")
git --git-dir="$repo" archive "$sha" | tar -x -C "$upgrade"
backup="$HOME/backups/myhealth/postgres19/$(date -u +%Y%m%dT%H%M%SZ)"
python3 "$upgrade/infra/deploy/prepare-postgres19.py" \
  --application myhealth \
  --env-file "$HOME/MyHealth/.env.production" \
  --backup-dir "$backup"
```

The helper takes the host deployment lock, requires a PostgreSQL 16 source and
previously unused target container/volume, and pulls the reviewed image before
stopping PHP. It saves mode-0600 container configuration, roles (including their
password hashes), HBA/identity/ALTER SYSTEM configuration, production environment
and a custom-format database dump in a mode-0700 directory. Do not commit or share
these files. `prepared.env` preserves credentials and changes `serverVersion` to 19.

It restores the globals and database into an isolated PostgreSQL 19 container,
checks every user table's count and content checksum, sequence values and role
attributes/password hashes, then copies the original authentication configuration
and verifies administration after a restart. Existing role ownership and the
disabled bootstrap role are retained. Unexpected additional databases or custom
configuration file paths require a separate migration plan.

On preparation failure, the helper restores the source connection limit and
restarts PHP if it stopped it. A partial target and all backup files remain for
diagnosis; inspect them before explicitly removing the partial target to retry.
On success, PHP stays stopped and the source remains fenced. The verified target
has `--network none`, so clients cannot write to it before cutover.

## Cutover

Keep the same `upgrade` and `backup` paths from preparation. Check `prepared.json`
and retain the old image before removing either container. These commands remove
containers only, never their named data volumes.

```sh
docker tag "$(docker inspect -f '{{.Image}}' myhealth-database-1)" \
  "myhealth-postgres:pre19-$(date -u +%Y%m%dT%H%M%SZ)"
docker stop myhealth-postgres19-prepared
docker rm myhealth-postgres19-prepared
docker stop myhealth-database-1
docker rm myhealth-database-1
install -m 600 "$backup/prepared.env" "$HOME/MyHealth/.env.production"
MYHEALTH_PHP_IMAGE=myhealth-php:postgres19-preparation docker compose \
  --project-name myhealth --project-directory "$upgrade" \
  --env-file "$HOME/MyHealth/.env.production" \
  -f "$upgrade/compose.yaml" -f "$upgrade/compose.deploy.yaml" \
  up -d --no-deps --wait database
docker exec myhealth-database-1 psql -U myhealth_admin -d app \
  -c 'SELECT version(), current_database();'
```

Verify the new cluster's HBA policy still rejects administrator TCP login and
permits the application role only from the existing application network/SSH
tunnel. The Compose overlay continues to publish port 32770 on loopback only.
Then run the normal Forgejo deployment for the reviewed SHA to apply application
migrations and start the new PHP image. Its predeploy backup now uses the local
`myhealth_admin` role, since the old bootstrap role has NOLOGIN.

Do not remove the old volume, pre-19 image or migration backup after cutover.
Once the new cluster is exposed to clients, never automatically switch back to
the old volume: it no longer contains subsequent writes. A rollback requires a
verified recovery decision. The original image/container configuration, original
environment and logical dump are retained in the private backup directory. If
deliberately returning to the old cluster, restore its original database connection
limit from `prepared.json` before restarting the old application.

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
