#!/usr/bin/env python3
"""Private exact wrapper QA: Apache TLS/rewrite/authz, loopback PHP HTTP backend,
local disposable MariaDB. Test fixture only; no provider calls, no owner deployment."""
import base64,hashlib,html,http.client,json,os,pwd,re,shutil,socket,ssl,subprocess,sys,tempfile,time,urllib.parse,zipfile
from pathlib import Path
installer,base_zip,owner,deps,source,report=map(Path,sys.argv[1:]);installer=installer.resolve();checks=[]
sha=lambda b:hashlib.sha256(b).hexdigest();original=sha(installer.read_bytes())
def check(n,v):
 if not v:raise AssertionError(n)
 checks.append(n);print('PASS '+n,flush=True)
def port():
 with socket.socket() as s:s.bind(('127.0.0.1',0));return s.getsockname()[1]
usr=deps/'usr'
if os.environ.get('SOKNA_QA_NATIVE_PHP')=='1':
 assert os.environ.get('GITHUB_ACTIONS')=='true' and os.environ.get('SOKNA_DISPOSABLE_DB')=='YES' and deps.resolve()==Path('/')
 env=os.environ.copy();php=[str(usr/'bin/php')]
else:
 ver_requested=os.environ.get('SOKNA_QA_OFFLINE_PHP_VERSION','8.4');assert ver_requested in ('8.2','8.4')
 libs=usr/'lib/x86_64-linux-gnu';env=os.environ|{'LD_LIBRARY_PATH':str(libs)+':'+str(deps/'lib/x86_64-linux-gnu')};mods=usr/'lib/php'/('20220829' if ver_requested=='8.2' else '20240924');php=[str(usr/'bin'/('php'+ver_requested)),'-n']
 for m in ['ctype','fileinfo','iconv','pdo','mysqlnd','pdo_mysql','zip','gd','mbstring','curl','tokenizer','phar','posix']:php+=['-d','extension='+str(mods/(m+'.so'))]
php+=['-d','display_errors=0','-d','log_errors=1','-d','upload_max_filesize=32M','-d','post_max_size=34M']
ver=subprocess.check_output(php+['-r','echo PHP_VERSION;'],env=env,text=True);dbver=subprocess.check_output([str(usr/'sbin/mariadbd'),'--version'],env=env,text=True).strip()
if os.environ.get('SOKNA_QA_NATIVE_PHP')=='1':
 assert ver.startswith('8.2.'), 'expected actual PHP 8.2 runtime'
else:assert ver.startswith(ver_requested+'.'), 'offline runtime version mismatch'
with zipfile.ZipFile(owner) as k:
 token=k.read('install-token.txt').decode();recovery=k.read('update-recovery-key.txt').decode();sk=k.read('OFFLINE-ONLY/ed25519-secret.key')
with zipfile.ZipFile(base_zip) as z:
 meta=json.loads(z.read('MANIFEST.json'));manifest=meta['files'];table_count={'allocation-v5':'31','venue-v4':'30'}.get(meta.get('schema_profile'),'28');trust=z.read('private/release-trust.pub');schema=sha(z.read('private/core/schema.sql'))
check('encrypted wrapper excludes plaintext owner keys/token and ZIP',all(x not in installer.read_bytes() for x in [token.encode(),recovery.encode(),sk,b'PK\x03\x04']))
u=pwd.getpwnam('www-data');uid,gid=u.pw_uid,u.pw_gid
with tempfile.TemporaryDirectory(prefix='sokna-universal-') as name, tempfile.TemporaryDirectory(prefix='sokna-universal-qa-',dir='/home') as hname:
 w=Path(name);w.chmod(0o755);home=Path(hname);os.chown(home,uid,gid);home.chmod(0o700)
 def mk(p):p.mkdir();os.chown(p,uid,gid);p.chmod(0o755);return p
 def put(p,data,mode=0o644):p.write_bytes(data);os.chown(p,uid,gid);p.chmod(mode)
 independent=mk(home/'independent');main=mk(home/'public_html');sub=mk(main/'events');nested=mk(main/'nested');restore=mk(main/'restore-target');retry=mk(main/'retry');bad=mk(main/'tampered');unavailable=mk(main/'no-private');traverse=mk(main/'traversal');symlink=mk(main/'zip-link')
 site=b'<?php echo "UNCHANGED MAIN SITE";';put(main/'index.php',site);ht=b'RewriteEngine On\nRewriteCond %{REQUEST_FILENAME} !-f\nRewriteCond %{REQUEST_FILENAME} !-d\nRewriteRule . index.php [L]\n';put(main/'.htaccess',ht)
 for p in [independent,sub,nested,restore,retry,bad,unavailable]:put(p/'sokna-install.php',installer.read_bytes())
 tam=bad/'sokna-install.php';raw,n=re.subn(rb"const SU_CIPHERTEXT='([A-Za-z0-9+/])",lambda m:b"const SU_CIPHERTEXT='"+(b'A' if m[1]!=b'A' else b'B'),tam.read_bytes(),count=1);assert n==1;put(tam,raw)
 # Malformed but correctly signed local-only archive fixtures; no signing key in web or CI.
 def malformed(dest,kind):
  import io
  b=io.BytesIO(base_zip.read_bytes())
  with zipfile.ZipFile(b,'a') as z:
   if kind=='traversal':z.writestr('private/core/../../outside.txt',b'unsafe')
   else:
    i=zipfile.ZipInfo('private/core/qa-link.php');i.create_system=3;i.external_attr=0o120777<<16;z.writestr(i,b'/tmp/never-follow')
  raw=b.getvalue();values={'raw':base64.b64encode(raw).decode(),'token':token,'sk':base64.b64encode(sk).decode(),'sha':sha(raw),'th':sha(token.encode())}
  code=r'$v=json_decode(stream_get_contents(STDIN),true);$n=random_bytes(24);$key=hash("sha256","sokna-universal-encryption-v1\0".$v["token"],true);$c=sodium_crypto_secretbox(base64_decode($v["raw"]),$n,$key);$sig=sodium_crypto_sign_detached("sokna-universal-v1\0".$v["sha"]."\0".$v["th"]."\0".$n.$c,base64_decode($v["sk"]));echo json_encode(["ARCHIVE_SHA"=>$v["sha"],"NONCE"=>base64_encode($n),"CIPHERTEXT"=>base64_encode($c),"SIGNATURE"=>base64_encode($sig)]);'
  v=json.loads(subprocess.run(['php','-r',code],input=json.dumps(values).encode(),capture_output=True,check=True).stdout)
  text=installer.read_text()
  for k,x in v.items():text,n=re.subn(r"const SU_"+k+r"='[^']*';",lambda m:"const SU_"+k+"='"+x+"';",text,count=1);assert n==1
  put(dest/'sokna-install.php',text.encode())
 malformed(traverse,'traversal');malformed(symlink,'symlink')
 def root(p):return home/('sokna-events-private-'+sha(str(p).encode())[:24])
 cert=w/'cert.pem';key=w/'tls.key';subprocess.run(['openssl','req','-x509','-newkey','rsa:2048','-nodes','-days','1','-subj','/CN=localhost','-keyout',str(key),'-out',str(cert)],stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL,check=True)
 data=w/'db';data.mkdir();sock=w/'db.sock';dbport=port();dbinit=[str(usr/'bin/mariadb-install-db'),'--no-defaults','--basedir='+str(usr),'--datadir='+str(data),'--auth-root-authentication-method=normal','--skip-test-db','--user=root']
 rr=subprocess.run(dbinit,env=env,capture_output=True,timeout=60);assert rr.returncode==0,'disposable DB init'
 db_log=(w/'db.log').open('wb');dbproc=subprocess.Popen([str(usr/'sbin/mariadbd'),'--no-defaults','--user=root','--basedir='+str(usr),'--datadir='+str(data),'--bind-address=127.0.0.1','--port='+str(dbport),'--socket='+str(sock),'--pid-file='+str(w/'db.pid'),'--skip-log-bin','--skip-name-resolve'],env=env,stdout=db_log,stderr=db_log,start_new_session=True)
 procs=[];logs=[];apache=None;cli=[str(usr/'bin/mariadb'),'--no-defaults','--protocol=socket','--socket='+str(sock),'-uroot','-N','-B']
 def sql(q):return subprocess.check_output(cli+['-e',q],env=env,text=True).strip()
 try:
  for _ in range(100):
   if subprocess.run(cli+['-e','SELECT 1'],env=env,stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL).returncode==0:break
   time.sleep(.15)
  else:raise RuntimeError('DB startup')
  dbnames=['su_root','su_sub','su_nested','su_retry','su_restore'];sql("CREATE USER 'su_qa'@'127.0.0.1' IDENTIFIED BY 'disposable-ci-only';"+''.join(f"CREATE DATABASE `{n}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci; GRANT ALL PRIVILEGES ON `{n}`.* TO 'su_qa'@'127.0.0.1';" for n in dbnames))
  httpsport=port();httpport=port();vhosts={'root.qa.invalid':independent,'events.qa.invalid':sub,'main.qa.invalid':main,'unsafe.qa.invalid':unavailable}
  router=w/'router.php';router.write_text(r'''<?php
  $doc=realpath(getenv('QA_DOC'));$path=explode('?',$_SERVER['REQUEST_URI'],2)[0];$file=realpath('/'.ltrim($path,'/'));
  if(!$file||!str_starts_with($file,$doc.'/')||!str_ends_with($file,'.php')||($_SERVER['REMOTE_ADDR']??'')!=='127.0.0.1'||!preg_match('~^[A-Z]+ (/[\x21-\x7e]*) HTTP/[0-9.]+$~D',$_SERVER['HTTP_X_SOKNA_QA_ORIGINAL']??'',$m)){http_response_code(404);exit;}
  $_SERVER['DOCUMENT_ROOT']=$doc;$_SERVER['SCRIPT_FILENAME']=$file;$_SERVER['SCRIPT_NAME']=substr($file,strlen($doc));$_SERVER['REQUEST_URI']=$m[1];$_SERVER['SERVER_SOFTWARE']='Apache/2.4 (local fixture)';$_SERVER['HTTPS']=($_SERVER['HTTP_X_SOKNA_QA_TLS']??'')==='on'?'on':'off';require $file;
  ''');router.chmod(0o644)
  configs=[]
  for host,doc in vhosts.items():
   backend=port();log=(w/(host+'.log')).open('wb');logs.append(log);e=env|{'QA_DOC':str(doc)}
   if host=='unsafe.qa.invalid':e['SOKNA_PRIVATE_BASE']=str(main)
   proc=subprocess.Popen(['runuser','-u','www-data','--',*php,'-S',f'127.0.0.1:{backend}','-t',str(doc),str(router)],env=e,stdout=log,stderr=log,start_new_session=True);procs.append(proc)
   common=f'ServerName {host}\nDocumentRoot "{doc}"\n<Directory "{doc}">\nAllowOverride All\nRequire all granted\n</Directory>\nProxyPreserveHost On\n<FilesMatch "\\.php$">\nSetHandler "proxy:http://127.0.0.1:{backend}/"\n</FilesMatch>\nRequestHeader set X-Sokna-QA-Original "expr=%{{THE_REQUEST}}"\n'
   configs.append(f'<VirtualHost 127.0.0.1:{httpsport}>\n'+common+f'SSLEngine on\nSSLCertificateFile "{cert}"\nSSLCertificateKeyFile "{key}"\nRequestHeader set X-Sokna-QA-TLS "on"\n</VirtualHost>\n<VirtualHost 127.0.0.1:{httpport}>\n'+common+'RequestHeader set X-Sokna-QA-TLS "off"\n</VirtualHost>\n')
  conf=w/'apache.conf';modules='/usr/lib/apache2/modules/'
  conf.write_text(f'ServerRoot "{w}"\nPidFile "{w}/apache.pid"\nListen 127.0.0.1:{httpsport}\nListen 127.0.0.1:{httpport}\nServerName localhost\nUser www-data\nGroup www-data\nErrorLog "{w}/apache.log"\nLogLevel warn\n'+''.join(f'LoadModule {m}_module {modules}mod_{m}.so\n' for m in ['mpm_prefork','authz_core','authz_host','dir','mime','rewrite','headers','ssl','env','proxy','proxy_http'])+f'TypesConfig /etc/mime.types\n<Directory />\nAllowOverride None\nRequire all denied\n</Directory>\n'+''.join(configs))
  subprocess.run(['apache2','-f',str(conf),'-t'],check=True,capture_output=True);apache=subprocess.Popen(['apache2','-f',str(conf),'-DFOREGROUND'],stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL,start_new_session=True)
  ctx=ssl._create_unverified_context()
  def request(host,path,fields=None,files=None,plain=False,extra=None,jsonbody=None):
   po=httpport if plain else httpsport;origin=('http' if plain else 'https')+'://'+host+':'+str(po);headers={'Host':host+':'+str(po),'Origin':origin};headers.update(extra or {});body=None
   if files is not None:
    bd='sokna-test-boundary-987';parts=[]
    for k,v in (fields or {}).items():parts+=[f'--{bd}\r\nContent-Disposition: form-data; name="{k}"\r\n\r\n{v}\r\n'.encode()]
    for k,(n,b) in files.items():parts+=[f'--{bd}\r\nContent-Disposition: form-data; name="{k}"; filename="{n}"\r\nContent-Type: application/octet-stream\r\n\r\n'.encode()+b+b'\r\n']
    body=b''.join(parts)+f'--{bd}--\r\n'.encode();headers['Content-Type']='multipart/form-data; boundary='+bd
   elif jsonbody is not None:body=json.dumps(jsonbody).encode();headers['Content-Type']='application/json'
   elif fields is not None:body=urllib.parse.urlencode(fields).encode();headers['Content-Type']='application/x-www-form-urlencoded'
   conn=http.client.HTTPConnection('127.0.0.1',po,timeout=25) if plain else http.client.HTTPSConnection('127.0.0.1',po,context=ctx,timeout=25)
   try:
    conn.request('POST' if body is not None else 'GET',path,body=body,headers=headers);r=conn.getresponse();return r.status,r.read(),dict(r.getheaders())
   finally:conn.close()
  for _ in range(60):
   try:
    if request('root.qa.invalid','/sokna-install.php')[0]==200:break
   except OSError:pass
   time.sleep(.1)
  else:
   st,b,_=request('root.qa.invalid','/sokna-install.php');print('PREFLIGHT',st,b[-500:].decode(errors='replace'));raise RuntimeError('Apache/PHP preflight unavailable')
  modes=[('root.qa.invalid','',independent,'su_root'),('events.qa.invalid','',sub,'su_sub'),('main.qa.invalid','/nested',nested,'su_nested')]
  def fields(db,**kw):return {'mode':'install','token':token,'db_host':'127.0.0.1','db_port':str(dbport),'db_name':db,'db_user':'su_qa','db_password':'disposable-ci-only','admin_user':'qa-manager','admin_password':'Synthetic manager password 1405!','brand':'QA '+db}|kw
  for host,prefix,web,db in modes:
   st,b,_=request(host,prefix+'/sokna-install.php');check(db+' GET preflight no writes',st==200 and b'name="token"' in b and not root(web).exists())
  check('plain HTTP rejected before files or credentials',request('root.qa.invalid','/sokna-install.php',plain=True)[0]==400 and not root(independent).exists())
  st,b,_=request('root.qa.invalid','/sokna-install.php',fields('su_root',token='0'*64));check('wrong install token cannot deploy',st==400 and b'invalid_token' in b and not root(independent).exists())
  st,b,_=request('root.qa.invalid','/sokna-install.php',fields('su_root'),extra={'Origin':'https://unrelated.invalid'});check('wrong origin cannot deploy',st==400 and b'invalid_request' in b and not root(independent).exists())
  st,b,_=request('main.qa.invalid','/tampered/sokna-install.php',fields('su_root'));check('tampered ciphertext rejected before extraction',st==400 and b'invalid_package' in b and not root(bad).exists())
  for path,p in [('traversal',traverse),('zip-link',symlink)]:
   st,b,_=request('main.qa.invalid','/'+path+'/sokna-install.php',fields('su_root'));check('signed malformed ZIP rejected '+path,st==400 and b'invalid_package' in b and not (p/'install.php').exists() and not (root(p)/'core').exists())
  st,b,_=request('unsafe.qa.invalid','/sokna-install.php',fields('su_root'));check('unsafe private base fails closed',st==400 and b'private_unavailable' in b and not root(unavailable).exists())
  put(main/'sokna-install.php',installer.read_bytes());st,b,_=request('main.qa.invalid','/sokna-install.php',fields('su_root'));check('existing site not overwritten',st==400 and b'destination_not_empty' in b and (main/'index.php').read_bytes()==site and (main/'.htaccess').read_bytes()==ht and not root(main).exists());(main/'sokna-install.php').unlink()
  (retry/'index.php').symlink_to(main/'index.php');st,b,_=request('main.qa.invalid','/retry/sokna-install.php',fields('su_retry'));check('symlink target not overwritten',st==400 and (retry/'index.php').is_symlink() and (main/'index.php').read_bytes()==site);(retry/'index.php').unlink()
  st,b,_=request('main.qa.invalid','/retry/sokna-install.php',fields('su_retry',db_password='wrong'))
  if not (st==400 and b'name="mode" value="install"' in b):print('FAIL_DB',st,b[-700:].decode(errors='replace'))
  check('failed DB connection leaves safe resumable deployment',st==400 and b'name="mode" value="install"' in b and root(retry).is_dir() and not (root(retry)/'config.json').exists() and sql("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='su_retry'")== '0')
  st,b,_=request('main.qa.invalid','/retry/sokna-install.php',fields('su_retry',db_password='wrong'));check('ready deployment revalidates without overwriting on retry',st==400 and b'name="mode" value="install"' in b and not (root(retry)/'config.json').exists())
  rr=root(retry);journal=rr/'.universal-deploy.json';j=json.loads(journal.read_text());j['phase']='deploying';put(journal,json.dumps(j).encode(),0o600);(rr/'core'/'TransactionCore.php').unlink();(retry/'install.php').unlink();put(retry/'install.php',b'<?php // unrelated collision');
  st,b,_=request('main.qa.invalid','/retry/sokna-install.php',fields('su_retry'));check('partial deployment refuses collision and preserves unrelated bytes',st==400 and b'file_conflict' in b and (retry/'install.php').read_bytes()==b'<?php // unrelated collision' and not (rr/'config.json').exists())
  (retry/'install.php').unlink();st,b,_=request('main.qa.invalid','/retry/sokna-install.php',fields('su_retry'));check('simulated interrupted file deployment resumes with exact files and DB',st==200 and b'id="installed"' in b and (rr/'config.json').exists() and sql("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='su_retry'")==table_count)
  for host,prefix,web,db in modes:
   st,b,_=request(host,prefix+'/sokna-install.php',fields(db));
   if not(st==200 and b'id="installed"' in b):print('FAIL_RESPONSE',db,st,b[-700:].decode(errors='replace'),flush=True)
   check(db+' one-form exact universal installation',st==200 and b'id="installed"' in b)
   private=root(web);cfg=json.loads((private/'config.json').read_text());check(db+' independent private path and correct origin/prefix',private.parent==home and cfg['origin']==f'https://{host}:{httpsport}' and cfg['prefix']==prefix and cfg['db']['db_name']==db and not (private/'install-token.json').exists() and not (web/'sokna-install.php').exists())
   check(db+' all '+table_count+' tables and original schema',sql(f"SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='{db}'")==table_count and sha((private/'core/schema.sql').read_bytes())==schema)
   check(db+' all accepted payload bytes (except consumed token) unchanged',all(sha(((web/n[4:]) if n.startswith('web/') else (private/n[8:])).read_bytes())==v['sha256'] for n,v in manifest.items() if n!='private/install-token.json'))
   check(db+' private directory/file permissions set automatically',all((p.stat().st_mode&0o077)==0 for p in [private,*private.rglob('*')]) and (private/'release-trust.pub').read_bytes()==trust)
   check(db+' admin and public UI/API via actual Apache rewrite',request(host,prefix+'/events.html')[0]==200 and request(host,prefix+'/events-public.html')[0]==200 and request(host,prefix+'/api/session')[0]==200 and json.loads(request(host,prefix+'/api/public/brand')[1])['display_name']=='QA '+db)
   check(db+' real provider remains disabled',request(host,prefix+'/api/customer/session')[0]==404)
   check(db+' no private/download exposure on public URL',all(request(host,prefix+'/'+n)[0] in (403,404) for n in ['bootstrap.php','private-location.php','.htaccess','private/config.json','MANIFEST.json','private/release-trust.pub']))
   check(db+' original install.php refuses reinstallation',request(host,prefix+'/install.php')[0]==409)
   put(web/'sokna-install.php',installer.read_bytes());st,b,_=request(host,prefix+'/sokna-install.php',fields(db));check(db+' reuploaded universal installer refuses overwrite',st==409 and b'already_installed' in b and sha((private/'core/schema.sql').read_bytes())==schema);(web/'sokna-install.php').unlink()
  check('all three private roots and independent DBs distinct',len({root(x[2]) for x in modes})==3 and len({json.loads((root(x[2])/'config.json').read_text())['db']['db_name'] for x in modes})==3)
  check('main site index and rewrite not altered by nested/subdomain install',(main/'index.php').read_bytes()==site and (main/'.htaccess').read_bytes()==ht and request('main.qa.invalid','/index.php')[1]==b'UNCHANGED MAIN SITE')
  check('subdomain private path is not inside main public_html',not root(sub).is_relative_to(main) and request('main.qa.invalid','/events/private/config.json')[0] in (403,404))
  if os.environ.get('SOKNA_QA_VENUE_BROWSER')=='1':
   assert table_count in ('30','31') and os.environ.get('GITHUB_ACTIONS')=='true' and os.environ.get('SOKNA_DISPOSABLE_DB')=='YES' and meta.get('factory_profile')=='disposable-ci-v1'
   sys.path.insert(0,str(source/'shared-host/seating'));from venue_browser import exercise
   exercise(httpsport,fields('su_root'),Path(report).parent,check,table_count=='31')
  host='events.qa.invalid';private=root(sub)
  historic=None
  if table_count=='31':
   import uuid,datetime,zoneinfo,http.cookies
   def apiclient(host,prefix=''):
    cookies=http.cookies.SimpleCookie();csrf=None
    def api(name,body=None):
     nonlocal csrf
     headers={'Cookie':'; '.join(f'{k}={m.value}' for k,m in cookies.items())}
     if csrf:headers['X-CSRF-Token']=csrf
     status,raw,h=request(host,prefix+'/api/'+name,extra=headers,jsonbody=body)
     if h.get('Set-Cookie'):cookies.load(h['Set-Cookie'])
     assert status==200,(name,status,raw[:100]);d=json.loads(raw)
     if 'csrf' in d:csrf=d['csrf']
     return d
    api('session');assert api('login',{'username':'qa-manager','password':'Synthetic manager password 1405!'})['authenticated'];return api
   api=apiclient(host);eid,vid,section,row,seat=[str(uuid.uuid4()) for _ in range(5)];key=lambda:uuid.uuid4().hex
   start=datetime.datetime.now(zoneinfo.ZoneInfo('Asia/Tehran'))+datetime.timedelta(days=2)
   api('manage/save',{'id':eid,'version':0,'title':'آزمون واقعی نصاب صندلی','venue':'سالن آزمایشی','starts_at':start.strftime('%Y-%m-%dT%H:%M'),'ends_at':(start+datetime.timedelta(hours=2)).strftime('%Y-%m-%dT%H:%M'),'capacity':1,'slug':'exact-private-seating','summary':'داده مصنوعی','price_irr':'10000'})
   layout={'sections':[{'id':section,'name':'اصلی','level':'همکف','kind':'seated','capacity':0,'x':0,'y':0,'rows':[{'id':row,'label':'A','x':0,'y':2,'seats':[{'id':seat,'number':'1','offset':0,'state':'available'}]}]}],'markers':[{'kind':'stage','label':'صحنه','level':'همکف','x':0,'y':0,'width':2,'height':1}]}
   api('venues/save',{'id':vid,'revision':0,'name':'سالن نصاب','location':'آزمون','layout':layout,'key':key()});base=api('venues/event',{'event':eid})['tariffs'][0]['id'];api('venues/attach',{'event':eid,'version':1,'venue':vid,'revision':1,'base':base,'rules':[],'key':key()})
   check('exact wrapper official seating enabled by installed schema',api('venues/event',{'event':eid})['sales_enabled'] is True)
   for v,a in enumerate(('schedule','open','publish'),2):api('manage/action',{'id':eid,'version':v,'action':a})
   h=api('hold',{'event':eid,'places':[{'place':'seat:'+seat,'quantity':1}],'first':'آزمایشی','last':'نصاب','phone':None,'source':'in_person','quantity':1,'key':key()});rid=h['reservation_id'];api('confirm',{'event':eid,'reservation':rid,'amount_irr':h['amount_irr'],'method':'cash','reference':None,'key':key()});t=api('ticket/retrieve',{'event':eid,'reservation':rid});historic=(eid,rid,t)
   check('exact wrapper ordinary staff sale and ticket through Apache HTTP',t['display']['seats']==[{'label':'اصلی / A / 1','quantity':1}] and api('report/summary',{'event':eid})['finance']['sales_irr']=='10000')

  st,b,_=request(host,'/update.php',{'action':'status','recovery_key':recovery});check('existing update control resolves auto private path',st==200 and b'id="result"' in b)
  keypath=w/'owner-offline.key';keypath.write_bytes(sk);keypath.chmod(0o600);upd=w/'fixture-update.zip'
  subprocess.run([*php,str(source/'shared-host/update/build-code.php'),str(private/'core'),'baseline','qa-universal-fixture','1',str(keypath),str(upd)],env=env|{'SOKNA_COMPONENT_ROOT':str(private)},capture_output=True,check=True);keypath.unlink()
  def action(a,archive=None):return request(host,'/update.php',{'action':a,'recovery_key':recovery},files={'archive':('fixture-update.zip',archive)} if archive is not None else None)
  def state(b):
   m=re.search(rb'data-state="([^"]+)"',b);return json.loads(html.unescape(m[1].decode())) if m else {}
  st,b,_=action('stage',upd.read_bytes());check('unchanged owner trust accepts signed code-only fixture',st==200 and state(b).get('phase')=='staged')
  st,b,_=action('prepare');check('existing updater takes recovery point',st==200 and state(b).get('recovery_recorded') is True and request(host,'/api/session')[0]==503)
  st,b,_=action('probe');check('existing updater publishes fixture and API works',st==200 and state(b).get('current')=='qa-universal-fixture' and request(host,'/api/session')[0]==200)
  st,b,_=action('rollback');check('existing signed rollback retains same DB and private path',st==200 and state(b).get('current')=='baseline' and request(host,'/api/session')[0]==200)
  if meta.get('control_profile')=='versioned-v2':
   st,b,_=action('control-status');v=state(b);check('stable control status from normal HTTP entrypoint',st==200 and v.get('control_files_verified') is True and v.get('control_sequence')==0)
   controlzip=w/'fixture-control.zip';keypath.write_bytes(sk);keypath.chmod(0o600)
   try:subprocess.run([*php,str(source/'shared-host/update/build-control.php'),str(private/'control'),v['control_active'],'1',v['control_installation'],schema,'baseline',str(keypath),str(controlzip)],env=env,capture_output=True,check=True)
   finally:keypath.unlink()
   raw=controlzip.read_bytes();st,b,_=action('control-stage',raw);check('signed control upload through ordinary HTTP',st==200 and state(b).get('control_phase')=='staged' and request(host,'/api/session')[0]==503)
   st,b,_=action('control-prepare');check('control HTTP prepare records verified recovery point',st==200 and state(b).get('control_phase')=='prepared' and state(b).get('control_recovery_recorded') is True)
   st,b,_=action('control-probe');v2=state(b);check('control HTTP probe publishes new active slot',st==200 and v2.get('control_sequence')==1 and v2.get('control_active')!=v['control_active'] and request(host,'/api/session')[0]==200)
   if historic is not None:check('selected control retains exact allocated ticket and amount',api('ticket/retrieve',{'event':eid,'reservation':rid})==t and api('report/summary',{'event':eid})['finance']['sales_irr']=='10000')
   damaged=private/'control-releases'/v2['control_active']/'Slots.php';put(damaged,damaged.read_bytes()+b'\n// disposable corruption',0o600)
   st,b,_=action('control-status');check('HTTP control status independent of corrupted selected slot',st==200 and state(b).get('control_files_verified') is False and request(host,'/api/session')[0]==503)
   st,b,_=request(host,'/emergency.php',{'recovery_key':recovery,'backup_password':'Synthetic recovery password 1405!','mode':'control'});check('independent HTTP control recovery export',st==200 and b.startswith(b'SOKNA-SKB1\n'))
   st,b,_=action('control-rollback');check('HTTP control rollback works without loading corrupted slot',st==200 and state(b).get('control_active')==v['control_active'] and state(b).get('control_high_water')==1 and request(host,'/api/session')[0]==200)
   check('HTTP replay rejected after rollback',action('control-stage',raw)[0]==400)
  bp='Synthetic recovery password 1405!';st,archive,h=request(host,'/emergency.php',{'recovery_key':recovery,'backup_password':bp,'mode':'pinned'});check('existing emergency export produces encrypted backup',st==200 and archive.startswith(b'SOKNA-SKB1\n'))
  st,b,h=request('main.qa.invalid','/restore-target/sokna-install.php',{'mode':'restore','token':token});check('same universal installer prepares independent restore target',st==303 and h.get('Location')=='restore.php' and not (root(restore)/'config.json').exists())
  params={'token':token,'backup_password':bp,'db_host':'127.0.0.1','db_port':str(dbport),'db_name':'su_restore','db_user':'su_qa','db_password':'disposable-ci-only'}
  st,b,h=request('main.qa.invalid','/restore-target/restore.php',params,files={'archive':('fixture.skb',archive)});check('existing restore via auto private path creates '+table_count+' tables',st==200 and b'id="restored"' in b and sql("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='su_restore'")==table_count)
  check('restored brand and provider gate preserved',json.loads(request('main.qa.invalid','/restore-target/api/public/brand')[1])['display_name']=='QA su_sub' and request('main.qa.invalid','/restore-target/api/customer/session')[0]==404)
  if historic is not None:
   eid,rid,t=historic;restored=apiclient('main.qa.invalid','/restore-target')
   check('exact wrapper restores original allocated ticket and amount',restored('ticket/retrieve',{'event':eid,'reservation':rid})==t and restored('report/summary',{'event':eid})['finance']['sales_irr']=='10000')
  check('restored wrapper denies repeat deployment' ,request('main.qa.invalid','/restore-target/sokna-install.php',{'mode':'restore','token':token})[0]==409)
  check('same original installer byte digest unchanged',sha(installer.read_bytes())==original)
 except Exception:
  if (w/'apache.log').exists():print((w/'apache.log').read_text()[-2500:])
  for l in logs:
   l.flush();p=Path(l.name);print(p.name,p.read_text()[-1800:])
  raise
 finally:
  if apache:apache.terminate();apache.wait(timeout=10)
  for proc in procs:
   try:os.killpg(proc.pid,15);proc.wait(timeout=5)
   except ProcessLookupError:pass
  dbproc.terminate();dbproc.wait(timeout=10);db_log.close()
  for l in logs:l.close()
Path(report).write_text(json.dumps({'installer_sha256':original,'base_zip_sha256':sha(base_zip.read_bytes()),'php_version':ver,'database':dbver,'scope':'Apache HTTPS actual rewrite/authz, matching PHP CLI-server loopback proxy fixture, disposable MariaDB; '+('exact disposable CI file' if meta.get('factory_profile')=='disposable-ci-v1' else 'exact owner file')+'; three deployment modes plus recovery','checks':checks,'passed':len(checks),'production_authorized':False,'owner_host_tested':False,'provider_calls':'none'},indent=2));print('ALL PASS',len(checks),flush=True)
