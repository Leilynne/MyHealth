#!/usr/bin/env python3
"""Prepare, verify and switch serv to the PostgreSQL image pinned in this checkout."""
import argparse
import datetime
import importlib.util
import json
import os
from pathlib import Path
import signal
import subprocess
import sys

SPEC = importlib.util.spec_from_file_location("prepare", Path(__file__).with_name("prepare-postgres19.py"))
PREPARE = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(PREPARE)


def preserve_source(run, source, name, backup):
    """Compose discovers renamed containers by service labels; preserve an unlabelled clone."""
    environment = source["Config"]["Env"]
    if any("\n" in value or "\r" in value for value in environment):
        raise ValueError("Multiline container environment requires manual recovery preparation")
    env_file = backup / "source-container.env"
    env_file.write_text("\n".join(environment) + "\n")
    os.chmod(env_file, 0o600)
    command = ["docker", "create", "--name", name, "--restart", "no", "--network", "none",
               "--env-file", str(env_file)]
    for mount in source["Mounts"]:
        if mount["Type"] != "volume":
            raise ValueError("Source bind mounts require a separate recovery plan")
        option = "type=volume,src=" + mount["Name"] + ",dst=" + mount["Destination"]
        if not mount["RW"]:
            option += ",readonly"
        command += ["--mount", option]
    for port, bindings in (source["HostConfig"].get("PortBindings") or {}).items():
        for binding in bindings or []:
            command += ["--publish", binding["HostIp"] + ":" + binding["HostPort"] + ":" + port]
    entrypoint = source["Config"].get("Entrypoint") or []
    if entrypoint:
        command += ["--entrypoint", entrypoint[0]]
    command += [source["Image"], *entrypoint[1:], *(source["Config"].get("Cmd") or [])]
    run(*command)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--backup-dir", type=Path, required=True)
    args = parser.parse_args()
    root = Path(__file__).resolve().parents[2]
    prod = Path.home() / "MyHealth"
    env = prod / ".env.production"
    backup = args.backup_dir.resolve()
    source = "myhealth-database-1"
    target = "myhealth-postgres19-prepared"
    stamp = datetime.datetime.now(datetime.timezone.utc).strftime("%Y%m%dT%H%M%SZ")
    old = "myhealth-database-pre19-" + stamp
    image = PREPARE.image_from_compose(root / "compose.yaml")
    prepared = False
    exposed = False
    removed = False
    phase = "preflight"

    def run(*command, data=None):
        result = subprocess.run(command, input=data, capture_output=True, timeout=3600)
        if result.returncode:
            if backup.is_dir():
                error = backup / "cutover-error.log"
                with error.open("ab") as out:
                    os.chmod(error, 0o600)
                    out.write(result.stderr)
            raise RuntimeError("Maintenance command failed; inspect the private backup directory")
        return result.stdout

    def inspect(name):
        return json.loads(run("docker", "inspect", name))[0]

    def record():
        path = backup / "cutover.json"
        content = {"phase": phase, "old_container": old, "source": source,
                   "image": image, "application_exposed": exposed}
        path.write_text(json.dumps(content, indent=2))
        os.chmod(path, 0o600)

    def sql(container, statement):
        return run("docker", "exec", "-i", container, "psql", "-XAt", "-U", "myhealth_admin",
                   "-d", "app", "-v", "ON_ERROR_STOP=1", data=statement.encode())

    def install_env(content):
        temporary = env.with_name(".env.production.maintenance")
        with temporary.open("wb") as output:
            os.chmod(temporary, 0o600)
            output.write(content)
        os.replace(temporary, env)

    def compose(*command):
        return run("docker", "compose", "--project-name", "myhealth", "--project-directory", str(root),
                   "--env-file", str(env), "-f", str(root / "compose.yaml"),
                   "-f", str(root / "compose.deploy.yaml"), *command)

    def interrupt(signum, frame):
        raise InterruptedError("Maintenance interrupted")

    signal.signal(signal.SIGTERM, interrupt)
    with PREPARE.deployment_lock() as lock:
        if run("git", "-C", str(prod), "status", "--porcelain", "--untracked-files=no").strip():
            raise RuntimeError("Production checkout has tracked changes")
        application = inspect("myhealth")
        # Keep the original PHP container/image until the verified DB is ready.
        os.environ["MYHEALTH_PHP_IMAGE"] = application["Image"]
        if not application["State"]["Running"]:
            raise RuntimeError("Expected a running source application")
        try:
            phase = "preparing"
            subprocess.run([sys.executable, str(Path(__file__).with_name("prepare-postgres19.py")),
                            "--application", "myhealth", "--env-file", str(env),
                            "--backup-dir", str(backup), "--lock-fd", str(lock.fileno())],
                           check=True, pass_fds=(lock.fileno(),))
            prepared = True
            metadata = json.loads((backup / "prepared.json").read_text())
            if metadata["image"] != image or metadata["volume"] != "myhealth_database_data_pg19":
                raise RuntimeError("Prepared copy does not match the pinned project configuration")
            app_config = backup / "application-container.json"
            app_config.write_text(json.dumps(application))
            os.chmod(app_config, 0o600)
            phase = "switching"
            record()
            source_config = json.loads((backup / "source-container.json").read_text())
            run("docker", "tag", source_config["Image"], "myhealth-postgres:pre19-" + stamp)
            preserve_source(run, source_config, old, backup)
            # Keep SSH-tunnel/application clients fenced while Compose exposes the DB port.
            sql(target, "ALTER DATABASE app CONNECTION LIMIT 0;")
            run("docker", "stop", target)
            run("docker", "rm", target)  # Retains the verified named PG19 volume.
            run("docker", "stop", source)
            run("docker", "rm", source)  # The unlabelled recovery container retains the PG16 volume.
            removed = True
            install_env((backup / "prepared.env").read_bytes())
            compose("up", "-d", "--no-deps", "--wait", "--wait-timeout", "120", "database")
            if inspect(source)["Image"] != inspect(image)["Id"]:
                raise RuntimeError("Running database image differs from the pinned image")
            if int(sql(source, "SHOW server_version_num;")) // 10000 != 19:
                raise RuntimeError("Running database major version is not 19")
            sql(source, "SELECT 1;")
            # First possible application write is the rollback boundary.
            phase = "starting-application"
            exposed = True
            record()
            sql(source, "ALTER DATABASE app CONNECTION LIMIT " + str(metadata["original_connection_limit"]) + ";")
            compose("up", "-d", "--no-deps", "--no-build", "--renew-anon-volumes",
                    "--wait", "--wait-timeout", "180", "php")
            run("docker", "exec", "myhealth", "curl", "--fail", "--silent", "--show-error",
                "--max-time", "15", "http://127.0.0.1/api/health")
            phase = "complete"
            record()
            print("PostgreSQL 19 cutover complete; previous PHP image is healthy on the new database.")
            print("Old container retained:", old)
            print("Private backup:", backup)
            print("Run the normal deployment for the reviewed main SHA to apply app migrations.")
        except BaseException:
            if prepared and not exposed:
                # No new application writes could occur: the original cluster is still authoritative.
                try:
                    if removed:
                        result = subprocess.run(["docker", "inspect", source], capture_output=True)
                        if result.returncode == 0:
                            run("docker", "rm", "-f", source)  # Preserve target volume for diagnosis.
                        run("docker", "rename", old, source)
                        run("docker", "network", "disconnect", "none", source)
                        source_config = json.loads((backup / "source-container.json").read_text())
                        for network, settings in source_config["NetworkSettings"]["Networks"].items():
                            command = ["docker", "network", "connect"]
                            for alias in settings.get("Aliases") or []:
                                command += ["--alias", alias]
                            run(*command, network, source)
                    run("docker", "start", source)
                    for _ in range(60):
                        result = subprocess.run(["docker", "exec", source, "pg_isready", "-q"], capture_output=True)
                        if result.returncode == 0:
                            break
                        import time
                        time.sleep(1)
                    metadata = json.loads((backup / "prepared.json").read_text())
                    sql(source, "ALTER DATABASE app CONNECTION LIMIT " + str(metadata["original_connection_limit"]) + ";")
                    install_env((backup / "production.env").read_bytes())
                    run("docker", "start", "myhealth")
                    phase = "recovered-source"
                    record()
                except BaseException as recovery_error:
                    raise RuntimeError("Source recovery failed; inspect the retained containers and private backup") from recovery_error
            elif exposed:
                phase = "forward-recovery-required"
                record()
            raise


if __name__ == "__main__":
    os.umask(0o077)
    main()
