#!/usr/bin/env python3
"""UPD08: only the missing MySQL browser checkpoint witness; no new package factory."""
import hashlib,http.client,json,os,pwd,shutil,socket,ssl,subprocess as sp,sys,tempfile,time,urllib.parse,zipfile
from pathlib import Path
from playwright.sync_api import sync_playwright,expect
assert os.environ.get('GITHUB_ACTIONS')=='true' and os.environ.get('SOKNA_DISPOSABLE_DB')=='YES' and os.geteuid()==0
SOURCE='2e26bfd49b729b68f4dc188b2cb069c61ba9a25a'
inp,repo,out=map(lambda x:Path(x).resolve(),sys.argv[1:]);out.mkdir(parents=True,exist_ok=True)
sha=lambda b:hashlib.sha256(b).hexdigest()
v6=inp/'setup-media-v3.zip';v7=inp/'setup-crm-v3.zip'
assert sha(v6.read_bytes())=='8f92f5d107be3816e5d2b76543fdcac94a68a70465e62eb284a2f9807ab40744'
assert sha(v7.read_bytes())=='d265550973ac8279acc01fc03be131f090d8e6ef1f683293dcf105fefd2b8c34'
assert all(json.loads((inp/n).read_text())['source_commit']==SOURCE for n in ('inventory-media-v3.json','inventory-crm-v3.json'))
assert sp.check_output(['git','-c','safe.directory='+str(repo),'-C',str(repo),'rev-parse','HEAD'],text=True).strip()==SOURCE
dbport=int(os.environ['DB_PORT']);assert 1024<dbport<65536
php=['php','-d','display_errors=0','-d','log_errors=1','-d','upload_max_filesize=32M','-d','post_max_size=34M']
mysql=['mysql','--protocol=TCP','-h127.0.0.1','-P'+str(dbport),'-uroot','-pdisposable-root-only','-N','-B']
def sql(q):return sp.check_output(mysql+['-e',q],text=True).strip()
db='sz_upd08_browser';scratch='sz_upd08_scratch'
engine=sql('SELECT VERSION()');assert engine.startswith('8.0.') and 'MariaDB' not in engine
assert sql('SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME IN ("'+db+'","'+scratch+'")')=='0'
sql("CREATE DATABASE "+db+" CHARACTER SET utf8mb4 COLLATE utf8mb4_bin;CREATE DATABASE "+scratch+" CHARACTER SET utf8mb4 COLLATE utf8mb4_bin;CREATE USER 'sz_qa'@'%' IDENTIFIED BY 'disposable-ci-only';GRANT ALL ON "+db+".* TO 'sz_qa'@'%';GRANT ALL ON "+scratch+".* TO 'sz_qa'@'%';")
def count():return int(sql("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='"+db+"'"))
def rows():
 return {t:sha(sql('SELECT * FROM '+db+'.'+t).encode()) for t in ('events','reservations','tickets','payment_entries','event_access')}
def port():
 with socket.socket() as s:s.bind(('127.0.0.1',0));return s.getsockname()[1]
def listen(p,proc):
 for _ in range(100):
  assert proc.poll() is None
  try:
   with socket.create_connection(('127.0.0.1',p),timeout=.2):return
  except OSError:time.sleep(.1)
 raise AssertionError('fixture listener did not start')
u=pwd.getpwnam('www-data');checks=[];visual=[]
def check(n,ok):
 assert ok,n
 checks.append(n);print('PASS '+n,flush=True)
with tempfile.TemporaryDirectory(prefix='sokna-upd08-',dir='/home') as hh,tempfile.TemporaryDirectory(prefix='sokna-upd08-') as ww:
 home=Path(hh);work=Path(ww);os.chown(home,u.pw_uid,u.pw_gid);home.chmod(0o700);work.chmod(0o755)
 web=home/'site';web.mkdir();z=zipfile.ZipFile(v6);assert z.testzip() is None;z.extractall(web)
 for p in (web,*web.rglob('*')):os.chown(p,u.pw_uid,u.pw_gid);p.chmod(0o755 if p.is_dir() else 0o644)
 root=home/('sokna-events-private-'+sha(str(web).encode())[:24]);hp,bp=port(),port();assert hp!=bp
 host='upd08.qa.invalid';origin=f'https://{host}:{hp}'
 router=work/'router.php'
 router.write_text(r"""<?php
$doc=realpath(getenv('QA_DOC'));$path=explode('?',$_SERVER['REQUEST_URI'],2)[0];$file=realpath('/'.ltrim($path,'/'));
if(!$file||!str_starts_with($file,$doc.'/')||!str_ends_with($file,'.php')||($_SERVER['REMOTE_ADDR']??'')!=='127.0.0.1'||!preg_match('~^[A-Z]+ (/[^\x00-\x20]*) HTTP/[0-9.]+$~D',$_SERVER['HTTP_X_SOKNA_QA_ORIGINAL']??'',$m)){http_response_code(404);exit;}
$_SERVER['DOCUMENT_ROOT']=$doc;$_SERVER['SCRIPT_FILENAME']=$file;$_SERVER['SCRIPT_NAME']=substr($file,strlen($doc));$_SERVER['REQUEST_URI']=$m[1];$_SERVER['SERVER_SOFTWARE']='Apache/2.4 (local fixture)';$_SERVER['HTTPS']=($_SERVER['HTTP_X_SOKNA_QA_TLS']??'')==='on'?'on':'off';require $file;
""")
 procs=[]
 try:
  backend=sp.Popen(['runuser','-u','www-data','--',*php,'-S',f'127.0.0.1:{bp}','-t',str(web),str(router)],env=os.environ|{'QA_DOC':str(web)},stdout=open(work/'php.log','w'),stderr=sp.STDOUT);procs.append(backend);listen(bp,backend)
  sp.run(['openssl','req','-x509','-newkey','rsa:2048','-nodes','-days','1','-subj','/CN=upd08.qa.invalid','-keyout',str(work/'key.pem'),'-out',str(work/'cert.pem')],check=True,capture_output=True)
  mods=['mpm_prefork','authz_core','authz_host','dir','mime','rewrite','headers','ssl','env','proxy','proxy_http']
  conf=work/'apache.conf';conf.write_text(f'ServerRoot "{work}"\nPidFile "{work}/apache.pid"\nListen 127.0.0.1:{hp}\nServerName localhost\nUser www-data\nGroup www-data\nErrorLog "{work}/apache.log"\nLogLevel warn\n'+''.join(f'LoadModule {m}_module /usr/lib/apache2/modules/mod_{m}.so\n' for m in mods)+f'''TypesConfig /etc/mime.types
DirectoryIndex index.php index.html
<Directory />
AllowOverride None
Require all denied
</Directory>
<VirtualHost 127.0.0.1:{hp}>
ServerName {host}
DocumentRoot "{web}"
<Directory "{web}">
AllowOverride None
Require all granted
</Directory>
ProxyPreserveHost On
<FilesMatch "\\.php$">
SetHandler "proxy:http://127.0.0.1:{bp}/"
</FilesMatch>
RequestHeader set X-Sokna-QA-Original "expr=%{{THE_REQUEST}}"
SSLEngine on
SSLCertificateFile {work}/cert.pem
SSLCertificateKeyFile {work}/key.pem
RequestHeader set X-Sokna-QA-TLS "on"
</VirtualHost>
''')
  apache=sp.Popen(['apache2','-f',str(conf),'-DFOREGROUND'],stdout=open(work/'apache-start.log','w'),stderr=sp.STDOUT);procs.append(apache);listen(hp,apache)
  cookie={}
  def req(path,fields=None):
   headers={'Host':f'{host}:{hp}','Origin':origin,'Accept':'application/json'}
   if cookie:headers['Cookie']='; '.join(k+'='+v for k,v in cookie.items())
   body=None if fields is None else urllib.parse.urlencode(fields).encode()
   if body is not None:headers['Content-Type']='application/x-www-form-urlencoded'
   c=http.client.HTTPSConnection('127.0.0.1',hp,context=ssl._create_unverified_context(),timeout=60)
   c.request('GET' if body is None else 'POST',path,body,headers);r=c.getresponse();b=r.read()
   for k,v in r.getheaders():
    if k.lower()=='set-cookie':n,val=v.split(';',1)[0].split('=',1);cookie[n]=val
   c.close();return r.status,b
  cfg={'db_host':'127.0.0.1','db_port':str(dbport),'db_name':db,'db_user':'sz_qa','db_password':'disposable-ci-only'}
  assert req('/setup.php')[0]==200
  assert req('/setup.php',cfg|{'mode':'test'})[0]==200
  assert req('/setup.php',{'mode':'prepare'})[0]==200
  assert req('/setup.php',cfg|{'mode':'install','admin_user':'qa-manager','admin_password':'Synthetic manager password 1405!','brand':'آزمایش سکنا'})[0]==200
  if (web/'setup.php').exists():assert req('/setup.php')[0]==303
  assert count()==31
  check('exact v6 installed on MySQL 8.0, required checkpoint fixture',True)
  state=json.loads((root/'release-state.json').read_text());schema=(root/'core/schema.sql').read_bytes()
  ddl=(repo/'shared-host/phase1/contact-profiles-migration.sql').read_bytes();target=schema+ddl;targethash=sha(target)
  assert sha(schema)==state['schema'] and targethash==json.loads((inp/'inventory-crm-v3.json').read_text())['schema_sha256']
  statements=[x.strip() for x in '\n'.join(l for l in ddl.decode().splitlines() if not l.startswith('--')).split(';') if x.strip()];assert len(statements)==2
  planphp=r"""require $argv[1].'/core/TransactionCore.php';require $argv[1].'/core/Installer.php';require $argv[1].'/control/MigrationJournal.php';
$d=json_decode(stream_get_contents(STDIN),true,16,JSON_THROW_ON_ERROR);$s=file_get_contents($argv[1].'/core/schema.sql');$cfg=$d['cfg'];
if(PHP_SAPI!=='cli'||getenv('GITHUB_ACTIONS')!=='true'||getenv('SOKNA_DISPOSABLE_DB')!=='YES'||$cfg['db_name']!=='sz_upd08_browser'||$cfg['db_host']!=='127.0.0.1'||$cfg['db_user']!=='sz_qa')throw new RuntimeException('fixture only');
$p=\SoknaEvents\Install\Installer::connectSchema($cfg,$s,hash('sha256',$s));$cfg['db_name']='sz_upd08_scratch';$q=\SoknaEvents\Install\Installer::connectSchema($cfg,$s,hash('sha256',$s));
if((int)$q->query('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()')->fetchColumn()!==0||stripos($q->query('SELECT VERSION()')->fetchColumn(),'MariaDB')!==false)throw new RuntimeException('fixture engine');
$m=new ReflectionMethod(\SoknaEvents\Install\Installer::class,'statements');foreach($m->invoke(null,$s,'mysql') as $sql)$q->exec($sql);
$fp=\SoknaEvents\Update\MigrationJournal::fingerprint($p);if($fp!==\SoknaEvents\Update\MigrationJournal::fingerprint($q))throw new RuntimeException('scratch fingerprint mismatch');
$steps=[];foreach($d['ddl'] as $sql){$q->exec($sql);$next=\SoknaEvents\Update\MigrationJournal::fingerprint($q);$steps[]=['sql'=>$sql,'before'=>$fp,'after'=>$next];$fp=$next;}echo json_encode($steps,JSON_THROW_ON_ERROR);"""
  steps=json.loads(sp.check_output([*php,'-r',planphp,str(root)],input=json.dumps({'cfg':cfg,'ddl':statements}).encode(),timeout=60))
  plan={'format':'sokna-events-contact-profiles-migration-v7','product':'sokna-events','from':state['schema'],'to':targethash,'steps':steps}
  build=work/'build';build.mkdir(mode=0o700)
  for n in ('core','ui','engine'):shutil.copytree(root/n,build/n)
  (build/'core/schema.sql').write_bytes(target);(build/'plan.json').write_text(json.dumps(plan,separators=(',',':')))
  key=build/'synthetic-signing-key';key.write_bytes(sp.check_output([*php,'-r',"$k=sodium_crypto_sign_seed_keypair(hash('sha256','sokna-zip-disposable-fixture-v1:'.$argv[1],true));echo sodium_crypto_sign_secretkey($k);",SOURCE]));key.chmod(0o600)
  archive=build/'migration.zip'
  sp.run([*php,str(repo/'shared-host/update/build-code.php'),str(build/'core'),'baseline','qa-upd08-mysql-checkpoint','1',str(key),str(archive),str(build/'plan.json')],env=os.environ|{'SOKNA_COMPONENT_ROOT':str(build)},check=True,capture_output=True,timeout=60);key.unlink()
  before=rows();web_before={x.relative_to(web).as_posix():sha(x.read_bytes()) for x in web.rglob('*') if x.is_file()}
  def shot(page,name):
   p=out/name;page.screenshot(path=str(p));visual.append({'name':name,'sha256':sha(p.read_bytes())})
  def login(page):
   expect(page.locator('#reauth')).to_be_visible(timeout=30000)
   expect(page.locator('#login-button')).to_be_enabled(timeout=30000)
   page.locator('#login-user').fill('qa-manager');page.locator('#login-password').fill('Synthetic manager password 1405!');page.locator('#login-button').click()
  held=[]
  def action(req,name,phase=None):
   body=req.post_data or ''
   return req.method=='POST' and 'name="action"\r\n\r\n'+name in body and (phase is None or 'name="phase"\r\n\r\n'+phase in body)
  with sync_playwright() as pw:
   browser=pw.chromium.launch(headless=True,args=['--no-sandbox','--host-resolver-rules=MAP upd08.qa.invalid 127.0.0.1','--no-proxy-server'])
   c1=browser.new_context(ignore_https_errors=True,viewport={'width':390,'height':844});p=c1.new_page()
   def stop_next(route):
    if action(route.request,'next','migration-1'):held.append(True);route.abort()
    else:route.continue_()
   p.route('**/routine-update.php',stop_next)
   p.goto(origin+'/routine-update.php');login(p);expect(p.locator('#archive')).to_be_enabled(timeout=30000)
   p.locator('#archive').set_input_files({'name':'به‌روزرسانی آزمایشی.zip','mimeType':'application/zip','buffer':archive.read_bytes()})
   expect(p.locator('#start')).to_be_enabled(timeout=30000);p.locator('#start').click()
   expect(p.locator('#migration-count')).to_contain_text('۱ از ۲',timeout=60000);shot(p,'mysql-checkpoint-390.png')
   deadline=time.monotonic()+15
   while not held and time.monotonic()<deadline:p.wait_for_timeout(100)
   assert held
   j=json.loads((root/'migration-journal.json').read_text());assert j['phase']=='checkpoint' and j['next']==1 and count()==32
   job=json.loads((root/'routine-confirmation.json').read_text());pin=j['recovery'];pre=sha((root/'backups'/pin['name']).read_bytes());assert pre==pin['sha256']
   c1.close();check('browser interrupted at actual checkpoint 1; 32 tables, signed job and source pin persisted',True)
   c2=browser.new_context(ignore_https_errors=True,viewport={'width':1440,'height':900});p2=c2.new_page();posted=[];p2.on('request',lambda r:posted.append(r.post_data or '') if r.method=='POST' and r.url.endswith('/routine-update.php') else None)
   p2.goto(origin+'/routine-update.php');expect(p2.locator('#reauth')).to_be_visible(timeout=30000);shot(p2,'mysql-reauth-1440.png');login(p2)
   expect(p2.locator('#return-app')).to_be_visible(timeout=90000);expect(p2.locator('#status')).to_contain_text('نسخه جدید فعال شد');shot(p2,'mysql-complete-1440.png')
   assert not any('name="action"\r\n\r\nstart' in x or 'name="action"\r\n\r\ninspect' in x for x in posted)
   assert sum('name="phase"\r\n\r\nmigration-1' in x for x in posted)==1
   assert not any('name="phase"\r\n\r\nmigration-0' in x for x in posted)
   assert count()==33 and not (root/'migration-journal.json').exists()
   assert json.loads((root/'routine-confirmation.json').read_text())==job
   check('new actual browser manager session resumes the same signed job without upload/replaying DDL',True)
   c2.close();browser.close()
  after=json.loads((root/'release-state.json').read_text());assert after['schema']==targethash and after['current']=='qa-upd08-mysql-checkpoint'
  assert sha((root/'backups'/pin['name']).read_bytes())==pre
  post=json.loads((root/'post-migration-recovery.json').read_text())
  assert post['schema']==targethash and sha((root/'backups'/post['recovery']['name']).read_bytes())==post['recovery']['sha256']
  assert rows()==before and {x.relative_to(web).as_posix():sha(x.read_bytes()) for x in web.rglob('*') if x.is_file()}==web_before
  check('final exact MySQL schema, both pins and webroot unchanged',True)
  (out/'receipt.json').write_text(json.dumps({'classification':'UPD08_MYSQL_BROWSER_CHECKPOINT_QA_NOT_PRODUCTION','harness_commit':os.environ['GITHUB_SHA'],'package_source_commit':SOURCE,'producer_run':48973391492,'package_artifact':16616437071,'v6_sha256':sha(v6.read_bytes()),'v7_sha256':sha(v7.read_bytes()),'engine':engine,'archive_sha256':sha(archive.read_bytes()),'target_schema':targethash,'pre_pin_sha256':pre,'post_pin_sha256':post['recovery']['sha256'],'checks':checks,'visual':visual,'production_authorized':False},indent=2))
 finally:
  for p in reversed(procs):p.terminate()
  for p in reversed(procs):
   try:p.wait(timeout=5)
   except sp.TimeoutExpired:p.kill()
