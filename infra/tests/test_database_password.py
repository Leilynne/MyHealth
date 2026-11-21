import importlib.util
import json
from pathlib import Path
import subprocess
import tempfile
from types import SimpleNamespace
import unittest
from unittest.mock import patch
from urllib.parse import unquote, urlsplit

spec = importlib.util.spec_from_file_location(
    'rotate_db_password', Path(__file__).resolve().parents[1] / 'deploy/rotate-db-password.py')
rotation = importlib.util.module_from_spec(spec)
spec.loader.exec_module(rotation)


class PasswordRotationTests(unittest.TestCase):
    def exercise(self, fail_rollout):
        with tempfile.TemporaryDirectory() as directory:
            home = Path(directory)
            for path in ['MyHealth', 'myhealth-deploy', '.local/state']:
                (home / path).mkdir(parents=True)
            env_path = home / 'MyHealth/.env.production'
            before = "APP_SECRET='unchanged'\nDATABASE_URL='postgresql://myhealth_app:old-password@database:5432/app'\n"
            env_path.write_text(before)
            password = "new-password-'$\\special-123"
            config = {'services': {'php': {'environment': {
                'DATABASE_URL': 'postgresql://myhealth_app:old-password@database:5432/app'}}}}
            statements = []
            starts = []

            def command(args, **kwargs):
                if args[:2] == ['docker', 'inspect']:
                    return SimpleNamespace(stdout='myhealth-php:fixture\n')
                if args[:2] == ['docker', 'compose'] and 'up' in args:
                    starts.append(1)
                    if fail_rollout and len(starts) == 1:
                        raise subprocess.CalledProcessError(1, args)
                if args[:3] == ['docker', 'exec', '-i']:
                    statements.append(kwargs['input'])
                return SimpleNamespace(stdout='1\n')

            with patch.object(rotation.Path, 'home', return_value=home), \
                    patch.object(rotation.subprocess, 'run', side_effect=command), \
                    patch.object(rotation.subprocess, 'check_output', return_value=json.dumps(config).encode()), \
                    patch.object(rotation.getpass, 'getpass', return_value=password), \
                    patch('sys.argv', ['rotate-db-password.py']):
                if fail_rollout:
                    with self.assertRaisesRegex(SystemExit, 'previous password/configuration restored'):
                        rotation.main()
                    self.assertEqual(before, env_path.read_text())
                    self.assertIn("PASSWORD 'old-password'", statements[-1])
                    self.assertEqual(2, len(starts))
                    self.assertFalse((home / 'myhealth-deploy/database-credentials.json').exists())
                else:
                    rotation.main()
                    line = next(x for x in env_path.read_text().splitlines() if x.startswith('DATABASE_URL='))
                    url = urlsplit(line.split('=', 1)[1].strip("'"))
                    self.assertEqual(password, unquote(url.password))
                    self.assertIn("APP_SECRET='unchanged'", env_path.read_text())
                    self.assertIn("''", statements[0])
                    credentials = home / 'myhealth-deploy/database-credentials.json'
                    self.assertEqual(password, json.loads(credentials.read_text())['password'])
                    self.assertEqual('127.0.0.1', json.loads(credentials.read_text())['host'])
                    self.assertEqual(0o600, credentials.stat().st_mode & 0o777)

    def test_password_with_special_characters_is_encoded_and_saved_privately(self):
        self.exercise(False)

    def test_failed_rollout_restores_password_and_environment(self):
        self.exercise(True)
