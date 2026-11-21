#!/usr/bin/env python3
"""Rotate the existing production application role without rebuilding its database."""
import argparse
import datetime
import fcntl
import getpass
import json
import os
from pathlib import Path
import secrets
import subprocess
from urllib.parse import quote, unquote, urlsplit, urlunsplit


def atomic(path, content):
    temporary = path.with_name(path.name + '.new')
    temporary.write_text(content)
    temporary.chmod(0o600)
    temporary.replace(path)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--generate', action='store_true', help='generate a random password')
    args = parser.parse_args()
    os.umask(0o077)
    home = Path.home()
    with open(home / '.local/state/serv-heavy.lock', 'a') as lock:
        fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
        rotate(args, home)


def rotate(args, home):
    prod = home / 'MyHealth'
    state = home / 'myhealth-deploy'
    password = secrets.token_hex(24) if args.generate else getpass.getpass('New application DB password: ')
    if not args.generate and password != getpass.getpass('Repeat password: '):
        raise SystemExit('Passwords do not match; nothing changed')
    if len(password) < 20 or any(ord(c) < 32 or ord(c) == 127 for c in password):
        raise SystemExit('Use at least 20 characters, without control characters')

    def run(command, data=None):
        return subprocess.run(command, input=data, capture_output=True, text=True, check=True).stdout

    image = run(['docker', 'inspect', 'myhealth', '--format', '{{.Config.Image}}']).strip()
    env = dict(os.environ, MYHEALTH_PHP_IMAGE=image)
    env_path = prod / '.env.production'
    before = env_path.read_text()
    compose = ['docker', 'compose', '--project-name', 'myhealth', '--project-directory', str(prod),
               '--env-file', str(env_path), '-f', str(prod / 'compose.yaml'),
               '-f', str(prod / 'compose.deploy.yaml')]
    config = json.loads(subprocess.check_output(compose + ['config', '--format', 'json'], env=env))
    url = urlsplit(config['services']['php']['environment']['DATABASE_URL'])
    if url.username != 'myhealth_app' or url.hostname != 'database' or url.path != '/app':
        raise SystemExit('Unexpected production database configuration; nothing changed')
    new_url = urlunsplit((url.scheme, 'myhealth_app:' + quote(password, safe='') + '@database:5432',
                         url.path, url.query, url.fragment))
    # URI-encoded credentials contain no dotenv quoting or interpolation characters.
    after = '\n'.join(line for line in before.splitlines() if not line.startswith('DATABASE_URL='))
    after += "\nDATABASE_URL='" + new_url + "'\n"
    stamp = datetime.datetime.now(datetime.timezone.utc).strftime('%Y%m%dT%H%M%S.%fZ')
    recovery = state / ('password-rotation-' + stamp)
    recovery.mkdir(mode=0o700)
    atomic(recovery / 'env.production.before', before)
    atomic(recovery / 'env.production.after', after)
    candidate = compose.copy()
    candidate[candidate.index('--env-file') + 1] = str(recovery / 'env.production.after')
    subprocess.run(candidate + ['config', '--quiet'], env=env, check=True)

    def set_password(value):
        statement = "SET standard_conforming_strings=on; ALTER ROLE myhealth_app PASSWORD '" + value.replace("'", "''") + "';\n"
        run(['docker', 'exec', '-i', 'myhealth-database-1', 'psql', '-U', 'myhealth_admin',
             '-d', 'postgres', '-v', 'ON_ERROR_STOP=1'], statement)

    def up():
        subprocess.run(compose + ['up', '-d', '--no-build', '--no-deps', '--wait',
                                 '--wait-timeout', '180', 'php'], env=env, check=True)

    try:
        subprocess.run(compose + ['stop', 'php'], env=env, check=True)
        set_password(password)
        atomic(env_path, after)
        up()
        run(['docker', 'exec', 'myhealth', 'php', 'bin/console', 'dbal:run-sql', 'SELECT 1'])
    except (Exception, KeyboardInterrupt):
        try:
            set_password(unquote(url.password))
            atomic(env_path, before)
            up()
        except Exception:
            raise SystemExit('Rotation and recovery failed; inspect ' + str(recovery)) from None
        raise SystemExit('Rotation failed; previous password/configuration restored') from None
    credentials = {'host': '192.168.31.100', 'port': 32770, 'database': 'app',
                   'user': 'myhealth_app', 'password': password}
    atomic(state / 'database-credentials.json', json.dumps(credentials, indent=2) + '\n')
    print('Password rotated; credentials: ' + str(state / 'database-credentials.json'))


if __name__ == '__main__':
    main()
