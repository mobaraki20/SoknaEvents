"""Start/check the existing disposable loopback lab. Never install or migrate a database."""
import argparse
import http.client
import json
import os
from pathlib import Path
import re
import signal
import socket
import subprocess
import sys
import time

ROOT = Path(__file__).resolve().parents[1]


def checked_config(path):
    # Use the existing authoritative validator; return only non-secret readiness metadata.
    php = r'''require $argv[1].'/src/Bootstrap.php';
try { $c=\SoknaEvents\Bootstrap::config($argv[2],$argv[1].'/public');
 echo json_encode(['origin'=>$c['origin'],'catalog'=>isset($c['catalog_db_password']),'audience'=>isset($c['audience_db_password'])],JSON_THROW_ON_ERROR);
} catch(Throwable $e) { exit(2); }'''
    result = subprocess.run(['php', '-d', 'display_errors=0', '-r', php, str(ROOT), str(path)],
                            capture_output=True, text=True, timeout=10, check=False)
    if result.returncode != 0:
        raise ValueError('invalid or unsafe lab configuration')
    info = json.loads(result.stdout)
    match = re.fullmatch(r'http://127\.0\.0\.1:([1-9][0-9]{0,4})', info['origin'])
    if not match or int(match[1]) > 65535:
        raise ValueError('invalid lab origin')
    return int(match[1]), info


def request(port, path):
    conn = http.client.HTTPConnection('127.0.0.1', port, timeout=3)
    try:
        conn.request('GET', path)
        res = conn.getresponse()
        return res.status, res.read(1024 * 1024 + 1)
    finally:
        conn.close()


def ready(port, info, child):
    deadline = time.monotonic() + 12
    while time.monotonic() < deadline:
        if child.poll() is not None:
            raise RuntimeError('PHP listener stopped before readiness')
        try:
            status, data = request(port, '/api/session')
            break
        except OSError:
            time.sleep(.1)
    else:
        raise RuntimeError('PHP listener unavailable')
    if status != 200 or json.loads(data).get('authenticated') is not False:
        raise RuntimeError('staff database or session preflight failed')
    status, data = request(port, '/api/public/events')
    if status != 200 or not isinstance(json.loads(data).get('events'), list):
        raise RuntimeError('public event list preflight failed')
    if info['catalog']:
        # This deliberately missing slug exercises the configured catalog reader without writes.
        status, data = request(port, '/api/public/catalog/qa-launcher-readiness-probe')
        if status not in (200, 404):
            raise RuntimeError('catalog reader preflight failed')
    status, _ = request(port, '/audience.html')
    if status != (200 if info['audience'] else 404):
        raise RuntimeError('audience page preflight failed')
    status, data = request(port, '/api/account/session')
    if info['audience']:
        if status != 200 or json.loads(data).get('authenticated') is not False:
            raise RuntimeError('audience database or session preflight failed')
    elif status != 503:
        raise RuntimeError('disabled audience unexpectedly available')
    if request(port, '/api/account/checkout')[0] != 404:
        raise RuntimeError('checkout boundary preflight failed')
    if child.poll() is not None:
        raise RuntimeError('PHP listener stopped during readiness')


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--config', required=True, type=Path, help='Existing private disposable lab config')
    parser.add_argument('--check', action='store_true', help='Validate real HTTP readiness then stop')
    args = parser.parse_args()
    child = None
    try:
        if os.getenv('SOKNA_DISPOSABLE_DB') != 'YES':
            raise ValueError('explicit disposable database opt-in required')
        config = args.config.absolute()  # Do not resolve symlinks before Bootstrap checks them.
        port, info = checked_config(config)
        with socket.socket() as sock:
            if os.name == 'posix':
                sock.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEADDR, 1)
            sock.bind(('127.0.0.1', port))
        env = dict(os.environ, SOKNA_HTTP_PDO_QA='YES', SOKNA_HTTP_PDO_CONFIG=str(config))
        # Prevent inherited PHP worker setting from spawning unsupervised children.
        env.pop('PHP_CLI_SERVER_WORKERS', None)
        child = subprocess.Popen(['php', '-S', f'127.0.0.1:{port}', '-t', str(ROOT/'public'),
                                  str(ROOT/'qa/lab_router.php')], cwd=ROOT, env=env,
                                 stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
        def stop(_sig, _frame):
            raise KeyboardInterrupt
        signal.signal(signal.SIGTERM, stop)
        ready(port, info, child)
        print(json.dumps({'state':'READY_DISPOSABLE_LAB_ONLY','origin':info['origin'],
                          'staff':True,'catalog':info['catalog'],'audience':info['audience'],
                          'checkout':False,'installation':False}), flush=True)
        if not args.check:
            print('Staff: '+info['origin']+'/events.html', flush=True)
            print('Catalog: '+info['origin']+'/events-public.html', flush=True)
            if info['audience']:
                print('Audience: '+info['origin']+'/audience.html', flush=True)
            return child.wait()
        return 0
    except KeyboardInterrupt:
        return 0
    except (OSError, ValueError, KeyError, TypeError, RuntimeError, http.client.HTTPException, subprocess.SubprocessError):
        # Do not print exception details, configuration, credentials, URLs from responses, or cookies.
        print('LAB_NOT_READY: configuration, listener or database preflight failed', file=sys.stderr, flush=True)
        return 1
    finally:
        if child is not None and child.poll() is None:
            child.terminate()
            try:
                child.wait(timeout=3)
            except subprocess.TimeoutExpired:
                child.kill()
                child.wait(timeout=3)


if __name__ == '__main__':
    sys.exit(main())
