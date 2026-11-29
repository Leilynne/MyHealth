#!/usr/bin/env python3
"""Prepare and verify a PostgreSQL 16 -> 19 copy, without switching production."""

import argparse
import contextlib
import datetime
import fcntl
import hashlib
import json
import os
from pathlib import Path
import re
import secrets
import subprocess
import time


def identifier(value):
    if not re.fullmatch(r"[A-Za-z_][A-Za-z0-9_]*", value):
        raise ValueError("Only simple PostgreSQL identifiers are supported")
    return '"' + value + '"'


def image_from_compose(path):
    matches = re.findall(r"^\s+image: (postgres:19\.\d+-alpine(?:@sha256:[0-9a-f]{64})?)$",
                         path.read_text(), re.MULTILINE)
    if len(matches) != 1:
        raise ValueError("Expected one literal PostgreSQL 19 image in compose.yaml")
    return matches[0]


def pg19_environment(content):
    lines = content.decode().splitlines(keepends=True)
    urls = [i for i, line in enumerate(lines) if line.startswith("DATABASE_URL=")]
    if len(urls) != 1 or not re.search(r"[?&]serverVersion=[^&\s\"']+", lines[urls[0]]):
        raise ValueError("Expected a single DATABASE_URL with an explicit serverVersion")
    lines[urls[0]] = re.sub(r"([?&]serverVersion=)[^&\s\"']+", r"\g<1>19", lines[urls[0]])
    return "".join("POSTGRES_VERSION=19\n" if line.startswith("POSTGRES_VERSION=") else line
                   for line in lines).encode()


@contextlib.contextmanager
def deployment_lock(inherited_fd=None):
    path = Path.home() / ".local/state/serv-heavy.lock"
    path.parent.mkdir(parents=True, exist_ok=True)
    with path.open("a") as expected:
        if inherited_fd is None:
            descriptor = os.dup(expected.fileno())
        else:
            actual, wanted = os.fstat(inherited_fd), os.fstat(expected.fileno())
            if (actual.st_dev, actual.st_ino) != (wanted.st_dev, wanted.st_ino):
                raise ValueError("Inherited descriptor must refer to the deployment lock")
            descriptor = os.dup(inherited_fd)
        with os.fdopen(descriptor, "a") as lock:
            fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
            yield lock


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--lock-fd", type=int, help=argparse.SUPPRESS)
    parser.add_argument("--source", default="myhealth-database-1")
    parser.add_argument("--target", default="myhealth-postgres19-prepared")
    parser.add_argument("--volume", default="myhealth_database_data_pg19")
    parser.add_argument("--admin", default="myhealth_admin")
    parser.add_argument("--bootstrap", default="app")
    parser.add_argument("--database", default="app")
    parser.add_argument("--application")
    parser.add_argument("--env-file", type=Path)
    parser.add_argument("--backup-dir", type=Path, required=True)
    args = parser.parse_args()
    for name in (args.admin, args.bootstrap, args.database):
        identifier(name)
    if args.source == args.target:
        parser.error("Source and target containers must differ")
    if args.source == "myhealth-database-1" and args.application != "myhealth":
        parser.error("Production preparation requires --application myhealth")
    image = image_from_compose(Path(__file__).resolve().parents[2] / "compose.yaml")
    args.backup_dir.mkdir(mode=0o700, parents=True, exist_ok=False)
    os.chmod(args.backup_dir, 0o700)

    def save(name, content):
        path = args.backup_dir / name
        with path.open("xb") as output:
            os.chmod(path, 0o600)
            output.write(content)

    def run(*command, data=None):
        result = subprocess.run(command, input=data, capture_output=True, timeout=3600)
        if result.returncode:
            with (args.backup_dir / "error.log").open("ab") as output:
                os.chmod(output.name, 0o600)
                output.write(result.stderr)
            raise RuntimeError("Command failed; see the private backup directory/error.log")
        return result.stdout

    def sql(container, statement, database="postgres", admin=None):
        return run("docker", "exec", "-i", container, "psql", "-XAt", "-v", "ON_ERROR_STOP=1",
                   "-U", admin or args.admin, "-d", database, data=statement.encode())

    def ready(container):
        for _ in range(90):
            result = subprocess.run(["docker", "exec", container, "pg_isready", "-q"],
                                    capture_output=True, timeout=10)
            if result.returncode == 0:
                return
            time.sleep(1)
        raise RuntimeError("Prepared PostgreSQL container did not become ready")

    def snapshot(container):
        statements = sql(container, "SELECT format('SELECT %L, count(*), "
                         "md5(coalesce(string_agg(md5(row_to_json(t)::text), '''' "
                         "ORDER BY md5(row_to_json(t)::text)), '''')) FROM %I.%I t;', "
                         "schemaname || '.' || tablename, schemaname, tablename) FROM pg_tables "
                         "WHERE schemaname NOT IN ('pg_catalog', 'information_schema') "
                         "ORDER BY schemaname, tablename;", args.database)
        rows = sql(container, statements.decode(), args.database) if statements.strip() else b""
        sequences = sql(container, "SELECT schemaname, sequencename, last_value, start_value, "
                        "increment_by FROM pg_sequences WHERE schemaname NOT LIKE 'pg_%' "
                        "ORDER BY schemaname, sequencename;", args.database)
        roles = sql(container, "SELECT rolname, rolsuper, rolinherit, rolcreaterole, rolcreatedb, "
                    "rolcanlogin, rolreplication, rolbypassrls, rolpassword FROM pg_authid "
                    "WHERE rolname NOT LIKE 'pg_%' ORDER BY rolname;")
        return rows, sequences, roles

    with deployment_lock(args.lock_fd):
        source = json.loads(run("docker", "inspect", args.source))[0]
        save("source-container.json", json.dumps(source).encode())
        if args.env_file:
            original_env = args.env_file.read_bytes()
            save("production.env", original_env)
            save("prepared.env", pg19_environment(original_env))
        if int(sql(args.source, "SHOW server_version_num;")) // 10000 != 16:
            raise RuntimeError("Only PostgreSQL 16 source clusters are supported")
        databases = sql(args.source, "SELECT datname FROM pg_database WHERE NOT datistemplate "
                        "ORDER BY datname;").decode().splitlines()
        if set(databases) != {"postgres", args.database}:
            raise RuntimeError("Unexpected databases: prepare a complete cluster migration manually")
        for kind, name in (("container", args.target), ("volume", args.volume)):
            if subprocess.run(["docker", kind, "inspect", name], capture_output=True).returncode == 0:
                raise RuntimeError("Target container and volume must not already exist")
        run("docker", "pull", image)
        globals_dump = run("docker", "exec", args.source, "pg_dumpall", "-U", args.admin,
                           "--globals-only", "--quote-all-identifiers")
        save("globals.sql", globals_dump)
        configs = {}
        for name, setting in (("pg_hba.conf", "hba_file"), ("pg_ident.conf", "ident_file")):
            path = sql(args.source, "SHOW " + setting + ";").decode().strip()
            configs[name] = run("docker", "exec", args.source, "cat", path)
        configs["postgresql.auto.conf"] = run("docker", "exec", args.source, "sh", "-ec",
                                             'cat "$PGDATA/postgresql.auto.conf"')
        if re.search(rb"^\s*(?:data_directory|hba_file|ident_file|config_file)\s*=",
                     configs["postgresql.auto.conf"], re.MULTILINE):
            raise RuntimeError("Custom PostgreSQL file paths require manual migration")
        for name, content in configs.items():
            save(name, content)
        limit = int(sql(args.source, "SELECT datconnlimit FROM pg_database WHERE datname = '" +
                        args.database + "';"))
        application_running = False
        frozen = False
        succeeded = False
        try:
            if args.application:
                application_running = json.loads(run("docker", "inspect", args.application))[0]["State"]["Running"]
                if application_running:
                    run("docker", "stop", args.application)
            frozen = True
            sql(args.source, "ALTER DATABASE " + identifier(args.database) + " CONNECTION LIMIT 0;")
            sql(args.source, "SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname = '" +
                args.database + "' AND pid <> pg_backend_pid();")
            print("Application writers stopped; taking a consistent database copy", flush=True)
            dump = run("docker", "exec", args.source, "pg_dump", "-U", args.admin,
                       "-d", args.database, "--format=custom", "--create")
            save("database.dump", dump)
            expected = snapshot(args.source)
            for name, content in zip(("tables.snapshot", "sequences.snapshot", "roles.snapshot"), expected):
                save(name, content)
            run("docker", "volume", "create", args.volume)
            env = f"POSTGRES_USER={args.bootstrap}\nPOSTGRES_DB=postgres\nPOSTGRES_PASSWORD={secrets.token_hex(32)}\n"
            save("init.env", env.encode())
            run("docker", "run", "-d", "--name", args.target, "--network", "none",
                "--env-file", str(args.backup_dir / "init.env"),
                "--volume", args.volume + ":/var/lib/postgresql", image)
            ready(args.target)
            # initdb already created the bootstrap role; retain all its ALTER ROLE statements.
            existing = ("CREATE ROLE " + identifier(args.bootstrap) + ";").encode()
            globals_restore = b"\n".join(line for line in globals_dump.splitlines() if line != existing)
            sql(args.target, "ALTER ROLE " + identifier(args.bootstrap) + " PASSWORD NULL;", admin=args.bootstrap)
            sql(args.target, globals_restore.decode(), admin=args.bootstrap)
            run("docker", "exec", "-i", args.target, "pg_restore", "-U", args.admin,
                "--dbname=postgres", "--create", "--exit-on-error", data=dump)
            sql(args.target, "ALTER DATABASE " + identifier(args.database) + " CONNECTION LIMIT " + str(limit) + ";")
            if snapshot(args.target) != expected:
                raise RuntimeError("Restored table checksums, sequences or roles differ from the frozen source")
            for name, content in configs.items():
                run("docker", "exec", "-i", "--user", "postgres", args.target, "sh", "-ec",
                    'cat > "$PGDATA/' + name + '"', data=content)
            run("docker", "restart", args.target)
            ready(args.target)
            sql(args.target, "SELECT 1;", args.database)
            manifest = {"prepared_at": datetime.datetime.now(datetime.timezone.utc).isoformat(),
                        "source": args.source, "target": args.target, "volume": args.volume,
                        "image": image, "database": args.database, "original_connection_limit": limit,
                        "dump_sha256": hashlib.sha256(dump).hexdigest(),
                        "verification_sha256": [hashlib.sha256(part).hexdigest() for part in expected],
                        "table_count": len(expected[0].splitlines()),
                        "sequence_count": len(expected[1].splitlines())}
            save("prepared.json", json.dumps(manifest, indent=2).encode())
            succeeded = True
            print("Verified PostgreSQL 19 copy prepared. Source remains fenced; application remains stopped.")
            print("Target has no network. Follow docs/postgres19.md for cutover and recovery.")
        finally:
            (args.backup_dir / "init.env").unlink(missing_ok=True)
            if not succeeded:
                if frozen:
                    sql(args.source, "ALTER DATABASE " + identifier(args.database) + " CONNECTION LIMIT " + str(limit) + ";")
                if application_running:
                    run("docker", "start", args.application)


if __name__ == "__main__":
    os.umask(0o077)
    main()
