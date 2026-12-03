"""Combined private tariff acceptance, actual CA-validated HTTPS/FPM/PostgreSQL and Chromium."""
import base64,http.cookiejar,json,os,pathlib,re,ssl,urllib.request,urllib.error,secrets
from playwright.sync_api import sync_playwright,expect
ROOT=pathlib.Path(os.environ['STAGE_ROOT']);OUT=pathlib.Path(os.environ['RUNNER_TEMP'])/'private-stage-evidence'/'tariff-web-results.json'
ORIGIN='https://events-stage.example.invalid';AUTH='Basic '+base64.b64encode(b'qa-gate:disposable-gate-only').decode();checks=[];complete=False
assert os.environ.get('GITHUB_ACTIONS')=='true' and os.environ.get('SOKNA_DISPOSABLE_DB')=='YES' and re.fullmatch(r'pgsql:host=127\.0\.0\.1;port=[0-9]+;dbname=sokna_events_stage_ci',os.environ['SOKNA_PDO_DSN'])
ctx=ssl.create_default_context(cafile=str(ROOT/'ca.pem'))
def check(n,v):
 checks.append({'name':n,'passed':bool(v)});print(n,bool(v),flush=True);assert v,n
class Client:
 def __init__(self):
  self.jar=http.cookiejar.CookieJar();self.op=urllib.request.build_opener(urllib.request.ProxyHandler({}),urllib.request.HTTPSHandler(context=ctx),urllib.request.HTTPCookieProcessor(self.jar));self.csrf=''
 def req(self,path,b=None,auth=True,headers=None):
  h={'Accept':'application/json'}
  if auth:h['Authorization']=AUTH
  if b is not None:h.update({'Content-Type':'application/json','Origin':ORIGIN,'X-CSRF-Token':self.csrf})
  h.update(headers or {});q=urllib.request.Request(ORIGIN+path,data=None if b is None else json.dumps(b).encode(),headers=h)
  try:r=self.op.open(q,timeout=10)
  except urllib.error.HTTPError as ex:r=ex
  with r:return r.status,r.read(1024*1024),r.headers
 def session(self):
  c,raw,h=self.req('/api/session');assert c==200;d=json.loads(raw);self.csrf=d['csrf'];return d
 def login(self,name,pw):
  self.session();c,raw,h=self.req('/api/login',{'username':name,'password':pw});
  if c==200:self.csrf=json.loads(raw)['csrf']
  return c
 def data(self,path,b):
  c,r,_=self.req(path,b);assert c==200;return json.loads(r)
import datetime as dt, uuid
from zoneinfo import ZoneInfo
try:
 a=Client();check('outer gate protects tariff API',a.req('/api/manage/action',{},auth=False)[0]==401)
 a.session();check('anonymous tariff route denied',a.req('/api/manage/action',{})[0]==401)
 check('manager login and opt-in list',a.login('qa-staff','disposable-staff-only')==200 and a.data('/api/manage/list',{})['tariff_management'] is True)
 event=str(uuid.uuid4());day=(dt.datetime.now(ZoneInfo('Asia/Tehran'))+dt.timedelta(days=2)).strftime('%Y-%m-%d')
 draft=dict(id=event,version=0,title='رویداد چند تعرفه آزمایشی',venue='سالن آزمایشی',starts_at=day+'T17:00',ends_at=day+'T19:00',capacity=30,price_irr='100000',slug='qa-combined-tariff',summary='ساختگی')
 check('create draft through real HTTPS',a.data('/api/manage/save',draft)==dict(id=event,version=1))
 def act(v,action,**kw):return a.data('/api/manage/action',dict(id=event,version=v,action=action,**kw))
 def listing():return act(1,'tariff_list')
 first=listing();check('initial tariff and editability',first['editable'] is True and len(first['tariffs'])==1 and first['tariffs'][0]['price_irr']=='100000')
 with sync_playwright() as pw:
  browser=pw.chromium.launch(args=['--no-sandbox','--no-proxy-server']);c=browser.new_context(http_credentials={'username':'qa-gate','password':'disposable-gate-only'},ignore_https_errors=False,viewport={'width':390,'height':844});p=c.new_page();errors=[];p.on('pageerror',lambda e:errors.append(str(e)));p.on('dialog',lambda d:d.accept());p.goto(ORIGIN+'/events.html',wait_until='domcontentloaded');expect(p.locator('#login')).to_be_visible(timeout=20000);p.fill('#username','qa-staff');p.fill('#password','disposable-staff-only');p.locator('#login button').click();card=p.locator('#cards article').filter(has_text=draft['title']);expect(card).to_be_visible(timeout=20000);check('real combined navigation',p.locator('#iam-link').is_visible());card.get_by_role('button',name='تعرفه‌ها',exact=True).click();expect(p.locator('#tariff-panel')).to_be_visible(timeout=20000);p.select_option('#tariff-select','');p.fill('#tariff-name','ویژه آزمایشی');p.fill('#tariff-price','30000.1');p.click('#tariff-save');expect(p.locator('#tariff-list')).to_contain_text('ویژه آزمایشی',timeout=20000);latest=listing();premium=next(t for t in latest['tariffs'] if t['name']=='ویژه آزمایشی');check('real browser save exact rial and stable first type',latest['version']==2 and premium['price_irr']=='300001' and any(t==first['tariffs'][0] for t in latest['tariffs']));p.click('#tariff-close');expect(card).to_be_visible(timeout=20000);check('multi tariff event retains edit and schedule',card.get_by_role('button',name='ویرایش',exact=True).is_visible() and card.get_by_role('button',name='آماده‌سازی رویداد',exact=True).is_visible());check('browser no script errors',not errors);c.close();browser.close()
 check('stale version rejected over HTTPS',a.req('/api/manage/action',dict(id=event,version=1,action='tariff_save',type_id=premium['id'],name=premium['name'],price_irr='0',enabled=True))[0]==409)
 meta={k:v for k,v in draft.items() if k not in ('id','version','price_irr')};meta['title']='رویداد چند تعرفه ویرایش شده';check('metadata independent',act(2,'metadata',**meta)['version']==3 and listing()['tariffs']==latest['tariffs'])
 check('schedule publish open on same multi tariff event',act(3,'schedule')['version']==4 and act(4,'publish')['version']==5 and act(5,'open')['version']==6)
 cat=a.data('/api/registration/catalog',{'event':event});check('manual catalog contains both tariffs',len(cat['types'])==2 and next(t for t in cat['types'] if t['id']==premium['id'])['price_irr']=='300001')
 hold=a.data('/api/hold',dict(event=event,type=premium['id'],first='مخاطب',last='آزمایشی',phone=None,source='in_person',quantity=2,key=uuid.uuid4().hex));check('selected tariff reservation exact amount',hold['status']=='held' and hold['amount_irr']=='600002')
 res=hold['reservation_id'];check('manual confirmation',a.data('/api/confirm',dict(event=event,reservation=res,amount_irr='600002',method='cash',reference=None,key=uuid.uuid4().hex))['status']=='confirmed')
 meta['title']='رویداد بعد از رزرو';check('edit metadata after booking',act(6,'metadata',**meta)['version']==7)
 page=a.data('/api/registration/page',dict(event=event,after=None,limit=50));check('existing reservation price remains exact',any(row['id']==res and row['amount_irr']=='600002' for row in page['rows']))
 check('tariff now read only and direct write refused',listing()['editable'] is False and a.req('/api/manage/action',dict(id=event,version=7,action='tariff_save',type_id=premium['id'],name=premium['name'],price_irr='0',enabled=True))[0]==409)
 check('checkout and candidate SQL not exposed',a.req('/api/public/checkout',{})[0]==404 and a.req('/candidate/028_event_tariffs.sql')[0]==404)
 complete=True
finally:
 OUT.parent.mkdir(exist_ok=True);OUT.write_text(json.dumps({'scope':'combined IAM and draft tariff synthetic private stage; actual CA TLS Nginx PHP-FPM PostgreSQL and Chromium; no public checkout or host deployment','checks':checks,'all_pass':complete and len(checks)==19 and all(x['passed'] for x in checks)},indent=2))
 if not complete or len(checks)!=19 or not all(x['passed'] for x in checks):raise SystemExit(1)
