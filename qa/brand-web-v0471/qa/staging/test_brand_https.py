"""Combined private brand appearance acceptance, actual CA-validated HTTPS/FPM/PostgreSQL and Chromium."""
import base64,http.cookiejar,json,os,pathlib,re,ssl,urllib.request,urllib.error,secrets
from playwright.sync_api import sync_playwright,expect
ROOT=pathlib.Path(os.environ['STAGE_ROOT']);OUT=pathlib.Path(os.environ['RUNNER_TEMP'])/'private-stage-evidence'/'brand-web-results.json'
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
import hashlib,subprocess,uuid
try:
 a=Client();check('outer gate protects brand asset and API',a.req('/brand.html',auth=False)[0]==401 and a.req('/api/public/brand',auth=False)[0]==401)
 c,raw,h=a.req('/api/public/brand');initial=json.loads(raw);check('public appearance exact allowlist no session cookie',c==200 and h.get('Set-Cookie') is None and set(initial)=={'revision','display_name','product_name','palette','phone','email','logo_id'} and initial['revision']==1 and initial['display_name']=='QA' and initial['logo_id'] is None)
 a.session();check('anonymous settings denied',a.req('/api/brand/read',{})[0]==401 and a.req('/api/brand/save',{})[0]==401)
 check('manager real permission',a.login('qa-staff','disposable-staff-only')==200 and a.session()['brand_settings'] is True and a.session()['staff_admin'] is True)
 check('manager reads active profile',a.data('/api/brand/read',{})==initial and a.data('/api/manage/list',{})['tariff_management'] is True)
 check('origin and csrf enforced',a.req('/api/brand/read',{},headers={'Origin':'https://different.example.invalid'})[0]==403 and a.req('/api/brand/read',{},headers={'X-CSRF-Token':'invalid'})[0]==403)
 viewer=Client();check('viewer cannot access settings',viewer.login('qa-brand-viewer','disposable-viewer-only')==200 and viewer.session()['brand_settings'] is False and viewer.req('/api/brand/read',{})[0]==403)
 values=dict(revision=1,display_name='مجموعه برند آزمایشی',product_name='Events QA',palette='navy',phone='09000000000',email='qa@example.invalid',logo_action='keep',image=None)
 check('viewer cannot mutate settings',viewer.req('/api/brand/save',values)[0]==403)
 check('invalid input rejected without revision change',a.req('/api/brand/save',dict(values,palette='evil'))[0]==400 and a.req('/api/brand/save',dict(values,logo_action='replace',image='YWJj'))[0]==400 and a.data('/api/brand/read',{})==initial)
 # Use the known confirmed manual synthetic reservation from the unchanged private-stage regression.
 event=next(e['id'] for e in a.data('/api/manage/list',{})['events'] if e['slug']=='qa-private-stage');rows=a.data('/api/registration/page',dict(event=event,after=None,limit=50))['rows'];old_res=next(x['id'] for x in rows if x['status']=='confirmed');old=a.data('/api/ticket/retrieve',dict(event=event,reservation=old_res));check('prior ticket has original identity',old['display']['brand']=='QA')
 with sync_playwright() as pw:
  browser=pw.chromium.launch(args=['--no-sandbox','--no-proxy-server']);cxt=browser.new_context(http_credentials={'username':'qa-gate','password':'disposable-gate-only'},ignore_https_errors=False,viewport={'width':390,'height':844});p=cxt.new_page();errors=[];p.on('pageerror',lambda e:errors.append(str(e)));p.goto(ORIGIN+'/events.html',wait_until='domcontentloaded');expect(p.locator('#login')).to_be_visible(timeout=20000);check('navigation before login closed',p.locator('#brand-link').is_hidden());p.fill('#username','qa-staff');p.fill('#password','disposable-staff-only');p.locator('#login button').click();expect(p.locator('#brand-link')).to_be_visible(timeout=20000);p.click('#brand-link');expect(p.locator('#brand-form')).to_be_visible(timeout=20000);check('real manager settings form',p.input_value('#brand-name')=='QA' and p.url==ORIGIN+'/brand.html');
  p.fill('#brand-name',values['display_name']);p.fill('#brand-product',values['product_name']);p.select_option('#brand-palette','navy');p.fill('#brand-phone','۰۹۰۰۰۰۰۰۰۰۰');p.fill('#brand-email',values['email']);p.select_option('#brand-logo-action','replace');p.locator('#brand-logo').set_input_files(str(ROOT/'release/public/brand-icon.png'));expect(p.locator('#brand-preview')).to_have_attribute('src',re.compile('^blob:'));p.click('#brand-save');expect(p.locator('#brand-note')).to_have_text('تنظیمات هویت ذخیره شد.',timeout=20000);new=a.data('/api/brand/read',{});lid=new['logo_id'];check('real browser persisted exact profile and logo',new=={k:values[k] for k in ('display_name','product_name','palette','phone','email')}|{'revision':2,'logo_id':lid} and isinstance(lid,str) and re.fullmatch(r'[a-f0-9-]{36}',lid) is not None and p.input_value('#brand-logo')=='');
  expect(p.locator('.topbar .context b')).to_have_text(values['display_name']);expect(p.locator('.topbar .context img')).to_have_attribute('src','/api/brand/logo?id='+lid);p.wait_for_function("document.querySelector('.topbar .context img').complete&&document.querySelector('.topbar .context img').naturalWidth>0");check('real header palette and logo',p.evaluate("document.documentElement.style.getPropertyValue('--sc-brand')")== '#24527a' and p.locator('.topbar .context img').evaluate('el=>el.complete&&el.naturalWidth>0'));
  for page in ['events.html','registration.html','staff.html','reports.html','events-public.html','users.html']:
   p.goto(ORIGIN+'/'+page,wait_until='domcontentloaded');expect(p.locator('.topbar .context b')).to_have_text(values['display_name'],timeout=20000);expect(p.locator('.topbar .context img')).to_have_attribute('src','/api/brand/logo?id='+lid)
  check('shared brand on all six previous shells',True)
  p.goto(ORIGIN+'/events-public.html',wait_until='domcontentloaded');expect(p.locator('#brand-contacts')).to_be_visible(timeout=20000);check('public contacts and mobile layout',values['phone'] in p.locator('#brand-contacts').inner_text() and values['email'] in p.locator('#brand-contacts').inner_text() and p.evaluate('document.documentElement.scrollWidth <= innerWidth'));check('no uncaught browser errors',not errors);cxt.close();browser.close()
 c,raw,h=a.req('/api/brand/logo?id='+lid);check('real sanitized JPEG with verified file digest',c==200 and h.get('Content-Type')=='image/jpeg' and raw[:2]==b'\xff\xd8' and raw[-2:]==b'\xff\xd9' and len(raw)<=1048576 and subprocess.check_output(['sudo','-u','www-data','sha256sum',str(ROOT/'private/media'/ (lid+'.jpg'))],text=True).split()[0]==hashlib.sha256(raw).hexdigest());digest=hashlib.sha256(raw).hexdigest()
 check('arbitrary or non-brand asset denied',a.req('/api/brand/logo?id='+str(uuid.uuid4()))[0]==404 and a.req('/api/media/image?id='+lid)[0]==404 and a.req('/api/brand/logo?id='+lid+'&extra=1')[0]==404)
 check('stale update rejected',a.req('/api/brand/save',values)[0]==409 and a.data('/api/brand/read',{})==new)
 check('no-op does not create revision',a.data('/api/brand/save',dict(values,revision=2))==new)
 check('old issued ticket remains byte-equivalent',a.data('/api/ticket/retrieve',dict(event=event,reservation=old_res))==old)
 tariff=a.data('/api/registration/catalog',{'event':event})['types'][0]['id'];hold=a.data('/api/hold',dict(event=event,type=tariff,first='مخاطب',last='برند آزمایشی',phone=None,source='in_person',quantity=1,key=uuid.uuid4().hex));new_res=hold['reservation_id'];a.data('/api/confirm',dict(event=event,reservation=new_res,amount_irr=hold['amount_irr'],method='cash',reference=None,key=uuid.uuid4().hex));check('new issued ticket uses new brand name',a.data('/api/ticket/retrieve',dict(event=event,reservation=new_res))['display']['brand']==values['display_name'])
 removed=a.data('/api/brand/save',dict(values,revision=2,palette='plum',phone='',email='',logo_action='remove'));check('remove resets active logo and contacts',removed['revision']==3 and removed['logo_id'] is None and removed['phone']==removed['email']=='' and removed['palette']=='plum')
 check('previous logo no longer public but file preserved',a.req('/api/brand/logo?id='+lid)[0]==404 and subprocess.check_output(['sudo','-u','www-data','sha256sum',str(ROOT/'private/media'/(lid+'.jpg'))],text=True).split()[0]==digest)
 check('blocked routes remain absent',a.req('/api/public/checkout',{})[0]==404 and a.req('/candidate/030_brand_appearance.sql')[0]==404 and a.req('/api/recovery/restore',{})[0]==404)
 # Logout rotates both session ID and CSRF; the next request must use the new token.
 c,raw,h=a.req('/api/logout',{}); logged_out=json.loads(raw);old_csrf=a.csrf;a.csrf=logged_out.get('csrf','');check('logout denies settings but public projection remains',c==200 and logged_out.get('authenticated') is False and bool(a.csrf) and a.csrf!=old_csrf and a.req('/api/brand/read',{})[0]==401 and a.req('/api/public/brand')[0]==200)
 complete=True
finally:
 OUT.parent.mkdir(exist_ok=True);OUT.write_text(json.dumps({'scope':'actual local CA TLS Nginx PHP-FPM PostgreSQL GD and Chromium, versioned brand profile; private synthetic opt-in only; no production or checkout','checks':checks,'all_pass':complete and all(x['passed'] for x in checks)},indent=2))
 if not complete or not all(x['passed'] for x in checks):raise SystemExit(1)
