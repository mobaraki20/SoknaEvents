"""Synthetic IAM only, actual CA-validated HTTPS/FPM/PostgreSQL and Chromium."""
import base64,http.cookiejar,json,os,pathlib,re,ssl,urllib.request,urllib.error,secrets
from playwright.sync_api import sync_playwright,expect
ROOT=pathlib.Path(os.environ['STAGE_ROOT']);OUT=pathlib.Path(os.environ['RUNNER_TEMP'])/'private-stage-evidence'/'iam-results.json'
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
try:
 a=Client();check('outer web gate protects IAM assets and API',a.req('/users.html',auth=False)[0]==401 and a.req('/api/iam/list',{},auth=False)[0]==401)
 s=a.session();check('anonymous IAM unavailable',s['authenticated'] is False and s['staff_admin'] is False and a.req('/api/iam/list',{})[0]==401)
 check('manager real login',a.login('qa-staff','disposable-staff-only')==200 and a.session()['staff_admin'] is True)
 check('IAM cross origin and CSRF rejected',a.req('/api/iam/list',{},headers={'Origin':'https://different.example.invalid'})[0]==403 and a.req('/api/iam/list',{},headers={'X-CSRF-Token':'invalid'})[0]==403)
 check('strict IAM routes and blocked checkout',all(a.req(p,b)[0]==404 for p,b in [('/api/iam/list?x=1',{}),('/api/iam/reset',{}),('/api/account/checkout',{}),('/candidate/026_staff_admin.sql',None)]))
 directory=a.data('/api/iam/list',{});role=next(x['id'] for x in directory['roles'] if x['name']=='stage-admission');event=directory['events'][0]['id'];manager=next(x['id'] for x in directory['users'] if x['username']=='qa-staff');check('scoped directory no secrets',len(directory['events'])==1 and len(directory['roles'])==3 and 'password' not in json.dumps(directory) and 'argon2' not in json.dumps(directory))
 pw=secrets.token_hex(24);staff=Client()
 with sync_playwright() as p:
  browser=p.chromium.launch(args=['--no-sandbox','--no-proxy-server']);c=browser.new_context(http_credentials={'username':'qa-gate','password':'disposable-gate-only'},ignore_https_errors=False,viewport={'width':390,'height':844});page=c.new_page();errors=[];page.on('pageerror',lambda e:errors.append(str(e)));page.goto(ORIGIN+'/events.html',wait_until='domcontentloaded');expect(page.locator('#login')).to_be_visible(timeout=20000);check('navigation hidden before login',page.locator('#iam-link').is_hidden());page.fill('#username','qa-staff');page.fill('#password','disposable-staff-only');page.locator('#login button').click();expect(page.locator('#iam-link')).to_be_visible(timeout=20000);page.click('#iam-link');expect(page.locator('#work')).to_be_visible(timeout=20000);expect(page.locator('#add')).to_be_enabled(timeout=20000);check('manager navigation and real directory',page.url==ORIGIN+'/users.html' and page.locator('#rows article').count()==1)
  page.click('#add');page.fill('#new-name','qa-admission');page.fill('#new-pass',pw);page.select_option('#role',role);page.locator('#scopes input').check();page.fill('#manager-name','qa-staff');page.fill('#manager-pass','disposable-staff-only');page.click('#submit');expect(page.locator('#rows article').filter(has_text='qa-admission')).to_be_visible(timeout=20000);check('real browser create and password cleared',page.input_value('#manager-pass')=='' and page.input_value('#new-pass')=='')
  target=next(x['id'] for x in a.data('/api/iam/list',{})['users'] if x['username']=='qa-admission')
  check('new staff real login scoped without IAM',staff.login('qa-admission',pw)==200 and staff.session()['staff_admin'] is False and staff.req('/api/iam/list',{})[0]==403 and [e['id'] for e in staff.data('/api/staff/events',{})['events']]==[event])
  check('nonmanager cannot submit manager credentials',staff.req('/api/iam/disable',{'manager_username':'qa-staff','manager_password':'disposable-staff-only','target':target})[0]==403)
  page.locator('#rows article').filter(has_text='qa-admission').get_by_role('button',name='غیرفعال‌کردن').click();page.fill('#manager-name','qa-staff');page.fill('#manager-pass','disposable-staff-only');page.click('#submit');expect(page.locator('#rows article').filter(has_text='qa-admission').get_by_text('غیرفعال',exact=True)).to_be_visible(timeout=20000);check('real browser disable',page.locator('#rows article').filter(has_text='qa-admission').locator('button').count()==0)
  status,raw,_=staff.req('/api/staff/events',{});ended=staff.session();check('already active session revoked after disable',status==401 and json.loads(raw)=={'error':'unauthorized'} and ended['authenticated'] is False and ended['staff_admin'] is False)
  check('disabled user cannot log in',Client().login('qa-admission',pw)==401)
  check('no browser page errors',not errors);c.close();browser.close()
 # Two successful changes already consumed 2 slots. Invalid username must never verify another user's password.
 body={'manager_username':'qa-staff','manager_password':'incorrect','target':target}
 check('mismatched manager username rejected',a.req('/api/iam/disable',dict(body,manager_username='qa-admission'))[0]==403)
 check('three invalid attempts consume remaining slots',all(a.req('/api/iam/disable',body)[0]==400 for _ in range(3)))
 b=Client();check('second independent manager session',b.login('qa-staff','disposable-staff-only')==200 and b.session()['staff_admin'] is True)
 status,raw,h=b.req('/api/iam/disable',dict(body,manager_password='disposable-staff-only'));check('sixth attempt blocked across sessions even with correct password',status==429 and h.get('Retry-After')=='300' and json.loads(raw)=={'error':'rate_limit'})
 check('directory still usable and no state change while limited',any(x['id']==target and x['enabled'] is False for x in b.data('/api/iam/list',{})['users']))
 check('logout revokes IAM access',b.req('/api/logout',{})[0]==200 and b.session()['authenticated'] is False and b.req('/api/iam/list',{})[0]==401)
 complete=True
finally:
 OUT.parent.mkdir(exist_ok=True);OUT.write_text(json.dumps({'scope':'actual local CA TLS Nginx PHP-FPM PostgreSQL and Chromium; 026/027 synthetic only; no production activation','checks':checks,'all_pass':complete and len(checks)==21 and all(x['passed'] for x in checks)},indent=2))
 if not complete or len(checks)!=21 or not all(x['passed'] for x in checks):raise SystemExit(1)
