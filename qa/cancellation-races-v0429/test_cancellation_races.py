"""Exact 0.4.28 HTTP/PDO, eight isolated races, two staff; synthetic only."""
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
    subprocess.run(['php',str(R/'qa/seed.php')],check=True)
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
            check('exact cumulative bootstrap with 014 and media configured',code==200 and not s['authenticated'])
            anonymous.csrf=s['csrf']
            a.login('qa-staff','disposable-staff-only');b.login('qa-other','disposable-other-only')
            check('two independent authenticated staff sessions',a.csrf!=b.csrf and next(iter(a.jar)).value!=next(iter(b.jar)).value)
            def published(i):
                c,v,_=anonymous.req('/api/public/events');assert c==200
                return any(x['slug']==f'qa-race-{i}' for x in v['events'])
            check('all eight synthetic events initially public',all(published(i) for i in range(1,9)))
            def hold_body(e,t,i):
                return dict(event=e,type=t,first='QA',last='Fixture',phone=None,source='instagram',quantity=1,key=f'race-hold-{i}')
            def hold(e,t,i):
                c,v,_=a.req('/api/hold',hold_body(e,t,i));assert c==200 and v['status']=='held';return v['reservation_id']
            def confirm_body(e,r,i):
                return dict(event=e,reservation=r,amount_irr='100000',method='cash',reference=None,key=f'race-confirm-{i}')
            def confirm(e,r,i):
                c,v,_=a.req('/api/confirm',confirm_body(e,r,i));assert c==200 and v['status']=='confirmed'
                c,t,h=a.req('/api/ticket/retrieve',dict(event=e,reservation=r));assert c==200 and 'no-store' in h['Cache-Control'];return t['token']
            def detail(e,r):
                c,v,_=a.req('/api/adjustment/detail',dict(event=e,reservation=r));assert c==200;return v
            def report(e):
                c,v,h=a.req('/api/report/summary',dict(event=e));assert c==200 and 'no-store' in h['Cache-Control'];return v
            def rows(e):
                c,v,_=a.req('/api/registration/page',dict(event=e,after=None,limit=20));assert c==200;return v['rows']
            def change(e,r,op,n,**kw):
                return dict(event=e,reservation=r,version=detail(e,r)['version'],operation=op,reason='synthetic only',key=f'{n:032x}',**kw)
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
            for i,op in enumerate(('hold','hold','confirm','confirm','admit','admit','refund','refund'),1):
                e=f'88888888-8888-4888-8888-{i:012d}';t=f'33333333-3333-4333-8333-{i:012d}'
                cancel_first=i%2==1;label=op+(' cancellation first' if cancel_first else ' competing request first')
                cancel_body=dict(id=e,version=1,action='cancel',reason='synthetic event cancellation',key=f'{100+i:032x}')
                if i==1:
                    check('anonymous and wrong CSRF cancellation denied',anonymous.req('/api/manage/action',cancel_body)[0]==401 and a.req('/api/manage/action',cancel_body,{'X-CSRF-Token':'bad'})[0]==403)
                r=token=None
                if op=='hold':
                    path='/api/hold';body=hold_body(e,t,i)
                else:
                    r=hold(e,t,i)
                    if op=='confirm':
                        path='/api/confirm';body=confirm_body(e,r,i)
                    else:
                        token=confirm(e,r,i)
                        if op=='admit':
                            path='/api/qr/admit';body=dict(event=e,token=token,quantity=1,key=f'{200+i:032x}')
                        else:
                            c,v,_=a.req('/api/adjustment/change',change(e,r,'cancel',300+i));assert c==200 and v['status']=='cancelled'
                            path='/api/adjustment/change';body=change(e,r,'refund',400+i,amount_irr='100000',method='cash')
                cancelled,competed=race(e,label,lambda:a.req('/api/manage/action',cancel_body)[:2],lambda:b.req(path,body)[:2],cancel_first)
                expected=(200,409) if cancel_first and op!='refund' else ((409,200) if op=='admit' else (200,200))
                check(label+' exact HTTP outcomes',(cancelled[0],competed[0])==expected)
                v=report(e);rs=rows(e)
                if cancelled[0]==200:
                    check(label+' final event closed and not public',v['status']=='cancelled' and not published(i) and v['confirmed_people']==0 and v['held_people']==0 and v['admitted_people']==0)
                    check(label+' successful cancellation retry exact',a.req('/api/manage/action',cancel_body)[:2]==cancelled)
                    check(label+' fresh hold rejected',b.req('/api/hold',hold_body(e,t,1000+i))[0]==409)
                else:
                    check(label+' event and publication survive admission',v['status']=='scheduled' and published(i) and v['admitted_people']==1 and v['confirmed_people']==1)
                    check(label+' retry cancellation still rejected',a.req('/api/manage/action',cancel_body)[0]==409)
                    check(label+' used ticket preserved',a.req('/api/qr/preview',dict(event=e,token=token))[1]['status']=='used')
                finance=v['finance']
                if op=='hold':
                    check(label+' hold history and ledger correct',len(rs)==(0 if cancel_first else 1) and all(x['status']=='cancelled' for x in rs) and finance['receipts_irr']=='0' and finance['refunds_irr']=='0')
                elif op=='confirm':
                    check(label+' confirmation money preserved iff committed',len(rs)==1 and rs[0]['status']=='cancelled' and finance['receipts_irr']==('0' if cancel_first else '100000') and finance['refunds_irr']=='0' and a.req('/api/ticket/retrieve',dict(event=e,reservation=r))[0]==409 and detail(e,r)['can_refund']==(not cancel_first))
                elif op=='admit':
                    check(label+' participation and ledger coherent',len(rs)==1 and rs[0]['status']==('cancelled' if cancel_first else 'confirmed') and finance['receipts_irr']=='100000' and finance['refunds_irr']=='0' and a.req('/api/qr/preview',dict(event=e,token=token))[1]['status']==('invalid' if cancel_first else 'used'))
                else:
                    check(label+' existing refund and receipt preserved exactly',len(rs)==1 and rs[0]['status']=='cancelled' and finance['receipts_irr']=='100000' and finance['refunds_irr']=='100000' and finance['net_irr']=='0' and detail(e,r)['finance']['remaining_irr']=='0' and b.req(path,body)[:2]==competed)
                check(label+' capacity and net invariant',v['available']+v['confirmed_people']+v['held_people']==v['capacity'] and int(finance['receipts_irr'])-int(finance['refunds_irr'])==int(finance['net_irr']))
            check('only admitted race event remains public',all(published(i)==(i==6) for i in range(1,9)))
        finally:
            os.killpg(server.pid,signal.SIGTERM);server.wait(timeout=5)
finally:
    expected=61
    (R/'qa/cancellation-races-results.json').write_text(json.dumps({'scope':'exact 0.4.28 PHP HTTP multi-worker and PostgreSQL 001-014; synthetic two staff, eight observed races, no browser/production','checks':checks,'all_pass':len(checks)==expected and all(x['passed'] for x in checks)},indent=2))
    if len(checks)!=expected or not all(x['passed'] for x in checks):raise SystemExit(1)
