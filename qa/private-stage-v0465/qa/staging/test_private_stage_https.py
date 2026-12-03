"""Private stage acceptance: actual CA-validated HTTPS/FPM/PostgreSQL and Chromium. Synthetic CI only."""
import base64,csv,datetime as dt,http.cookiejar,io,json,os,pathlib,re,ssl,urllib.request,urllib.error,uuid
from zoneinfo import ZoneInfo
from playwright.sync_api import sync_playwright,expect
ROOT=pathlib.Path(os.environ['STAGE_ROOT']);OUT=pathlib.Path(os.environ['RUNNER_TEMP'])/'private-stage-evidence'/'results.json'
ORIGIN='https://events-stage.example.invalid';AUTH='Basic '+base64.b64encode(b'qa-gate:disposable-gate-only').decode();csrf='';checks=[];complete=False
assert os.environ.get('SOKNA_DISPOSABLE_DB')=='YES' and re.fullmatch(r'pgsql:host=127\.0\.0\.1;port=[0-9]+;dbname=sokna_events_stage_ci',os.environ['SOKNA_PDO_DSN'])
ctx=ssl.create_default_context(cafile=str(ROOT/'ca.pem'));jar=http.cookiejar.CookieJar();op=urllib.request.build_opener(urllib.request.ProxyHandler({}),urllib.request.HTTPSHandler(context=ctx),urllib.request.HTTPCookieProcessor(jar))
def check(n,v):
 checks.append({'name':n,'passed':bool(v)});print(n,bool(v),flush=True);assert v,n
def req(path,b=None,auth=True,headers=None):
 h={'Accept':'application/json'}
 if auth:h['Authorization']=AUTH
 if b is not None:h.update({'Content-Type':'application/json','Origin':ORIGIN,'X-CSRF-Token':csrf})
 h.update(headers or {});q=urllib.request.Request(ORIGIN+path,data=None if b is None else json.dumps(b).encode(),headers=h)
 try:r=op.open(q,timeout=10)
 except urllib.error.HTTPError as ex:r=ex
 with r:
  raw=r.read(1024*1024)
  return r.status,raw,r.headers

def data(path,b=None):
 code,raw,_=req(path,b);check(path+' success',code==200);return json.loads(raw)
try:
 check('web gate protects static and API',all(req(p,auth=False)[0]==401 for p in ['/','/registration.html','/registration.js','/api/session','/api/public/events']))
 check('header cannot replace web gate',req('/api/session',auth=False,headers={'Remote-User':'qa-gate','X-Forwarded-Proto':'https'})[0]==401)
 c,raw,h=req('/registration.html');check('CA verified HTTPS static exact bytes',c==200 and raw==(ROOT/'release/public/registration.html').read_bytes() and 'no-store' in h['Cache-Control'] and 'noindex' in h['X-Robots-Tag'])
 check('private source and unqualified routes denied',all(req(p)[0]==404 for p in ['/index.php','/src/Bootstrap.php','/deployment/staging/entry-candidate.php','/api/account/session','/api/public/catalog/example','/api/payment/confirm','/api/recovery/restore']))
 c,raw,h=req('/api/session');s=json.loads(raw);csrf=s['csrf'];cookie=h['Set-Cookie'] or '';check('real PHP session and secure cookie',c==200 and s['authenticated'] is False and all(x in cookie.lower() for x in ['__host-events=','secure','httponly','samesite=strict']))
 check('anonymous app read denied',req('/api/registration/events',{})[0]==401)
 check('cross origin denied',req('/api/login',{},headers={'Origin':'https://different.example.invalid'})[0]==403)
 check('invalid csrf denied',req('/api/login',{},headers={'X-CSRF-Token':'invalid'})[0]==403)
 s=data('/api/login',{'username':'qa-staff','password':'disposable-staff-only'});csrf=s['csrf'];check('real staff authenticated',s['authenticated'] is True)
 event=str(uuid.uuid4());start=(dt.datetime.now(ZoneInfo('Asia/Tehran'))+dt.timedelta(days=1)).replace(second=0,microsecond=0);end=start+dt.timedelta(hours=1)
 d=data('/api/manage/save',dict(id=event,version=0,title='رویداد آزمایشی وب',venue='سالن آزمایشی',starts_at=start.strftime('%Y-%m-%dT%H:%M'),ends_at=end.strftime('%Y-%m-%dT%H:%M'),capacity=30,price_irr='100000',slug='qa-private-stage',summary='اطلاعات ساختگی'));check('draft persisted',d=={'id':event,'version':1})
 for action,v in [('schedule',1),('publish',2),('open',3)]:
  d=data('/api/manage/action',dict(id=event,version=v,action=action));check('event '+action,d=={'id':event,'version':v+1})
 check('catalog protected publication',any(x['slug']=='qa-private-stage' for x in data('/api/public/events')['events']))
 t=data('/api/registration/catalog',{'event':event})['types'][0]['id'];d=data('/api/hold',dict(event=event,type=t,first='مخاطب',last='آزمایشی',phone=None,source='in_person',quantity=2,key=uuid.uuid4().hex));check('manual reservation',d['status']=='held' and d['amount_irr']=='200000');reservation=d['reservation_id'];d=data('/api/confirm',dict(event=event,reservation=reservation,amount_irr='200000',method='cash',reference=None,key=uuid.uuid4().hex));check('manual fixture confirmed',d['status']=='confirmed' and d['quantity']==2)
 check('foreign event read denied',req('/api/registration/page',dict(event=str(uuid.uuid4()),after=None,limit=50))[0]==403)
 check('checkout stays absent',req('/api/account/checkout',{})[0]==404 and req('/api/public/checkout',{})[0]==404)
 # Actual browser transport with local CA installed in the disposable runner trust store.
 with sync_playwright() as pw:
  browser=pw.chromium.launch(args=['--no-sandbox','--no-proxy-server']);context=browser.new_context(http_credentials={'username':'qa-gate','password':'disposable-gate-only'},ignore_https_errors=False,accept_downloads=True,viewport={'width':390,'height':844});p=context.new_page();errors=[];p.on('pageerror',lambda e:errors.append(str(e)));p.goto(ORIGIN+'/registration.html',wait_until='domcontentloaded');expect(p.locator('#login')).to_be_visible(timeout=20000);p.fill('#username','qa-staff');p.fill('#password','disposable-staff-only');p.locator('#login button').click();expect(p.locator('#event option[value="'+event+'"]')).to_be_attached(timeout=20000);p.select_option('#event',event);expect(p.locator('#roster-open')).to_be_enabled(timeout=20000);p.click('#roster-open');expect(p.locator('#roster-panel')).to_be_visible(timeout=20000);check('real roster row and quantity',p.locator('#roster-body tr').count()==1 and 'مخاطب آزمایشی' in p.locator('#roster-body').inner_text() and '۲ نفر' in p.locator('#roster-count').inner_text());
  with p.expect_download(timeout=20000) as dl:p.click('#roster-csv')
  rows=list(csv.reader(io.StringIO(dl.value.path().read_bytes().decode('utf-8-sig'))));check('real roster CSV',len(rows)==2 and len(rows[1])==8 and rows[1][3]=='مخاطب آزمایشی' and rows[1][5]=='2' and rows[1][6:]==['',''])
  p.goto(ORIGIN+'/reports.html',wait_until='domcontentloaded');expect(p.locator('#report')).to_be_visible(timeout=20000);check('same authenticated browser session',p.locator('#login').is_hidden());
  with p.expect_download(timeout=20000) as dl:p.click('#report-csv')
  summary=dict((row[0],row[1:]) for row in csv.reader(io.StringIO(dl.value.path().read_bytes().decode('utf-8-sig'))));check('real summary CSV with finance',summary.get('فروش قطعی پولی')==['200000','ریال'] and summary.get('رزرو قطعی')==['1','پرونده']);p.click('#logout');expect(p.locator('#login')).to_be_visible(timeout=20000);check('browser logout clears report',p.locator('#report').is_hidden() and not errors);context.close();browser.close()
 complete=True
finally:
 OUT.parent.mkdir(exist_ok=True);OUT.write_text(json.dumps({'scope':'actual local CA TLS, Nginx basic auth, PHP-FPM, fresh PostgreSQL 001-019, browser CSV; synthetic CI only; no public checkout or host deployment','checks':checks,'all_pass':complete and all(x['passed'] for x in checks)},indent=2))
 if not complete or not all(x['passed'] for x in checks):raise SystemExit(1)
