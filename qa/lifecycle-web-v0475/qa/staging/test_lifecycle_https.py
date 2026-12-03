"""Synthetic IAM only, actual CA-validated HTTPS/FPM/PostgreSQL and Chromium."""
import base64,http.cookiejar,json,os,pathlib,re,ssl,urllib.request,urllib.error,secrets,sys
from playwright.sync_api import sync_playwright,expect
ROOT=pathlib.Path(os.environ['STAGE_ROOT']);OUT=pathlib.Path(os.environ['RUNNER_TEMP'])/'private-stage-evidence'/'lifecycle-web-results.json'
ORIGIN='https://events-stage.example.invalid';AUTH='Basic '+base64.b64encode(b'qa-gate:disposable-gate-only').decode();checks=[];complete=False;failure=None;phase="setup"
assert os.environ.get('GITHUB_ACTIONS')=='true' and os.environ.get('SOKNA_DISPOSABLE_DB')=='YES' and re.fullmatch(r'pgsql:host=127\.0\.0\.1;port=[0-9]+;dbname=sokna_events_stage_ci',os.environ['SOKNA_PDO_DSN'])
ctx=ssl.create_default_context(cafile=str(ROOT/'ca.pem'))
def check(n,v):
 checks.append({'name':n,'passed':bool(v)});print(n,bool(v),flush=True);assert v,n
class BrowserSignInError(RuntimeError):
 def __init__(self, step, status):
  super().__init__('synthetic browser sign-in did not return HTTP 200')
  self.step=step;self.status=status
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
# Preserve one synthetic pre-migration cookie only within the disposable private runner.
legacy=ROOT/'legacy-test-session.json'
if sys.argv[1:]==['before']:
 a=Client();assert a.login('qa-staff','disposable-staff-only')==200
 assert a.req('/api/iam/lifecycle/list',{})[0]==404
 cookie=next(c for c in a.jar if c.name=='__Host-events')
 fd=os.open(legacy,os.O_WRONLY|os.O_CREAT|os.O_EXCL,0o600)
 with os.fdopen(fd,'w') as f:json.dump({'cookie':cookie.value,'csrf':a.csrf},f)
 sys.exit(0)
try:
 a=Client();old=json.loads(legacy.read_text());legacy.unlink()
 status,raw,h=a.req('/api/session',headers={'Cookie':'__Host-events='+old['cookie']})
 check('legacy epochless session is invalid after activation',status==200 and json.loads(raw)['authenticated'] is False)
 check('outer gate and anonymous lifecycle denied',a.req('/users.html',auth=False)[0]==401 and a.session()['authenticated'] is False and a.req('/api/iam/lifecycle/list',{})[0]==401)
 check('manager real epoch-aware login',a.login('qa-staff','disposable-staff-only')==200 and a.session()['staff_lifecycle'] is True)
 check('origin csrf and exact route guards',a.req('/api/iam/lifecycle/list',{},headers={'Origin':'https://different.example.invalid'})[0]==403 and a.req('/api/iam/lifecycle/list',{},headers={'X-CSRF-Token':'wrong'})[0]==403 and a.req('/api/iam/lifecycle/list?x=1',{})[0]==404 and a.req('/api/public/checkout',{})[0]==404)
 def directory():return a.data('/api/iam/lifecycle/list',{})
 d=directory();event=d['events'][0]['id'];role=next(x['id'] for x in d['roles'] if x['name']=='stage-admission');rr=next(x['id'] for x in d['roles'] if x['name']=='stage-report-reader');manager=next(x for x in d['users'] if x['username']=='qa-staff')
 check('directory exposes only bounded metadata, not password or hashes',not manager['lifecycle_manageable'] and all(isinstance(x['epoch'],str) and isinstance(x['event_ids'],list) for x in d['users']) and 'password' not in json.dumps(d) and 'argon2' not in json.dumps(d))
 pw=secrets.token_hex(24);np=secrets.token_hex(24);rp=secrets.token_hex(24)
 def target():return next(x for x in directory()['users'] if x['username']=='qa-lifecycle')
 with sync_playwright() as p:
  browser=p.chromium.launch(args=['--no-sandbox','--no-proxy-server'])
  def context():return browser.new_context(http_credentials={'username':'qa-gate','password':'disposable-gate-only'},ignore_https_errors=False,viewport={'width':390,'height':844})
  c=context();page=c.new_page();errors=[];page.on('pageerror',lambda e:errors.append(str(e)));page.goto(ORIGIN+'/users.html',wait_until='domcontentloaded');expect(page.locator('#login')).to_be_visible(timeout=20000);page.fill('#username','qa-staff');page.fill('#password','disposable-staff-only');page.locator('#login button').click();expect(page.locator('#work')).to_be_visible(timeout=20000);expect(page.locator('#add')).to_be_enabled(timeout=20000)
  def manager_submit():
   page.fill('#manager-name','qa-staff');page.fill('#manager-pass','disposable-staff-only');page.click('#submit');expect(page.locator('#editor')).not_to_be_visible(timeout=20000);expect(page.locator('#work')).to_be_visible(timeout=20000);expect(page.locator('#note')).to_contain_text('تغییر ثبت شد',timeout=20000)
  def row():return page.locator('#rows article').filter(has_text='qa-lifecycle')
  page.click('#add');page.fill('#new-name','qa-lifecycle');page.fill('#new-pass',pw);page.select_option('#role',role);page.locator('#scopes input').first.check();manager_submit();expect(row()).to_be_visible();u=target()
  check('new account via real browser and session epoch',u['enabled'] and u['lifecycle_manageable'] and u['event_ids']==[event] and page.input_value('#manager-pass')=='' and page.input_value('#new-pass')=='')
  def login_context(name,password):
   bc=context();session=bc.request.get(ORIGIN+'/api/session')
   if session.status!=200:raise BrowserSignInError('session',session.status)
   s=session.json();res=bc.request.post(ORIGIN+'/api/login',data={'username':name,'password':password},headers={'Origin':ORIGIN,'X-CSRF-Token':s['csrf']})
   if res.status!=200:raise BrowserSignInError('login',res.status)
   return bc,res.json()['csrf']
  def post(bc,token,path,body={}):return bc.request.post(ORIGIN+path,data=body,headers={'Origin':ORIGIN,'X-CSRF-Token':token})
  phase='first synthetic staff sign-in'
  b1,t1=login_context('qa-lifecycle',pw)
  phase='second synthetic staff sign-in'
  b2,t2=login_context('qa-lifecycle',pw)
  phase='synthetic staff event scope'
  def scope_matches(response,expected_event):
   if response.status!=200:return False
   body=response.json()
   rows=body.get('events') if isinstance(body,dict) else None
   return isinstance(rows,list) and len(rows)==1 and isinstance(rows[0],dict) and rows[0].get('id')==expected_event
  check('two independent browser contexts login and are scoped',all(scope_matches(response,event) for response in (post(b1,t1,'/api/staff/events'),post(b2,t2,'/api/staff/events'))))
  phase='remaining staff lifecycle checks'
  # Directory permission denial and the application's distinct self-change policy.
  scope_denied=post(b1,t1,'/api/iam/lifecycle/list').status==403
  self_denied=post(b1,t1,'/api/iam/lifecycle/password',{'target':u['id'],'expected':u['epoch'],'manager_username':'qa-staff','manager_password':'disposable-staff-only','password':np}).status==400
  check('staff cannot list or change accounts',scope_denied and self_denied and target()==u)
  row().get_by_role('button',name='تغییر رمز',exact=True).click();page.fill('#new-pass',np);manager_submit();u2=target();check('real browser password change increments epoch',int(u2['epoch'])>int(u['epoch']) and page.input_value('#manager-pass')=='' and page.input_value('#new-pass')=='')
  check('both old browser sessions rejected on protected routes',post(b1,t1,'/api/staff/events').status==401 and post(b2,t2,'/api/report/events').status==401);b1.close();b2.close()
  check('old password refused and new password valid',Client().login('qa-lifecycle',pw)==401 and Client().login('qa-lifecycle',np)==200)
  b3,t3=login_context('qa-lifecycle',np)
  row().get_by_role('button',name='نقش و رویدادها',exact=True).click();check('role editor preselects actual scope',page.input_value('#role')==role and page.locator('#scopes input:checked').count()==1);page.select_option('#role',rr);manager_submit();u3=target()
  check('role change persisted and previous session invalid',u3['roles']==['stage-report-reader'] and int(u3['epoch'])>int(u2['epoch']) and post(b3,t3,'/api/staff/events').status==401);b3.close()
  b4,t4=login_context('qa-lifecycle',np);b5,t5=login_context('qa-lifecycle',np)
  check('new role can read report but no registration',post(b4,t4,'/api/report/events').status==200 and post(b4,t4,'/api/registration/catalog',{'event':event}).status==403)
  row().get_by_role('button',name='غیرفعال‌کردن',exact=True).click();manager_submit();disabled=target();check('disable changes epoch and blocks new login',not disabled['enabled'] and int(disabled['epoch'])>int(u3['epoch']) and Client().login('qa-lifecycle',np)==401)
  row().get_by_role('button',name='فعال‌سازی مجدد',exact=True).click();page.fill('#new-pass',rp);manager_submit();u4=target();check('reenable uses new password and increments epoch',u4['enabled'] and int(u4['epoch'])>int(disabled['epoch']) and Client().login('qa-lifecycle',rp)==200 and Client().login('qa-lifecycle',np)==401)
  check('sessions from before disable never revive after reenable',post(b4,t4,'/api/report/events').status==401 and post(b5,t5,'/api/report/events').status==401);b4.close();b5.close()
  check('manager protected, no unsafe form or page error',not errors and page.locator('#rows article').filter(has_text='qa-staff').locator('button').count()==0 and page.evaluate('document.documentElement.scrollWidth<=innerWidth'))
  c.close();browser.close()
 check('shared limit includes legacy create disable and new lifecycle actions',a.req('/api/iam/lifecycle/password',{'target':u4['id'],'expected':u4['epoch'],'manager_username':'qa-staff','manager_password':'disposable-staff-only','password':np})[0]==429)
 check('directory still available and account unchanged after throttle',target()==u4)
 check('logout clears authenticated manager',a.req('/api/logout',{})[0]==200 and a.session()['authenticated'] is False and a.req('/api/iam/lifecycle/list',{})[0]==401)
 complete=True
except Exception as exc:
 failure={'phase':phase,'kind':type(exc).__name__}
 if isinstance(exc,BrowserSignInError):failure.update(step=exc.step,http_status=exc.status)
finally:
 OUT.parent.mkdir(exist_ok=True);OUT.write_text(json.dumps({'scope':'actual synthetic private CA TLS Nginx PHP-FPM PostgreSQL and Chromium; 032 lifecycle; next-request invalidation only','checks':checks,'all_pass':complete and len(checks)==21 and all(x['passed'] for x in checks),'failure':failure},indent=2))
if failure is not None:print(json.dumps(failure),flush=True)
if not complete or len(checks)!=21 or not all(x['passed'] for x in checks):raise SystemExit(1)
