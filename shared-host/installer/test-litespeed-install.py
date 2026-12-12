"""Native LiteSpeed acceptance for the existing extracted ZIP factory.
Run only on disposable CI infrastructure. Uses vendor image unchanged, except fixture files.
No external provider calls and no owner material.
"""
import hashlib,http.client,json,os,re,ssl,subprocess,sys,time,urllib.parse,zipfile
from pathlib import Path
from test_standalone_v3 import exercise,browser_exercise
assert os.environ.get('GITHUB_ACTIONS')=='true' and os.environ.get('SOKNA_DISPOSABLE_DB')=='YES'
package,inventory,mount,report=map(lambda x:Path(x).resolve(),sys.argv[1:]); port=int(os.environ['SOKNA_LS_PORT']);dbcontainer='sokna-ls-db';doc=mount/'html';checks=[];identity={}
def docker(*args):return subprocess.check_output(['docker',*args],text=True).strip()
def sql(q):return docker('exec',dbcontainer,'mariadb','-uroot','-pdisposable-root-only','-N','-B','-e',q)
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
result=None;error=None
try:
 for _ in range(90):
  try:
   if request('localhost','/setup.php?diagnostic=1')[0]==200:break
  except OSError:pass
  time.sleep(1)
 else:raise RuntimeError('Native LiteSpeed HTTPS not ready')
 st,raw,headers=request('localhost','/setup.php?diagnostic=1');d=json.loads(raw);identity={'sapi':d['sapi'],'php':d['php'],'server':headers.get('Server',''),'image':docker('inspect','--format','{{.Image}}','sokna-ls-web')}
 check('Native PHP LiteSpeed SAPI, PHP 8.3 and actual TLS web response',st==200 and d['sapi']=='litespeed' and d['php'].startswith('8.3.') and 'litespeed' in identity['server'].lower())
 for _ in range(60):
  try:sql('SELECT 1');break
  except subprocess.CalledProcessError:time.sleep(1)
 else:raise RuntimeError('MariaDB startup failed')
 sql("CREATE USER 'sz_qa'@'%' IDENTIFIED BY 'disposable-ci-only';CREATE DATABASE sz_ls_native CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;CREATE DATABASE sz_ls_browser CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;GRANT ALL ON sz_ls_native.* TO 'sz_qa'@'%';GRANT ALL ON sz_ls_browser.* TO 'sz_qa'@'%';")
 original=(doc/'.htaccess').read_bytes() if (doc/'.htaccess').exists() else None
 result=exercise(package,inventory,[('localhost','',doc,'sz_ls_native','direct')],request,fields,tablecount,root,check)
 check('Native host configuration preserved', (doc/'.htaccess').read_bytes()==original if original is not None else not (doc/'.htaccess').exists())
 check('Native private data outside document root with mode 0700/0600',root(doc).stat().st_mode&0o777==0o700 and (root(doc)/'config.json').stat().st_mode&0o777==0o600)
 # Add a second fresh destination only after the parent has installed.
 nested=doc/'browser';extract(nested)
 browser_exercise(port,fields,[('localhost','/browser','sz_ls_browser','direct',390)],check,evidence=report.parent/'native-visual',admission_fixture=browser_admission_fixture,routine_package=package)
 result['routine_visual']=[{'name':p.name,'sha256':hashlib.sha256(p.read_bytes()).hexdigest()} for p in sorted((report.parent/'native-visual').glob('*-routine-*.png'))];check('native actual routine browser evidence',len(result['routine_visual'])==21)
 check('Native browser installation has 31 tables and preserves parent',tablecount('sz_ls_browser')==31 and tablecount('sz_ls_native')==31 and request('localhost','/api.php?route=session')[0]==200)
 from test_routine_migration import exercise_media_zip
 media_package=Path(os.environ['SOKNA_QA_MEDIA_PACKAGE']);media_inventory=Path(os.environ['SOKNA_QA_MEDIA_INVENTORY'])
 for db in ('sz_ls_media_clean','sz_ls_media_restore'):
  sql(f"CREATE DATABASE {db} CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;GRANT ALL ON {db}.* TO 'sz_qa'@'%';")
 targets=[('localhost','/media-clean',doc/'media-clean','sz_ls_media_clean','direct'),('localhost','/media-restore',doc/'media-restore','sz_ls_media_restore','direct')]
 for _,_,dest,_,_ in targets:extract(dest,media_package)
 result['media_zip']=exercise_media_zip(media_package,media_inventory,targets,request,fields,tablecount,root,check,port,sql)
 check('Native LiteSpeed exact v6 nested install and independent restore preserve both previously installed sites',tablecount('sz_ls_native')==31 and tablecount('sz_ls_browser')==31 and request('localhost','/api.php?route=session')[0]==200 and request('localhost','/browser/api.php?route=session')[0]==200)
 from test_contact_profiles import exercise_crm_routing
 crm_package=Path(os.environ['SOKNA_QA_CRM_PACKAGE']);crm_inventory=Path(os.environ['SOKNA_QA_CRM_INVENTORY'])
 db='sz_ls_crm';sql(f"CREATE DATABASE {db} CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;GRANT ALL ON {db}.* TO 'sz_qa'@'%';")
 dest=doc/'crm';extract(dest,crm_package)
 result['crm_routes']=exercise_crm_routing(crm_package,crm_inventory,[('localhost','/crm',dest,db,'direct')],request,fields,tablecount,root,check)
 check('Native LiteSpeed exact v7 installation preserves parent and existing v6 sites',tablecount('sz_ls_native')==31 and tablecount('sz_ls_media_clean')==31 and request('localhost','/api.php?route=session')[0]==200 and request('localhost','/media-clean/api.php?route=session')[0]==200)
except Exception as exc:
 error=type(exc).__name__+': '+str(exc);raise
finally:
 report.write_text(json.dumps({'classification':'NATIVE_LITESPEED_INSTALL_PASS' if error is None else 'NATIVE_LITESPEED_INSTALL_FAIL','identity':identity,'package_sha256':hashlib.sha256(package.read_bytes()).hexdigest(),'source_commit':os.environ['GITHUB_SHA'],'checks':checks,'passed':len(checks),'result':result,'error':error,'production_authorized':False,'scope':'Official LiteSpeed Enterprise container, not owner cPanel host'},ensure_ascii=False,indent=2))
