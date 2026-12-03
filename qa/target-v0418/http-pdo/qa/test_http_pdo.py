"""Run only on a fresh isolated PostgreSQL instance; real HTTP->PDO, not mocked."""
import base64, json, os, pathlib, re, shutil, socket, subprocess, tempfile, time, urllib.request, urllib.error, http.cookiejar
R=pathlib.Path(__file__).resolve().parents[1]; checks=[]
def check(n,v):
 checks.append({'name':n,'passed':bool(v)});print(n,bool(v));assert v,n
if os.getenv('SOKNA_DISPOSABLE_DB')!='YES' or not re.fullmatch(r'pgsql:host=127\.0\.0\.1;port=[0-9]+;dbname=sokna_events_qa_[a-z0-9_]+',os.getenv('SOKNA_PDO_DSN','')):raise SystemExit('fresh disposable loopback DB required')
if subprocess.call(['php','-r','exit(extension_loaded("pdo_pgsql")?0:1);']):raise SystemExit('pdo_pgsql required; no tests executed')
try:
 with tempfile.TemporaryDirectory(prefix='events-http-pdo-qa-') as tmp:
  d=pathlib.Path(tmp); sd=d/'sessions';sd.mkdir(mode=0o700);(d/'qa').mkdir();(d/'migrations').mkdir();(d/'src').mkdir()
  for p in (R/'migrations').glob('00[1-5]*.sql'):shutil.copy2(p,d/'migrations'/p.name)
  shutil.copy2(R/'src/Runtime.php',d/'src/Runtime.php');shutil.copy2(R/'qa/test_pdo.php',d/'qa/test_pdo.php')
  # Reuse unchanged fixture: it creates restricted roles, seeds a confirmed two-person booking, disables actor at end.
  subprocess.run(['php',str(d/'qa/test_pdo.php')],check=True)
  shutil.copy2(d/'qa/pdo-results.json',R/'qa/http-pdo-fixture-results.json')
  with socket.socket() as s:s.bind(('127.0.0.1',0));port=s.getsockname()[1]
  origin=f'http://127.0.0.1:{port}';p=d/'config.json'; key=base64.b64encode(os.urandom(32)).decode()
  c=dict(mode='disposable-http-pdo',origin=origin,dsn=os.environ['SOKNA_PDO_DSN'],db_user='events_runtime',db_password='disposable-runtime-only',ticket_key=key,key_version='qa-http-v1',dummy_hash=subprocess.check_output(['php','-r','echo password_hash(bin2hex(random_bytes(32)),PASSWORD_ARGON2ID);'],text=True),session_dir=str(sd));p.write_text(json.dumps(c));p.chmod(0o600)
  # Trusted setup/inspection helper, not routed through HTTP; all fixtures are synthetic.
  helper=R/'qa/http_pdo_fixture.php'; env=dict(os.environ,SOKNA_HTTP_PDO_CONFIG=str(p),SOKNA_HTTP_PDO_QA='YES')
  def fixture(cmd,*args):return json.loads(subprocess.check_output(['php',str(helper),cmd,*args],env=env,text=True))
  check('fixture six migrations',fixture('setup')['ready']);
  proc=subprocess.Popen(['php','-S',f'127.0.0.1:{port}','-t',str(R/'public'),str(R/'public/index.php')],env=env,stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
  try:
   for _ in range(60):
    try:urllib.request.urlopen(origin+'/api/session',timeout=1).close();break
    except urllib.error.HTTPError as ex:raise RuntimeError('bootstrap rejected database') from ex
    except OSError:time.sleep(.05)
   jar=http.cookiejar.CookieJar();op=urllib.request.build_opener(urllib.request.HTTPCookieProcessor(jar));csrf=''
   def req(path,b=None):
    data=None if b is None else json.dumps(b).encode();headers={} if data is None else {'Content-Type':'application/json','Origin':origin,'X-CSRF-Token':csrf};q=urllib.request.Request(origin+path,data=data,headers=headers)
    try:r=op.open(q,timeout=10)
    except urllib.error.HTTPError as ex:r=ex
    with r:return r.status,json.loads(r.read())
   code,b=req('/api/session');csrf=b['csrf'];check('anonymous HTTP session',code==200 and not b['authenticated'])
   code,b=req('/api/login',{'username':'qa-staff','password':'disposable-staff-only'});check('real database HTTP login',code==200 and b['authenticated']);csrf=b['csrf']
   event='22222222-2222-4222-8222-222222222222'; typ='33333333-3333-4333-8333-333333333333'
   hold=dict(event=event,type=typ,first='HTTP',last='Fixture',phone=None,source='instagram',quantity=2,key='http-hold-1');code,h=req('/api/hold',hold);check('HTTP hold persisted',code==200 and h['status']=='held' and h['amount_irr']=='200000');check('HTTP hold retry',req('/api/hold',hold)==(200,h))
   confirm=dict(event=event,reservation=h['reservation_id'],amount_irr='200000',method='cash',reference=None,key='http-confirm-1');code,v=req('/api/confirm',confirm);check('HTTP confirm persisted',code==200 and v['status']=='confirmed');check('HTTP confirm retry',req('/api/confirm',confirm)==(200,v))
   token=fixture('ticket',h['reservation_id'])['token'];q=dict(event=event,token=token);check('issued token preview',req('/api/qr/preview',q)[1]['status']=='valid');check('preview leaves admission count zero',fixture('count',h['reservation_id'])['count']==0)
   a=dict(q,quantity=1,key='http-admit-1');code,v=req('/api/qr/admit',a);check('partial admission',code==200 and v['remaining']==1);check('partial admission retry',req('/api/qr/admit',a)==(200,v));check('remaining partial preview',req('/api/qr/preview',q)[1]['status']=='partial');check('final admission',req('/api/qr/admit',dict(a,key='http-admit-2'))[1]['remaining']==0);check('used QR rejected',req('/api/qr/admit',dict(a,key='http-admit-3'))[0]==409);check('ledger count verified',fixture('count',h['reservation_id'])['count']==2)
   fixture('disable');check('disabled account session invalidated',req('/api/session')[1]['authenticated'] is False)
  finally:proc.terminate();proc.wait(timeout=5)
finally:
 (R/'qa/http-pdo-results.json').write_text(json.dumps({'scope':'fresh disposable PG and PHP HTTP; not production','checks':checks,'all_pass':len(checks)==16 and all(x['passed'] for x in checks)},indent=2))
