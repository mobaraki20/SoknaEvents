#!/usr/bin/env python3
"""Exact extracted ZIP QA via real Apache TLS + PHP backend, disposable DB only.
Optional browser screenshots use synthetic credentials only. No owner credentials in CI.
"""
import io,base64,struct,hashlib,http.client,json,os,pwd,re,shutil,socket,ssl,subprocess,sys,tempfile,time,urllib.parse,zipfile,uuid,http.cookies
from pathlib import Path
package,owner,inventory,deps,report=map(lambda x:Path(x).resolve(),sys.argv[1:]);meta=json.loads(inventory.read_text());digest=lambda b:hashlib.sha256(b).hexdigest();original=digest(package.read_bytes());assert original==meta['package_sha256'];checks=[];visual=[];v3_receipt=None
v3_package=os.getenv('SOKNA_QA_V3_PACKAGE');v3_inventory=os.getenv('SOKNA_QA_V3_INVENTORY');assert bool(v3_package)==bool(v3_inventory)
media_package=os.getenv('SOKNA_QA_MEDIA_PACKAGE');media_inventory=os.getenv('SOKNA_QA_MEDIA_INVENTORY');assert bool(media_package)==bool(media_inventory) and (not media_package or v3_package)
crm_package=os.getenv('SOKNA_QA_CRM_PACKAGE');crm_inventory=os.getenv('SOKNA_QA_CRM_INVENTORY');assert bool(crm_package)==bool(crm_inventory) and (not crm_package or media_package)
def check(n,v):
 if not v:raise AssertionError(n)
 checks.append(n);print('PASS '+n,flush=True)
# QA-only socket leases: reserve all allocated loopback ports until their own process binds.
# Retain the used numbers for the whole harness (even after releasing a lease).
_port_leases={}
_used_ports=set()
def port():
 for _ in range(100):
  s=socket.socket()
  try:
   s.bind(('127.0.0.1',0));n=s.getsockname()[1]
   if n in _used_ports:s.close();continue
   _used_ports.add(n);_port_leases[n]=s;return n
  except BaseException:s.close();raise
 raise RuntimeError('QA loopback port allocation exhausted')
def release_port(n):
 _port_leases.pop(n).close()
def close_port_leases():
 for s in _port_leases.values():s.close()
 _port_leases.clear()
def await_listener(proc,ports,label,startup_log=None,ready_text=None,timeout=12):
 deadline=time.monotonic()+timeout
 while time.monotonic()<deadline:
  if proc.poll() is not None:raise RuntimeError('QA '+label+' exited before listening: '+str(proc.returncode))
  log_ready=not ready_text or (startup_log.exists() and ready_text in startup_log.read_text(errors='replace'))
  listening=True
  if log_ready:
   for n in ports:
    try:
     with socket.create_connection(('127.0.0.1',n),timeout=.2):pass
    except OSError:listening=False;break
   if listening:
    time.sleep(.08)
    if proc.poll() is not None:raise RuntimeError('QA '+label+' exited at startup: '+str(proc.returncode))
    return
  time.sleep(.05)
 raise RuntimeError('QA '+label+' not ready on reserved loopback ports '+str(ports))
usr=deps/'usr';native=os.getenv('SOKNA_QA_NATIVE_PHP')=='1';external=os.getenv('SOKNA_QA_EXTERNAL_DB')=='1';fpm=os.getenv('SOKNA_QA_FPM')=='1'
if fpm:assert native and external and os.getenv('GITHUB_ACTIONS')=='true' and os.getenv('SOKNA_DISPOSABLE_DB')=='YES'
if native:
 assert os.getenv('GITHUB_ACTIONS')=='true' and os.getenv('SOKNA_DISPOSABLE_DB')=='YES' and deps==Path('/')
 env=os.environ.copy();php=[str(usr/'bin/php'),'-d','opcache.enable=1','-d','opcache.enable_cli=1','-d','opcache.file_update_protection=0','-d','opcache.revalidate_freq=60']
else:
 ver_requested=os.getenv('SOKNA_QA_OFFLINE_PHP_VERSION','8.4');assert ver_requested=='8.4'
 env=os.environ|{'LD_LIBRARY_PATH':str(usr/'lib/x86_64-linux-gnu')+':'+str(deps/'lib/x86_64-linux-gnu')};mods=usr/'lib/php'/('20220829' if ver_requested=='8.2' else '20240924');php=[str(usr/'bin'/('php'+ver_requested)),'-n']
 for m in ['ctype','fileinfo','iconv','pdo','mysqlnd','pdo_mysql','zip','gd','mbstring','curl','tokenizer','phar','posix']:php+=['-d','extension='+str(mods/(m+'.so'))]
php+=['-d','display_errors=0','-d','log_errors=1','-d','upload_max_filesize=32M','-d','post_max_size=34M'];ver=subprocess.check_output(php+['-r','echo PHP_VERSION;'],env=env,text=True);assert ver.startswith(('8.3.','8.4.','8.5.'))
with zipfile.ZipFile(owner) as k:
 token=k.read('install-token.txt').decode();recovery=k.read('update-recovery-key.txt').decode();sk=k.read('OFFLINE-ONLY/ed25519-secret.key')
with zipfile.ZipFile(package) as z:
 entries={n:z.read(n) for n in z.namelist()};assert z.testzip() is None
 check('outer ZIP matches full inventory and no plaintext token, key, or inner ZIP',set(entries)=={x['path'] for x in meta['outer_files']} and all(digest(entries[x['path']])==x['sha256'] for x in meta['outer_files']) and all(token.encode() not in x and recovery.encode() not in x and sk not in x for x in entries.values()) and not entries['setup-package/payload.bin'].startswith(b'PK\x03\x04'))
assert meta['minimum_php_id']==80300
signed_manifest=json.loads(entries['setup-package/manifest.json'])
assert signed_manifest['transport_source_commit']==meta['transport_source_commit']
versioned=meta.get('product_version') is not None
if versioned:check('signed product, build and installer identity match delivery inventory',all(signed_manifest[k]==meta[k] for k in ('product_version','build_id','installer_version')) and meta['build_id']==meta['source_commit'] and re.fullmatch(r'[0-9]+\.[0-9]+\.[0-9]+',meta['product_version']))
assert set(entries)=={'index.php','index.html','setup.php','setup-engine.php','INSTALL-FA.txt','guide.php','setup-assets/tokens.css','setup-assets/brand-icon.png','setup-assets/setup.css','setup-assets/setup.js','setup-package/.htaccess','setup-package/payload.bin','setup-package/manifest.json','setup-package/manifest.sig','setup-check/.htaccess','setup-check/api.php','setup-check/asset.php','setup-check/index.php','setup-check/bootstrap.php'}
legacy=Path(os.environ['SOKNA_QA_LEGACY_WRAPPER']).read_bytes();assert digest(legacy)==meta['inner_wrapper_sha256']
u=pwd.getpwnam('www-data');uid,gid=u.pw_uid,u.pw_gid
with tempfile.TemporaryDirectory(prefix='sokna-zip-') as name,tempfile.TemporaryDirectory(prefix='sokna-zip-qa-',dir='/home') as hname:
 w=Path(name);w.chmod(0o755);home=Path(hname);os.chown(home,uid,gid);home.chmod(0o700)
 # This newly created disposable hosting-account fixture must not inherit runner-wide ACLs.
 # Test an unsafe default ACL separately, without changing any system/account directory.
 inherited_acl='system.posix_acl_default' in os.listxattr(home);print('QA inherited default ACL on disposable home:',inherited_acl,flush=True)
 if inherited_acl:os.removexattr(home,'system.posix_acl_default')
 def mk(p):p.mkdir();os.chown(p,uid,gid);p.chmod(0o755);return p
 def put(p,data,mode=0o644):p.write_bytes(data);os.chown(p,uid,gid);p.chmod(mode)
 def extract(p):
  for n,b in entries.items():
   x=p/n
   if not x.parent.exists():mk(x.parent)
   put(x,b)
 v3_modes=[];v3_hosts={};v3_browser=[];v3_restore=None;media_targets=[];crm_targets=[];point_targets=[];crm_route_targets=[]
 if v3_package:
  assert os.getenv('GITHUB_ACTIONS')=='true' and os.getenv('SOKNA_DISPOSABLE_DB')=='YES'
  with zipfile.ZipFile(v3_package) as zv3:v3_entries={n:zv3.read(n) for n in zv3.namelist()};assert zv3.testzip() is None
  v3_main=mk(home/'v3-main');v3_nested=mk(mk(v3_main/'nested')/'level2');v3_root=mk(home/'v3-root');v3_sub=mk(home/'v3-sub');v3_rewrite=mk(home/'v3-rewrite')
  v3_modes=[('v3-root.qa.invalid','',v3_root,'sz_v3_root','direct'),('v3-sub.qa.invalid','',v3_sub,'sz_v3_sub','direct'),('v3-main.qa.invalid','/nested/level2',v3_nested,'sz_v3_nested','direct'),('v3-rewrite.qa.invalid','',v3_rewrite,'sz_v3_rewrite','direct')]
  v3_hosts={'v3-root.qa.invalid':v3_root,'v3-sub.qa.invalid':v3_sub,'v3-main.qa.invalid':v3_main,'v3-rewrite.qa.invalid':v3_rewrite}
  v3_restore=('v3-restore.qa.invalid','',mk(home/'v3-restore'),'sz_v3_restore','direct');v3_hosts[v3_restore[0]]=v3_restore[2]
  targets=[m[2] for m in v3_modes]+[v3_restore[2]]
  if os.getenv('SOKNA_QA_ZIP_BROWSER')=='1':
   vd=mk(home/'v3-browser-direct');vr=mk(home/'v3-browser-rewrite');v3_hosts.update({'v3-browser-direct.qa.invalid':vd,'v3-browser-rewrite.qa.invalid':vr});targets.extend([vd,vr]);v3_browser=[('v3-browser-direct.qa.invalid','','sz_v3_browser_direct','direct',390),('v3-browser-rewrite.qa.invalid','','sz_v3_browser_rewrite','direct',1440)]
  for dest in targets:
   for n,b in v3_entries.items():
    p=dest/n
    if not p.parent.exists():mk(p.parent)
    put(p,b)
 if media_package:
  with zipfile.ZipFile(media_package) as zm:media_entries={n:zm.read(n) for n in zm.namelist()};assert zm.testzip() is None
  media_parent=mk(home/'media-parent');media_nested=mk(mk(media_parent/'nested')/'level2')
  media_targets=[('media-clean.qa.invalid','',mk(home/'media-clean'),'sz_media_zip_clean','direct'),('media-restore.qa.invalid','',mk(home/'media-restore'),'sz_media_zip_restore','direct'),('media-sub.qa.invalid','',mk(home/'media-sub'),'sz_media_zip_sub','direct'),('media-parent.qa.invalid','/nested/level2',media_nested,'sz_media_zip_nested','direct')]
  put(media_parent/'index.php',b'<?php echo "UNCHANGED MEDIA PARENT";')
  for host,prefix,dest,db,mode in media_targets:
   v3_hosts[host]=media_parent if prefix else dest
   for n,b in media_entries.items():
    p=dest/n
    if not p.parent.exists():mk(p.parent)
    put(p,b)
 if crm_package:
  with zipfile.ZipFile(crm_package) as z:crm_entries={n:z.read(n) for n in z.namelist()};assert z.testzip() is None
  crm_targets=[('crm-clean.qa.invalid','',mk(home/'crm-clean'),'sz_crm_clean','direct'),('crm-restore.qa.invalid','',mk(home/'crm-restore'),'sz_crm_restore','direct'),('crm-upgrade-restore.qa.invalid','',mk(home/'crm-upgrade-restore'),'sz_crm_upgrade_restore','direct'),('crm-auto-restore.qa.invalid','',mk(home/'crm-auto-restore'),'sz_crm_auto_restore','direct')]
  for host,prefix,dest,db,mode in crm_targets:
   v3_hosts[host]=dest
   for n,b in crm_entries.items():
    p=dest/n
    if not p.parent.exists():mk(p.parent)
    put(p,b)
 if crm_targets:
  crm_parent=mk(home/'crm-parent');crm_nested=mk(mk(crm_parent/'nested')/'level2');put(crm_parent/'index.php',b'<?php echo "UNCHANGED CRM PARENT";')
  crm_route_targets=[('crm-sub.qa.invalid','',mk(home/'crm-sub'),'sz_crm_sub','direct'),('crm-parent.qa.invalid','/nested/level2',crm_nested,'sz_crm_nested','direct'),('crm-scope.qa.invalid','',mk(home/'crm-scope'),'sz_crm_scope','direct')]
  for host,prefix,dest,db,mode in crm_route_targets:
   v3_hosts[host]=crm_parent if prefix else dest
   for n,b in crm_entries.items():
    p=dest/n
    if not p.parent.exists():mk(p.parent)
    put(p,b)
  point_targets=[('crm-pre-point.qa.invalid','',mk(home/'crm-pre-point'),'sz_crm_pre_point','direct'),('crm-post-point.qa.invalid','',mk(home/'crm-post-point'),'sz_crm_post_point','direct')]
  for (host,prefix,dest,db,mode),source_entries in zip(point_targets,(media_entries,crm_entries)):
   v3_hosts[host]=dest
   for n,b in source_entries.items():
    p=dest/n
    if not p.parent.exists():mk(p.parent)
    put(p,b)
 independent=mk(home/'independent');main=mk(home/'public_html');sub=mk(main/'events');nested=mk(mk(main/'nested')/'level2');retry=mk(main/'retry');bad=mk(main/'tamper');sigbad=mk(main/'bad-signature');unavailable=mk(main/'no-private');nosodium=mk(main/'no-sodium');collision=mk(main/'collision');ambiguous=mk(main/'ambiguous');limited=mk(main/'limited');restore=mk(main/'restore-target');aclweb=mk(main/'acl-fixture');browser_mobile=mk(main/'browser-mobile');browser_desktop=mk(main/'browser-desktop');htconflict=mk(main/'host-conflict');iniconflict=mk(main/'ini-conflict');legacyconflict=mk(main/'legacy-conflict');existingsite=mk(main/'existing-site');lowlimits=mk(main/'low-limits');norewrite=mk(main/'no-rewrite')
 site=b'<?php echo "UNCHANGED MAIN SITE";';put(main/'index.php',site);ht=b'RewriteEngine On\nRewriteCond %{REQUEST_FILENAME} !-f\nRewriteCond %{REQUEST_FILENAME} !-d\nRewriteRule . index.php [L]\n';put(main/'.htaccess',ht)
 for p in (independent,sub,nested,retry,bad,sigbad,unavailable,nosodium,collision,ambiguous,limited,restore,aclweb,browser_mobile,browser_desktop,htconflict,iniconflict,legacyconflict,existingsite,lowlimits,norewrite):extract(p)
 # File Manager may rename or repack a verified archive, including explicit directory entries.
 def repack(files):
  b=io.BytesIO()
  with zipfile.ZipFile(b,'w',zipfile.ZIP_DEFLATED) as z:
   for n in ('setup-assets/','setup-package/','setup-check/'):z.writestr(n,b'')
   for n,v in files.items():z.writestr(n,v)
  return b.getvalue()
 renamed='SOKNA Events (1).zip';repacked='SOKNA-EVENTS-0.5.1.zip';historical='SOKNA Events older.zip'
 old=dict(entries);m=json.loads(old['setup-package/manifest.json']);old['guide.php']+=b'\n<!-- historical QA fixture -->';m['files']['guide.php']={'bytes':len(old['guide.php']),'sha256':digest(old['guide.php'])};raw=json.dumps(m,sort_keys=True,separators=(',',':')).encode();old['setup-package/manifest.json']=raw
 old['setup-package/manifest.sig']=subprocess.run(php+['-r',r'$v=json_decode(stream_get_contents(STDIN),true);echo base64_encode(sodium_crypto_sign_detached("sokna-setup-zip-v2\0".base64_decode($v["raw"]),base64_decode($v["sk"])));'],input=json.dumps({'raw':base64.b64encode(raw).decode(),'sk':base64.b64encode(sk).decode()}).encode(),capture_output=True,check=True,env=env).stdout
 oldbytes=repack(old)
 for p in (independent,sub,nested,browser_mobile,browser_desktop):
  put(p/renamed,package.read_bytes());put(p/repacked,repack(entries));put(p/historical,oldbytes)
 archivebad=mk(main/'archive-bad');extract(archivebad);put(archivebad/'damaged.zip',b'PK not a real archive')
 forged=mk(main/'archive-forged');extract(forged);changed=dict(entries);changed['guide.php']+=b'not signed';put(forged/'forged.zip',repack(changed))
 # Representative hosting files, actual owner-observed combination in all three modes.
 cp_ht=b'AddDefaultCharset ISO-8859-1\n# php -- BEGIN cPanel-generated handler, do not edit\n<IfModule mime_module>\n AddHandler application/x-httpd-ea-php83 .php .php8 .phtml\n</IfModule>\n# php -- END cPanel-generated handler, do not edit\n<IfModule php8_module>\n php_value max_execution_time 60\n php_value memory_limit 128M\n php_flag display_errors Off\n</IfModule>\nDirectoryIndex index.php index.html\n'
 ssl_ht=b'# SSL redirect from hosting panel\nRewriteEngine On\nRewriteCond %{HTTPS} off\nRewriteRule ^ https://%{HTTP_HOST}%{REQUEST_URI} [L,R=301]\n<IfModule mime_module>\n AddHandler application/x-httpd-alt-php83___lsphp .php .phtml\n</IfModule>\n'
 da_ht=b'AddDefaultCharset ISO-8859-1\n# DirectAdmin-style per-directory settings\nOptions -Indexes\nDirectoryIndex index.html index.php\n<IfModule mime_module>\n <FilesMatch "\\.php$">\n AddHandler application/x-httpd-php83 .php\n </FilesMatch>\n</IfModule>\n'
 ini=b'; managed by hosting panel\nmax_execution_time = 60\nmemory_limit = 128M\nupload_max_filesize = 64M\npost_max_size = 70M\nsession.gc_maxlifetime = 1440\n'
 hosts={independent:cp_ht,sub:ssl_ht,nested:da_ht,retry:cp_ht,browser_mobile:da_ht,browser_desktop:cp_ht,restore:cp_ht}
 if fpm:
  # php_module is not loaded by this native Apache/FPM fixture. A directive that
  # would be rejected if active is genuinely inactive at the web server.
  hosts[nested]+=b'<IfModule php_module>\n  CustomHostingDirective /private/opaque\n</IfModule>\n'
 hosts[nested]+=b'AddLanguage fa .html\nAddType image/webp .webp\nFileETag MTime Size\n'
 for wweb,htraw in hosts.items():
  put(wweb/'.htaccess',htraw);put(wweb/'.user.ini',ini);put(wweb/'sokna-install.php',legacy);mk(wweb/'.well-known');mk(wweb/'.well-known/acme-challenge');put(wweb/'.well-known/acme-challenge/sokna-qa-challenge',b'ACME challenge preserved')
 put(nested/'php.ini',ini);mk(nested/'cgi-bin')
 if fpm:
  put(lowlimits/'.user.ini',b'max_execution_time = 5\n')
  inherited_parent=mk(main/'parent-limit');inherited=mk(inherited_parent/'child');extract(inherited);put(inherited_parent/'.user.ini',b'max_execution_time = 5\n')
 put(htconflict/'.htaccess',b'RewriteEngine On\nRewriteRule ^other$ /site.php [L]\n');put(iniconflict/'.user.ini',b'auto_prepend_file = /unrelated/app.php\n');put(legacyconflict/'sokna-install.php',b'<?php echo "unrelated";');put(existingsite/'index.php',site);put(existingsite/'index.html',b'existing website')
 q=bad/'setup-package/payload.bin';b=q.read_bytes();put(q,bytes([b[0]^1])+b[1:]);q=sigbad/'setup-package/manifest.sig';b=q.read_bytes();put(q,(b'A' if b[0]!=65 else b'B')+b[1:]);put(collision/'unrelated.html',b'keep existing');put(collision/'SOKNA-EVENTS-CLEAN-INSTALL.zip',b'not the released archive');
 def root(p):return home/('sokna-events-private-'+digest(str(p).encode())[:24])
 cert=w/'cert.pem';key=w/'tls.key';subprocess.run(['openssl','req','-x509','-newkey','rsa:2048','-nodes','-days','1','-subj','/CN=localhost','-keyout',str(key),'-out',str(cert)],stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL,check=True)
 dbproc=None;db_log=None;procs=[];logs=[];apache=None
 if external:
  assert native and os.environ['SOKNA_DISPOSABLE_DB']=='YES';dbport=int(os.environ['DB_PORT']);dbver='external '+os.environ['DB_ENGINE'];cli=['mysql','--protocol=tcp','-h127.0.0.1','-P'+str(dbport),'-uroot','-pdisposable-root-only','-N','-B'];dbuserhost='%'
 else:
  dbver=subprocess.check_output([str(usr/'sbin/mariadbd'),'--version'],env=env,text=True).strip();data=w/'db';data.mkdir();sock=w/'db.sock';dbport=port();dbinit=[str(usr/'bin/mariadb-install-db'),'--no-defaults','--basedir='+str(usr),'--datadir='+str(data),'--auth-root-authentication-method=normal','--skip-test-db','--user=root']
  rr=subprocess.run(dbinit,env=env,capture_output=True,timeout=60);assert rr.returncode==0,'disposable DB init';db_log=(w/'db.log').open('wb');release_port(dbport);dbproc=subprocess.Popen([str(usr/'sbin/mariadbd'),'--no-defaults','--user=root','--basedir='+str(usr),'--datadir='+str(data),'--bind-address=127.0.0.1','--port='+str(dbport),'--socket='+str(sock),'--pid-file='+str(w/'db.pid'),'--skip-log-bin','--skip-name-resolve'],env=env,stdout=db_log,stderr=db_log,start_new_session=True);cli=[str(usr/'bin/mariadb'),'--no-defaults','--protocol=socket','--socket='+str(sock),'-uroot','-N','-B'];dbuserhost='127.0.0.1'
 def sql(q):return subprocess.check_output(cli+['-e',q],env=env,text=True).strip()
 try:
  for _ in range(100):
   if subprocess.run(cli+['-e','SELECT 1'],env=env,stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL).returncode==0:break
   time.sleep(.15)
  else:raise RuntimeError('DB startup')
  dbnames=['sz_root','sz_sub','sz_nested','sz_retry','sz_ambiguous','sz_limited','sz_restore','sz_acl','sz_browser_mobile','sz_browser_desktop','sz_occupied']+[m[3] for m in v3_modes]+[m[2] for m in v3_browser]+[m[3] for m in media_targets+crm_targets+point_targets+crm_route_targets]+(['sz_crm_migration_plan'] if crm_targets else [])+([v3_restore[3],'sz_migration_plan','sz_media_clean','sz_media_restore'] if v3_restore else []);sql(f"CREATE USER 'sz_qa'@'{dbuserhost}' IDENTIFIED BY 'disposable-ci-only';CREATE USER 'sz_read'@'{dbuserhost}' IDENTIFIED BY 'disposable-ci-only';"+''.join(f"CREATE DATABASE `{n}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci; GRANT ALL PRIVILEGES ON `{n}`.* TO 'sz_qa'@'{dbuserhost}';" for n in dbnames)+f"GRANT SELECT ON sz_limited.* TO 'sz_read'@'{dbuserhost}';CREATE TABLE sz_occupied.keep_data (id INT PRIMARY KEY);INSERT INTO sz_occupied.keep_data VALUES(123);")
  httpsport=port();httpport=port();vhosts={'root.qa.invalid':independent,'events.qa.invalid':sub,'main.qa.invalid':main,'unsafe.qa.invalid':unavailable,'sodium.qa.invalid':nosodium,'limits.qa.invalid':lowlimits,'routing.qa.invalid':norewrite}|v3_hosts
  router=w/'router.php';router.write_text(r'''<?php
  $doc=realpath(getenv('QA_DOC'));$path=explode('?',$_SERVER['REQUEST_URI'],2)[0];$file=realpath('/'.ltrim($path,'/'));
  if(!$file||!str_starts_with($file,$doc.'/')||!str_ends_with($file,'.php')||($_SERVER['REMOTE_ADDR']??'')!=='127.0.0.1'||!preg_match('~^[A-Z]+ (/[^\x00-\x20]*) HTTP/[0-9.]+$~D',$_SERVER['HTTP_X_SOKNA_QA_ORIGINAL']??'',$m)){http_response_code(404);exit;}
  $_SERVER['DOCUMENT_ROOT']=$doc;$_SERVER['SCRIPT_FILENAME']=$file;$_SERVER['SCRIPT_NAME']=substr($file,strlen($doc));$_SERVER['REQUEST_URI']=$m[1];$_SERVER['SERVER_SOFTWARE']='Apache/2.4 (local fixture)';$_SERVER['HTTPS']=($_SERVER['HTTP_X_SOKNA_QA_TLS']??'')==='on'?'on':'off';header('X-Sokna-QA-Cached: '.((function_exists('opcache_is_script_cached')&&opcache_is_script_cached($file))?'yes':'no'));require $file;
  ''');router.chmod(0o644);configs=[]
  for host,doc in vhosts.items():
   backend=port();log=(w/(host+'.log')).open('wb');logs.append(log);e=env|{'QA_DOC':str(doc)}
   if host=='unsafe.qa.invalid':e['SOKNA_PRIVATE_BASE']=str(main)
   cmd=php+(['-d','disable_functions=sodium_crypto_sign_verify_detached'] if host=='sodium.qa.invalid' else (['-d','max_execution_time=5'] if host=='limits.qa.invalid' else []))
   if fpm:
    pool=w/(host+'.fpm.conf')
    pool.write_text(f'[global]\ndaemonize = no\nerror_log = {w}/{host}.fpm-error.log\npid = {w}/{host}.fpm.pid\n[fixture]\nuser = www-data\ngroup = www-data\nlisten = 127.0.0.1:{backend}\nlisten.allowed_clients = 127.0.0.1\npm = static\npm.max_children = 2\nclear_env = yes\ncatch_workers_output = yes\nphp_admin_flag[display_errors] = off\nphp_admin_flag[log_errors] = on\nphp_admin_value[upload_max_filesize] = 32M\nphp_admin_value[post_max_size] = 34M\nphp_admin_value[opcache.file_update_protection] = 0\nphp_admin_value[opcache.revalidate_freq] = 60\n'+(f'env[SOKNA_PRIVATE_BASE] = {main}\n' if host=='unsafe.qa.invalid' else '')+('php_admin_value[disable_functions] = sodium_crypto_sign_verify_detached\n' if host=='sodium.qa.invalid' else ''))
    release_port(backend);proc=subprocess.Popen(['/usr/sbin/php-fpm8.3','-F','-y',str(pool)],env=env,stdout=log,stderr=log,start_new_session=True)
   else:
    release_port(backend);proc=subprocess.Popen(['runuser','-u','www-data','--',*cmd,'-S',f'127.0.0.1:{backend}','-t',str(doc),str(router)],env=e,stdout=log,stderr=log,start_new_session=True)
   procs.append(proc)
   await_listener(proc,[backend],host,w/(host+'.fpm-error.log') if fpm else w/(host+'.log'),'ready to handle connections' if fpm else 'Development Server (http://127.0.0.1:'+str(backend)+') started')
   common=f'ServerName {host}\nDocumentRoot "{doc}"\n<Directory "{doc}">\nAllowOverride {"None" if host in ("routing.qa.invalid","v3-root.qa.invalid","v3-sub.qa.invalid","v3-main.qa.invalid","v3-browser-direct.qa.invalid","v3-restore.qa.invalid","media-clean.qa.invalid","media-restore.qa.invalid","crm-clean.qa.invalid","crm-sub.qa.invalid","crm-parent.qa.invalid") else "All"}\nRequire all granted\n</Directory>\nProxyPreserveHost On\n<FilesMatch "\\.php$">\nSetHandler "proxy:http://127.0.0.1:{backend}/"\n</FilesMatch>\nRequestHeader set X-Sokna-QA-Original "expr=%{{THE_REQUEST}}"\n'
   if fpm:common=common.replace(f'proxy:http://127.0.0.1:{backend}/',f'proxy:fcgi://127.0.0.1:{backend}')
   configs.append(f'<VirtualHost 127.0.0.1:{httpsport}>\n'+common+f'SSLEngine on\nSSLCertificateFile "{cert}"\nSSLCertificateKeyFile "{key}"\nRequestHeader set X-Sokna-QA-TLS "on"\n</VirtualHost>\n<VirtualHost 127.0.0.1:{httpport}>\n'+common+'RequestHeader set X-Sokna-QA-TLS "off"\n</VirtualHost>\n')
  conf=w/'apache.conf';modules='/usr/lib/apache2/modules/'
  conf.write_text(f'ServerRoot "{w}"\nPidFile "{w}/apache.pid"\nListen 127.0.0.1:{httpsport}\nListen 127.0.0.1:{httpport}\nServerName localhost\nUser www-data\nGroup www-data\nErrorLog "{w}/apache.log"\nLogLevel warn\n'+''.join(f'LoadModule {m}_module {modules}mod_{m}.so\n' for m in ['mpm_prefork','authz_core','authz_host','dir','mime','rewrite','headers','ssl','env','proxy','proxy_http','proxy_fcgi'])+f'TypesConfig /etc/mime.types\nDirectoryIndex index.php index.html\n<Directory />\nAllowOverride None\nRequire all denied\n</Directory>\n'+''.join(configs))
  subprocess.run(['apache2','-f',str(conf),'-t'],check=True,capture_output=True);release_port(httpsport);release_port(httpport);apache=subprocess.Popen(['apache2','-f',str(conf),'-DFOREGROUND'],stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL,start_new_session=True);await_listener(apache,[httpsport,httpport],'Apache');ctx=ssl._create_unverified_context()
  def request(host,path,fields=None,plain=False,extra=None,jsonbody=None,files=None):
   po=httpport if plain else httpsport;origin=('http' if plain else 'https')+'://'+host+':'+str(po);headers={'Host':host+':'+str(po),'Origin':origin};headers.update(extra or {});body=None
   if files is not None:
    bd='sokna-qa-boundary-987';parts=[]
    for k,v in (fields or {}).items():parts+=[f'--{bd}\r\nContent-Disposition: form-data; name="{k}"\r\n\r\n{v}\r\n'.encode()]
    for k,(n,b) in files.items():parts+=[f'--{bd}\r\nContent-Disposition: form-data; name="{k}"; filename="{n}"\r\nContent-Type: application/octet-stream\r\n\r\n'.encode()+b+b'\r\n']
    body=b''.join(parts)+f'--{bd}--\r\n'.encode();headers['Content-Type']='multipart/form-data; boundary='+bd
   elif jsonbody is not None:body=json.dumps(jsonbody).encode();headers['Content-Type']='application/json'
   elif fields is not None:body=urllib.parse.urlencode(fields).encode();headers['Content-Type']='application/x-www-form-urlencoded'
   conn=http.client.HTTPConnection('127.0.0.1',po,timeout=45) if plain else http.client.HTTPSConnection('127.0.0.1',po,context=ctx,timeout=45)
   try:conn.request('POST' if body is not None else 'GET',path,body=body,headers=headers);r=conn.getresponse();return r.status,r.read(),dict(r.getheaders())
   finally:conn.close()
  def fields(db,**kw):return {'mode':'install','token':token,'db_host':'127.0.0.1','db_port':str(dbport),'db_name':db,'db_user':'sz_qa','db_password':'disposable-ci-only','admin_user':'qa-manager','admin_password':'Synthetic manager password 1405!','brand':'رویدادهای آزمایشی سکنا'}|kw
  def routing_proof(host,prefix,tok=token,prepared=False):
   st,raw,_=request(host,prefix+('/api/setup-preflight' if prepared else '/setup-check/api/preflight'),{'token':tok},extra={'Accept':'application/json'})
   return json.loads(raw)['proof'] if st==200 else ''
  def action(host,prefix,db,mode='install',**kw):
   b=fields(db,mode=mode,**kw)
   if mode=='test':b={k:v for k,v in b.items() if k not in ('brand','admin_user','admin_password')}
   st,raw,_=request(host,prefix+'/setup-check/api/preflight',{'token':b['token']},extra={'Accept':'application/json'})
   if st!=200:return st,json.loads(raw)
   b['routing_proof']=json.loads(raw)['proof']
   if mode=='install':
    st,raw,_=request(host,prefix+'/setup-check/api/preflight',b|{'mode':'prepare'},extra={'Accept':'application/json'})
    if st!=200:return st,json.loads(raw)
    b['root_proof']=routing_proof(host,prefix,b['token'],prepared=True)
   st,raw,_=request(host,prefix+('/api/setup-preflight' if mode=='install' else '/setup-check/api/preflight'),b,extra={'Accept':'application/json'});return st,json.loads(raw)
  def tablecount(db):return int(sql(f"SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='{db}'"))
  for _ in range(80):
   try:
    if request('root.qa.invalid','/setup.php')[0]==200:break
   except OSError:pass
   time.sleep(.1)
  else:
   st,b,_=request('root.qa.invalid','/setup.php');print('PREFLIGHT',st,b[-500:].decode(errors='replace'));raise RuntimeError('Apache/PHP preflight unavailable')
  if fpm:
   st,b,_=request('root.qa.invalid','/setup.php');check('actual native FastCGI PHP SAPI',st==200 and b'data-sapi="fpm-fcgi"' in b)
   st,b,_=request('main.qa.invalid','/parent-limit/child/setup.php');check('actual inherited parent .user.ini resource limit before writes',st==400 and b'resource_limit' in b and not root(inherited).exists())
  modes=[('root.qa.invalid','',independent,'sz_root'),('events.qa.invalid','',sub,'sz_sub'),('main.qa.invalid','/nested/level2',nested,'sz_nested')]
  for host,prefix,web,db in modes:
   st,b,_=request(host,prefix+'/setup.php');check(db+' ZIP preflight has six steps, no writes',st==200 and b'data-ready="1"' in b and len(re.findall(rb'data-step="[0-5]"',b))==6 and not root(web).exists() and tablecount(db)==0)
   if versioned:check(db+' wizard displays signed product and installer version',meta['product_version'].encode() in b and meta['installer_version'].encode() in b)
   gs,gb,gh=request(host,prefix+'/guide.php');check(db+' UTF-8 guide through real HTTP before install',gs==200 and 'charset=utf-8' in gh.get('Content-Type','').lower() and 'راه‌اندازی و نگهداری سامانه'.encode() in gb and b'lang="fa" dir="rtl"' in gb and b'guide.php?download=1' in gb)
   if versioned:check(db+' guide identifies exact package version',meta['product_version'].encode() in gb and meta['installer_version'].encode() in gb)
   gs,gb,gh=request(host,prefix+'/guide.php?download=1');check(db+' standalone UTF-8 HTML download',gs==200 and gh.get('Content-Disposition','').startswith('attachment;') and 'charset=utf-8' in gh.get('Content-Type','').lower() and b'<style>' in gb and b'guide.php?download=1' not in gb)
   check(db+' guide is read only',request(host,prefix+'/guide.php',{'x':'1'})[0]==405)
   rt,rb,rh=request(host,prefix+'/');check(db+' destination root opens wizard without filename',rt==303 and rh.get('Location')=='setup.php' or rt==200 and b'url=setup.php' in rb)
   check(db+' ACME challenge and existing host settings untouched before install',request(host,prefix+'/.well-known/acme-challenge/sokna-qa-challenge')[1]==b'ACME challenge preserved' and (web/'.htaccess').read_bytes()==hosts[web] and (web/'.user.ini').read_bytes()==ini and (web/'sokna-install.php').read_bytes()==legacy)
   check(db+' real webserver routing, directory index and deny probe',request(host,prefix+'/setup-check/')[1]==b'SOKNA-ROUTING-INDEX-V2' and request(host,prefix+'/setup-check/api/ping')[1]==b'SOKNA-ROUTING-API-V2' and request(host,prefix+'/setup-check/probe-route.html')[1]==b'SOKNA-ROUTING-ASSET-V2' and request(host,prefix+'/setup-check/bootstrap.php')[0] in (403,404) and request(host,prefix+'/setup-check/api.php',{'token':token},extra={'Accept':'application/json'})[0]==404 and re.fullmatch(r'[012]{39}\.[a-f0-9]{64}',routing_proof(host,prefix)) is not None)
   if fpm and web==nested:
    proof=routing_proof(host,prefix);check('native FPM server proved inactive PHP module branch',proof.split('.')[0][0]=='1')
   check(db+' extracted sealed files denied by real Apache',all(request(host,prefix+'/'+n)[0] in (403,404) for n in ('setup-package/payload.bin','setup-package/manifest.json','setup-package/manifest.sig','setup-engine.php')))
  st,_,h=request('events.qa.invalid','/setup.php',plain=True);check('pre-existing SSL redirect stays intact',st==301 and h.get('Location','').startswith('https://events.qa.invalid:'))
  st,b,_=request('limits.qa.invalid','/setup.php');check('low PHP runtime limit stops before writes',st==400 and b'resource_limit' in b and not root(lowlimits).exists())
  for pre,web,filename,code in [('/host-conflict',htconflict,'.htaccess','host_settings_conflict'),('/ini-conflict',iniconflict,'.user.ini','host_settings_conflict'),('/legacy-conflict',legacyconflict,'sokna-install.php','destination_not_empty'),('/existing-site',existingsite,'index.html','destination_not_empty')]:
   before=(web/filename).read_bytes();st,b,_=request('main.qa.invalid',pre+'/setup.php')
   if fpm and pre=='/ini-conflict':
    check('native FPM startup failure before installer execution preserves destination and DB',st==500 and (web/filename).read_bytes()==before and not root(web).exists() and tablecount('sz_root')==0)
   else:
    check(pre+' named conflict is blocked without touching existing file or DB',st==400 and code.encode() in b and filename.encode() in b and (web/filename).read_bytes()==before and not root(web).exists())
  st,b,_=request('routing.qa.invalid','/setup.php',fields('sz_root',mode='prepare',routing_proof=''),extra={'Accept':'application/json'});check('real AllowOverride None refuses prepare before DDL and leaves destination unchanged',st==400 and json.loads(b)['code']=='routing_unverified' and request('routing.qa.invalid','/setup-check/api/ping')[0]==404 and not root(norewrite).exists() and tablecount('sz_root')==0)
  # Diagnostic transport is independent of pretty routes and never authorizes installation.
  secret='SYNTHETIC-NOT-FOR-DIAGNOSTIC';query=urllib.parse.urlencode({'diagnostic':'1','stage':'3','code':'routing_unverified','host_file':'.htaccess','host_line':'7','db_password':secret,'checks':json.dumps({'initial_route_1':404,'initial_route_1_match':False,'root_pointer':secret,'unknown':secret,'archive_12':200})})
  ds,dbody,dh=request('routing.qa.invalid','/setup.php?'+query);d=json.loads(dbody)
  check('native diagnostic download with rewrite unavailable; only fixed evidence exported',ds==200 and dh.get('Content-Disposition','').startswith('attachment;') and 'no-store' in dh.get('Cache-Control','') and d['format']=='sokna-install-diagnostic-v2' and d['code']=='routing_unverified' and d['stage']==3 and d['host_file']=='.htaccess' and d['host_line']==7 and d['checks']=={'initial_route_1':404,'initial_route_1_match':False} and secret.encode() not in dbody and not root(norewrite).exists() and tablecount('sz_root')==0)
  ds,dbody,dh=request('routing.qa.invalid','/setup.php?diagnostic=1');d=json.loads(dbody);check('diagnostic fallback without JavaScript',ds==200 and d['browser_evidence']=='unavailable' and d['checks']=={})
  check('HTTP fails with actionable page',request('root.qa.invalid','/setup.php',plain=True)[0]==400 and b'https_required' in request('root.qa.invalid','/setup.php',plain=True)[1] and not root(independent).exists())
  st,b,_=request('root.qa.invalid','/setup.php',plain=True,extra={'X-Forwarded-Proto':'https','Forwarded':'proto=https;host=root.qa.invalid'});check('forged forwarded scheme cannot authorize plain HTTP',st==400 and b'https_required' in b and not root(independent).exists())
  st,b,_=request('sodium.qa.invalid','/setup.php');check('missing Sodium verification function fails with Persian UI and no writes',st==400 and b'sodium_missing' in b and not root(nosodium).exists())
  st,b,_=request('unsafe.qa.invalid','/setup.php');check('unsafe private access rejected before writes',st==400 and b'private_unavailable' in b and not root(unavailable).exists())
  for prefix,p in [('/tamper',bad),('/bad-signature',sigbad)]:
   st,b,_=request('main.qa.invalid',prefix+'/setup.php');check(prefix+' rejected before any deployment',st==400 and b'invalid_package' in b and not root(p).exists())
  for prefix,p,n in [('/archive-bad',archivebad,'damaged.zip'),('/archive-forged',forged,'forged.zip')]:
   before=(p/n).read_bytes();st,b,_=request('main.qa.invalid',prefix+'/setup.php');check(prefix+' unverified archive preserved and named, no writes',st==400 and b'destination_not_empty' in b and n.encode() in b and (p/n).read_bytes()==before and not root(p).exists())
  st,b,_=request('main.qa.invalid','/collision/setup.php');check('nonempty destination protected',st==400 and b'destination_not_empty' in b and (collision/'unrelated.html').read_bytes()==b'keep existing' and not root(collision).exists())
  st,b=action('root.qa.invalid','','sz_root','test',token='0'*64);check('wrong token rejected before DB read/deployment',st==400 and b['code']=='invalid_token' and not root(independent).exists())
  st,b,_=request('root.qa.invalid','/setup.php',fields('sz_root'),extra={'Origin':'https://unrelated.invalid','Accept':'application/json'});check('cross origin denied',st==400 and json.loads(b)['code']=='invalid_request' and not root(independent).exists())
  st,b=action('root.qa.invalid','','sz_root','test',db_password='wrong');check('bad DB password returns meaningful error without writes',st==400 and b['code']=='database_connection' and not root(independent).exists() and tablecount('sz_root')==0)
  st,b=action('root.qa.invalid','','sz_occupied','test');check('nonempty DB rejected and original data preserved',st==400 and b['code']=='database_not_empty' and sql('SELECT id FROM sz_occupied.keep_data')=='123')
  st,b=action('root.qa.invalid','','sz_root','test');check('read-only database preflight succeeds without writes',st==200 and b['ok'] and tablecount('sz_root')==0 and not root(independent).exists())
  initial=routing_proof('root.qa.invalid','');old=(independent/'.user.ini').read_bytes();put(independent/'.user.ini',old+b'; changed after proof\n');st,b,_=request('root.qa.invalid','/setup-check/api/preflight',fields('sz_root',mode='prepare',routing_proof=initial),extra={'Accept':'application/json'});check('host INI edit after proof invalidates prepare before writes',st==400 and json.loads(b)['code']=='routing_unverified' and not root(independent).exists() and tablecount('sz_root')==0);put(independent/'.user.ini',old)
  initial=routing_proof('root.qa.invalid','');mask,mac=initial.split('.');badmask=('1' if mask[0]!='1' else '2')+mask[1:];st,b,_=request('root.qa.invalid','/setup-check/api/preflight',fields('sz_root',mode='prepare',routing_proof=badmask+'.'+mac),extra={'Accept':'application/json'});check('tampered module mask cannot authorize deployment',st==400 and json.loads(b)['code']=='routing_unverified' and not root(independent).exists())
  old=(independent/'.htaccess').read_bytes();put(independent/'.htaccess',old+b'ServerSignature Off\n');st,b,_=request('root.qa.invalid','/setup.php');check('opaque active setting reaches read-only environment checks',st==200 and b'data-ready="1"' in b and request('root.qa.invalid','/setup-check/api/ping')[0]==200);st,b,_=request('root.qa.invalid','/setup-check/api/preflight',{'token':token},extra={'Accept':'application/json'});check('unclassified active setting still needs proof before mutation',st==400 and json.loads(b)['code']=='host_settings_unverified' and not root(independent).exists() and tablecount('sz_root')==0);put(independent/'.htaccess',old)
  # Real filesystem default ACL causes PHP-created files to inherit broad mode despite umask.
  aclroot=mk(root(aclweb));aclroot.chmod(0o700);acl=struct.pack('<I',2)+b''.join(struct.pack('<HHI',tag,perm,0xffffffff) for tag,perm in [(1,7),(4,5),(32,5)])
  os.setxattr(aclroot,'system.posix_acl_default',acl);st,b=action('main.qa.invalid','/acl-fixture','sz_acl','prepare');check('unsafe inherited ACL rejected before DDL and no residual probe files',st==400 and b['code']=='private_permissions' and tablecount('sz_acl')==0 and not (aclroot/'config.json').exists() and list(aclroot.iterdir())==[])
  st,b=action('main.qa.invalid','/limited','sz_limited','test',db_user='sz_read');check('read-only connection check explicitly defers write privileges',st==200 and b['ok'])
  st,b=action('main.qa.invalid','/limited','sz_limited','install',db_user='sz_read');check('DDL privilege failure is meaningful, no config or tables',st==400 and b['code']=='database_permission' and not (root(limited)/'config.json').exists() and tablecount('sz_limited')==0)
  st,b,_=request('main.qa.invalid','/limited/setup.php',{'token':token,'mode':'cancel'},extra={'Accept':'application/json'});check('cancel forbidden after DDL entry boundary',st==400 and json.loads(b)['code']=='routing_unverified' and (limited/'.htaccess').exists())
  st,b=action('main.qa.invalid','/retry','sz_retry','prepare');check('prepare phase stages verified files only, no DB writes',st==200 and b['ok'] and tablecount('sz_retry')==0 and not (root(retry)/'config.json').exists())
  st,raw,_=request('main.qa.invalid','/retry/setup.php',{'token':token,'mode':'cancel'},extra={'Accept':'application/json'});check('authenticated cancel restores exact original before DDL',st==200 and json.loads(raw)['ok'] and (retry/'.htaccess').read_bytes()==hosts[retry] and tablecount('sz_retry')==0)
  st,b=action('main.qa.invalid','/retry','sz_retry','prepare');check('prepare resumes after safe cancel',st==200 and b['ok'] and tablecount('sz_retry')==0)
  rr=root(retry);merged=(retry/'.htaccess').read_bytes();put(retry/'.htaccess',merged+b'# hosting panel edited during install\n');st,b=action('main.qa.invalid','/retry','sz_retry');check('host edit after prepare blocked, no database writes or replacement',st==400 and b['code']=='host_settings_conflict' and b['blocker']['file']=='.htaccess' and tablecount('sz_retry')==0 and (retry/'.htaccess').read_bytes().endswith(b'# hosting panel edited during install\n'));put(retry/'.htaccess',merged)
  rr=root(retry);journal=rr/'.universal-deploy.json';j=json.loads(journal.read_text());j['phase']='deploying';put(journal,json.dumps(j).encode(),0o600);put(rr/'core'/'TransactionCore.php',b'<?php // synthetic interrupted private collision',0o600);st,b=action('main.qa.invalid','/retry','sz_retry','prepare');check('interrupted pre-DDL deployment rolls back only exact managed routing to original',st==400 and b['code']=='file_conflict' and (retry/'.htaccess').read_bytes()==hosts[retry] and tablecount('sz_retry')==0 and (rr/'core'/'TransactionCore.php').read_bytes()==b'<?php // synthetic interrupted private collision');(rr/'core'/'TransactionCore.php').unlink();check('rollback removed exact executable product files before restoring host settings',not (retry/'install.php').exists() and not (retry/'restore.php').exists() and not (retry/'private-location.php').exists());put(retry/'install.php',b'<?php // unrelated collision');
  st,b=action('main.qa.invalid','/retry','sz_retry');check('interrupted file deployment refuses collision',st==400 and b['code']=='file_conflict' and (retry/'install.php').read_bytes()==b'<?php // unrelated collision' and tablecount('sz_retry')==0)
  (retry/'install.php').unlink();st,b=action('main.qa.invalid','/retry','sz_retry');print('RESUME RESULT',st,b,'tables',tablecount('sz_retry'),'phase',json.loads((rr/'install-state.json').read_text()).get('phase') if (rr/'install-state.json').exists() else 'no-state','config',(rr/'config.json').exists(),'customer',(rr/'customer').exists(),flush=True);check('simulated interrupted deployment resumes from exact safe files',st==200 and b['installed'] and tablecount('sz_retry')==31)
  check('DDL failure persists actual ambiguous intent checkpoint',json.loads((root(limited)/'install-state.json').read_text())['phase']=='ddl_running');sql('CREATE TABLE sz_limited.keep_data (id INT PRIMARY KEY);INSERT INTO sz_limited.keep_data VALUES(456)');st,b=action('main.qa.invalid','/limited','sz_limited',db_user='sz_read');check('ambiguous DDL checkpoint stops, preserves data',st==400 and b['code']=='ambiguous_install' and sql('SELECT id FROM sz_limited.keep_data')=='456' and not (root(limited)/'config.json').exists())
  for host,prefix,web,db in modes:
   st,b=action(host,prefix,db,'prepare');check(db+' actual file phase',st==200 and b['ok'] and tablecount(db)==0)
   check(db+' direct legacy install and restore POST denied before root proof',request(host,prefix+'/install.php',fields(db))[0]==403 and request(host,prefix+'/restore.php',fields(db))[0]==403 and tablecount(db)==0)
   api_st,api_b,api_h=request(host,prefix+'/api/session');check(db+' actual root API pre-DDL',api_st==503 and json.loads(api_b)=={'error':'unavailable'} and 'no-store' in api_h.get('Cache-Control',''))
   check(db+' actual root asset routing pre-DDL',all(request(host,prefix+'/'+n)[0]==200 and request(host,prefix+'/'+n)[2].get('X-Sokna-UI-Release')=='baseline' for n in ('events.html','events.js','tokens.css')))
   check(db+' all retained archive names denied after prepare',all(request(host,prefix+'/'+urllib.parse.quote(n))[0] in (403,404) for n in (renamed,repacked,historical)))
   check(db+' actual root protection pre-DDL',all(request(host,prefix+'/'+n)[0] in (403,404) for n in ('bootstrap.php','private-location.php','.htaccess','.user.ini','php.ini')))
   st,raw,_=request(host,prefix+'/api/setup-preflight',fields(db,routing_proof=routing_proof(host,prefix),root_proof='0'*64),extra={'Accept':'application/json'});check(db+' missing valid prepared root proof stops DDL',st==400 and json.loads(raw)['code']=='routing_unverified' and tablecount(db)==0)
   st,b=action(host,prefix,db);check(db+' complete exact ZIP install',st==200 and b['installed'] and b['tables']==31)
   pr=root(web);cfg=json.loads((pr/'config.json').read_text());check(db+' isolated automatic private root and exact origin/prefix',pr.parent==home and cfg['origin']==f'https://{host}:{httpsport}' and cfg['prefix']==prefix and cfg['db']['db_name']==db)
   check(db+' 31 tables and exact accepted product payload bytes',tablecount(db)==31 and all(digest(((web/x['path'][4:]) if x['path'].startswith('web/') else (pr/x['path'][8:])).read_bytes())==x['sha256'] for x in meta['inner_product_files'] if not x['sha256'].startswith('withheld') and x['path']!='web/.htaccess'))
   check(db+' private permissions, token consumption, payload cleanup',all(p.stat().st_mode&0o077==0 for p in [pr,*pr.rglob('*')]) and not (pr/'install-token.json').exists() and not (web/'setup-package/payload.bin').exists() and not (web/'SOKNA-EVENTS-CLEAN-INSTALL.zip').exists())
   check(db+' actual web API, provider gate and product pages',request(host,prefix+'/events.html')[0]==200 and request(host,prefix+'/api/session')[0]==200 and request(host,prefix+'/api/customer/session')[0]==404 and json.loads(request(host,prefix+'/api/public/brand')[1])['display_name']=='رویدادهای آزمایشی سکنا')
   if versioned:
    st,raw,_=request(host,prefix+'/api/release');info=json.loads(raw);check(db+' active version matches signed package and build',st==200 and info['product_version']==meta['product_version'] and info['build_id']==meta['build_id'] and info['release']=='baseline')
    st,raw,_=request(host,prefix+'/events.html');check(db+' actual product HTML contains active version',st==200 and f'<meta name="sokna-product-version" content="{meta["product_version"]}">'.encode() in raw)
   hp=json.loads((pr/'.setup-host-plan.json').read_text());check(db+' byte-preserved host config and private original backup with managed routing', (web/'.htaccess').read_bytes().startswith(hosts[web]) and (web/'.htaccess').read_bytes().count(b'# BEGIN SOKNA EVENTS MANAGED ROUTING')==1 and __import__('base64').b64decode(hp['original'])==hosts[web] and (web/'.user.ini').read_bytes()==ini and request(host,prefix+'/.well-known/acme-challenge/sokna-qa-challenge')[1]==b'ACME challenge preserved')
   st,b,h=request(host,prefix+'/');check(db+' product root switched to exact signed index and routes to management',st==303 and h.get('Location')=='events.html')
   check(db+' only current archives cleaned, historical archive preserved and not public',not (web/renamed).exists() and not (web/repacked).exists() and (web/historical).read_bytes()==oldbytes and request(host,prefix+'/'+urllib.parse.quote(historical))[0] in (403,404))
   check(db+' signed wizard, retained archive and old single-file installer all cleaned',all(not (web/n).exists() for n in ('setup.php','setup-engine.php','setup-assets','setup-package','setup-check','INSTALL-FA.txt','index.html','sokna-install.php','SOKNA-EVENTS-CLEAN-INSTALL.zip')))
   gs,gb,gh=request(host,prefix+'/guide.php');check(db+' exact signed guide retained after cleanup',gs==200 and 'charset=utf-8' in gh.get('Content-Type','').lower() and (web/'guide.php').read_bytes()==entries['guide.php'] and 'راه‌اندازی و نگهداری سامانه'.encode() in gb)
   st,b,_=request(host,prefix+'/setup.php');check(db+' installed gate prevents repeat after cleanup',st==404 and request(host,prefix+'/install.php')[0]==409)
   check(db+' PHP ini files not served after routing merge',request(host,prefix+'/.user.ini')[0] in (403,404) and request(host,prefix+'/php.ini')[0] in (403,404))
   check(db+' private/download exposure blocked',all(request(host,prefix+'/'+n)[0] in (403,404) for n in ('private/config.json','bootstrap.php','private-location.php','setup-package/manifest.json')))
  check('nested PHP ini and cgi-bin preserved', (nested/'php.ini').read_bytes()==ini and (nested/'cgi-bin').is_dir())
  check('independent private roots and existing main site preserved',len({root(x[2]) for x in modes})==3 and (main/'index.php').read_bytes()==site and (main/'.htaccess').read_bytes()==ht)
  st,b=action('main.qa.invalid','/restore-target','sz_restore','prepare');check('restore prepared root before redirect',st==200 and b['ok']);st,b,h=request('main.qa.invalid','/restore-target/api/setup-preflight',{'mode':'restore','token':token,'routing_proof':routing_proof('main.qa.invalid','/restore-target'),'root_proof':routing_proof('main.qa.invalid','/restore-target',prepared=True)});check('independent restore option delegates to accepted restore engine',st==303 and h.get('Location')=='/restore-target/restore.php' and not (root(restore)/'config.json').exists() and request('main.qa.invalid','/restore-target/restore.php')[0]==200)
  # Stage an owner-signed code-only fixture using the accepted unchanged updater, pin recovery, restore the actual encrypted export.
  source=Path(__file__).resolve().parents[2];private=root(sub);keypath=w/'offline-fixture.key';keypath.write_bytes(sk);keypath.chmod(0o600);upd=w/'fixture-update.zip'
  candidate_core=private/'core';candidate_version=None
  if versioned:
   candidate_core=w/'version-candidate-core';shutil.copytree(private/'core',candidate_core);p=candidate_core/'Installer.php';candidate_version='.'.join(meta['product_version'].split('.')[:2]+[str(int(meta['product_version'].split('.')[-1])+1)]);p.write_text(p.read_text().replace("PRODUCT_VERSION='"+meta['product_version']+"';","PRODUCT_VERSION='"+candidate_version+"';"))
  subprocess.run([*php,str(source/'shared-host/update/build-code.php'),str(candidate_core),'baseline','zip-install-fixture','1',str(keypath),str(upd)],env=env|{'SOKNA_COMPONENT_ROOT':str(private)},capture_output=True,check=True)
  if versioned:
   with zipfile.ZipFile(upd) as u:um=json.loads(u.read('manifest.json'));check('update signed manifest names candidate product and build',um['product_version']==candidate_version and um['build_id']==meta['build_id'])
  keypath.unlink()
  def update(a,archive=None):return request('events.qa.invalid','/update.php',{'action':a,'recovery_key':recovery},files={'archive':('fixture-update.zip',archive)} if archive is not None else None)
  st,raw,_=update('stage',upd.read_bytes());check('same trust accepts signed code update after extracted ZIP install',st==200)
  if versioned:check('update page distinguishes active and staged product versions',meta['product_version'].encode() in raw and candidate_version.encode() in raw)
  check('prepare pins recovery and blocks runtime',update('prepare')[0]==200 and request('events.qa.invalid','/api/session')[0]==503)
  st,raw,_=update('probe');check('signed publish retains installed API',st==200 and request('events.qa.invalid','/api/session')[0]==200)
  if versioned:check('published runtime reports candidate version',json.loads(request('events.qa.invalid','/api/release')[1])['product_version']==candidate_version)
  check('signed rollback retains installed API',update('rollback')[0]==200)
  if versioned:check('rollback restores exact former product version',json.loads(request('events.qa.invalid','/api/release')[1])['product_version']==meta['product_version'])
  bp='Synthetic recovery password 1405!';st,archive,h=request('events.qa.invalid','/emergency.php',{'recovery_key':recovery,'backup_password':bp,'mode':'pinned'});check('independent encrypted emergency export from exact ZIP install',st==200 and archive.startswith(b'SOKNA-SKB1\n'))
  if versioned:
   pin=w/'version-pinned.skb';plain=w/'version-pinned.zip';pin.write_bytes(archive);decoded=subprocess.run(php+['-r',r'require $argv[1];\SoknaEvents\Recovery\maintenance_secure_backup_decrypt_file($argv[2],$argv[3],$argv[4]);',str(private/'core/SecureEnvelope.php'),str(pin),str(plain),bp],env=env,capture_output=True);assert decoded.returncode==0, 'synthetic backup decrypt failed: '+decoded.stderr.decode(errors='replace')[-1000:]
   with zipfile.ZipFile(plain) as z:check('encrypted recovery manifest carries original product version and build',json.loads(z.read('manifest.json'))['product_identity']=={'product_version':meta['product_version'],'build_id':meta['build_id']})
   plain.unlink();pin.unlink()
  params={'token':token,'backup_password':bp,'db_host':'127.0.0.1','db_port':str(dbport),'db_name':'sz_restore','db_user':'sz_qa','db_password':'disposable-ci-only'}
  st,b,h=request('main.qa.invalid','/restore-target/restore.php',params,files={'archive':('fixture.skb',archive)});check('actual restore in independently prepared ZIP destination',st==200 and b'id="restored"' in b and tablecount('sz_restore')==31 and json.loads(request('main.qa.invalid','/restore-target/api/public/brand')[1])['display_name']=='رویدادهای آزمایشی سکنا')
  gs,gb,gh=request('main.qa.invalid','/restore-target/guide.php');check('guide survives restore with explicit UTF-8',gs==200 and 'charset=utf-8' in gh.get('Content-Type','').lower() and (restore/'guide.php').read_bytes()==entries['guide.php'])
  st,b,h=request('main.qa.invalid','/restore-target/');check('restored destination root starts safe finalization',st==303 and h.get('Location')=='setup.php');
  if native and not fpm:
   st,b,h=request('main.qa.invalid','/restore-target/');check('native PHP old entry actually cached before finalization',st==303 and h.get('Location')=='setup.php' and h.get('X-Sokna-QA-Cached')=='yes')
  st,b,h=request('main.qa.invalid','/restore-target/setup.php');print('RESTORE FINISH',st,h.get('Location'),'setup-present',(restore/'setup.php').exists(),'root-location',request('main.qa.invalid','/restore-target/')[2].get('Location'),'error',re.findall(rb'<small dir="ltr">([^<]+)</small>',b),'remaining',sorted(x.name for x in restore.iterdir()),flush=True);check('restored destination finalizes original product entry and cleans exact wizard',st==303 and h.get('Location')=='events.html' and not (restore/'setup.php').exists() and request('main.qa.invalid','/restore-target/')[2].get('Location')=='events.html' and (restore/'.user.ini').read_bytes()==ini)
  # Verify control selector and signed update status in actual installed bundle. Prior exact inner payload bytes were qualified in 7369953.
  st,b,_=request('events.qa.invalid','/update.php',{'action':'status','recovery_key':recovery});check('accepted control-v2 endpoint reachable after ZIP install',st==200 and b'id="result"' in b)
  if os.getenv('SOKNA_QA_ZIP_BROWSER')=='1':
   assert native and os.getenv('GITHUB_ACTIONS')=='true' and os.getenv('SOKNA_DISPOSABLE_DB')=='YES'
   from zip_browser import exercise
   visual=exercise(httpsport,fields,report.parent/'visual',check)
  if v3_package:
   from test_standalone_v3 import exercise,browser_exercise,restore_exercise
   v3_receipt=exercise(v3_package,v3_inventory,v3_modes,request,fields,tablecount,root,check,port=httpsport)
   v3_receipt['restored']=restore_exercise(v3_restore,request,fields,tablecount,root,check,archive,bp)
   upgrade=None
   if crm_targets:
    from test_contact_profiles import exercise_crm_zip,exercise_crm_migration,exercise_crm_routing
    v3_receipt['crm_zip']=exercise_crm_zip(crm_package,crm_inventory,crm_targets[:2]+crm_targets[3:],request,fields,tablecount,root,check,httpsport,evidence=report.parent/'v3-visual' if v3_browser else None,php=php,env=env)
    v3_receipt['crm_routes']=exercise_crm_routing(crm_package,crm_inventory,crm_route_targets,request,fields,tablecount,root,check,sql,port=httpsport,evidence=report.parent/'v3-visual' if v3_browser else None,php=php,env=env)
    check('v7 nested destination leaves unrelated parent intact', (crm_parent/'index.php').read_bytes()==b'<?php echo "UNCHANGED CRM PARENT";')
    def upgrade(src,event,res,projection,client,share,before):
     return exercise_crm_migration(src,crm_targets[2],crm_targets[0],event,res,projection,client,share,before,crm_inventory,request,fields,tablecount,root,check,php,env,Path(__file__).resolve().parents[2],point_targets,port=httpsport,evidence=report.parent/'v3-visual' if v3_browser else None)
   if media_targets:
    from test_routine_migration import exercise_media_zip
    v3_receipt['media_zip']=exercise_media_zip(media_package,media_inventory,media_targets,request,fields,tablecount,root,check,httpsport,sql,crm_upgrade=upgrade)
    check('v6 subfolder preserves unrelated parent bytes', (media_parent/'index.php').read_bytes()==b'<?php echo "UNCHANGED MEDIA PARENT";')
   if v3_browser:
    visual_dir=report.parent/'v3-visual';browser_exercise(httpsport,fields,v3_browser,check,evidence=visual_dir,routine_package=v3_package);v3_receipt['browser_destinations']=[m[2] for m in v3_browser]
    v3_receipt['routine_visual']=[{'name':p.name,'sha256':digest(p.read_bytes())} for p in sorted(visual_dir.glob('*-routine-*.png'))];check('actual routine browser evidence for both destinations',len(v3_receipt['routine_visual'])==42)
    v3_receipt['print_visual']=[{'name':p.name,'sha256':digest(p.read_bytes())} for p in sorted(visual_dir.glob('*-report-print-*.pdf'))];check('eight exact authorized report PDF files',len(v3_receipt['print_visual'])==8)
   # Additive migration is a new requirement. Exercise only the actual MySQL engine
   # and one installed Chromium destination; keep existing receipts and gates.
   from test_routine_migration import run_migration
   if external and os.environ.get('DB_ENGINE') in ('mysql-8.0','mariadb-10.6'):
    host,prefix,web,db,_=next(m for m in v3_modes if m[3]=='sz_v3_nested')
    v3_receipt['routine_migration']=run_migration(root(web),fields(db),'sz_migration_plan',php,env,source,check,http=(request,host,prefix))
    check('actual engine routine media migration qualified',v3_receipt['routine_migration']['engine']==('mysql' if os.environ['DB_ENGINE']=='mysql-8.0' else 'mariadb'))
   elif v3_browser:
    host,prefix,db,_,_=next(m for m in v3_browser if m[2]=='sz_v3_browser_direct')
    v3_receipt['routine_migration']=run_migration(root(v3_hosts[host]),fields(db)|{'admin_password':'abcdefgh'},'sz_migration_plan',php,env,source,check,browser=(httpsport,host,prefix,report.parent/'migration-visual'))
    v3_receipt['routine_migration']['visual']=[{'name':p.name,'sha256':digest(p.read_bytes())} for p in sorted((report.parent/'migration-visual').glob('*.png'))];check('actual browser migration visual evidence',set(x['name'] for x in v3_receipt['routine_migration']['visual'])=={f'{n}-{w}.png' for n in ('migration-preview','migration-checkpoint','migration-reauth','migration-complete','media-details-preview') for w in (390,1440)})
   if media_targets:
    check('fresh signed media ZIP schema equals signed migration destination',v3_receipt['media_zip']['schema_sha256']==v3_receipt['routine_migration']['target_schema'])
  check('exact ZIP digest unchanged throughout',digest(package.read_bytes())==original)
 except Exception:
  if (w/'apache.log').exists():print((w/'apache.log').read_text()[-1800:])
  for l in logs:
   l.flush();p=Path(l.name);print(p.name,p.read_text()[-4000:])
  raise
 finally:
  close_port_leases()
  if apache:apache.terminate();apache.wait(timeout=10)
  for proc in procs:
   try:os.killpg(proc.pid,15);proc.wait(timeout=5)
   except ProcessLookupError:pass
  if dbproc:dbproc.terminate();dbproc.wait(timeout=10);db_log.close()
  for l in logs:l.close()
report.write_text(json.dumps({'standalone_v3':v3_receipt,'zip_sha256':original,'inner_payload_sha256':meta['inner_payload_sha256'],'inner_wrapper_sha256':meta['inner_wrapper_sha256'],'source_commit':meta['source_commit'],'transport_source_commit':meta['transport_source_commit'],'php_version':ver,'php_backend':'native-fpm' if fpm else 'loopback-cli-server','database':dbver,'scope':'Apache HTTPS actual rewrite/authz; '+('native PHP-FPM' if fpm else 'PHP loopback CLI-server backend')+'; extracted ZIP in three modes; synthetic data, owner host not tested','checks':checks,'passed':len(checks),'visual':visual,'production_authorized':False,'provider_calls':'none'},ensure_ascii=False,indent=2));print('ALL PASS',len(checks),flush=True)
