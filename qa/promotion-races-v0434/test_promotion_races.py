"""Exact 0.4.33 HTTP/PDO, eight isolated races, two staff; synthetic only."""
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
        for folder in ('sessions','media'):(d/folder).mkdir(mode=0o700)
        with socket.socket() as sock:sock.bind(('127.0.0.1',0));port=sock.getsockname()[1]
        origin=f'http://127.0.0.1:{port}';p=d/'config.json'
        p.write_text(json.dumps(dict(mode='disposable-http-pdo',origin=origin,dsn=dsn,db_user='events_runtime',db_password='disposable-runtime-only',ticket_key=base64.b64encode(os.urandom(32)).decode(),key_version='race-v1',dummy_hash=subprocess.check_output(['php','-r','echo password_hash(bin2hex(random_bytes(32)),PASSWORD_ARGON2ID);'],text=True),session_dir=str(d/'sessions'),media_dir=str(d/'media'))));p.chmod(0o600)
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
            check('exact cumulative bootstrap with 018 and media configured',code==200 and not s['authenticated'])
            anonymous.csrf=s['csrf']
            a.login('qa-staff','disposable-staff-only');b.login('qa-other','disposable-other-only')
            check('two independent authenticated staff sessions',a.csrf!=b.csrf and next(iter(a.jar)).value!=next(iter(b.jar)).value)
            def race(e,label,cancel,compete,cancel_first):
                gate=subprocess.Popen(['php',str(R/'qa/lock_gate.php'),e],stdin=subprocess.PIPE,stdout=subprocess.PIPE,stderr=subprocess.DEVNULL,text=True,bufsize=1)
                pool=concurrent.futures.ThreadPoolExecutor(max_workers=2)
                try:
                    assert gate.stdout.readline().strip()=='ready'
                    def ask(command):
                        gate.stdin.write(command+'\n');gate.stdin.flush();return gate.stdout.readline().strip()
                    f1=pool.submit(cancel if cancel_first else compete)
                    first=ask('observe')
                    f2=pool.submit(compete if cancel_first else cancel)
                    second=ask('observe')
                    assert ask('release')=='released' and gate.wait(timeout=5)==0
                    check(label+' distinct two PostgreSQL lock waiters',first=='1' and second=='2')
                    x,y=f1.result(timeout=30),f2.result(timeout=30)
                    return (x,y) if cancel_first else (y,x)
                finally:
                    if gate.poll() is None:gate.kill();gate.wait(timeout=5)
                    pool.shutdown(wait=True,cancel_futures=True)
            from datetime import datetime,timedelta
            from zoneinfo import ZoneInfo
            def manage(e):
                c,v,_=a.req('/api/manage/list',{});assert c==200
                return next(x for x in v['events'] if x['id']==e)
            def report(e):
                c,v,h=a.req('/api/report/summary',{'event':e});assert c==200 and 'no-store' in h['Cache-Control'];return v
            def request(path,body,client):return client.req(path,body)[:2]
            def body(e,t,n,q=1):return dict(event=e,type=t,first='QA',last='Fixture',phone=None,source='instagram',quantity=q,key=f'{n:032x}')
            expiry=(datetime.now(ZoneInfo('Asia/Tehran'))+timedelta(minutes=45)).strftime('%Y-%m-%dT%H:%M')
            for i in range(1,9):
                e=f'88888888-8888-4888-8888-{i:012d}';t=f'33333333-3333-4333-8333-{i:012d}'
                cap=5 if i<=2 else (1 if i<=6 else 4)
                if i<=2 or 5<=i<=6:
                    cb=dict(id=e,version=1,action='code_create',code='QA20',kind='percent',value='20',max_uses=1,expires_at=expiry)
                    check(f'{i} code configured through HTTP',a.req('/api/manage/action',cb)[0]==200 and manage(e)['discount_codes'][0]['used']==0)
                if i>=7:
                    ob=dict(id=e,version=1,action='offers',group_min=3,group_percent=10,gift_paid=3,gift_free=1)
                    check(f'{i} offer configured through HTTP',a.req('/api/manage/action',ob)[0]==200 and manage(e)['gift_free']==1)
                x,y=body(e,t,i*10),body(e,t,i*10+1)
                if i<=2:
                    p1=p2='/api/code-hold';x['code']=y['code']='QA20';amount1=amount2='80000'
                elif i<=4:
                    p1='/api/hold';p2='/api/guest-hold';y.update(category='invited',inviter='QA host',reason='synthetic');amount1='100000';amount2='0'
                elif i<=6:
                    p1='/api/discount-hold';p2='/api/code-hold';x.update(kind='fixed',value='10001',reason='synthetic');y['code']='QA20';amount1='89999';amount2='80000'
                else:
                    p1=p2='/api/hold';x['quantity']=4;amount1='300000';amount2='100000'
                first=i%2==1
                label=f'race {i}'
                if i==1:
                    check('anonymous and wrong CSRF code denied',anonymous.req(p1,x)[0]==401 and a.req(p1,x,{'X-CSRF-Token':'bad'})[0]==403)
                r1,r2=race(e,label,lambda:request(p1,x,a),lambda:request(p2,y,b),first)
                check(label+' queued first wins and second conflicts',(r1[0],r2[0])==((200,409) if first else (409,200)))
                client,route,req,res,amount=(a,p1,x,r1,amount1) if first else (b,p2,y,r2,amount2)
                rid=res[1]['reservation_id'];qty=req['quantity']
                check(label+' server quote exact',res[1]['amount_irr']==amount and res[1]['quantity']==qty)
                check(label+' idempotent winning replay',request(route,req,client)==res)
                v=report(e)
                check(label+' no oversell and no premature receipt',v['held_people']==qty and v['available']==cap-qty and v['finance']['net_irr']=='0')
                check(label+' exact payment or zero confirmation',client.req('/api/confirm',dict(event=e,reservation=rid,amount_irr=amount,method='none' if amount=='0' else 'cash',reference=None,key=f'promotion-race-confirm-{i}'))[0]==200)
                c,ticket,h=client.req('/api/ticket/retrieve',dict(event=e,reservation=rid))
                check(label+' ticket material valid',c==200 and 'no-store' in h['Cache-Control'] and re.fullmatch('[a-f0-9]{64}',ticket['token']) is not None)
                v=report(e);f=v['finance'];gross=100000*qty
                check(label+' report capacity and monetary snapshot',v['confirmed_people']==qty and v['held_people']==0 and v['available']==cap-qty and f['net_irr']==amount and f['sales_irr']==amount and f['discount_irr']==str(gross-int(amount) if amount!='0' else 0) and f['complimentary_value_irr']==str(gross if amount=='0' else 0))
                if i<=2 or 5<=i<=6:
                    check(label+' exact code usage and private projection',manage(e)['discount_codes'][0]['used']==(1 if route=='/api/code-hold' else 0) and 'QA20' not in json.dumps(anonymous.req('/api/public/events')[1]))
            check('logout one preserves other staff session',a.req('/api/logout',{})[0]==200 and not a.req('/api/session')[1]['authenticated'] and b.req('/api/session')[1]['authenticated'])
        finally:
            os.killpg(server.pid,signal.SIGTERM);server.wait(timeout=5)
finally:
    expected=78
    (R/'qa/promotion-races-results.json').write_text(json.dumps({'scope':'exact 0.4.33 HTTP/PDO, eight two-session lock races, synthetic only; no browser','checks':checks,'all_pass':len(checks)==expected and all(x['passed'] for x in checks)},indent=2))
    if len(checks)!=expected or not all(x['passed'] for x in checks):raise SystemExit(1)
