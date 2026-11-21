import os
from pathlib import Path
import subprocess
import tempfile
import unittest


ROOT = Path(__file__).resolve().parents[2]


class AuditRetryTests(unittest.TestCase):
    def run_audit(self, responses):
        with tempfile.TemporaryDirectory() as directory:
            work = Path(directory)
            for index, (status, output) in enumerate(responses, 1):
                (work / f"status-{index}").write_text(str(status))
                (work / f"output-{index}").write_text(output + "\n")
            (work / "composer").write_text("""#!/bin/sh
test "$*" = 'audit --locked --no-interaction --no-ansi' || exit 99
count=$(cat "$AUDIT_TEST_DIR/count" 2>/dev/null || echo 0)
count=$((count + 1))
echo "$count" >"$AUDIT_TEST_DIR/count"
cat "$AUDIT_TEST_DIR/output-$count"
exit "$(cat "$AUDIT_TEST_DIR/status-$count")"
""")
            (work / "sleep").write_text('#!/bin/sh\necho "$1" >>"$AUDIT_TEST_DIR/sleeps"\n')
            for command in ["composer", "sleep"]:
                (work / command).chmod(0o755)
            env = dict(os.environ, PATH=directory + os.pathsep + os.environ["PATH"],
                       AUDIT_TEST_DIR=directory)
            result = subprocess.run(["sh", str(ROOT / ".forgejo/ci/audit.sh")],
                                    env=env, text=True, capture_output=True, timeout=5)
            count = int((work / "count").read_text())
            sleeps = (work / "sleeps").read_text().splitlines() if (work / "sleeps").exists() else []
            return result, count, sleeps

    def test_success_needs_no_retry(self):
        result, count, sleeps = self.run_audit([(0, "No security vulnerability advisories found.")])
        self.assertEqual((0, 1, []), (result.returncode, count, sleeps))

    def test_timeout_then_success(self):
        result, count, sleeps = self.run_audit([
            (100, "curl error 28 while downloading https://packagist.org/api/security-advisories/: Connection timed out after 10005 milliseconds"),
            (0, "No security vulnerability advisories found."),
        ])
        self.assertEqual((0, 2, ["10"]), (result.returncode, count, sleeps))
        self.assertIn("curl error 28", result.stdout)

    def test_exhausted_retries_remain_failure(self):
        result, count, sleeps = self.run_audit([(100, "HTTP/2 503 Service Unavailable")] * 3)
        self.assertEqual((100, 3, ["10", "20"]), (result.returncode, count, sleeps))

    def test_findings_and_permanent_errors_fail_immediately(self):
        for status, output in [
            (1, "Found security advisories; curl error 28 warning"),
            (2, "Found abandoned packages"),
            (3, "Found security advisories and abandoned packages"),
            (1, "Invalid composer.lock"),
            (100, "HTTP/2 403 Forbidden"),
            (100, "curl error 60: SSL certificate problem"),
        ]:
            with self.subTest(status=status, output=output):
                result, count, sleeps = self.run_audit([(status, output)])
                self.assertEqual((status, 1, []), (result.returncode, count, sleeps))

    def test_dns_proxy_and_rate_limit_errors_are_retried(self):
        for output in ["curl error 6: Could not resolve host", "curl error 56: CONNECT tunnel failed, response 500", "HTTP/1.1 429 Too Many Requests"]:
            with self.subTest(output=output):
                result, count, sleeps = self.run_audit([(100, output), (0, "Audit passed")])
                self.assertEqual((0, 2, ["10"]), (result.returncode, count, sleeps))
