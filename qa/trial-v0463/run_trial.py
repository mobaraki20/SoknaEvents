"""Disposable SOKNA EVENTS trial: create only a new local PostgreSQL container."""
import argparse
import base64
import hashlib
import json
import os
from pathlib import Path
import re
import secrets
import signal
import socket
import subprocess
import sys
import tempfile
import time
import uuid

ROOT = Path(__file__).resolve().parent
IMAGE = 'postgres:16@sha256:ce81150802644ddfac1db4da9e63be6f2a3818aa6ee98a7a28838aeea65dc37a'
DOCKER = ['docker', '--context', 'default']


def require(ok, message):
    if not ok:
        raise ValueError(message)


def verify():
    meta = json.loads((ROOT / 'TRIAL-MANIFEST.json').read_text())
    require(meta['status'] == 'DISPOSABLE_TRIAL_ONLY_NOT_RELEASE', 'not a trial package')
    paths = list(ROOT.rglob('*'))
    require(not any(p.is_symlink() for p in paths), 'symlink in package')
    actual = {p.relative_to(ROOT).as_posix() for p in paths if p.is_file()} - {'TRIAL-MANIFEST.json'}
    require(actual == set(meta['files']), 'unexpected or missing package file')
    for name, record in meta['files'].items():
        data = (ROOT / name).read_bytes()
        require(len(data) == record['bytes'] and hashlib.sha256(data).hexdigest() == record['sha256'], 'package integrity failed: ' + name)
    require(not any(name.startswith(('candidate/023_', 'candidate/025_')) for name in actual), 'gated SQL present')
    return len(actual)


def command(args, env=None, data=None, timeout=60):
    r = subprocess.run(args, cwd=ROOT, env=env, input=data, text=True, capture_output=True, timeout=timeout, check=False)
    if r.returncode:
        raise RuntimeError('command failed: ' + args[0])
    return r.stdout.strip()


def preflight():
    require(os.name == 'posix', 'use Linux or WSL2 with POSIX file permissions')
    require(not os.environ.get('DOCKER_HOST') and not os.environ.get('DOCKER_CONTEXT'), 'unset external Docker endpoint overrides')
    endpoint = json.loads(command(DOCKER + ['context', 'inspect', 'default']))[0]['Endpoints']['docker']['Host']
    require(endpoint in ('unix:///var/run/docker.sock', 'unix:///run/docker.sock'), 'local default Docker socket required')
    version = command(DOCKER + ['version', '--format', '{{.Server.Version}}'])
    require(re.match(r'^[0-9]+\.', version) and int(version.split('.')[0]) >= 28, 'Docker Engine 28 or newer required for localhost publishing')
    command(DOCKER + ['image', 'inspect', IMAGE])
    command(['php', '-r', 'exit(extension_loaded("pdo_pgsql") && extension_loaded("gd") && extension_loaded("sodium") && defined("PASSWORD_ARGON2ID") ? 0 : 1);'])


def free_port():
    with socket.socket() as s:
        s.bind(('127.0.0.1', 0))
        return s.getsockname()[1]


def start_container(name):
    return command(DOCKER + ['run', '--detach', '--rm', '--pull=never', '--name', name,
        '--label', 'org.sokna.events.disposable-trial=true', '--publish', '127.0.0.1::5432',
        '--env', 'POSTGRES_USER=qa', '--env', 'POSTGRES_PASSWORD=disposable-test-only',
        '--env', 'POSTGRES_DB=sokna_events_qa_ci', IMAGE], timeout=90)


def provision(cid, port):
    deadline = time.monotonic() + 60
    while True:
        try:
            # TCP, not the temporary Unix-only initialization server.
            command(DOCKER + ['exec', cid, 'pg_isready', '-h', '127.0.0.1', '-U', 'qa', '-d', 'sokna_events_qa_ci'], timeout=5)
            break
        except RuntimeError:
            if time.monotonic() >= deadline:
                raise RuntimeError('new PostgreSQL container did not become ready')
            time.sleep(.5)
    dsn = f'pgsql:host=127.0.0.1;port={port};dbname=sokna_events_qa_ci'
    env = dict(os.environ, SOKNA_DISPOSABLE_DB='YES', SOKNA_PDO_DSN=dsn)
    # The exact existing successful CI seed, with no gated 023/025 SQL.
    for args in (['php', 'seed.php'], ['php', 'qa/catalog_admin.php', 'seed'], ['php', 'qa/audience_admin.php', 'seed']):
        command(args, env=env, timeout=120)
    # Rotate fixture-only database passwords in this newly created container before serving.
    roles = ['qa', 'events_runtime', 'events_catalog_qa', 'events_account_qa', 'events_owner_material_qa']
    pw = {role: secrets.token_hex(32) for role in roles}
    sql = '\n'.join(f"ALTER ROLE {role} PASSWORD '{pw[role]}';" for role in roles)
    command(DOCKER + ['exec', '-i', cid, 'psql', '-X', '-v', 'ON_ERROR_STOP=1', '-U', 'qa', '-d', 'sokna_events_qa_ci'], data=sql)
    return dsn, pw


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    mode = parser.add_mutually_exclusive_group(required=True)
    mode.add_argument('--verify', action='store_true', help='verify bytes only; no Docker or database access')
    mode.add_argument('--check', action='store_true', help='create fresh trial, test readiness and discard it')
    mode.add_argument('--serve', action='store_true', help='serve fresh trial until Ctrl+C, then discard it')
    parser.add_argument('--disposable', action='store_true', help='explicitly accept loss of all synthetic trial data on stop')
    args = parser.parse_args()
    name = 'sokna-events-trial-' + uuid.uuid4().hex
    cid = None
    child = None
    result = 1
    def stop(_sig, _frame):
        raise KeyboardInterrupt
    signal.signal(signal.SIGTERM, stop)
    try:
        count = verify()
        if args.verify:
            print(json.dumps({'state':'TRIAL_PACKAGE_INTEGRITY_OK','files':count,'runtime_qualified':False}))
            return 0
        require(args.disposable, 'explicit --disposable required; this trial discards all synthetic data on stop')
        preflight()
        with tempfile.TemporaryDirectory(prefix='sokna-events-trial-') as td:
            private = Path(td)
            for folder in ('sessions', 'sink', 'media'):
                (private/folder).mkdir(mode=0o700)
            attempted_start = True
            new_id = start_container(name)
            require(re.fullmatch(r'[a-f0-9]{64}', new_id), 'invalid new container ID')
            cid = new_id
            mapping = command(DOCKER + ['port', cid, '5432/tcp'])
            m = re.fullmatch(r'127\.0\.0\.1:([1-9][0-9]{0,4})', mapping)
            require(m and int(m[1]) <= 65535, 'unexpected database port binding')
            dsn, pw = provision(cid, int(m[1]))
            origin = f'http://127.0.0.1:{free_port()}'
            key = lambda: base64.b64encode(secrets.token_bytes(32)).decode()
            config = dict(mode='disposable-http-pdo', origin=origin, dsn=dsn, db_user='events_runtime', db_password=pw['events_runtime'], ticket_key=key(), key_version='trial', dummy_hash=command(['php','-r','echo password_hash(bin2hex(random_bytes(32)),PASSWORD_ARGON2ID);']), session_dir=str(private/'sessions'), media_dir=str(private/'media'), catalog_db_password=pw['events_catalog_qa'], audience_db_password=pw['events_account_qa'], audience_key=key(), audience_sink_dir=str(private/'sink'), audience_material_db_password=pw['events_owner_material_qa'])
            path = private/'config.json'
            fd = os.open(path, os.O_CREAT | os.O_EXCL | os.O_WRONLY, 0o600)
            with os.fdopen(fd, 'w') as f:
                json.dump(config, f)
            env = dict(os.environ, SOKNA_DISPOSABLE_DB='YES')
            # No admin DSN passed to the HTTP server.
            env.pop('SOKNA_PDO_DSN', None)
            launch = [sys.executable, str(ROOT/'qa/launch_lab.py'), '--config', str(path)]
            readiness = json.loads(command(launch+['--check'], env=env, timeout=30))
            require(readiness == dict(state='READY_DISPOSABLE_LAB_ONLY', origin=origin, staff=True, catalog=True, audience=True, checkout=False, installation=False), 'incomplete trial readiness')
            print('DISPOSABLE TRIAL READY — no real payment, SMS or public checkout.', flush=True)
            if args.serve:
                print('Staff login (synthetic only): qa-staff / disposable-staff-only', flush=True)
                child = subprocess.Popen(launch, cwd=ROOT, env=env)
                try:
                    result = child.wait()
                finally:
                    if child.poll() is None:
                        child.terminate()
                        try: child.wait(timeout=8)
                        except subprocess.TimeoutExpired: child.kill(); child.wait()
            else:
                result = 0
    except KeyboardInterrupt:
        result = 130
    except (OSError, ValueError, KeyError, TypeError, RuntimeError, subprocess.SubprocessError) as e:
        # Do not echo configuration or underlying process output.
        print('TRIAL_NOT_READY: ' + (str(e) if isinstance(e, (ValueError, RuntimeError)) else type(e).__name__), file=sys.stderr)
    finally:
        # If interrupted during docker run, recover only our exact randomly named, labelled container.
        if cid is None and not args.verify and args.disposable and 'attempted_start' in locals():
            try:
                matches = command(DOCKER+['ps','-aq','--no-trunc','--filter','name=^/'+name+'$','--filter','label=org.sokna.events.disposable-trial=true'])
                if re.fullmatch(r'[a-f0-9]{64}', matches): cid = matches
            except (OSError, RuntimeError, subprocess.SubprocessError):
                print('TRIAL_CLEANUP_UNCONFIRMED: '+name, file=sys.stderr)
                result = 1
        if cid and re.fullmatch(r'[a-f0-9]{64}', cid):
            try:
                command(DOCKER+['rm','-f','-v',cid], timeout=30)
            except (OSError, RuntimeError, subprocess.SubprocessError):
                # --rm may already have removed it. A remaining container is a cleanup failure.
                try:
                    remaining = command(DOCKER+['ps','-aq','--filter','id='+cid])
                    if remaining: raise RuntimeError('container remains')
                except (OSError, RuntimeError, subprocess.SubprocessError):
                    print('TRIAL_CLEANUP_UNCONFIRMED: '+name, file=sys.stderr)
                    result = 1
    return result


if __name__ == '__main__':
    sys.exit(main())
