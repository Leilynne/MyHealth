"""Exercise CI resource naming and lock ownership without a Docker daemon."""
import json
import os
from pathlib import Path
import socket
import subprocess
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[2]
RUNNER = ROOT / ".forgejo/ci/run.sh"
PREFIX = "myhealth-ci"
FAKE_DOCKER = r'''#!/usr/bin/env python3
import json, os, sys
args = sys.argv[1:]
with open(os.environ['CALLS'], 'a') as output:
    output.write(json.dumps(args) + '\n')
if args[:2] == ['inspect', '--format']:
    field = args[2]
    if '.State.Running' in field:
        print('true')
    elif 'orchestrator' in field:
        print('legacy-owner')
    else:
        for name, value in zip(('run', 'job', 'attempt'), os.environ['OWNER'].split('/')):
            if 'epicly.ci.' + name + '"' in field:
                print(value)
elif args[0] == 'ps' and 'label=epicly.ci.ticket' in args:
    print('1 forgejo-ci-ticket-' + os.environ['HOST'] + ' ' + os.environ['HOST'])
elif args[:2] == ['inspect', 'epicly-forgejo-ci-lock']:
    if os.environ['MODE'] == 'prepare' and not os.environ.get('LIVE_LEGACY'):
        sys.exit(1)
elif args[:3] == ['create', '--name', 'epicly-forgejo-ci-lock'] and os.environ.get('GUARD_RACE'):
    sys.exit(1)
elif args[:3] == ['create', '--name', 'forgejo-ci-lock'] and os.environ.get('ALIAS_FAIL'):
    sys.exit(1)
elif args[:2] == ['exec', '-i']:
    sys.stdin.buffer.read()
'''


class CiNamingTests(unittest.TestCase):
    def invoke(self, mode, attempt="1", owner=None, extra_env=None, expected_status=0):
        with tempfile.TemporaryDirectory() as directory:
            base = Path(directory)
            binary = base / "docker"
            binary.write_text(FAKE_DOCKER)
            binary.chmod(0o755)
            (base / ".env.dist").touch()
            env = dict(os.environ, PATH=str(base) + os.pathsep + os.environ['PATH'],
                       GITHUB_RUN_ID="412", GITHUB_JOB="quality", GITHUB_RUN_ATTEMPT=attempt,
                       GITHUB_ENV=str(base / "env"), DOCKER_HOST="tcp://fixture:2375",
                       HOST=socket.gethostname(), CALLS=str(base / "calls"), MODE=mode,
                       OWNER=owner or "412/quality/" + attempt, **(extra_env or {}))
            if mode == "reap":
                # Load the real functions without the command dispatcher.
                source = RUNNER.read_text().rsplit('\ncase ', 1)[0]
                script = base / "reap.sh"
                script.write_text(source + '\nreap_stale_lock\n')
                command = ["bash", str(script)]
            else:
                command = ["bash", str(RUNNER), mode]
            result = subprocess.run(command, cwd=base, env=env, capture_output=True, text=True)
            self.assertEqual(expected_status, result.returncode, result.stderr)
            calls = [json.loads(line) for line in (base / "calls").read_text().splitlines()]
            return calls

    def test_prepare_uses_project_name_for_container_workspace_and_compose(self):
        for attempt in ("1", "2"):
            with self.subTest(attempt=attempt):
                calls = self.invoke("prepare", attempt)
                project = PREFIX + "-412-quality-attempt-" + attempt
                run = next(call for call in calls if call[0] == "run" and "--network" in call)
                self.assertEqual(project, run[run.index("--name") + 1])
                self.assertIn("COMPOSE_PROJECT_NAME=" + project, run)
                self.assertTrue(run[run.index("--workdir") + 1].endswith('/' + project))
                self.assertIn(["exec", project, "docker", "info"], calls)

    def test_cleanup_only_removes_its_own_attempt(self):
        calls = self.invoke("cleanup")
        project = PREFIX + "-412-quality-attempt-1"
        self.assertIn(["rm", "--force", project], calls)
        self.assertIn(["rm", "epicly-forgejo-ci-lock"], calls)
        other = self.invoke("cleanup", owner="412/quality/2")
        self.assertTrue(all(call[0] == "inspect" for call in other))

    def test_stale_cleanup_understands_new_and_legacy_prefixes(self):
        calls = self.invoke("reap", owner="411/quality/2")
        for prefix in ("epicly-ci", "myhealth-ci", "everything-ci", "everything-client-ci"):
            project = prefix + "-411-quality-attempt-2"
            self.assertIn(["rm", "--force", project], calls)
            self.assertIn(["ps", "-aq", "--filter", "label=com.docker.compose.project=" + project], calls)
        release = calls.index(["rm", "epicly-forgejo-ci-lock"])
        self.assertEqual(len(calls) - 1, release)
        self.assertFalse(any("412-quality" in arg for call in calls for arg in call))

    def test_live_legacy_owner_prevents_neutral_admission(self):
        calls = self.invoke("prepare", extra_env={"LIVE_LEGACY": "1", "CI_LOCK_WAIT_SECONDS": "0"}, expected_status=1)
        self.assertFalse(any(call[0] == "create" for call in calls))
        self.assertFalse(any(call[0] == "run" and "--network" in call for call in calls))
        self.assertNotIn(["rm", "epicly-forgejo-ci-lock"], calls)

    def test_legacy_guard_is_acquired_before_neutral_alias(self):
        calls = self.invoke("prepare")
        creates = [call for call in calls if call[0] == "create"]
        self.assertEqual(["epicly-forgejo-ci-lock", "forgejo-ci-lock"], [call[2] for call in creates])
        self.assertIn("forgejo.ci.run=412", creates[0])
        self.assertIn("epicly.ci.run=412", creates[0])

    def test_lost_guard_race_never_creates_a_parallel_neutral_lock(self):
        calls = self.invoke("prepare", extra_env={"GUARD_RACE": "1", "CI_LOCK_WAIT_SECONDS": "0"}, expected_status=1)
        self.assertFalse(any(call[:3] == ["create", "--name", "forgejo-ci-lock"] for call in calls))
        self.assertNotIn(["rm", "epicly-forgejo-ci-lock"], calls)

    def test_neutral_alias_failure_releases_guard_before_work_starts(self):
        calls = self.invoke("prepare", extra_env={"ALIAS_FAIL": "1"}, expected_status=1)
        self.assertIn(["rm", "epicly-forgejo-ci-lock"], calls)
        self.assertFalse(any(call[0] == "run" and "--network" in call for call in calls))
