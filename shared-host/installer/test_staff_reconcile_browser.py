"""QA-only synthetic gateway composition for the exact installed v7 classes.
No product qualification flags, provider settings, source webroot or trust are changed.
A separate loopback worker may be killed; the native installed server is untouched.
"""
import hashlib,http.client,http.server,json,os,pwd,re,signal,socket,ssl,subprocess as sp,tempfile,threading,time,urllib.parse,uuid
from pathlib import Path
from datetime import datetime,timedelta
from zoneinfo import ZoneInfo

ROUTER=r'''<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli-server'||getenv('GITHUB_ACTIONS')!=='true'||getenv('SOKNA_DISPOSABLE_DB')!=='YES'||($_SERVER['REMOTE_ADDR']??'')!=='127.0.0.1'){http_response_code(404);exit;}
try{
 $root=getenv('QA140_PRIVATE');$web=getenv('QA140_WEB');$fixture=getenv('QA140_FIXTURE');$origin=getenv('QA140_ORIGIN');
 if(realpath($root)!==$root||realpath($web)!==$web||realpath($fixture)!==$fixture||(fileperms($fixture)&0077)!==0||!preg_match('~^https://localhost:[0-9]{1,5}$~D',$origin)||($_SERVER['HTTP_HOST']??'')!==substr($origin,8))throw new RuntimeException('fixture only');
 $_SERVER['HTTPS']='on';$_SERVER['DOCUMENT_ROOT']=$web;$_SERVER['SCRIPT_NAME']='/api.php';
 require $web.'/bootstrap.php';if(sokna_root()!==$root||!sokna_direct($root))throw new RuntimeException('fixture root');sokna_direct_api($root,'');
 $path=parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH);if(!is_string($path)||!str_starts_with($path,'/api/')||str_starts_with($path,'/api/customer/')||str_starts_with($path,'/api/providers/'))throw new RuntimeException('fixture route');
 $lock=sokna_runtime_lock($root,false);$core=sokna_core($root);$i=sokna_load($root,$core);$cfg=$i->readPrivate('config.json');
 if(!$i->installed()||$cfg['db']['db_name']!=='sz_crm_sub'||$cfg['db']['db_host']!=='127.0.0.1'||$cfg['db']['db_user']!=='sz_qa'||$cfg['schema']!=='51d3298691c9a52240f370dc54b8117e5ea769d82fdff54115688c40ec31d3d3')throw new RuntimeException('fixture database');
 require_once $core.'/ProviderSettings.php';require_once $core.'/PortableWeb.php';require_once $core.'/CustomerPayment.php';
 if(\SoknaEvents\SmsLab\ProviderSettings::qualified('payment'))throw new RuntimeException('no live qualification');
 [$pdo,$pay,$seats]=$i::installedConnection($cfg,$core.'/schema.sql');if(!$pay||!$seats)throw new RuntimeException('fixture schema');$c=new \SoknaEvents\SharedHost\TransactionCore($pdo,$pay,$seats);$ring=new \SoknaEvents\TicketKeyring($cfg['keys'],'initial');
 $gateway=new class($fixture) implements \SoknaEvents\Payment\PaymentGateway{
  public function __construct(private string $dir){}
  public function initiate(array $r):array{throw new RuntimeException('initiation forbidden in fixture');}
  public function verify(array $d):array{
   if($d['provider']!=='qa139-dense'||$d['amount_irr']!=='125000'||!preg_match('/^[a-f0-9]{32}$/D',$d['intent'])||!preg_match('/^qa139-authority-[0-9]+$/D',$d['authority']))throw new RuntimeException('fixture coordinates');
   $old=umask(0077);try{file_put_contents($this->dir.'/calls.ndjson',json_encode(['intent'=>$d['intent']],JSON_THROW_ON_ERROR)."\n",FILE_APPEND|LOCK_EX);}finally{umask($old);}
   if(is_file($this->dir.'/stop-intent')&&trim(file_get_contents($this->dir.'/stop-intent'))===$d['intent'])sleep(90);
   // Independent native HTTP session may defer the exact live claim before
   // this original synthetic verification returns its proof. Bounded wait.
   if(is_file($this->dir.'/wait-intent')&&trim(file_get_contents($this->dir.'/wait-intent'))===$d['intent']){
    $until=microtime(true)+18;do{clearstatcache(true,$this->dir.'/release-intent');if(is_file($this->dir.'/release-intent')&&trim(file_get_contents($this->dir.'/release-intent'))===$d['intent'])break;usleep(25000);}while(microtime(true)<$until);
    if(!is_file($this->dir.'/release-intent')||trim(file_get_contents($this->dir.'/release-intent'))!==$d['intent'])throw new RuntimeException('fixture proof not released');
   }
   return $d+['outcome'=>'verified','receipt'=>'qa140-receipt-'.$d['intent']];
  }
 };
 $bridge=new \SoknaEvents\Payment\CustomerPayment($c,$ring,'qa139-dense',$gateway,fn()=>throw new RuntimeException('redirect forbidden'));
 $state=(new \SoknaEvents\Update\Slots($root))->state();$stamp=$state['current'];header('X-Sokna-UI-Release: '.$stamp);
 if(isset($_SERVER['HTTP_X_SOKNA_UI_RELEASE'])&&$_SERVER['HTTP_X_SOKNA_UI_RELEASE']!==$stamp)throw new RuntimeException('fixture release');
 // This QA front controller is never included in the distributable package.
 // Exact production auth/CSRF/ACL and mutation paths, only the transport is synthetic.
 (new \SoknaEvents\SharedHost\PortableWeb($c,$ring,$origin,'',$root.'/sessions',$root.'/media',$cfg['dummy'],$cfg['rate'],managerReissueEnabled:true,paymentPoll:$bridge->staffRefresh(...)))->serve();
}catch(Throwable $e){error_log('QA140 composition: '.$e->getMessage());http_response_code(503);header('Content-Type: application/json');echo '{"error":"fixture unavailable"}';}
'''

def exercise(target,port,private,php,env,sql,eid,browser,evidence,check):
    from playwright.sync_api import expect
    assert os.environ.get('GITHUB_ACTIONS')=='true' and os.environ.get('SOKNA_DISPOSABLE_DB')=='YES'
    host,prefix,web,db,_=target;assert db=='sz_crm_sub' and prefix=='' and host=='crm-sub.qa.invalid'
    user='qa140-reconcile-manager';password='Synthetic reconcile manager 1405!';actor=str(uuid.uuid4());other=str(uuid.uuid4());assert str(uuid.UUID(eid))==eid
    # Separate test manager avoids resetting accepted IAM rate windows.
    hashed=sp.check_output([*php,'-r','echo password_hash($argv[1],PASSWORD_ARGON2ID);',password],env=env,text=True).strip();assert re.fullmatch(r'\$argon2id\$[A-Za-z0-9$=,/+.\-]+',hashed)
    sql(f"START TRANSACTION;INSERT INTO {db}.users VALUES('{actor}','installation','{user}','{hashed}',1,1,UTC_TIMESTAMP(6));INSERT INTO {db}.user_roles SELECT '{actor}',id FROM {db}.roles WHERE name='installation-manager';INSERT INTO {db}.event_access VALUES('{actor}','{eid}');COMMIT;")
    images=[];checks=[];trace=[]
    def passed(label):check('v7 staff reconcile '+label,True);checks.append(label)
    with tempfile.TemporaryDirectory(prefix='sokna-staff-reconcile-qa-') as name:
        fixture=Path(name);u=pwd.getpwnam('www-data');os.chown(fixture,u.pw_uid,u.pw_gid);fixture.chmod(0o700)
        router=fixture/'router.php';router.write_text(ROUTER);router.chmod(0o644)
        with socket.socket() as s:s.bind(('127.0.0.1',0));backend=s.getsockname()[1]
        native_host=f'{host}:{port}'
        class Proxy(http.server.BaseHTTPRequestHandler):
            def log_message(self,*a):pass
            def forward(self):
                url=urllib.parse.urlsplit(self.path);q=urllib.parse.parse_qs(url.query);route=q.get('route',[''])[0]
                local=(url.path=='/api.php' and route!='release') or (url.path.startswith('/api/') and url.path!='/api/release')
                # Native installed server supplies exact signed HTML, scripts and release identity.
                headers={k:v for k,v in self.headers.items() if k.lower() not in ('connection','transfer-encoding','host')};headers['Host']=self.headers['Host'] if local else native_host
                conn=http.client.HTTPConnection('127.0.0.1',backend,timeout=22) if local else http.client.HTTPSConnection('127.0.0.1',port,timeout=22,context=ssl._create_unverified_context())
                try:
                    conn.request(self.command,self.path,body=self.rfile.read(int(self.headers.get('Content-Length','0'))),headers=headers)
                    r=conn.getresponse();data=r.read();self.send_response(r.status)
                    for k,v in r.getheaders():
                        if k.lower() not in ('connection','transfer-encoding','content-length','date','server'):self.send_header(k,v)
                    self.send_header('Content-Length',str(len(data)));self.end_headers();self.wfile.write(data)
                except (OSError,http.client.HTTPException):
                    # Only the dedicated test worker may disappear. A transport
                    # error is not a successful or rejected financial result.
                    try:self.send_error(502)
                    except OSError:pass
                finally:conn.close()
            do_GET=forward;do_POST=forward
        server=http.server.ThreadingHTTPServer(('127.0.0.1',0),Proxy);origin=f'https://localhost:{server.server_port}'
        cert=fixture/'cert.pem';key=fixture/'tls.key';sp.run(['openssl','req','-x509','-newkey','rsa:2048','-nodes','-days','1','-subj','/CN=localhost','-addext','subjectAltName=DNS:localhost','-keyout',str(key),'-out',str(cert)],check=True,capture_output=True)
        tls=ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER);tls.load_cert_chain(cert,key);server.socket=tls.wrap_socket(server.socket,server_side=True);thread=threading.Thread(target=server.serve_forever,daemon=True);thread.start()
        worker=None;ctx=None
        E=env|{'QA140_PRIVATE':str(private),'QA140_WEB':str(web),'QA140_FIXTURE':str(fixture),'QA140_ORIGIN':origin}
        with (fixture/'worker.log').open('w+') as log:
            def launch():
                nonlocal worker
                worker=sp.Popen(['runuser','-u','www-data','--',*php,'-S',f'127.0.0.1:{backend}',str(router)],env=E,stdout=log,stderr=log,start_new_session=True)
                for _ in range(100):
                    if worker.poll() is not None:raise AssertionError('dedicated worker did not start')
                    try:
                        with socket.create_connection(('127.0.0.1',backend),timeout=.1):return
                    except OSError:time.sleep(.1)
                raise AssertionError('dedicated worker unavailable')
            def stop():
                if worker is not None and worker.poll() is None:os.killpg(worker.pid,signal.SIGTERM);worker.wait(timeout=10)
            def calls():return [json.loads(x)['intent'] for x in (fixture/'calls.ndjson').read_text().splitlines()] if (fixture/'calls.ndjson').exists() else []
            try:
                launch();ctx=browser.new_context(ignore_https_errors=True,viewport={'width':390,'height':900});ctx.route('**/*',lambda r:r.continue_() if r.request.url.startswith(origin+'/') else r.abort())
                page=ctx.new_page();page.set_default_timeout(25000);loc=lambda id:page.locator('#'+id);url=origin+'/asset.php?name=reports.html#event='+eid
                def login():
                    expect(loc('login')).to_be_visible();loc('username').fill(user);loc('password').fill(password);loc('login').get_by_role('button',name='ورود').click();expect(loc('work')).to_be_visible()
                def call(op,b=None,status=200):
                    r=page.evaluate("""async ({op,b})=>{const s=await fetch('api/session').then(r=>r.json());const r=await fetch('api/'+op,b===null?{}:{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':s.csrf},body:JSON.stringify(b)});return [r.status,await r.json()]}""",{'op':op,'b':b});assert r[0]==status,(op,r[0],status);return r[1]
                def shot(label,selector):
                    e=loc(selector);e.scroll_into_view_if_needed();assert e.evaluate('e=>{const r=e.getBoundingClientRect();return r.top<innerHeight&&r.bottom>0&&document.documentElement.scrollWidth<=innerWidth+1}')
                    f=evidence/('staff-reconcile-'+label+'.png');page.screenshot(path=str(f),animations='disabled');images.append({'name':f.name,'sha256':hashlib.sha256(f.read_bytes()).hexdigest()})
                def select_event(id):
                    loc('event').select_option(id);expect(loc('event')).to_have_value(id);expect(loc('report')).to_be_visible();expect(loc('event')).to_be_enabled()
                def open_case(case):
                    loc('payment-load').click();row=loc('payment-rows').locator('.payment-case').filter(has_text=case['reservation_id']);expect(row).to_have_count(1);row.get_by_role('button',name='جزئیات و یادداشت بررسی').click();expect(loc('payment-detail')).to_be_visible();expect(loc('payment-detail-title')).to_be_focused()
                def submit():
                    f=loc('payment-reconcile-form');expect(f).to_be_visible();expect(f.get_by_role('button',name='استعلام موردی درگاه')).to_be_enabled();f.locator('[name=reconcile_username]').fill(user);f.locator('[name=reconcile_password]').fill(password);f.get_by_role('button',name='استعلام موردی درگاه').click()
                def pending():return call('payment/reconcile-pending',{})
                def click_confirm(id):page.once('dialog',lambda d:d.accept());loc(id).click()
                page.goto(url);login();expect(loc('event')).to_have_value(eid);expect(loc('payment-worklist')).to_be_visible();assert call('session')['payment_poll'] is True
                start=datetime.now(ZoneInfo('Asia/Tehran'))+timedelta(days=5);call('manage/save',{'id':other,'version':0,'title':'رویداد مستقل پیگیری ۱۴۰','venue':'QA','starts_at':start.strftime('%Y-%m-%dT%H:%M'),'ends_at':(start+timedelta(hours=2)).strftime('%Y-%m-%dT%H:%M'),'capacity':2,'slug':'qa140-other','summary':'synthetic','price_irr':'125000'});page.reload();expect(loc('event')).to_have_value(eid);expect(loc('event')).to_be_enabled()
                aggregate=call('report/summary',{'event':eid})['online_payments'];cases=call('payment/worklist',{'event':eid,'filter':'attention','after':None,'limit':30})['rows'];a,b,c,d=cases[:4]
                matcher=re.compile(r'(?:/api/payment/reconcile(?:\?|$)|[?&]route=payment(?:%2[fF]|/)reconcile(?:&|$))')
                open_case(a)
                def drop_before(route):trace.append({'before':route.request.post_data_json['key']});route.abort('failed')
                page.route(matcher,drop_before);submit();expect(loc('payment-reconcile-fence')).to_be_visible();pa=pending();assert pa['outcome']=={'state':'armed'} and pa['pending']['key']==trace[-1]['before'] and calls()==[]
                shot('armed-390','payment-reconcile-panel');page.unroute(matcher);click_confirm('payment-reconcile-fence');expect(loc('payment-reconcile-panel')).to_be_hidden();assert pending()['pending'] is None and calls()==[];passed('abort before claim, durable fence, no provider call')
                open_case(a);captured=[]
                def drop_after(route):
                    key=route.request.post_data_json['key'];r=route.fetch(timeout=20000);assert r.status==200;captured.append({'key':key,'receipt':r.json()});route.abort('failed')
                page.route(matcher,drop_after);submit();expect(loc('payment-reconcile-ack')).to_be_visible();page.unroute(matcher);receipt=captured[0];assert calls()==[a['id']] and pending()['outcome']['receipt']==receipt['receipt'] and pending()['pending']['key']==receipt['key']
                successor=str(uuid.uuid4());successor_name='qa142-successor';successor_password='Synthetic successor manager 1425!'
                successor_hash=sp.check_output([*php,'-r','echo password_hash($argv[1],PASSWORD_ARGON2ID);',successor_password],env=env,text=True).strip()
                assert re.fullmatch(r'\$argon2id\$[A-Za-z0-9$=,/+.\-]+',successor_hash)
                sql(f"START TRANSACTION;INSERT INTO {db}.users VALUES('{successor}','installation','{successor_name}','{successor_hash}',1,1,UTC_TIMESTAMP(6));INSERT INTO {db}.user_roles SELECT '{successor}',id FROM {db}.roles WHERE name='installation-manager';INSERT INTO {db}.event_access VALUES('{successor}','{eid}');COMMIT;")
                # A committed receipt whose response was lost is discoverable by
                # another authorized account before origin acknowledges it.
                late_ctx=browser.new_context(ignore_https_errors=True,viewport={'width':390,'height':900})
                try:
                    late_ctx.route('**/*',lambda r:r.continue_() if r.request.url.startswith(origin+'/') else r.abort())
                    late=late_ctx.new_page();late.goto(url);expect(late.locator('#login')).to_be_visible()
                    late.locator('#username').fill(successor_name);late.locator('#password').fill(successor_password);late.locator('#login').get_by_role('button',name='ورود').click()
                    expect(late.locator('#payment-successor')).to_be_visible();expect(late.locator('#payment-successor-rows')).to_contain_text(user)
                    data=late.evaluate("""async event=>{const s=await fetch('api/session').then(r=>r.json());const r=await fetch('api/payment/reconcile-successor',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':s.csrf},body:JSON.stringify({event,after:null})});return [r.status,await r.json()]}""",eid)
                    assert data[0]==200
                    cases=[x for x in data[1]['items'] if x['pending']['key']==receipt['key']]
                    assert len(cases)==1 and cases[0]['origin']==actor and cases[0]['outcome']=={'state':'completed','receipt':receipt['receipt']}
                    assert cases[0]['context']['account']==user and cases[0]['context']['amount_irr']==receipt['receipt']['amount_irr'] and cases[0]['context']['reservation_status']=='confirmed'
                    assert set(cases[0]['context'])=={'account','booking_code','reservation_status','amount_irr'}
                    expect(late.locator('#payment-successor-rows')).to_contain_text(cases[0]['context']['booking_code'])
                    assert calls()==[a['id']]
                    f=evidence/'staff-reconcile-successor-receipt-390.png';late.locator('#payment-successor').scroll_into_view_if_needed();late.screenshot(path=str(f),animations='disabled');images.append({'name':f.name,'sha256':hashlib.sha256(f.read_bytes()).hexdigest()})
                    passed('successor reads exact committed lost-response receipt and scoped human context without additional provider call')
                finally:late_ctx.close()
                page.reload();expect(loc('payment-reconcile-ack')).to_be_visible();assert pending()['outcome']['receipt']==receipt['receipt'];select_event(other);expect(loc('payment-reconcile-ack')).to_be_visible();assert pending()['pending']['key']==receipt['key']
                loc('logout').click();expect(loc('login')).to_be_visible();login();expect(loc('payment-reconcile-ack')).to_be_visible();assert pending()['outcome']['receipt']==receipt['receipt'] and calls()==[a['id']];shot('committed-390','payment-reconcile-panel');passed('abort after commit, reload, event change and new login recover exact receipt without call')
                sql(f"START TRANSACTION;DELETE FROM {db}.event_access WHERE user_id='{actor}' AND event_id='{eid}';UPDATE {db}.users SET auth_epoch=auth_epoch+1 WHERE id='{actor}';COMMIT;")
                page.reload();expect(loc('login')).to_be_visible();login();expect(loc('payment-reconcile-panel')).to_be_visible();assert pending()=={'pending':None,'restricted':True,'outcome':None};expect(loc('payment-reconcile-context')).to_be_hidden();expect(loc('payment-reconcile-reference')).to_be_hidden();expect(loc('payment-reconcile-key')).to_have_text('');assert receipt['key'] not in loc('payment-reconcile-panel').inner_text();shot('restricted-390','payment-reconcile-panel')
                sql(f"START TRANSACTION;INSERT INTO {db}.event_access VALUES('{actor}','{eid}');UPDATE {db}.users SET auth_epoch=auth_epoch+1 WHERE id='{actor}';COMMIT;")
                page.reload();expect(loc('login')).to_be_visible();login();expect(loc('payment-reconcile-ack')).to_be_visible();assert pending()['outcome']['receipt']==receipt['receipt'];loc('payment-reconcile-ack').click();expect(loc('payment-reconcile-panel')).to_be_hidden();select_event(eid);passed('real epoch and scope revocation hide receipt; restoration reads exact same result')
                open_case(b);flag=fixture/'stop-intent';flag.write_text(b['id']);flag.chmod(0o644);submit()
                deadline=time.monotonic()+15
                while calls()!=[a['id'],b['id']] and time.monotonic()<deadline:page.wait_for_timeout(100)
                assert calls()==[a['id'],b['id']];stop();assert worker.poll() is not None;flag.unlink();launch();page.reload();expect(loc('payment-reconcile-defer')).to_be_visible();pb=pending();assert pb['outcome']=={'state':'unknown'} and pb['pending']['intent']==b['id'];expect(loc('payment-reconcile-fence')).to_be_hidden();shot('claimed-390','payment-reconcile-panel')
                click_confirm('payment-reconcile-defer');expect(loc('payment-deferred')).to_be_visible();expect(loc('payment-reconcile-panel')).to_be_hidden();assert pending()['pending'] is None and call('payment/reconcile-deferred',{'event':eid,'after':None})['items'][0]['outcome']=={'state':'unknown'};shot('deferred-390','payment-deferred-title');passed('actual isolated process stopped after claim; deferred UNKNOWN persists and no false receipt')
                open_case(b);expect(loc('payment-reconcile-form').get_by_role('button',name='استعلام موردی درگاه')).to_be_disabled();call('payment/reconcile-begin',{'event':eid,'intent':b['id'],'key':uuid.uuid4().hex,'resolve':False,'reason':''},409);assert calls()==[a['id'],b['id']]
                open_case(c);submit();expect(loc('payment-reconcile-ack')).to_be_visible();assert pending()['outcome']['state']=='completed';loc('payment-reconcile-ack').click();expect(loc('payment-reconcile-panel')).to_be_hidden();assert calls()==[a['id'],b['id'],c['id']];assert call('payment/reconcile-deferred',{'event':eid,'after':None})['items'][0]['pending']['key']==pb['pending']['key']
                assert int(call('report/summary',{'event':eid})['online_payments']['receipts_irr'])==int(aggregate['receipts_irr'])+250000
                assert sql(f"SELECT COUNT(*) FROM {db}.payment_entries WHERE reservation_id='{b['reservation_id']}'")=='0';assert sql(f"SELECT COUNT(*) FROM {db}.tickets WHERE reservation_id='{b['reservation_id']}'")=='0';assert sql(f"SELECT COUNT(*) FROM {db}.idempotency_records WHERE scope='staff-payment-operation' AND actor_key='{actor}' AND status='in_progress'")=='1'
                stored=page.evaluate('JSON.stringify([localStorage,sessionStorage])');assert password not in stored and pb['pending']['key'] not in stored and receipt['key'] not in stored
                page.set_viewport_size({'width':1440,'height':900});shot('deferred-1440','payment-deferred-title');passed('same case blocked, unrelated verification proceeds, exactly two credits and three synthetic calls')
                # A distinct original command remains in flight while an independent
                # native session of its authorized actor defers it. Return the
                # exact synthetic proof from that same process, not a second poll.
                native_origin='https://'+native_host;native_ctx=browser.new_context(ignore_https_errors=True,viewport={'width':390,'height':900})
                try:
                    native_ctx.route('**/*',lambda r:r.continue_() if r.request.url.startswith(native_origin+'/') else r.abort())
                    np=native_ctx.new_page();np.goto(native_origin+'/asset.php?name=reports.html#event='+eid)
                    np.locator('#username').fill(user);np.locator('#password').fill(password);np.locator('#login').get_by_role('button',name='ورود').click()
                    expect(np.locator('#event')).to_have_value(eid)
                    def native_call(op,body):
                        result=np.evaluate("""async ({op,body})=>{const s=await fetch('api/session').then(r=>r.json());const r=await fetch('api/'+op,{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':s.csrf},body:JSON.stringify(body)});return [r.status,await r.json()]}""",{'op':op,'body':body})
                        assert result[0]==200,(op,result[0]);return result[1]
                    wait=fixture/'wait-intent';release=fixture/'release-intent';wait.write_text(d['id']);wait.chmod(0o644)
                    open_case(d);submit()
                    deadline=time.monotonic()+10
                    while calls()!=[a['id'],b['id'],c['id'],d['id']] and time.monotonic()<deadline:page.wait_for_timeout(50)
                    assert calls()==[a['id'],b['id'],c['id'],d['id']]
                    pd=native_call('payment/reconcile-pending',{});assert pd['outcome']=={'state':'unknown'} and pd['pending']['intent']==d['id']
                    assert native_call('payment/reconcile-defer',{'key':pd['pending']['key']})=={'state':'unknown','deferred':True}
                    assert native_call('payment/reconcile-pending',{})['pending'] is None
                    assert sql(f"SELECT COUNT(*) FROM {db}.payment_entries WHERE reservation_id='{d['reservation_id']}'")=='0'
                    release.write_text(d['id']);release.chmod(0o644)
                    deadline=time.monotonic()+12
                    while sql(f"SELECT status FROM {db}.idempotency_records WHERE scope='staff-payment-operation' AND actor_key='{actor}' AND idem_key='{pd['pending']['key']}'")!='completed' and time.monotonic()<deadline:page.wait_for_timeout(100)
                    deferred=native_call('payment/reconcile-deferred',{'event':eid,'after':None})['items']
                    late=[x for x in deferred if x['pending']['key']==pd['pending']['key']]
                    assert len(late)==1 and late[0]['outcome']['state']=='completed'
                    late_receipt=late[0]['outcome']['receipt'];assert late_receipt=={'intent':d['id'],'reservation':d['reservation_id'],'amount_irr':'125000','state':'credited','review':False}
                    assert calls()==[a['id'],b['id'],c['id'],d['id']]
                    assert sql(f"SELECT COUNT(*) FROM {db}.payment_entries WHERE reservation_id='{d['reservation_id']}' AND kind='receipt'")=='1'
                    assert sql(f"SELECT COUNT(*) FROM {db}.tickets WHERE reservation_id='{d['reservation_id']}'")=='1'
                    passed('actual deferred live claim receives exact late proof and one credit without second provider call')
                finally:
                    native_ctx.close()
                    for name in ('wait-intent','release-intent'):
                        p=fixture/name
                        if p.is_file():p.unlink()
                # A different installation-manager may inspect the original claim
                # only in an authorized event, without taking ownership or calling the gateway.
                sql(f"START TRANSACTION;DELETE FROM {db}.event_access WHERE user_id='{actor}' AND event_id='{eid}';UPDATE {db}.users SET auth_epoch=auth_epoch+1 WHERE id='{actor}';COMMIT;")
                successor_ctx=browser.new_context(ignore_https_errors=True,viewport={'width':390,'height':900})
                try:
                    successor_ctx.route('**/*',lambda r:r.continue_() if r.request.url.startswith(origin+'/') else r.abort())
                    q=successor_ctx.new_page();q.goto(url);expect(q.locator('#login')).to_be_visible()
                    q.locator('#username').fill(successor_name);q.locator('#password').fill(successor_password);q.locator('#login').get_by_role('button',name='ورود').click()
                    expect(q.locator('#payment-successor')).to_be_visible();expect(q.locator('#payment-successor-rows')).to_contain_text(pb['pending']['key'])
                    def successor_call(op,body):
                        return q.evaluate("""async ({op,body})=>{const s=await fetch('api/session').then(r=>r.json());const r=await fetch('api/'+op,{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':s.csrf},body:JSON.stringify(body)});return [r.status,await r.json()]}""",{'op':op,'body':body})
                    res=successor_call('payment/reconcile-successor',{'event':eid,'after':None});assert res[0]==200
                    matches=[x for x in res[1]['items'] if x['pending']['key']==pb['pending']['key']]
                    assert len(matches)==1 and matches[0]['origin']==actor and matches[0]['pending']['intent']==b['id'] and matches[0]['outcome']=={'state':'unknown'}
                    assert matches[0]['context']['account']==user and matches[0]['context']['amount_irr']=='125000'
                    expect(q.locator('#payment-successor-rows')).to_contain_text(user);expect(q.locator('#payment-successor-rows')).to_contain_text(matches[0]['context']['booking_code'])
                    expect(q.locator('#payment-successor-rows')).to_contain_text('بدون شاهد قطعی نتیجه تغییر نمی‌کند')
                    assert successor_call('payment/reconcile-successor',{'event':other,'after':None})[0]==403
                    assert successor_call('payment/reconcile-begin',{'event':eid,'intent':b['id'],'key':uuid.uuid4().hex,'resolve':False,'reason':''})[0]==409
                    assert calls()==[a['id'],b['id'],c['id'],d['id']]
                    assert sql(f"SELECT COUNT(*) FROM {db}.idempotency_records WHERE scope='staff-payment-operation' AND actor_key='{actor}' AND idem_key='{pb['pending']['key']}' AND status='in_progress'")=='1'
                    f=evidence/'staff-reconcile-successor-390.png';q.locator('#payment-successor').scroll_into_view_if_needed();q.screenshot(path=str(f),animations='disabled');images.append({'name':f.name,'sha256':hashlib.sha256(f.read_bytes()).hexdigest()})
                    passed('authorized successor reads original UNKNOWN after origin revocation; forbidden event rejected and no extra provider calls')
                    completed=[x for x in res[1]['items'] if x['pending']['key']==pd['pending']['key']]
                    assert len(completed)==1 and completed[0]['origin']==actor and completed[0]['outcome']=={'state':'completed','receipt':late_receipt}
                    command={'event':eid,'origin':actor,'key':pd['pending']['key'],'receipt':late_receipt,'confirmed':True}
                    unknown=command|{'key':pb['pending']['key'],'receipt':late_receipt|{'intent':b['id'],'reservation':b['reservation_id']}}
                    assert successor_call('payment/reconcile-successor-ack',unknown)[0]==409
                    assert successor_call('payment/reconcile-successor-ack',command|{'event':other})[0]==403
                    assert successor_call('payment/reconcile-successor-ack',command|{'receipt':late_receipt|{'amount_irr':'1'}})[0]==409
                    financial_before=successor_call('report/summary',{'event':eid})[1]
                    card=q.locator('#payment-successor-rows article').filter(has_text=pd['pending']['key'])
                    expect(card.get_by_role('button',name='تأیید مشاهده رسید قطعی مدیر قبلی')).to_be_visible()
                    assert q.locator('#payment-successor-rows article').filter(has_text=pb['pending']['key']).get_by_role('button',name='تأیید مشاهده رسید قطعی مدیر قبلی').count()==0
                    f=evidence/'staff-reconcile-successor-late-390.png';card.scroll_into_view_if_needed();q.screenshot(path=str(f),animations='disabled');images.append({'name':f.name,'sha256':hashlib.sha256(f.read_bytes()).hexdigest()})
                    q.once('dialog',lambda dialog:dialog.accept())
                    with q.expect_response(lambda r:r.request.method=='POST' and (urllib.parse.urlsplit(r.url).path.endswith('/api/payment/reconcile-successor-ack') or urllib.parse.parse_qs(urllib.parse.urlsplit(r.url).query).get('route') == ['payment/reconcile-successor-ack'])) as ack:
                        card.get_by_role('button',name='تأیید مشاهده رسید قطعی مدیر قبلی').click()
                    assert ack.value.status==200;acknowledged=ack.value.json()
                    assert acknowledged['event']==eid and acknowledged['origin']==actor and acknowledged['key']==command['key'] and acknowledged['receipt']==late_receipt and acknowledged['reviewed_by']==successor
                    expect(q.locator('#note')).to_contain_text('ثبت مشاهده همین رسید قطعی تأیید شد')
                    assert successor_call('payment/reconcile-successor-ack',command)==[200,acknowledged]
                    expect(q.locator('#payment-successor-rows')).not_to_contain_text(pd['pending']['key'])
                    expect(q.locator('#payment-successor-rows')).to_contain_text(pb['pending']['key'])
                    financial_after=successor_call('report/summary',{'event':eid})[1]
                    assert {k:v for k,v in financial_after.items() if k!='as_of'}=={k:v for k,v in financial_before.items() if k!='as_of'}
                    assert sql(f"SELECT COUNT(*) FROM {db}.idempotency_records WHERE scope='staff-payment-pending' AND actor_key='{actor}' AND idem_key='{pd['pending']['key']}' AND status='completed'")=='1'
                    assert sql(f"SELECT COUNT(*) FROM {db}.idempotency_records WHERE scope='staff-payment-operation' AND actor_key='{actor}' AND idem_key='{pd['pending']['key']}' AND status='completed'")=='1'
                    assert sql(f"SELECT COUNT(*) FROM {db}.idempotency_records WHERE scope='staff-payment-successor-review' AND actor_key='{actor}' AND idem_key='{pd['pending']['key']}' AND status='completed'")=='1'
                    assert sql(f"SELECT COUNT(*) FROM {db}.audit_events WHERE actor_id='{successor}' AND action='payment.staff_receipt_successor_reviewed'")=='1'
                    assert calls()==[a['id'],b['id'],c['id'],d['id']] and int(financial_after['online_payments']['receipts_irr'])==int(aggregate['receipts_irr'])+375000
                    f=evidence/'staff-reconcile-successor-ack-390.png';q.locator('#note').scroll_into_view_if_needed();q.screenshot(path=str(f),animations='disabled');images.append({'name':f.name,'sha256':hashlib.sha256(f.read_bytes()).hexdigest()})
                    passed('authorized successor acknowledges only exact late credited receipt with durable replay and audit; UNKNOWN and money unchanged')
                finally:successor_ctx.close()
            except BaseException:
                log.flush();log.seek(0);print('QA140 isolated worker tail',log.read()[-4000:],flush=True);raise
            finally:
                if ctx:ctx.close()
                stop();server.shutdown();server.server_close();thread.join(timeout=3)
    return {'checks':checks,'visual':images,'provider_calls':4,'real_provider_calls':0,'scope':'exact installed v7 UI and business classes; isolated QA PortableWeb composition with synthetic transport; no live qualification','production_authorized':False}
