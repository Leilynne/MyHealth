import importlib.util
from pathlib import Path
import tempfile
import unittest


ROOT = Path(__file__).resolve().parents[2]
SPEC = importlib.util.spec_from_file_location("postgres19", ROOT / "infra/deploy/prepare-postgres19.py")
UPGRADE = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(UPGRADE)


class Postgres19PreparationTests(unittest.TestCase):
    def test_environment_upgrade_preserves_credentials_and_other_values(self):
        original = (b"APP_SECRET='fixture-secret'\n"
                    b"DATABASE_URL='postgresql://myhealth_app:fixture%23%3D@database:5432/app?serverVersion=15&charset=utf8'\n"
                    b"POSTGRES_VERSION=16\nMYHEALTH_DB_PORT=32770\n")
        expected = original.replace(b"serverVersion=15", b"serverVersion=19").replace(
            b"POSTGRES_VERSION=16", b"POSTGRES_VERSION=19")
        self.assertEqual(expected, UPGRADE.pg19_environment(original))

    def test_ambiguous_or_missing_database_version_is_refused(self):
        url = b"DATABASE_URL='postgresql://app:fixture@database/app?serverVersion=16'\n"
        for content in [b"APP_SECRET=fixture\n", url + url,
                        b"DATABASE_URL='postgresql://app:fixture@database/app'\n"]:
            with self.subTest(content=content), self.assertRaises(ValueError):
                UPGRADE.pg19_environment(content)

    def test_image_is_read_from_reviewed_literal_compose_entry(self):
        with tempfile.TemporaryDirectory() as directory:
            path = Path(directory) / "compose.yaml"
            image = "postgres:19.1-alpine@sha256:" + "a" * 64
            path.write_text("services:\n  database:\n    image: " + image + "\n")
            self.assertEqual(image, UPGRADE.image_from_compose(path))
            for image in ["postgres:${POSTGRES_VERSION}-alpine", "postgres:20.0-alpine"]:
                path.write_text("services:\n  database:\n    image: " + image + "\n")
                with self.assertRaises(ValueError):
                    UPGRADE.image_from_compose(path)


class DeploymentLockTests(unittest.TestCase):
    def test_child_can_share_the_same_lock_without_allowing_other_owners(self):
        import os
        import subprocess
        from unittest.mock import patch
        with tempfile.TemporaryDirectory() as directory, patch.object(Path, "home", return_value=Path(directory)):
            with UPGRADE.deployment_lock() as lock:
                with UPGRADE.deployment_lock(lock.fileno()):
                    pass
                contender = subprocess.run(["python3", "-c",
                    "import fcntl,sys; f=open(sys.argv[1],'a'); fcntl.flock(f,fcntl.LOCK_EX|fcntl.LOCK_NB)",
                    str(Path(directory) / ".local/state/serv-heavy.lock")], capture_output=True)
                self.assertNotEqual(0, contender.returncode)
            with UPGRADE.deployment_lock():
                pass

    def test_unrelated_inherited_descriptor_is_rejected(self):
        from unittest.mock import patch
        with tempfile.TemporaryDirectory() as directory, patch.object(Path, "home", return_value=Path(directory)):
            with tempfile.TemporaryFile() as unrelated:
                with self.assertRaises(ValueError):
                    with UPGRADE.deployment_lock(unrelated.fileno()):
                        self.fail("Unrelated file must not bypass deployment admission")
