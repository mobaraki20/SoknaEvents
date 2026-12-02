"""Real 0.4.26 HTTP/PDO, two distinct staff and observed concurrent lock waits. Synthetic only."""
import base64, concurrent.futures, http.cookiejar, json, os, pathlib, re, signal, socket, subprocess, tempfile, time, urllib.error, urllib.request
R=pathlib.Path(__file__).resolve().parents[1]
checks=[]
def check(name,ok):
    checks.append({'name':name,'passed':bool(ok)})
    print(name,bool(ok),flush=True)
    assert ok,name
dsn=os.environ.get('SOKNA_PDO_DSN','')
assert os.getenv('SOKNA_DISPOSABLE_DB')=='YES' and re.fullmatch(r'pgsql:host=127\.0\.0\.1;port=[0-9]+;dbname=sokna_events_qa_[a-z0-9_]+',dsn)
event='22222222-2222-4222-8222-222222222222'
typ='33333333-3333-4333-8333-333333333333'
try:
    subprocess.run(['php',str(R/'qa/seed.php')],check=True)
    with tempfile.TemporaryDirectory() as td:
        d=pathlib.Path(td)
        for folder in ('sessions','media'):(d/folder).mkdir(mode=0o700)
        with socket.socket() as sock:sock.bind(('127.0.0.1',0));port=sock.getsockname()[1]
        origin=f'http://127.0.0.1:{port}';p=d/'config.json'
        p.write_text(json.dumps(dict(mode='disposable-http-pdo',origin=origin,dsn=dsn,db_user='events_runtime',db_password='disposable-runtime-only',ticket_key=base64.b64encode(os.urandom(32)).decode(),key_version='integrated-v1',dummy_hash=subprocess.check_output(['php','-r','echo password_hash(bin2hex(random_bytes(32)),PASSWORD_ARGON2ID);'],text=True),session_dir=str(d/'sessions'),media_dir=str(d/'media'))));p.chmod(0o600)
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
            anonymous=Client();a=Client();b=Client()
            for _ in range(60):
                try:code,s,h=anonymous.req('/api/session');break
                except OSError:time.sleep(.1)
            check('exact cumulative bootstrap with media configured',code==200 and not s['authenticated'])
            anonymous.csrf=s['csrf']
            check('anonymous report and adjustment denied',anonymous.req('/api/report/events',{})[0]==401 and anonymous.req('/api/adjustment/detail',{'event':event,'reservation':event})[0]==401)
            a.login('qa-staff','disposable-staff-only');b.login('qa-other','disposable-other-only')
            check('two independent authenticated staff sessions',a.csrf!=b.csrf and next(iter(a.jar)).value!=next(iter(b.jar)).value)
            check('report event list scoped',a.req('/api/report/events',{})[1]['events'][0]['id']==event and b.req('/api/report/events',{})[1]['events'][0]['id']==event)
            def report(client=a):
                c,v,h=client.req('/api/report/summary',{'event':event});assert c==200 and 'no-store' in h['Cache-Control'];return v
            v=report()
            check('real initial report matches known fixture',v['confirmed_people']==2 and v['held_people']==1 and v['admitted_people']==1 and v['available']==2 and v['finance']['net_irr']=='200000')
            check('public event and media routes still available',anonymous.req('/api/public/events')[0]==200 and anonymous.req('/api/public/media')[0]==200)
            rows=a.req('/api/registration/page',{'event':event,'after':None,'limit':20})[1]['rows']
            rid=next(x['id'] for x in rows if x['status']=='held')
            def detail(r,client=a):
                c,v,_=client.req('/api/adjustment/detail',{'event':event,'reservation':r});assert c==200;return v
            def change(r,version,op,n,**kw):
                return dict(event=event,reservation=r,version=version,operation=op,reason='synthetic QA',key=f'{n:032x}',**kw)
            def adjust(client,body):return client.req('/api/adjustment/change',body)[:2]
            correct=change(rid,detail(rid)['version'],'correct',1,first='Corrected',last='Fixture')
            check('wrong CSRF blocks adjustment',a.req('/api/adjustment/change',correct,{'X-CSRF-Token':'bad'})[0]==403)
            c,x=adjust(a,correct)
            check('correct hold via actual HTTP',c==200 and detail(rid)['first']=='Corrected' and x['version']==correct['version']+1)
            check('cancel existing hold frees capacity',adjust(a,change(rid,x['version'],'cancel',2))[0]==200 and report()['available']==3)
            def hold(n,q):
                c,v,_=a.req('/api/hold',dict(event=event,type=typ,first='QA',last='Fixture',phone=None,source='instagram',quantity=q,key=f'qa-integrated-hold-{n}'))
                assert c==200 and v['status']=='held';return v['reservation_id']
            def confirm_body(r,q,n):return dict(event=event,reservation=r,amount_irr=str(q*100000),method='cash',reference=None,key=f'qa-integrated-confirm-{n}')
            def confirm(r,q,n):
                c,v,_=a.req('/api/confirm',confirm_body(r,q,n));assert c==200 and v['status']=='confirmed'
                c,t,h=a.req('/api/ticket/retrieve',dict(event=event,reservation=r));assert c==200 and 'no-store' in h['Cache-Control'];return t['token']
            def preview(token):return a.req('/api/qr/preview',dict(event=event,token=token))[:2]
            def admission(token,n):return dict(event=event,token=token,quantity=1,key=f'{n:032x}')
            def race(name,one,two):
                gate=subprocess.Popen(['php',str(R/'qa/lock_gate.php')],stdin=subprocess.PIPE,stdout=subprocess.PIPE,stderr=subprocess.DEVNULL,text=True,bufsize=1)
                pool=concurrent.futures.ThreadPoolExecutor(max_workers=2)
                try:
                    assert gate.stdout.readline().strip()=='ready'
                    def ask(command):
                        gate.stdin.write(command+'\n');gate.stdin.flush();return gate.stdout.readline().strip()
                    f1=pool.submit(one)
                    first=ask('observe')
                    f2=pool.submit(two)
                    second=ask('observe')
                    assert ask('release')=='released' and gate.wait(timeout=5)==0
                    check(name+' two distinct PostgreSQL lock waiters observed',first=='1' and second=='2')
                    results=[f1.result(timeout=30),f2.result(timeout=30)]
                    check(name+' exactly one commit and one conflict',sorted(x[0] for x in results)==[200,409])
                    return results
                finally:
                    if gate.poll() is None:gate.kill();gate.wait(timeout=5)
                    pool.shutdown(wait=True,cancel_futures=True)
            r=hold(1,2);token=confirm(r,2,1);before=detail(r)
            check('new ticket valid before cancellation',preview(token)[1]['status']=='valid')
            c,x=adjust(b,change(r,before['version'],'cancel',3));v=detail(r)
            check('cancel confirmed through second staff and revoke ticket',c==200 and v['status']=='cancelled' and preview(token)[1]=={'status':'invalid'} and a.req('/api/ticket/retrieve',dict(event=event,reservation=r))[0]==409)
            check('cancellation is not refund',report()['finance']['receipts_irr']=='400000' and report()['finance']['refunds_irr']=='0' and v['finance']['remaining_irr']=='200000')
            rb=[change(r,v['version'],'refund',4,amount_irr='150000',method='cash'),change(r,v['version'],'refund',5,amount_irr='150000',method='pos')]
            results=race('competing refunds',lambda:adjust(a,rb[0]),lambda:adjust(b,rb[1]))
            winner=0 if results[0][0]==200 else 1;v=detail(r)
            check('only one refund recorded, balance and ledger agree',v['finance']['remaining_irr']=='50000' and v['finance']['refunded_irr']=='150000' and report()['finance']['refunds_irr']=='150000')
            check('winning retry idempotent',adjust([a,b][winner],rb[winner])==results[winner] and detail(r)['finance']['remaining_irr']=='50000')
            check('over-refund rejected with current version',adjust(a,change(r,v['version'],'refund',6,amount_irr='50001',method='cash'))[0]==409)
            check('remaining refund exact and report reconciled',adjust(b,change(r,v['version'],'refund',7,amount_irr='50000',method='cash'))[0]==200 and report()['finance']['net_irr']=='200000' and detail(r)['finance']['remaining_irr']=='0')
            r=hold(2,1);token=confirm(r,1,2);v=detail(r);cancel=change(r,v['version'],'cancel',8);ad=admission(token,9)
            results=race('cancel versus admission',lambda:adjust(a,cancel),lambda:b.req('/api/qr/admit',ad)[:2])
            after=detail(r);prev=preview(token)[1]
            check('cancel admission invariant', (results[0][0]==200 and after['status']=='cancelled' and prev=={'status':'invalid'}) or (results[1][0]==200 and after['status']=='confirmed' and not after['can_cancel'] and prev['status']=='used'))
            r=hold(3,1);v=detail(r);before=report();cancel=change(r,v['version'],'cancel',10);conf=confirm_body(r,1,3)
            results=race('cancel versus confirmation',lambda:adjust(a,cancel),lambda:b.req('/api/confirm',conf)[:2])
            after=detail(r);post=report();delta=int(post['finance']['receipts_irr'])-int(before['finance']['receipts_irr'])
            check('confirm cancellation invariant', (results[0][0]==200 and after['status']=='cancelled' and delta==0 and a.req('/api/ticket/retrieve',dict(event=event,reservation=r))[0]==409) or (results[1][0]==200 and after['status']=='confirmed' and delta==100000 and a.req('/api/ticket/retrieve',dict(event=event,reservation=r))[0]==200))
            r=hold(4,1);token=confirm(r,1,4);before=report()['admitted_people']
            ad1=admission(token,11);ad2=admission(token,12)
            results=race('two simultaneous admissions',lambda:a.req('/api/qr/admit',ad1)[:2],lambda:b.req('/api/qr/admit',ad2)[:2])
            check('one seat admitted once',preview(token)[1]['status']=='used' and report()['admitted_people']==before+1)
            final=report();check('final capacity and finance invariants',final['available']+final['confirmed_people']+final['held_people']==final['capacity'] and final['admitted_people']<=final['confirmed_people'] and int(final['finance']['receipts_irr'])-int(final['finance']['refunds_irr'])==int(final['finance']['net_irr']) and final['finance']['refunds_irr']=='200000')
            check('logout one staff preserves other session',a.req('/api/logout',{})[0]==200 and a.req('/api/session')[1]['authenticated'] is False and b.req('/api/session')[1]['authenticated'] is True)
        finally:
            os.killpg(server.pid,signal.SIGTERM)
            server.wait(timeout=5)
finally:
    expected=32
    (R/'qa/integrated-concurrency-results.json').write_text(json.dumps({'scope':'exact 0.4.26 HTTP PHP multi-worker plus PDO PostgreSQL 001-013; observed lock waiters; synthetic only; no browser','checks':checks,'all_pass':len(checks)==expected and all(x['passed'] for x in checks)},indent=2))
    if len(checks)!=expected or not all(x['passed'] for x in checks):raise SystemExit(1)
