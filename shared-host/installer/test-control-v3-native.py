"""Native fresh control V3 qualification; existing factory and disposable fixtures only."""
import hashlib,http.client,json,os,re,ssl,subprocess,sys,time,urllib.parse,zipfile
from pathlib import Path
from test_standalone_v3 import exercise
from control_first_qa import fixture,project,reduce_fixture,recovery_roundtrip
from private_crm_qualification import signed_zip, TRUST
from playwright.sync_api import sync_playwright,expect
import base64,tempfile
assert os.environ.get('GITHUB_ACTIONS')=='true' and os.environ.get('SOKNA_DISPOSABLE_DB')=='YES'
package,inventory,mount,report=map(lambda x:Path(x).resolve(),sys.argv[1:]); port=int(os.environ['SOKNA_LS_PORT']);dbcontainer='sokna-ls-db';doc=mount/'html';checks=[];identity={}
def docker(*args):return subprocess.check_output(['docker',*args],text=True).strip()
engine=os.environ['SOKNA_LS_DB_ENGINE'];assert engine in ('mysql','mariadb')
def sql(q):return docker('exec',dbcontainer,engine,'-uroot','-pdisposable-root-only','-N','-B','-e',q)
def browser_admission_fixture(db,cfg,event):
 # Deliberately open only the disposable browser event's test window after closed-state checks.
 assert os.environ.get('GITHUB_ACTIONS')=='true' and os.environ.get('SOKNA_DISPOSABLE_DB')=='YES'
 assert db=='sz_ls_browser' and cfg['db_name']==db and cfg['db_host']==dbcontainer and cfg['db_user']=='sz_qa'
 assert re.fullmatch(r'[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}',event)
 q=f"UPDATE events SET admission_from=UTC_TIMESTAMP(6)-INTERVAL 1 MINUTE WHERE id='{event}' AND starts_at>UTC_TIMESTAMP(6) AND admission_to>UTC_TIMESTAMP(6);SELECT ROW_COUNT();"
 result=docker('exec',dbcontainer,'mariadb','--protocol=tcp','-h127.0.0.1','-usz_qa','-pdisposable-ci-only','-N','-B',db,'-e',q)
 assert result=='1','disposable browser event window not prepared'
def check(n,v):
 if not v:raise AssertionError(n)
 checks.append(n);print('PASS '+n,flush=True)
def tablecount(db):return int(sql(f"SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='{db}'"))
def root(web):return mount/('sokna-events-private-'+hashlib.sha256(('/var/www/vhosts/localhost/'+web.relative_to(mount).as_posix()).encode()).hexdigest()[:24])
def fields(db):return {'mode':'install','db_host':'sokna-ls-db','db_port':'3306','db_name':db,'db_user':'sz_qa','db_password':'disposable-ci-only','admin_user':'qa-manager','admin_password':'Synthetic manager password 1405!','brand':'رویدادهای آزمایشی سکنا'}
def extract(dest,archive=package):
 dest.mkdir(parents=True,exist_ok=True)
 with zipfile.ZipFile(archive) as z:z.extractall(dest)
 for p in (dest,*dest.rglob('*')):os.chown(p,1000,1000);p.chmod(0o755 if p.is_dir() else 0o644)
ctx=ssl._create_unverified_context() # disposable vendor self-signed certificate only
origin=f'https://localhost:{port}'
def request(host,path,fields=None,extra=None,jsonbody=None,files=None):
 headers={'Host':f'{host}:{port}','Origin':origin};headers.update(extra or {});body=None
 if files is not None:
  bd='sokna-ls-media-fixture-boundary';parts=[]
  for k,v in (fields or {}).items():parts+=[f'--{bd}\r\nContent-Disposition: form-data; name="{k}"\r\n\r\n{v}\r\n'.encode()]
  for k,(n,b) in files.items():parts+=[f'--{bd}\r\nContent-Disposition: form-data; name="{k}"; filename="{n}"\r\nContent-Type: application/octet-stream\r\n\r\n'.encode()+b+b'\r\n']
  body=b''.join(parts)+f'--{bd}--\r\n'.encode();headers['Content-Type']='multipart/form-data; boundary='+bd
 elif jsonbody is not None:body=json.dumps(jsonbody).encode();headers['Content-Type']='application/json'
 elif fields is not None:body=urllib.parse.urlencode(fields).encode();headers['Content-Type']='application/x-www-form-urlencoded'
 c=http.client.HTTPSConnection('127.0.0.1',port,context=ctx,timeout=45)
 try:c.request('POST' if body is not None else 'GET',path,body=body,headers=headers);r=c.getresponse();return r.status,r.read(),r.headers
 finally:c.close()

result=None;error=None;visual=[];child_sha=None;reduction_sha=None;recovery_evidence=None
try:
 raw=package.read_bytes();inv=json.loads(inventory.read_text());_,om,inner,im=signed_zip(raw)
 assert hashlib.sha256(raw).hexdigest()==inv['package_sha256'] and inv['source_commit']==om['source_commit']==im['source_commit']==os.environ['GITHUB_SHA']
 assert inv['control_profile']==om['control_profile']==im['control_profile']=='versioned-v3' and inv['schema_tables']==om['schema_tables']==33 and im['factory_profile']=='disposable-ci-v1'
 assert hashlib.sha256(base64.b64decode(inner['private/release-trust.pub'])).hexdigest()!=TRUST
 assert inner['private/control/ControlAnchor.php']==(Path(__file__).parent.parent/'update/ControlAnchorV3.php').read_bytes()
 for _ in range(90):
  try:
   if request('localhost','/setup.php?diagnostic=1')[0]==200:break
  except OSError:pass
  time.sleep(1)
 else:raise RuntimeError('Native LiteSpeed HTTPS not ready')
 st,raw,headers=request('localhost','/setup.php?diagnostic=1');d=json.loads(raw);identity={'sapi':d['sapi'],'php':d['php'],'server':headers.get('Server','')}
 check('Native PHP LiteSpeed SAPI, PHP 8.3 and actual TLS web response',st==200 and d['sapi']=='litespeed' and d['php'].startswith('8.3.') and 'litespeed' in identity['server'].lower())
 for _ in range(60):
  try:sql('SELECT 1');break
  except subprocess.CalledProcessError:time.sleep(1)
 else:raise RuntimeError('database unavailable')
 sql("CREATE USER 'sz_qa'@'%' IDENTIFIED BY 'disposable-ci-only';CREATE DATABASE sz_control3_root CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;CREATE DATABASE sz_control3_nested CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;GRANT ALL ON sz_control3_root.* TO 'sz_qa'@'%';GRANT ALL ON sz_control3_nested.* TO 'sz_qa'@'%';")
 result=exercise(package,inventory,[('localhost','',doc,'sz_control3_root','direct')],request,fields,tablecount,root,check)
 def verify(web,db):
  private=root(web);cs=json.loads((private/'control-state.json').read_text());cb=json.loads((private/'control-baseline.json').read_text())
  check(db+' fresh control format3 sequence0, 33 tables',tablecount(db)==33 and cs['format']==cb['format']==3 and cs['sequence']==0 and cs['phase']=='ready' and cs['active']==hashlib.sha256((private/'control-baseline.json').read_bytes()).hexdigest())
  check(db+' exact signed anchor and gateway persisted',(private/'control/ControlAnchor.php').read_bytes()==inner['private/control/ControlAnchor.php'] and (web/'routine-update.php').read_bytes()==inner['web/routine-update.php'])
 verify(doc,'sz_control3_root')
 nested=doc/'nested';extract(nested)
 with tempfile.TemporaryDirectory(prefix='control3-native-ci-') as name:
  d=Path(name);key=d/'signer.bin'
  with zipfile.ZipFile(os.environ['SOKNA_QA_FIXTURE_KEYS']) as z:key.write_bytes(z.read('OFFLINE-ONLY/ed25519-secret.key'));recovery=z.read('update-recovery-key.txt').decode()
  key.chmod(0o600);assert key.read_bytes()[:32]==hashlib.sha256(('sokna-zip-disposable-fixture-v1:'+os.environ['GITHUB_SHA']).encode()).digest()
  for n,b in inner.items():
   if any(n.startswith('private/'+k+'/') for k in ('core','ui','engine')) and not n.endswith('/'):
    f=d/n[8:];f.parent.mkdir(parents=True,exist_ok=True);f.write_bytes(b)
  src=im['product_version'];a=src.split('.');target='.'.join(a[:2]+[str(int(a[2])+1)])
  f=d/'core/Installer.php';b=f.read_bytes();old=("PRODUCT_VERSION='"+src+"'").encode();assert b.count(old)==1;f.write_bytes(b.replace(old,("PRODUCT_VERSION='"+target+"'").encode()))
  with sync_playwright() as p:
   browser=p.chromium.launch(headless=True,args=['--no-sandbox']);ctx=browser.new_context(ignore_https_errors=True,viewport={'width':390,'height':900})
   page=ctx.new_page();page.set_default_timeout(30000);errors=[];page.on('pageerror',lambda e:errors.append(str(e)))
   url=origin+'/nested/';page.goto(url+'setup.php');expect(page.locator('body')).to_have_attribute('data-ready','1');expect(page.locator('[data-step="2"]')).to_be_visible()
   expect(page.locator('body')).to_have_attribute('data-schema-tables',str(om['schema_tables']))
   cfg=fields('sz_control3_nested');assert tablecount('sz_control3_nested')==0 and not root(nested).exists()
   for n in ('db_host','db_port','db_name','db_user','db_password'):page.locator(f'[name="{n}"]').fill(cfg[n])
   page.locator('#db-test').click();expect(page.locator('#db-result')).to_have_class('notice success');assert tablecount('sz_control3_nested')==0
   page.locator('#next').click()
   for n in ('brand','admin_user','admin_password'):page.locator(f'[name="{n}"]').fill(cfg[n])
   page.locator('#next').click()
   with page.expect_response(lambda r:r.url==url+'setup.php' and r.request.method=='POST' and 'mode=install' in (r.request.post_data or ''),timeout=90000) as response:
    page.locator('#install-submit').click()
   response=response.value;answer=response.json()
   print('Install receipt (redacted): '+json.dumps({'http':response.status,'installed':answer.get('installed'),'tables':answer.get('tables'),'code':answer.get('code'),'db_tables':tablecount('sz_control3_nested')}),flush=True)
   check('nested browser install response matches exact signed schema',response.ok and answer.get('installed') is True and answer.get('tables')==om['schema_tables'])
   verify(nested,'sz_control3_nested')
   expect(page.locator('#enter')).to_be_visible(timeout=90000)
   check('nested browser accepts verified table count and exposes manager entry',page.locator('#client-error').is_hidden())
   def shot(name):
    page.evaluate('async()=>{await document.fonts.ready;await new Promise(r=>requestAnimationFrame(()=>requestAnimationFrame(r)));}')
    assert page.evaluate('document.documentElement.dir==="rtl"&&document.documentElement.scrollWidth<=innerWidth+1')
    f=report.parent/(name+'.png');page.screenshot(path=str(f),animations='disabled',full_page=True);visual.append({'name':f.name,'sha256':hashlib.sha256(f.read_bytes()).hexdigest()})
   shot('fresh-installed')
   page.locator('#enter').click();expect(page.locator('#login')).to_be_visible();page.locator('#username').fill(cfg['admin_user']);page.locator('#password').fill(cfg['admin_password']);page.locator('#login button').click();expect(page.locator('body')).to_have_class(re.compile(r'\bproduct-auth\b'))
   page.goto(url+'asset.php?name=maintenance.html');expect(page.locator('#routine-link')).to_be_visible();page.locator('#routine-link').click()
   expect(page.locator('#archive')).to_be_enabled();expect(page.locator('#current')).to_have_text(src);expect(page.locator('#environment')).to_contain_text('PHP 8.3.');expect(page.locator('#historical-bridge')).to_be_hidden()
   check('actual manager maintenance without bridge or recovery key',page.locator('[name=recovery_key]').count()==0);shot('routine-ready')
   expect(page.locator('#routine-technical')).not_to_have_attribute('open','');expect(page.locator('#control-version')).to_be_hidden();expect(page.locator('#independent-report')).to_have_count(0)
   page.locator('#routine-technical summary').click();check('ordinary manager can inspect exact selected maintenance control identity on demand',page.locator('#control-version').is_visible() and 'نسل کنترل 3، توالی 0' in page.locator('#control-version').inner_text());page.locator('#routine-technical summary').click()
   # An ordinary manager visit is sufficient for the due private backup worker.
   assert ctx.request.get(url+'api.php?route=session').ok
   worker=root(nested)/'backup-worker.json'
   for _ in range(90):
    if worker.is_file() and json.loads(worker.read_text()).get('status') in ('completed','not_due'):break
    time.sleep(1)
   check('authenticated request triggers automatic verified backup',worker.is_file() and json.loads(worker.read_text()).get('status') in ('completed','not_due') and bool(list((root(nested)/'backups').glob('*.skb'))))
   check('ordinary manager cookie cannot authorize independent maintenance',ctx.request.get(url+'update.php?status=1').status==401)
   page.goto(url+'update.php');expect(page.locator('[name=recovery_key]')).to_be_visible();shot('independent-login')
   page.locator('[name=recovery_key]').fill(recovery);page.locator('form button').click();expect(page.locator('#archive')).to_be_enabled();expect(page.locator('#routine-technical')).to_be_visible();expect(page.locator('#control-version')).to_be_hidden()
   page.locator('#routine-technical summary').click();expect(page.locator('#control-version')).to_be_visible();page.locator('#routine-technical summary').click()
   check('independent one-time login grants actual automatic routine',page.locator('[name=recovery_key]').count()==0);shot('independent-ready')
   # Download the actual authenticated fixed report without navigating through the specialist page.
   expect(page.locator('#independent-report button')).to_be_enabled();prior_url=page.url;prior_pointer=(root(nested)/'release-state.json').read_bytes()
   with page.expect_download(timeout=60000) as downloaded:page.locator('#independent-report button').click()
   dl=downloaded.value;report_bytes=Path(dl.path()).read_bytes();report_data=json.loads(report_bytes)
   check('independent routine downloads real sanitized report in one action using current independent session',dl.suggested_filename=='sokna-events-support.json' and report_data['format']=='sokna-events-support-v1' and report_data['control']['control_sequence']==0 and page.url==prior_url and (root(nested)/'release-state.json').read_bytes()==prior_pointer and page.locator('[name=recovery_key]').count()==0)
   check('independent report omits credentials and customer records',all(x not in report_bytes.lower() for x in (b'password',b'api_key',b'recovery_key',b'ticket_token',b'reservation_id')))
   # A real business transaction in the installed app (disposable native fixture).
   fx=Path(__file__).parent.parent/'seating/fixed-upgrade-fixture.php'
   subprocess.run(['docker','cp',str(fx),'sokna-ls-web:/tmp/control-first-business.php'],check=True)
   seed=json.loads(docker('exec','-e','GITHUB_ACTIONS=true','-e','SOKNA_DISPOSABLE_DB=YES','sokna-ls-web','/usr/local/lsws/lsphp83/bin/php','/tmp/control-first-business.php','ga','/var/www/vhosts/localhost/'+root(nested).name))
   check('real installed reservation, cash payment and issued ticket',bool(seed['reservation']) and int(sql('SELECT COUNT(*) FROM sz_control3_nested.tickets'))>0)
   original=project(sql,'sz_control3_nested');initial=(root(nested)/'release-state.json').read_bytes()
   child,standalone,finalfp,fingerprint,originfp=fixture(d,key,inner,root(nested),sql,check,engine,os.environ['SOKNA_LS_DB_PORT'],'sz_control3_nested')
   child_sha=hashlib.sha256(child.read_bytes()).hexdigest()
   page.locator('#archive').set_input_files(str(standalone));expect(page.locator('#error')).to_be_visible();expect(page.locator('#confirmation')).to_be_hidden()
   check('initial control rejects unknown grammar without modifying source',(root(nested)/'release-state.json').read_bytes()==initial and fingerprint('sz_control3_nested')==originfp and not (root(nested)/'routine-cumulative.json').exists())
   page.locator('#archive').set_input_files({'name':'invalid.zip','mimeType':'application/zip','buffer':b'invalid archive'});expect(page.locator('#error')).to_be_visible();expect(page.locator('#confirmation')).to_be_hidden()
   check('invalid archive rejected before confirmation',json.loads((root(nested)/'release-state.json').read_text())['current']=='baseline')
   # DevTools/Playwright can omit the file-backed portions of multipart bodies.
   # Observe the actual native fetch FormData before serialization, WITHOUT replacing
   # the payload or the response. Independently bind the bytes at the real server.
   page.evaluate("""()=>{const native=window.fetch;const records=[];window.__qaRoutinePosts=records;
    window.fetch=function(input,opts){if(opts?.method==='POST'&&new URL(input,location.href).pathname.endsWith('/update.php')&&opts.body instanceof FormData){const form=opts.body,files=form.getAll('archive');records.push({action:form.get('action'),phase:form.get('phase'),archive_count:files.length,archive_size:files.length===1&&files[0] instanceof File?files[0].size:null,keys:Array.from(form.keys()).sort()});}return native.apply(this,arguments);};}""")
   page.locator('#archive').set_input_files(str(child));expect(page.locator('#start')).to_be_enabled();expect(page.locator('#target')).to_have_text(target);shot('routine-confirm')
   preview=root(nested)/'routine-preview.zip';meta=json.loads((root(nested)/'routine-preview.json').read_text())
   check('actual browser inspect stored byte-exact archive once',preview.is_file() and hashlib.sha256(preview.read_bytes()).hexdigest()==child_sha==meta['archive_sha256'])
   page.locator('#start').click();expect(page.locator('#status')).to_have_text('نسخه جدید فعال شد و بررسی سلامت موفق بود.',timeout=90000);expect(page.locator('#current')).to_have_text(target);expect(page.locator('#current-release')).to_have_text('qa-control-first-2');expect(page.locator('#return-app')).to_be_visible()
   posts=page.evaluate('window.__qaRoutinePosts');print('Browser native FormData receipt (no credentials or file bytes): '+json.dumps(posts),flush=True)
   uploads=[x for x in posts if x['archive_count']];starts=[x for x in posts if x['action']=='start']
   check('single archive upload, start without second upload',len(uploads)==len(starts)==1 and uploads[0]['action']=='inspect' and uploads[0]['archive_count']==1 and uploads[0]['archive_size']==child.stat().st_size and starts[0]['archive_count']==0 and starts[0]['keys']==['action','archive_sha256','confirmed','release'])
   check('server discarded preview only after confirmed admission',not preview.exists() and not (root(nested)/'routine-preview.json').exists())
   rs=json.loads((root(nested)/'release-state.json').read_text());check('actual control-first two-migration update ready',rs['current']=='qa-control-first-2' and rs['phase']=='ready' and tablecount('sz_control3_nested')==35 and fingerprint('sz_control3_nested')==finalfp and json.loads((root(nested)/'control-state.json').read_text())['sequence']==1)
   next_phases=[x['phase'] for x in posts if x['action']=='next'];check('control stage prepare and probe precede all migration actions',next_phases[:3]==['control-stage','control-prepare','control-probe'] and 'chain-stage-0' in next_phases and 'chain-stage-1' in next_phases)
   check('all original durable business rows preserved',project(sql,'sz_control3_nested')==original);shot('routine-complete')
   # A distinct future migration: actually transfer a populated extension
   # table, reduce the schema, and restore the target encrypted backup.
   reduced,after,target_schema=reduce_fixture(d,key,sql,check,fingerprint,engine);reduction_sha=hashlib.sha256(reduced.read_bytes()).hexdigest()
   page.locator('#another').click();expect(page.locator('#archive')).to_be_visible();page.evaluate('window.__qaRoutinePosts.length=0');page.locator('#archive').set_input_files(str(reduced));expect(page.locator('#confirmation')).to_be_visible();expect(page.locator('#start')).to_be_enabled()
   check('reduction preview bound to exact bytes',hashlib.sha256((root(nested)/'routine-preview.zip').read_bytes()).hexdigest()==reduction_sha)
   page.locator('#start').click();expect(page.locator('#status')).to_have_text('نسخه جدید فعال شد و بررسی سلامت موفق بود.',timeout=90000);expect(page.locator('#current-release')).to_have_text('qa-control-first-reduced')
   posts2=page.evaluate('window.__qaRoutinePosts');check('reduction uses one upload and one confirmation',len([x for x in posts2 if x['archive_count']])==1 and len([x for x in posts2 if x['action']=='start' and x['archive_count']==0])==1)
   check('actual table count reduced and transferred value exact',tablecount('sz_control3_nested')==34 and fingerprint('sz_control3_nested')==after and sql("SELECT memo FROM sz_control3_nested.ext_second WHERE id='00000000-0000-4000-8000-000000000001'")=='retained annotation' and not (root(nested)/'migration-journal.json').exists())
   check('reduction preserves all durable business rows',project(sql,'sz_control3_nested')==original)
   recovery_evidence=recovery_roundtrip(d,root(nested),sql,check,engine,fingerprint,target_schema,os.environ['SOKNA_QA_FIXTURE_KEYS']);shot('routine-reduced')
   # The same independent session also supports signed standalone control and fixed fallback.
   private=root(nested);st=json.loads((private/'control-state.json').read_text());app=json.loads((private/'release-state.json').read_text());control=d/'candidate-control'
   dispatch=control/'Dispatch.php';dispatch.write_text(dispatch.read_text().replace('نگهداری مستقل','نگهداری مستقل آزمایشی'))
   origins=d/'origins2.json';origins.write_text(json.dumps([{'predecessor':st['active'],'schema':app['schema'],'release':app['current'],'db':fingerprint('sz_control3_nested')}],separators=(',',':')))
   standalone_control=d/'standalone-control.zip';subprocess.run(['php8.3',str(Path(__file__).parent.parent/'update/build-control.php'),'--protocol-v3',str(control),'2',str(origins),str(key),str(standalone_control)],check=True)
   page.goto(url+'update.php?rescue=1');expect(page.locator('#control-zip')).to_be_visible();page.locator('#control-zip').set_input_files(str(standalone_control));page.locator('#control-confirm').click()
   expect(page.locator('#rescue-state')).to_contain_text('نسل کنترل 3، توالی 2',timeout=90000);check('standalone control automatically selects signed successor',json.loads((private/'control-state.json').read_text())['sequence']==2)
   page.goto(url+'update.php');expect(page.locator('h1')).to_have_text('نگهداری مستقل آزمایشی');shot('independent-engine-updated')
   active=private/'control-releases'/json.loads((private/'control-state.json').read_text())['active'];(active/'Dispatch.php').write_bytes(b'<?php // disposable deliberate corruption')
   page.goto(url+'update.php');expect(page.locator('#rescue-state')).to_contain_text('نامعتبر');shot('independent-fallback')
   with page.expect_download() as downloaded:page.get_by_role('button',name='دریافت گزارش پالایش‌شده پشتیبانی').click()
   support=json.loads(downloaded.value.path().read_bytes());check('independent support report safe during control corruption',support['control']['control_files_verified'] is False and support['database']['reachable'] is True and not any(x in json.dumps(support) for x in (recovery,'disposable-ci-only',str(private))))
   # On this disposable fixture only, disconnect the actual database. The fixed report must remain available without product/control code or SQL.
   docker('stop',dbcontainer)
   try:
    with page.expect_download(timeout=30000) as downloaded:page.get_by_role('button',name='دریافت گزارش پالایش‌شده پشتیبانی').click()
    offline=json.loads(downloaded.value.path().read_bytes());check('authenticated independent report remains available with broken control and database offline',offline['control']['control_files_verified'] is False and offline['database']['reachable'] is False and offline['database']['contract_verified'] is False and offline['database']['fingerprint'] is None and not any(x in json.dumps(offline) for x in (recovery,'disposable-ci-only',str(private))))
   finally:
    docker('start',dbcontainer)
    for _ in range(60):
     try:
      if sql('SELECT 1')=='1':break
     except subprocess.CalledProcessError:pass
     time.sleep(1)
    else:raise RuntimeError('disposable database did not restart')
   check('offline diagnostic does not change durable business rows',project(sql,'sz_control3_nested')==original)
   page.goto(url+'emergency.php');expect(page.locator('[name=csrf]')).to_be_attached();check('emergency export reuses independent session',page.locator('[name=recovery_key]').count()==0)
   page.locator('[name=mode]').select_option('control');page.locator('[name=backup_password]').fill('Synthetic archive password 1405!')
   with page.expect_download(timeout=90000) as downloaded:page.get_by_role('button',name='دریافت فایل رمزنگاری‌شده').click()
   check('actual encrypted emergency download with broken control',downloaded.value.path().stat().st_size>1000)
   page.goto(url+'update.php?rescue=1');expect(page.locator('#control-rollback')).to_be_visible();page.once('dialog',lambda dialog:dialog.accept());page.locator('#control-rollback').click();expect(page.locator('#rescue-state')).to_contain_text('نسل کنترل 3، توالی 1',timeout=90000)
   state=json.loads((private/'control-state.json').read_text());check('compatible control rollback preserves high water and durable data',state['sequence']==1 and state['high_water']==2 and project(sql,'sz_control3_nested')==original)
   page.goto(url+'update.php');expect(page.locator('#independent-exit button')).to_be_enabled();page.locator('#independent-exit button').click();expect(page.locator('[name=recovery_key]')).to_be_visible()
   check('independent routine logout terminates rescue session without changing product',ctx.request.get(url+'update.php?status=1').status==401 and project(sql,'sz_control3_nested')==original)
   check('no uncaught JavaScript errors',not errors);ctx.close();browser.close()
 check('nested install and code update preserve parent',tablecount('sz_control3_root')==33 and json.loads((root(doc)/'release-state.json').read_text())['current']=='baseline')
 check('exact synthetic package bytes unchanged',hashlib.sha256(package.read_bytes()).hexdigest()==inv['package_sha256'])
except BaseException as exc:
 error=type(exc).__name__+': '+str(exc)[:500];raise
finally:
 report.write_text(json.dumps({'classification':'FRESH_CONTROL_V3_NATIVE_QA_PASS' if error is None else 'FRESH_CONTROL_V3_NATIVE_QA_FAIL','source_commit':os.environ['GITHUB_SHA'],'package_sha256':hashlib.sha256(package.read_bytes()).hexdigest(),'control_profile':'versioned-v3','schema_tables':33,'runtime':identity,'engine':engine,'child_sha256':child_sha,'reduction_sha256':reduction_sha,'recovery_evidence':recovery_evidence,'checks':checks,'visual':visual,'error':error,'production_authorized':False},indent=2))
