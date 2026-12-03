"""Exact staff SMS report HTTP/PDO; no external dispatch."""
import base64, concurrent.futures, http.cookiejar, json, os, pathlib, re, signal, socket, subprocess, tempfile, time, urllib.error, urllib.request
R=pathlib.Path(__file__).resolve().parents[1]
checks=[]
def check(name,ok):
    checks.append({'name':name,'passed':bool(ok)})
    print(name,bool(ok),flush=True)
    assert ok,name
dsn=os.environ.get('SOKNA_PDO_DSN','')
assert os.getenv('SOKNA_DISPOSABLE_DB')=='YES' and re.fullmatch(r'pgsql:host=127\.0\.0\.1;port=[0-9]+;dbname=sokna_events_qa_[a-z0-9_]+',dsn)
try:
    assert os.getenv('SOKNA_PRESEEDED')=='YES'
    with tempfile.TemporaryDirectory() as td:
        d=pathlib.Path(td)
        for folder in ('sessions',):(d/folder).mkdir(mode=0o700)
        with socket.socket() as sock:sock.bind(('127.0.0.1',0));port=sock.getsockname()[1]
        origin=f'http://127.0.0.1:{port}';p=d/'config.json'
        p.write_text(json.dumps(dict(mode='disposable-http-pdo',origin=origin,dsn=dsn,db_user='events_runtime',db_password='disposable-runtime-only',ticket_key=base64.b64encode(os.urandom(32)).decode(),key_version='race-v1',dummy_hash=subprocess.check_output(['php','-r','echo password_hash(bin2hex(random_bytes(32)),PASSWORD_ARGON2ID);'],text=True),session_dir=str(d/'sessions'))));p.chmod(0o600)
        env=dict(os.environ,SOKNA_HTTP_PDO_CONFIG=str(p),SOKNA_HTTP_PDO_QA='YES',PHP_CLI_SERVER_WORKERS='4')
        server=subprocess.Popen(['php','-S',f'127.0.0.1:{port}','-t',str(R/'public'),str(R/'public/index.php')],env=env,stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL,start_new_session=True)
        try:
            class Client:
                def __init__(self):
                    self.jar=http.cookiejar.CookieJar();self.op=urllib.request.build_opener(urllib.request.HTTPCookieProcessor(self.jar));self.csrf=''
                def req(self,path,body=None,extra=None):
                    data=None if body is None else json.dumps(body).encode()
                    headers={} if data is None else {'Content-Type':'application/json','Origin':origin,'X-CSRF-Token':self.csrf}
                    headers.update(extra or {})
                    q=urllib.request.Request(origin+path,data=data,headers=headers)
                    try:r=self.op.open(q,timeout=30)
                    except urllib.error.HTTPError as ex:r=ex
                    with r:return r.status,json.loads(r.read()),r.headers
                def login(self,name,pw):
                    c,b,_=self.req('/api/session');assert c==200 and not b['authenticated'];self.csrf=b['csrf']
                    c,b,_=self.req('/api/login',{'username':name,'password':pw});assert c==200 and b['authenticated'];self.csrf=b['csrf']
            anonymous,a,b=Client(),Client(),Client()
            for _ in range(60):
                try:code,s,h=anonymous.req('/api/session');break
                except OSError:time.sleep(.1)
            check('exact 019 bootstrap report-only grants',code==200 and not s['authenticated'])
            anonymous.csrf=s['csrf']
            a.login('qa-staff','disposable-staff-only');b.login('qa-no-sms','disposable-other-only')
            fixture=json.loads((R/'qa/sms-fixture.json').read_text());ev=fixture['event'];res=fixture['reservation'];held=fixture['held'];body=dict(event=ev,reservation=res,before=None,before_id=None,limit=20)
            check('anonymous report denied',anonymous.req('/api/sms/report',body)[0]==401)
            check('wrong CSRF denied',a.req('/api/sms/report',body,{'X-CSRF-Token':'bad'})[0]==403)
            check('wrong origin denied',a.req('/api/sms/report',body,{'Origin':'https://example.invalid'})[0]==403)
            check('staff without SMS permission denied',b.req('/api/sms/report',body)[0]==403)
            c,v,h=a.req('/api/sms/report',body)
            check('exact reservation report and no cache',c==200 and v['event']==ev and v['reservation']==res and 'no-store' in h['Cache-Control'])
            check('ticket issuance independent of delivery',v['ticket_state']=='active' and v['counts']['delivered_tickets']==1 and v['counts']['attempts']==1 and v['rows'][0]['state']=='delivered')
            raw=json.dumps(v);check('privacy projection', '0900*****01' in raw and '09000000001' not in raw and '98765432109876543210' not in raw and 'account_revision' not in raw and 'provider_code' not in raw and 'synthetic-only' not in raw)
            c,v,_=a.req('/api/sms/report',dict(body,reservation=None));check('event scope',c==200 and v['reservation'] is None and v['ticket_state'] is None and v['counts']['attempts']==1)
            c,v,_=a.req('/api/sms/report',dict(body,reservation=held));check('empty held ticket status',c==200 and v['ticket_state']=='not_issued' and v['counts']['attempts']==0 and v['rows']==[])
            c,v,_=a.req('/api/sms/report',dict(body,limit=1));check('bounded first page',c==200 and len(v['rows'])==1);row=v['rows'][0]
            c,v,_=a.req('/api/sms/report',dict(body,limit=1,before=row['created_at'],before_id=row['id']));check('exact timestamp cursor next page',c==200 and v['rows']==[] and v['counts']['attempts']==1)
            check('invalid cursor rejected',a.req('/api/sms/report',dict(body,before='yesterday'))[0]==400)
            check('oversize page rejected',a.req('/api/sms/report',dict(body,limit=51))[0]==400)
            check('extra caller status rejected',a.req('/api/sms/report',dict(body,state='delivered'))[0]==400)
            check('wrong event scope denied',a.req('/api/sms/report',dict(body,event='aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'))[0]==403)
            check('wrong reservation scope denied',a.req('/api/sms/report',dict(body,reservation='aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'))[0]==409)
            check('no send or observe route',all(a.req(p,body)[0]==404 for p in ['/api/sms/send','/api/sms/observe']))
            check('logout clears authenticated report access',a.req('/api/logout',{})[0]==200 and a.req('/api/session')[1]['authenticated'] is False)
        finally:
            os.killpg(server.pid,signal.SIGTERM);server.wait(timeout=5)
finally:
    expected=19
    (R/'qa/sms-report-http-results.json').write_text(json.dumps({'scope':'exact 0.4.39 HTTP/PDO, synthetic only; no browser or external send','checks':checks,'all_pass':len(checks)==expected and all(x['passed'] for x in checks)},indent=2))
    if len(checks)!=expected or not all(x['passed'] for x in checks):raise SystemExit(1)
