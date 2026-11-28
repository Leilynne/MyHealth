import json
import os
from pathlib import Path
import subprocess
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[2]
SHA = "a" * 40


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

    def test_main_commit_deploys_without_ci_status_or_credentials(self):
        with tempfile.TemporaryDirectory() as directory:
            home = Path(directory)
            work = home / "work"
            work.mkdir()
            def git(*args):
                return subprocess.check_output(["git", "-C", str(work), *args], text=True).strip()
            git("init", "-q", "-b", "main")
            git("config", "user.name", "Deployment test")
            git("config", "user.email", "deployment@example.com")
            tooling = work / "infra/deploy"
            tooling.mkdir(parents=True)
            (tooling / "queue.sh").write_text('q_acquire() { echo queued; }\n')
            (tooling / "serv-deploy.sh").write_text('printf "deployed %s\\n" "$1"\n')
            git("add", ".")
            git("commit", "-qm", "deployment without CI verifier")
            sha = git("rev-parse", "HEAD")
            bare = home / "forgejo/data/git/repositories/leilynne/myhealth.git"
            bare.parent.mkdir(parents=True)
            subprocess.run(["git", "clone", "-q", "--bare", str(work), str(bare)], check=True)
            (home / "myhealth-deploy").mkdir()
            binary = home / "bin"
            binary.mkdir()
            docker = binary / "docker"
            docker.write_text('#!/bin/sh\nexit 0\n')
            docker.chmod(0o755)
            env = dict(os.environ, MYHEALTH_SERV_HOME=directory,
                       SSH_ORIGINAL_COMMAND="deploy " + sha,
                       PATH=str(binary) + os.pathsep + os.environ["PATH"])
            result = subprocess.run(["bash", str(ROOT / "infra/deploy/serv-command.sh")],
                                    env=env, text=True, capture_output=True)
            self.assertEqual(0, result.returncode, result.stderr)
            self.assertEqual(["queued", "deployed " + sha], result.stdout.splitlines())
            self.assertEqual([], list((home / "myhealth-deploy").iterdir()))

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
        (work / "compose.yaml").write_text("services:\n  database:\n    image: postgres:19.0-alpine\n")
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
    if args[2:] == ["postgres", "--version"]:
        print("postgres (PostgreSQL) " + ("16.11" if mode == "database_major" else "19.0"))
        sys.exit(0)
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
if "curl" in args:
    path = args[-1].split("/api/", 1)[1]
    if mode == "http_transport":
        sys.exit(28)
    code = "200" if path == "health" else "401"
    if mode == "http_server" and path == "health":
        code = "500"
    if mode == "http_public_docs" and path == "docs.jsonopenapi":
        code = "200"
    if "--fail" in args and code == "401":
        sys.exit(22)
    print(code, end="")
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

    def test_database_major_mismatch_refuses_before_build_or_stopping_php(self):
        result = self.release("database_major")
        self.assertNotEqual(0, result.returncode)
        self.assertIn("PostgreSQL major mismatch", result.stderr)
        commands = self.commands()
        self.assertFalse(any("build" in args or "stop" in args or "pg_dump" in args for args in commands))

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

    def test_release_succeeds_with_protected_documentation(self):
        result = self.release("success")
        self.assertEqual(0, result.returncode, result.stderr)
        self.assertEqual(self.target, (self.state / "deployed-sha").read_text().strip())
        self.assertFalse((self.state / "schema-attempt").exists())
        self.assertFalse((self.state / "failed-rollout").exists())
        self.assertIn("Deployed " + self.target, result.stdout)
        checks = [args[-1] for args in self.commands() if "curl" in args]
        self.assertEqual(["http://127.0.0.1/api/health",
                          "http://127.0.0.1/api/docs.jsonopenapi",
                          "http://127.0.0.1/api/user/current"], checks)

    def test_http_failures_report_cause_and_preserve_recovery_state(self):
        for mode, message in [
            ("http_server", "GET /api/health, expected 200, got 500"),
            ("http_public_docs", "GET /api/docs.jsonopenapi, expected 401, got 200"),
            ("http_transport", "GET /api/health, curl exit 28"),
        ]:
            with self.subTest(mode=mode):
                result = self.release(mode)
                self.assertNotEqual(0, result.returncode)
                self.assertIn(message, result.stderr)
                self.assertEqual(self.target, (self.state / "schema-attempt").read_text().strip())
                self.assertEqual(self.target + " checking", (self.state / "failed-rollout").read_text().strip())
                self.assertFalse((self.state / "deployed-sha").exists())
                self.assertFalse(any("pg_restore" in args for args in self.commands()))


if __name__ == "__main__":
    unittest.main()
