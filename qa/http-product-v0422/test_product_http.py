"""Real loopback HTTP through the exact 0.4.19 bootstrap to disposable PostgreSQL."""
import base64, json, os, pathlib, re, socket, subprocess, tempfile, time, urllib.request, urllib.error, http.cookiejar
R=pathlib.Path(__file__).resolve().parents[1]; checks=[]
def check(n,v):
    checks.append({'name':n,'passed':bool(v)});print(n,bool(v),flush=True);assert v,n
dsn=os.environ.get('SOKNA_PDO_DSN','')
assert os.getenv('SOKNA_DISPOSABLE_DB')=='YES' and re.fullmatch(r'pgsql:host=127\.0\.0\.1;port=[0-9]+;dbname=sokna_events_qa_[a-z0-9_]+',dsn)
try:
    subprocess.run(['php',str(R/'qa/seed.php')],check=True)
    with tempfile.TemporaryDirectory() as td:
        d=pathlib.Path(td);sd=d/'sessions';sd.mkdir(mode=0o700);p=d/'config.json'
        with socket.socket() as sock:sock.bind(('127.0.0.1',0));port=sock.getsockname()[1]
        origin=f'http://127.0.0.1:{port}';k1=base64.b64encode(os.urandom(32)).decode();k2=base64.b64encode(os.urandom(32)).decode()
        c=dict(mode='disposable-http-pdo',origin=origin,dsn=dsn,db_user='events_runtime',db_password='disposable-runtime-only',ticket_key=k1,key_version='http-v1',dummy_hash=subprocess.check_output(['php','-r','echo password_hash(bin2hex(random_bytes(32)),PASSWORD_ARGON2ID);'],text=True),session_dir=str(sd))
        def configure(conf):
            temp=d/'new.json';temp.write_text(json.dumps(conf));temp.chmod(0o600);temp.replace(p)
        configure(c)
        env=dict(os.environ,SOKNA_HTTP_PDO_CONFIG=str(p),SOKNA_HTTP_PDO_QA='YES')
        server=subprocess.Popen(['php','-S',f'127.0.0.1:{port}','-t',str(R/'public'),str(R/'public/index.php')],env=env,stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
        try:
            jar=http.cookiejar.CookieJar();op=urllib.request.build_opener(urllib.request.HTTPCookieProcessor(jar));csrf=''
            def req(path,b=None,extra=None):
                data=None if b is None else json.dumps(b).encode();headers={} if data is None else {'Content-Type':'application/json','Origin':origin,'X-CSRF-Token':csrf};headers.update(extra or {})
                q=urllib.request.Request(origin+path,data=data,headers=headers)
                try:r=op.open(q,timeout=10)
                except urllib.error.HTTPError as ex:r=ex
                with r:return r.status,json.loads(r.read()),r.headers
            for _ in range(60):
                try:code,b,h=req('/api/session');break
                except OSError:time.sleep(.1)
            check('actual bootstrap anonymous session',code==200 and b['authenticated'] is False);csrf=b['csrf']
            check('anonymous registration denied',req('/api/registration/events',{})[0]==401)
            code,b,h=req('/api/login',{'username':'qa-staff','password':'disposable-staff-only'});check('real HTTP login',code==200 and b['authenticated'] is True);csrf=b['csrf']
            event='22222222-2222-4222-8222-222222222222';typ='33333333-3333-4333-8333-333333333333'
            check('authorized registration list',req('/api/registration/events',{})[1]['events'][0]['id']==event)
            check('real ticket catalog exact price',req('/api/registration/catalog',{'event':event})[1]['types'][0]['price_irr']=='100000')
            check('authorized admission event list',req('/api/staff/events',{})[1]['events'][0]['id']==event)
            check('invalid csrf denied',req('/api/registration/events',{}, {'X-CSRF-Token':'bad'})[0]==403)
            page={'event':event,'after':None,'limit':20}
            def rows():return req('/api/registration/page',page)[1]['rows']
            check('existing synthetic reservations listed',len(rows())==2)
            def issue(n):
                hold=dict(event=event,type=typ,first='HTTP',last='Fixture'+str(n),phone=None,source='instagram',quantity=1,key='http-hold-'+str(n))
                code,r,_=req('/api/hold',hold);check('hold persisted '+str(n),code==200 and r['status']=='held' and r['amount_irr']=='100000')
                rid=r['reservation_id'];check('held row visible '+str(n),any(x['id']==rid and x['status']=='held' for x in rows()))
                conf=dict(event=event,reservation=rid,amount_irr='100000',method='cash',reference=None,key='http-confirm-'+str(n))
                code,r,_=req('/api/confirm',conf);check('confirm persisted '+str(n),code==200 and r['status']=='confirmed' and r['quantity']==1)
                check('confirm retry preserves id '+str(n),req('/api/confirm',conf)[:2]==(200,r))
                body=dict(event=event,reservation=rid);code,t,h=req('/api/ticket/retrieve',body)
                check('real ticket retrieval '+str(n),code==200 and re.fullmatch('[a-f0-9]{64}',t['token']) and t['display']['quantity']==1 and 'no-store' in h['Cache-Control'])
                return body,t
            body1,t1=issue(1)
            ring=dict(c);ring.pop('ticket_key');ring.update(key_version='http-v2',ticket_keyring=[{'version':'http-v1','key':k1},{'version':'http-v2','key':k2}]);configure(ring)
            check('old ticket identical via rotated bootstrap',req('/api/ticket/retrieve',body1)[:2]==(200,t1))
            body2,t2=issue(2)
            check('new ticket distinct',t2['token']!=t1['token'])
            missing=dict(ring,ticket_keyring=[ring['ticket_keyring'][1]]);configure(missing)
            check('missing historical key fails closed',req('/api/ticket/retrieve',body1)[0]==400)
            configure(ring);check('previous config restores exact old ticket',req('/api/ticket/retrieve',body1)[:2]==(200,t1))
            for n,t in enumerate([t1,t2],1):
                q=dict(event=event,token=t['token']);key=f'{n:032x}'
                check('preview valid without mutation '+str(n),req('/api/qr/preview',q)[1]['remaining']==1 and req('/api/qr/preview',q)[1]['admitted']==0)
                admission=dict(q,quantity=1,key=key);code,a,_=req('/api/qr/admit',admission)
                check('admission committed '+str(n),code==200 and a['remaining']==0 and a['admitted']==1)
                check('admission retry idempotent '+str(n),req('/api/qr/admit',admission)[:2]==(200,a))
                check('outcome committed '+str(n),req('/api/qr/outcome',dict(event=event,key=key))[1]['status']=='committed')
                check('used QR rejected '+str(n),req('/api/qr/preview',q)[1]['status']=='used' and req('/api/qr/admit',dict(admission,key=f'{n+10:032x}'))[0]==409)
            check('logout clears auth',req('/api/logout',{})[1]['authenticated'] is False and req('/api/session')[1]['authenticated'] is False)
        finally:server.terminate();server.wait(timeout=5)
finally:
    (R/'qa/product-http-results.json').write_text(json.dumps({'scope':'exact 0.4.19 loopback Bootstrap/Web/Runtime, real PDO 001-009 synthetic; HTTP API client, not browser or production','checks':checks,'all_pass':len(checks)==33 and all(x['passed'] for x in checks)},indent=2))
    if len(checks)!=33 or not all(x['passed'] for x in checks):raise SystemExit(1)
