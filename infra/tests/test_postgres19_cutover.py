import importlib.util
import json
from pathlib import Path
import subprocess
import tempfile
import unittest
from unittest.mock import patch

ROOT = Path(__file__).resolve().parents[2]
SPEC = importlib.util.spec_from_file_location("cutover", ROOT / "infra/deploy/upgrade-postgres19.py")
CUTOVER = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(CUTOVER)


class CutoverTests(unittest.TestCase):
    def exercise(self, failure=None):
        with tempfile.TemporaryDirectory() as directory:
            home = Path(directory)
            prod = home / "MyHealth"
            prod.mkdir()
            original = b"DATABASE_URL='postgresql://fixture@database/app?serverVersion=16'\n"
            (prod / ".env.production").write_bytes(original)
            backup = home / "backup"
            calls = []
            prepared_image = CUTOVER.PREPARE.image_from_compose(ROOT / "compose.yaml")

            def fake_run(command, **kwargs):
                command = list(command)
                calls.append(command)
                if (kwargs.get("input") or b"").startswith(b"ALTER DATABASE"):
                    calls.append(["SQL", kwargs["input"].decode()])
                text = " ".join(command)
                if command[0].endswith("python3") or command[0].endswith("python"):
                    backup.mkdir()
                    (backup / "source-container.json").write_text(json.dumps({"Image": "sha256:fixture",
                        "Config": {"Env": ["POSTGRES_DB=app"], "Entrypoint": ["docker-entrypoint.sh"], "Cmd": ["postgres"]},
                        "Mounts": [{"Type": "volume", "Name": "source-data", "Destination": "/var/lib/postgresql/data", "RW": True}],
                        "HostConfig": {"PortBindings": {}}, "NetworkSettings": {"Networks": {"fixture-network": {"Aliases": ["database"]}}}}))
                    (backup / "prepared.json").write_text(json.dumps({"image": prepared_image,
                        "volume": "myhealth_database_data_pg19", "original_connection_limit": -1}))
                    (backup / "production.env").write_bytes(original)
                    (backup / "prepared.env").write_bytes(original.replace(b"16", b"19"))
                if failure == "database" and "--wait-timeout 120 database" in text:
                    return subprocess.CompletedProcess(command, 1, b"", b"Database startup failure")
                if failure == "application" and "--wait-timeout 180 php" in text:
                    return subprocess.CompletedProcess(command, 1, b"", b"Application startup failure")
                output = b""
                if command[:2] == ["docker", "inspect"]:
                    output = json.dumps([{"Image": "sha256:fixture", "Id": "sha256:fixture", "State": {"Running": True}}]).encode()
                if (kwargs.get("input") or b"").startswith(b"SHOW server_version_num"):
                    output = b"190000\n"
                return subprocess.CompletedProcess(command, 0, output, b"")

            with patch.object(Path, "home", return_value=home), patch.object(subprocess, "run", side_effect=fake_run), \
                 patch("sys.argv", ["upgrade-postgres19.py", "--backup-dir", str(backup)]), \
                 patch.object(CUTOVER.signal, "signal"), patch.dict(CUTOVER.os.environ):
                if failure:
                    with self.assertRaises(RuntimeError):
                        CUTOVER.main()
                else:
                    CUTOVER.main()
            journal = json.loads((backup / "cutover.json").read_text())
            return journal, calls, (prod / ".env.production").read_bytes()

    def test_success_preserves_source_and_uses_project_image(self):
        journal, calls, environment = self.exercise()
        self.assertEqual("complete", journal["phase"])
        self.assertIn(b"serverVersion=19", environment)
        self.assertTrue(any(c[:2] == ["docker", "create"] and "--restart" in c and "none" in c for c in calls))
        self.assertFalse(any("--label" in c for c in calls if c[:2] == ["docker", "create"]))
        self.assertFalse(any(c[:3] == ["docker", "volume", "rm"] for c in calls))
        self.assertTrue(any("--lock-fd" in c for c in calls))
        fence = calls.index(["SQL", "ALTER DATABASE app CONNECTION LIMIT 0;"])
        database = next(i for i, c in enumerate(calls) if "database" in c and "--wait-timeout" in c)
        unfence = calls.index(["SQL", "ALTER DATABASE app CONNECTION LIMIT -1;"])
        application = next(i for i, c in enumerate(calls) if "php" in c and "--wait-timeout" in c)
        self.assertLess(fence, database)
        self.assertLess(database, unfence)
        self.assertLess(unfence, application)

    def test_failed_database_start_recovers_original_cluster_and_environment(self):
        journal, calls, environment = self.exercise("database")
        self.assertEqual("recovered-source", journal["phase"])
        self.assertIn(b"serverVersion=16", environment)
        self.assertTrue(any(c == ["docker", "start", "myhealth"] for c in calls))
        self.assertFalse(journal["application_exposed"])
        disconnect = calls.index(["docker", "network", "disconnect", "none", "myhealth-database-1"])
        connect = next(i for i, command in enumerate(calls) if command[:3] == ["docker", "network", "connect"])
        self.assertLess(disconnect, connect)

    def test_failed_application_start_does_not_restore_stale_source(self):
        journal, calls, environment = self.exercise("application")
        self.assertEqual("forward-recovery-required", journal["phase"])
        self.assertTrue(journal["application_exposed"])
        self.assertIn(b"serverVersion=19", environment)
        self.assertFalse(any(c == ["docker", "start", "myhealth"] for c in calls))
