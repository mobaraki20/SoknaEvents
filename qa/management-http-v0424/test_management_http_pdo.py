"""Actual 0.4.23 loopback HTTP + PDO, synthetic management only."""
import base64, datetime, json, os, pathlib, re, socket, subprocess, tempfile, time, urllib.request, urllib.error, http.cookiejar
from zoneinfo import ZoneInfo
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
        origin=f'http://127.0.0.1:{port}';p.write_text(json.dumps(dict(mode='disposable-http-pdo',origin=origin,dsn=dsn,db_user='events_runtime',db_password='disposable-runtime-only',ticket_key=base64.b64encode(os.urandom(32)).decode(),key_version='http-v1',dummy_hash=subprocess.check_output(['php','-r','echo password_hash(bin2hex(random_bytes(32)),PASSWORD_ARGON2ID);'],text=True),session_dir=str(sd))));p.chmod(0o600)
        env=dict(os.environ,SOKNA_HTTP_PDO_CONFIG=str(p),SOKNA_HTTP_PDO_QA='YES')
        server=subprocess.Popen(['php','-S',f'127.0.0.1:{port}','-t',str(R/'public'),str(R/'public/index.php')],env=env,stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
        try:
            op=urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()));public=urllib.request.build_opener();csrf=''
            def req(path,b=None,extra=None,client=None):
                data=None if b is None else json.dumps(b).encode();headers={} if data is None else {'Content-Type':'application/json','Origin':origin,'X-CSRF-Token':csrf};headers.update(extra or {})
                q=urllib.request.Request(origin+path,data=data,headers=headers)
                try:r=(client or op).open(q,timeout=10)
                except urllib.error.HTTPError as ex:r=ex
                with r:return r.status,json.loads(r.read()),r.headers
            for _ in range(60):
                try:code,b,h=req('/api/session');break
                except OSError:time.sleep(.1)
            check('actual 010 bootstrap anonymous session',code==200 and b['authenticated'] is False);csrf=b['csrf']
            check('anonymous management denied',req('/api/manage/list',{})[0]==401)
            check('anonymous public list empty',req('/api/public/events',client=public)[:2]==(200,{'events':[]}))
            code,b,h=req('/api/login',{'username':'qa-staff','password':'disposable-staff-only'});check('real HTTP login',code==200 and b['authenticated'] is True);csrf=b['csrf']
            check('wrong origin denied',req('/api/manage/list',{}, {'Origin':'https://invalid.example'})[0]==403)
            check('wrong csrf denied',req('/api/manage/list',{}, {'X-CSRF-Token':'bad'})[0]==403)
            event='88888888-8888-4888-8888-888888888888';day=(datetime.datetime.now(ZoneInfo('Asia/Tehran'))+datetime.timedelta(days=2)).date().isoformat()
            draft=dict(id=event,version=0,title='QA event',venue='QA venue',starts_at=day+'T17:00',ends_at=day+'T19:00',capacity=3,price_irr='100000',slug='qa-http-event',summary='<b>synthetic</b>')
            def item():return next(x for x in req('/api/manage/list',{})[1]['events'] if x['id']==event)
            def action(v,a):return req('/api/manage/action',dict(id=event,version=v,action=a))[:2]
            check('invalid actor field denied',req('/api/manage/save',dict(draft,actor='qa'))[0]==400)
            check('save draft on real DB',req('/api/manage/save',draft)[:2]==(200,{'id':event,'version':1}))
            row=item();check('draft list correct',row['price_irr']=='100000' and row['status']=='draft' and row['registration_status']=='closed' and row['starts_at']==draft['starts_at'])
            check('duplicate create conflict',req('/api/manage/save',draft)[0]==409)
            check('draft not public and publish blocked',req('/api/public/events',client=public)[1]['events']==[] and action(1,'publish')[0]==409)
            check('schedule via HTTP',action(1,'schedule')==(200,{'id':event,'version':2}))
            check('publish via HTTP',action(2,'publish')==(200,{'id':event,'version':3}))
            pub=req('/api/public/events',client=public);check('anonymous exact public fields and no-store',pub[0]==200 and 'no-store' in pub[2]['Cache-Control'] and len(pub[1]['events'])==1 and set(pub[1]['events'][0])=={'slug','title','venue','starts_at','ends_at','summary','price_irr'} and pub[1]['events'][0]['summary']==draft['summary'])
            check('publish not open registration',item()['registration_status']=='closed')
            check('stale action denied',action(2,'open')[0]==409)
            check('explicit open registration',action(3,'open')==(200,{'id':event,'version':4}))
            typ=item()['type_id']
            hold=dict(event=event,type=typ,first='HTTP',last='Fixture',phone=None,source='instagram',quantity=2,key='manage-http-hold')
            status,h,_=req('/api/hold',hold);check('new managed event usable by existing reservation API',status==200 and h['amount_irr']=='200000' and h['status']=='held')
            check('capacity below occupied rejected',req('/api/manage/save',dict(draft,version=4,capacity=1))[0]==409)
            check('price edit succeeds',req('/api/manage/save',dict(draft,version=4,price_irr='120000'))[:2]==(200,{'id':event,'version':5}))
            rows=req('/api/registration/page',dict(event=event,after=None,limit=20))[1]['rows'];check('old reservation unchanged',len(rows)==1 and rows[0]['amount_irr']=='200000')
            check('catalog price changed',req('/api/registration/catalog',dict(event=event))[1]['types'][0]['price_irr']=='120000')
            check('close independent of publication',action(5,'close')==(200,{'id':event,'version':6}) and len(req('/api/public/events',client=public)[1]['events'])==1)
            check('unpublish removes public data',action(6,'unpublish')==(200,{'id':event,'version':7}) and req('/api/public/events',client=public)[1]['events']==[])
            code,b,_=req('/api/logout',{});csrf=b['csrf'];check('logout blocks management but not public',code==200 and req('/api/manage/list',{})[0]==401 and req('/api/public/events',client=public)[0]==200)
        finally:server.terminate();server.wait(timeout=5)
finally:
    (R/'qa/management-http-pdo-results.json').write_text(json.dumps({'scope':'exact 0.4.23 HTTP→PDO 001-010 disposable synthetic; no browser','checks':checks,'all_pass':len(checks)==25 and all(x['passed'] for x in checks)},indent=2))
    if len(checks)!=25 or not all(x['passed'] for x in checks):raise SystemExit(1)
