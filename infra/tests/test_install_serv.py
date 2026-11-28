import json
import os
from pathlib import Path
import subprocess
import tempfile
import unittest


ROOT = Path(__file__).resolve().parents[2]


class InstallerTests(unittest.TestCase):
    def run_installer(self, services):
        temporary = tempfile.TemporaryDirectory()
        self.addCleanup(temporary.cleanup)
        home = Path(temporary.name)
        runner = home / "forgejo-runner"
        runner.mkdir()
        (runner / "compose.yaml").write_text("services: {}\n")
        overlay = runner / "compose.myhealth.yaml"
        overlay.write_text("preserved compatibility overlay\n")
        for role in ["ci", "gate", "deploy"]:
            directory = runner / f"myhealth-{role}"
            directory.mkdir()
            (directory / ".runner").write_text("{}")
        (runner / "myhealth-deploy/id_ed25519").touch()
        (home / "MyHealth").mkdir()
        (home / "MyHealth/.env.production").touch()
        (home / ".ssh").mkdir()
        (home / ".ssh/authorized_keys").write_text("fixture myhealth-deploy\n")
        binary = home / "bin"
        binary.mkdir()
        docker = binary / "docker"
        docker.write_text('''#!/usr/bin/env python3
import json, os, sys
args = sys.argv[1:]
with open(os.environ["DOCKER_LOG"], "a") as output:
    output.write(json.dumps(args) + "\\n")
if args[-2:] == ["config", "--services"]:
    print(os.environ["FIXTURE_SERVICES"])
''')
        docker.chmod(0o755)
        awk = binary / "awk"
        awk.write_text("#!/bin/sh\nprintf '172.20.0.1 ssh-ed25519 fixture\\n'\n")
        awk.chmod(0o755)
        log = home / "docker.log"
        env = dict(os.environ, HOME=str(home), PATH=str(binary) + os.pathsep + os.environ["PATH"],
                   MYHEALTH_FORGEJO_URL="https://forgejo.invalid", DOCKER_LOG=str(log),
                   FIXTURE_SERVICES="\n".join(services))
        result = subprocess.run(["bash", str(ROOT / "infra/deploy/install-serv.sh")],
                                env=env, text=True, capture_output=True)
        self.assertEqual(0, result.returncode, result.stderr)
        commands = [json.loads(line) for line in log.read_text().splitlines()]
        self.assertTrue(any("up" in args for args in commands))
        return overlay, commands

    def test_shared_stack_preserves_overlay_and_uses_base_services(self):
        overlay, commands = self.run_installer(["docker-daemon", "myhealth-ci", "myhealth-gate", "myhealth-deploy"])
        self.assertEqual("preserved compatibility overlay\n", overlay.read_text())
        self.assertFalse(any("compose.myhealth.yaml" in args for args in commands))

    def test_legacy_stack_installs_and_uses_myhealth_overlay(self):
        overlay, commands = self.run_installer(["docker-daemon", "epicly-ci"])
        self.assertEqual((ROOT / "infra/deploy/runners.compose.yaml").read_text(), overlay.read_text())
        changes = [args for args in commands if "up" in args or "run" in args or "restart" in args]
        self.assertTrue(all("compose.myhealth.yaml" in args for args in changes))
