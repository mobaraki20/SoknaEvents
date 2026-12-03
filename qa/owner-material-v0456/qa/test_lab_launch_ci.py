"""Readiness checks for the already-provisioned disposable CI database, no business writes."""
import base64
import json
import os
from pathlib import Path
import re
import socket
import subprocess
import sys
import tempfile

ROOT=Path(__file__).resolve().parents[1]
OUT=Path(os.environ['RUNNER_TEMP'])/'owner-material-evidence'/'launch-results.json'
checks=[]
def check(name, passed):
    checks.append({'name':name,'passed':bool(passed)})
    OUT.parent.mkdir(exist_ok=True)
    OUT.write_text(json.dumps({'scope':'real disposable PHP/PostgreSQL launch readiness; no checkout, installation or release',
                               'checks':checks,'all_pass':False},indent=2))
    print(name,bool(passed),flush=True)
    if not passed:raise RuntimeError(name)

dsn=os.environ.get('SOKNA_PDO_DSN','')
if os.environ.get('SOKNA_DISPOSABLE_DB')!='YES' or not re.fullmatch(r'pgsql:host=127\.0\.0\.1;port=[0-9]+;dbname=sokna_events_qa_ci',dsn):
    raise RuntimeError('disposable CI only')
with tempfile.TemporaryDirectory() as td:
    d=Path(td);sessions=d/'sessions';sink=d/'sink';sessions.mkdir(mode=0o700);sink.mkdir(mode=0o700)
    with socket.socket() as s:s.bind(('127.0.0.1',0));port=s.getsockname()[1]
    cfg=d/'config.json';origin=f'http://127.0.0.1:{port}'
    base=dict(mode='disposable-http-pdo',origin=origin,dsn=dsn,db_user='events_runtime',db_password='disposable-runtime-only',
              ticket_key=base64.b64encode(os.urandom(32)).decode(),key_version='launcher-qa',
              dummy_hash=subprocess.check_output(['php','-r','echo password_hash(bin2hex(random_bytes(32)),PASSWORD_ARGON2ID);'],text=True),session_dir=str(sessions))
    full=dict(catalog_db_password='disposable-catalog-only',audience_db_password='disposable-account-only',
              audience_key=base64.b64encode(os.urandom(32)).decode(),audience_sink_dir=str(sink))
    for label,extra,want in [('staff only',{},True),('staff catalog and audience',full,True),('invalid runtime',dict(db_password='invalid-fixture'),False)]:
        cfg.write_text(json.dumps(dict(base,**extra)));cfg.chmod(0o600)
        result=subprocess.run([sys.executable,str(ROOT/'qa/launch_lab.py'),'--config',str(cfg),'--check'],capture_output=True,text=True,timeout=30)
        if want:
            data=json.loads(result.stdout)
            check(label+' ready',result.returncode==0 and data==dict(state='READY_DISPOSABLE_LAB_ONLY',origin=origin,staff=True,catalog=bool(extra),audience=bool(extra),checkout=False,installation=False))
        else:
            check(label+' refused',result.returncode==1 and not result.stdout and 'LAB_NOT_READY' in result.stderr)
        with socket.socket() as s:
            s.settimeout(.5);check(label+' listener stopped',s.connect_ex(('127.0.0.1',port))!=0)
    cfg.write_text(json.dumps(dict(base,**full)));cfg.chmod(0o600)
    p=subprocess.Popen([sys.executable,str(ROOT/'qa/launch_lab.py'),'--config',str(cfg)],stdout=subprocess.PIPE,stderr=subprocess.PIPE,text=True)
    try:
        line=p.stdout.readline();check('serve mode ready',json.loads(line)['state']=='READY_DISPOSABLE_LAB_ONLY' and p.poll() is None)
        with socket.create_connection(('127.0.0.1',port),timeout=3):check('serve mode listener active',True)
    finally:
        if p.poll() is None:p.terminate()
        p.communicate(timeout=10)
    with socket.socket() as s:
        s.settimeout(.5);check('serve mode stops child',p.returncode==0 and s.connect_ex(('127.0.0.1',port))!=0)
OUT.write_text(json.dumps({'scope':'real disposable PHP/PostgreSQL launch readiness; no checkout, installation or release',
                           'checks':checks,'all_pass':len(checks)==9 and all(c['passed'] for c in checks)},indent=2))
