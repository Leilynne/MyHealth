import importlib.util
import io
import json
import os
from pathlib import Path
import subprocess
import tempfile
import unittest
from unittest.mock import patch

ROOT = Path(__file__).resolve().parents[2]
spec = importlib.util.spec_from_file_location("assert_ci", ROOT / "infra/deploy/assert-ci.py")
ci = importlib.util.module_from_spec(spec)
spec.loader.exec_module(ci)
SHA = "a" * 40


class CommitGateTests(unittest.TestCase):
    def statuses(self, values):
        return io.BytesIO(json.dumps(values).encode())

    def call(self, responses):
        with tempfile.TemporaryDirectory() as directory:
            Path(directory, "read-token").write_text("test-only-token")
            Path(directory, "forgejo-url").write_text("https://forgejo.example.com")
            with patch.dict(os.environ, MYHEALTH_DEPLOY_DIR=directory):
                with patch.object(ci, "urlopen", side_effect=responses) as request:
                    ci.require_ci(SHA)
                    return request

    def test_success_for_exact_context(self):
        request = self.call([self.statuses([{"context": ci.CONTEXT, "status": "success"}])])
        self.assertIn("/commits/" + SHA + "/statuses?", request.call_args.args[0].full_url)
        self.assertTrue(request.call_args.args[0].full_url.startswith("https://forgejo.example.com/"))

    def test_pending_retry_supersedes_old_success(self):
        for state in ["pending", "failure", "error"]:
            with self.subTest(state=state), self.assertRaisesRegex(RuntimeError, "deployment refused"):
                self.call([self.statuses([
                    {"context": ci.CONTEXT, "status": state},
                    {"context": ci.CONTEXT, "status": "success"},
                ])])

    def test_other_workflow_success_is_insufficient(self):
        with self.assertRaisesRegex(RuntimeError, "no successful main-push CI"):
            self.call([self.statuses([{"context": "Unrelated / Tests", "status": "success"}])])

    def test_status_pagination(self):
        unrelated = [{"context": "Other / Tests", "status": "success"}] * 50
        request = self.call([
            self.statuses(unrelated),
            self.statuses([{"context": ci.CONTEXT, "status": "success"}]),
        ])
        self.assertEqual(2, request.call_count)
        self.assertIn("page=2", request.call_args.args[0].full_url)

    def test_invalid_sha_never_reaches_network(self):
        with patch.object(ci, "urlopen") as request:
            for sha in ["main", SHA + "; reboot", "A" * 40, SHA[:-1]]:
                with self.assertRaises(ValueError):
                    ci.require_ci(sha)
            request.assert_not_called()


class RestrictedCommandTests(unittest.TestCase):
    def run_command(self, command, home):
        env = dict(os.environ, MYHEALTH_SERV_HOME=home, SSH_ORIGINAL_COMMAND=command)
        return subprocess.run(["bash", str(ROOT / "infra/deploy/serv-command.sh")],
                              env=env, text=True, capture_output=True)

    def test_key_rejects_shell_and_command_injection(self):
        with tempfile.TemporaryDirectory() as home:
            for command in ["bash", "deploy main", "deploy " + SHA + "; reboot", "", "applications " + SHA]:
                with self.subTest(command=command):
                    result = self.run_command(command, home)
                    self.assertEqual(2, result.returncode, result.stderr)

    def test_commit_outside_main_is_rejected_before_any_build(self):
        with tempfile.TemporaryDirectory() as directory:
            work = Path(directory, "work")
            work.mkdir()
            def git(*args):
                return subprocess.check_output(["git", "-C", str(work), *args], text=True).strip()
            git("init", "-q", "-b", "main")
            git("config", "user.name", "Deployment test")
            git("config", "user.email", "deployment@example.com")
            (work / "version").write_text("main")
            git("add", ".")
            git("commit", "-qm", "main")
            git("checkout", "-qb", "unmerged")
            (work / "version").write_text("unmerged")
            git("commit", "-qam", "unmerged")
            sha = git("rev-parse", "HEAD")
            bare = Path(directory, "forgejo/data/git/repositories/leilynne/myhealth.git")
            bare.parent.mkdir(parents=True)
            subprocess.run(["git", "clone", "-q", "--bare", str(work), str(bare)], check=True)
            result = self.run_command("deploy " + sha, directory)
            self.assertNotEqual(0, result.returncode)
            self.assertIn("must belong to Forgejo main", result.stderr)
            self.assertFalse(Path(directory, "myhealth-deploy").exists())


class QueueTests(unittest.TestCase):
    def test_ci_and_host_share_identical_fifo_algorithm(self):
        def queue(path):
            source = path.read_text()
            return source.split("# --- Fair queue", 1)[1].split("# --- end of the fair queue", 1)[0]
        self.assertEqual(queue(ROOT / ".forgejo/ci/run.sh"), queue(ROOT / "infra/deploy/queue.sh"))

    def test_oldest_live_ticket_wins_and_dead_owner_is_removed(self):
        script = r'''
set -euo pipefail
exec 3>&2
source "$QUEUE"
q_docker() {
  case "$1" in
    ps) printf '20 newer live-new\n10 older live-old\n1 cancelled dead\n' ;;
    inspect)
      if [ "${@: -1}" = dead ]; then echo false; else echo true; fi ;;
    rm) echo "removed ${@: -1}" >&3 ;;
    *) return 1 ;;
  esac
}
q_head
'''
        result = subprocess.run(["bash", "-c", script], text=True, capture_output=True,
                                env=dict(os.environ, QUEUE=str(ROOT / "infra/deploy/queue.sh")))
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertEqual("older", result.stdout.strip())
        self.assertIn("removed cancelled", result.stderr)


class EntrypointTests(unittest.TestCase):
    def test_normal_start_checks_database_without_running_migrations(self):
        with tempfile.TemporaryDirectory() as directory:
            work = Path(directory)
            (work / 'composer.json').write_text('{}')
            (work / 'vendor').mkdir()
            (work / 'vendor/autoload.php').touch()
            # Existing migrations must not make a normal start apply them.
            (work / 'migrations').mkdir()
            (work / 'migrations/VersionTest.php').touch()
            binary = work / 'bin'
            binary.mkdir()
            log = work / 'commands'
            for name in ['php', 'docker-php-entrypoint']:
                executable = binary / name
                executable.write_text('#!/bin/sh\nprintf "%s\\n" "$*" >> "$COMMAND_LOG"\n')
                executable.chmod(0o755)
            result = subprocess.run(['sh', str(ROOT / 'frankenphp/docker-entrypoint.sh'), 'frankenphp'],
                                    cwd=work, text=True, capture_output=True,
                                    env=dict(os.environ, PATH=str(binary) + os.pathsep + os.environ['PATH'],
                                             DATABASE_URL='fixture-only', COMMAND_LOG=str(log)))
            self.assertEqual(0, result.returncode, result.stderr)
            commands = log.read_text()
            self.assertIn('dbal:run-sql -q SELECT 1', commands)
            self.assertNotIn('migrations:', commands)
            self.assertTrue(commands.endswith('frankenphp\n'))


class ReleaseFailureTests(unittest.TestCase):
    def setUp(self):
        temporary = tempfile.TemporaryDirectory()
        self.addCleanup(temporary.cleanup)
        self.home = Path(temporary.name)
        work = self.home / "source"
        work.mkdir()
        def git(*args):
            return subprocess.check_output(["git", "-C", str(work), *args], text=True).strip()
        git("init", "-q", "-b", "main")
        git("config", "user.name", "Deployment test")
        git("config", "user.email", "deployment@example.com")
        (work / "application").write_text("previous")
        git("add", ".")
        git("commit", "-qm", "previous release")
        self.previous = git("rev-parse", "HEAD")
        (work / "application").write_text("target")
        git("commit", "-qam", "target release")
        self.target = git("rev-parse", "HEAD")
        bare = self.home / "forgejo/data/git/repositories/leilynne/myhealth.git"
        bare.parent.mkdir(parents=True)
        subprocess.run(["git", "clone", "-q", "--bare", str(work), str(bare)], check=True)
        self.prod = self.home / "MyHealth"
        subprocess.run(["git", "clone", "-q", str(bare), str(self.prod)], check=True)
        subprocess.run(["git", "-C", str(self.prod), "checkout", "-q", "--detach", self.previous], check=True)
        (self.prod / ".env.production").write_text("APP_SECRET=fixture-only\n")
        self.state = self.home / "myhealth-deploy"
        self.state.mkdir()
        binary = self.home / "bin"
        binary.mkdir()
        fake = binary / "docker"
        fake.write_text(r'''#!/usr/bin/env python3
import json, os, sys
args = sys.argv[1:]
with open(os.environ["DOCKER_LOG"], "a") as output:
    output.write(json.dumps(args) + "\n")
mode = os.environ["FAILURE_MODE"]
if args[0] == "build" and mode == "build":
    sys.exit(1)
if args[:2] == ["exec", "myhealth-database-1"]:
    if mode == "backup":
        sys.exit(1)
    print("fixture database dump")
if args[0] == "inspect":
    print("previous-image")
if args[0] == "compose":
    prod = os.path.join(os.environ["MYHEALTH_SERV_HOME"], "MyHealth")
    expected = [os.path.join(prod, name) for name in ["compose.yaml", "compose.deploy.yaml"]]
    if os.environ.get("COMPOSE_FILE", "").split(os.pathsep) != expected:
        sys.exit("Compose files must resolve from outside the production directory")
if "doctrine:migrations:migrate" in args and mode == "migration":
    sys.exit(1)
''')
        fake.chmod(0o755)
        self.log = self.home / "docker.log"
        self.env = dict(os.environ, MYHEALTH_SERV_HOME=str(self.home),
                        PATH=str(binary) + os.pathsep + os.environ["PATH"], DOCKER_LOG=str(self.log))

    def release(self, mode, sha=None):
        self.env["FAILURE_MODE"] = mode
        return subprocess.run(["bash", str(ROOT / "infra/deploy/serv-deploy.sh"), sha or self.target],
                              cwd=self.home, env=self.env, text=True, capture_output=True)

    def commands(self):
        return [json.loads(line) for line in self.log.read_text().splitlines()]

    def test_build_and_backup_failures_leave_running_app_untouched(self):
        for mode in ["build", "backup"]:
            with self.subTest(mode=mode):
                self.log.unlink(missing_ok=True)
                result = self.release(mode)
                self.assertNotEqual(0, result.returncode)
                commands = self.commands()
                self.assertFalse(any("stop" in args or "up" in args for args in commands))
                self.assertFalse((self.state / "schema-attempt").exists())
                head = subprocess.check_output(["git", "-C", str(self.prod), "rev-parse", "HEAD"], text=True).strip()
                self.assertEqual(self.previous, head)
                self.assertEqual([], list((self.home / "backups/myhealth/predeploy").glob("*.dump*")))

    def test_migration_failure_preserves_forward_recovery_guard(self):
        result = self.release("migration")
        self.assertNotEqual(0, result.returncode)
        self.assertEqual(self.target, (self.state / "schema-attempt").read_text().strip())
        commands = self.commands()
        self.assertTrue(any("stop" in args for args in commands))
        self.assertFalse(any("up" in args or "start" in args or "pg_restore" in args for args in commands))
        self.assertFalse((self.state / "deployed-sha").exists())
        self.assertIn("never restored automatically", result.stderr)
        before = self.log.read_text()
        rollback = self.release("build", self.previous)
        self.assertNotEqual(0, rollback.returncode)
        self.assertIn("forward retry", rollback.stderr)
        self.assertEqual(before, self.log.read_text())

    def test_successful_schema_checkpoint_rejects_older_release_before_docker(self):
        (self.state / "deployed-sha").write_text(self.target + "\n")
        rollback = self.release("build", self.previous)
        self.assertNotEqual(0, rollback.returncode)
        self.assertIn("forward retry", rollback.stderr)
        self.assertFalse(self.log.exists())

        retry = self.release("build", self.target)
        self.assertNotEqual(0, retry.returncode)
        self.assertTrue(any(args[0] == "build" for args in self.commands()))


if __name__ == "__main__":
    unittest.main()
