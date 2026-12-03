"""Combined private visual snapshot acceptance, actual CA-validated HTTPS/FPM/PostgreSQL and Chromium."""
import base64,http.cookiejar,json,os,pathlib,re,ssl,urllib.request,urllib.error,secrets
from playwright.sync_api import sync_playwright,expect
ROOT=pathlib.Path(os.environ['STAGE_ROOT']);OUT=pathlib.Path(os.environ['RUNNER_TEMP'])/'private-stage-evidence'/'visual-web-results.json'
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
  with r:return r.status,r.read(2*1024*1024),r.headers
 def session(self):
  c,raw,h=self.req('/api/session');assert c==200;d=json.loads(raw);self.csrf=d['csrf'];return d
 def login(self,name,pw):
  self.session();c,raw,h=self.req('/api/login',{'username':name,'password':pw});
  if c==200:self.csrf=json.loads(raw)['csrf']
  return c
 def data(self,path,b):
  c,r,_=self.req(path,b);assert c==200;return json.loads(r)
import csv,io,subprocess,uuid
from PIL import Image,ImageChops,ImageStat
try:
 a=Client();a.session();check('outer gate protects visual assets',a.req('/visual-snapshot.js',auth=False)[0]==401);check('unauthenticated material and report denied',a.req('/api/ticket/retrieve',{})[0]==401 and a.req('/api/report/summary',{})[0]==401)
 check('manager real login',a.login('qa-staff','disposable-staff-only')==200)
 event=next(e['id'] for e in a.data('/api/manage/list',{})['events'] if e['slug']=='qa-private-stage');rows=a.data('/api/registration/page',dict(event=event,after=None,limit=50))['rows'];old_res=next(x['id'] for x in rows if x['last']=='آزمایشی');historical_res=next(x['id'] for x in rows if x['last']=='برند آزمایشی');
 old=a.data('/api/ticket/retrieve',dict(event=event,reservation=old_res));historical=a.data('/api/ticket/retrieve',dict(event=event,reservation=historical_res));
 check('legacy and historical appearance distinct',old['visual']['revision']==1 and old['visual']['palette']=='teal' and old['visual']['logo_jpeg'] is None and historical['visual']['revision']==2 and historical['visual']['palette']=='navy' and isinstance(historical['visual']['logo_jpeg'],str));check('ticket identity still bound to same reservation',old['reservation']==old_res and historical['reservation']==historical_res and old['display']['brand']=='QA' and historical['visual']['display_name']==historical['display']['brand'] and old['token']!=historical['token'])
 current=a.data('/api/report/summary',dict(event=event));check('current report uses fresh revision not historical ticket identity',current['visual']['revision']==3 and current['visual']['palette']=='plum' and current['visual']['logo_jpeg'] is None and current['finance'] is not None)
 viewer=Client();check('scoped report-only account login',viewer.login('qa-brand-viewer','disposable-viewer-only')==200);v=viewer.data('/api/report/summary',dict(event=event));check('report-only finance masked, ticket denied',v['finance'] is None and v['visual']==current['visual'] and viewer.req('/api/ticket/retrieve',dict(event=event,reservation=historical_res))[0]==403)
 check('foreign event, origin and CSRF denied',a.req('/api/ticket/retrieve',dict(event=str(uuid.uuid4()),reservation=historical_res))[0] in (403,409) and a.req('/api/report/summary',dict(event=event),headers={'X-CSRF-Token':'invalid'})[0]==403 and a.req('/api/ticket/retrieve',dict(event=event,reservation=old_res),headers={'Origin':'https://different.example.invalid'})[0]==403)
 check('historical image not exposed by new route',a.req('/candidate/visual-snapshots/public/visual-snapshot.js')[0]==404 and a.req('/api/visual/logo')[0]==404 and a.req('/api/public/checkout',{})[0]==404)
 with sync_playwright() as pw:
  browser=pw.chromium.launch(args=['--no-sandbox','--no-proxy-server']);cxt=browser.new_context(http_credentials={'username':'qa-gate','password':'disposable-gate-only'},ignore_https_errors=False,accept_downloads=True,viewport={'width':390,'height':844});p=cxt.new_page();errors=[];p.on('pageerror',lambda e:errors.append(str(e)));p.goto(ORIGIN+'/registration.html',wait_until='domcontentloaded');expect(p.locator('#login')).to_be_visible(timeout=20000);p.fill('#username','qa-staff');p.fill('#password','disposable-staff-only');p.locator('#login button').click();expect(p.locator('#event option[value="'+event+'"]')).to_be_attached(timeout=20000);p.select_option('#event',event);expect(p.locator('#rows .ticket-open').first).to_be_visible(timeout=20000);
  def download(last,token):
   row=p.locator('#rows .reservation-row').filter(has=p.locator('b').filter(has_text=re.compile('^مخاطب '+last+'$')));expect(row).to_have_count(1);row.locator('.ticket-open').click();expect(p.locator('#ticket-card')).to_be_visible(timeout=20000);p.wait_for_function('!busy');p.wait_for_timeout(500)
   with p.expect_download(timeout=20000) as dl:p.click('#ticket-full')
   path=dl.value.path();raw=path.read_bytes();assert subprocess.check_output(['zbarimg','--quiet','--raw',str(path)],stderr=subprocess.DEVNULL).decode().strip()==token;dl.value.delete();p.click('#ticket-close');return raw
  png1=download('آزمایشی',old['token']);png2=download('برند آزمایشی',historical['token']);check('real browser PNG and independently decoded QR',Image.open(io.BytesIO(png1)).convert('RGB').getpixel((10,10))==(15,107,102) and Image.open(io.BytesIO(png2)).convert('RGB').getpixel((10,10))==(36,82,122));
  # Verify the actual historical JPEG within its bounded white panel; center brightness depends on logo artwork.
  canvas=Image.open(io.BytesIO(png2)).convert('RGB');logo=Image.open(io.BytesIO(base64.b64decode(historical['visual']['logo_jpeg'],validate=True))).convert('RGB');scale=min(180/logo.width,76/logo.height);lw=max(1,int(logo.width*scale+0.5));lh=max(1,int(logo.height*scale+0.5));x=592+(180-lw)/2;y=22+(76-lh)/2;expected=logo.resize((lw,lh),Image.Resampling.BILINEAR);actual=canvas.crop((round(x),round(y),round(x)+lw,round(y)+lh));delta=ImageStat.Stat(ImageChops.difference(actual,expected)).mean;check('historical logo panel rendered',canvas.getpixel((586,16))==(255,255,255) and max(delta)<18 and max(ImageStat.Stat(expected).stddev)>10)
  # Change active brand again after the previous profile's logo was removed. Neither old ticket may change.
  values=dict(revision=3,display_name='هویت تازه آزمایشی',product_name='Events QA',palette='charcoal',phone='',email='',logo_action='replace',image=base64.b64encode((ROOT/'release/public/brand-icon.png').read_bytes()).decode());latest=a.data('/api/brand/save',values);check('new active revision persisted',latest['revision']==4 and latest['palette']=='charcoal' and latest['logo_id'] is not None)
  check('historical material survives new active brand',a.data('/api/ticket/retrieve',dict(event=event,reservation=old_res))==old and a.data('/api/ticket/retrieve',dict(event=event,reservation=historical_res))==historical)
  check('historic rendered PNG bytes unchanged',download('آزمایشی',old['token'])==png1 and download('برند آزمایشی',historical['token'])==png2)
  p.goto(ORIGIN+'/reports.html',wait_until='domcontentloaded');expect(p.locator('#event option[value="'+event+'"]')).to_be_attached(timeout=20000);p.select_option('#event',event);expect(p.locator('#report-brand img')).to_be_visible(timeout=20000);p.wait_for_function('!busy');check('real report has active snapshot logo and revision','هویت تازه آزمایشی' in p.locator('#report-brand').inner_text() and '۴' in p.locator('#report-brand').inner_text() and p.locator('#report-brand img').evaluate('el=>el.naturalWidth>0'))
  with p.expect_download(timeout=20000) as dl:p.click('#report-csv')
  csvrows={row[0]:row[1:] for row in csv.reader(io.StringIO(dl.value.path().read_bytes().decode('utf-8-sig')))};dl.value.delete();check('real authorized CSV records exact brand revision and money',csvrows['مجموعه'][0]==latest['display_name'] and csvrows['نسخه هویت'][0]=='4' and csvrows['فروش قطعی پولی'][0]==current['finance']['sales_irr'])
  p.evaluate('()=>{window.qaPrinted=false;window.print=()=>{window.qaPrinted=true;};}');p.click('#report-print');expect(p.locator('#report-print')).to_be_enabled(timeout=20000);p.emulate_media(media='print');check('real report print snapshot and screen fit',p.evaluate('window.qaPrinted===true&&!busy') and p.locator('#report-brand').is_visible() and p.locator('.topbar').is_hidden());p.emulate_media(media='screen');check('no uncaught browser errors and responsive layout',not errors and p.evaluate('document.documentElement.scrollWidth<=innerWidth'));cxt.close()
  cxt=browser.new_context(http_credentials={'username':'qa-gate','password':'disposable-gate-only'},ignore_https_errors=False,accept_downloads=True,viewport={'width':390,'height':844});p=cxt.new_page();p.goto(ORIGIN+'/reports.html',wait_until='domcontentloaded');p.fill('#username','qa-brand-viewer');p.fill('#password','disposable-viewer-only');p.locator('#login button').click();expect(p.locator('#report-brand img')).to_be_visible(timeout=20000);p.wait_for_function('!busy')
  with p.expect_download(timeout=20000) as dl:p.click('#report-csv')
  csvrows={row[0]:row[1:] for row in csv.reader(io.StringIO(dl.value.path().read_bytes().decode('utf-8-sig')))};dl.value.delete();check('real report-only CSV excludes money','فروش قطعی پولی' not in csvrows and csvrows['نسخه هویت'][0]=='4');p.emulate_media(media='print');check('report-only print hides finance',p.locator('#finance-panel').is_hidden() and p.locator('#report-brand').is_visible());cxt.close();browser.close()
 check('report snapshot changes only on new read',current['visual']['revision']==3 and a.data('/api/report/summary',dict(event=event))['visual']['revision']==4)
 # Test revocation through the existing QR lifecycle is outside this new renderer acceptance; unchanged old tests remain authoritative.
 c,raw,h=a.req('/api/logout',{});a.csrf=json.loads(raw)['csrf'];check('logout denies visual material and report',c==200 and a.req('/api/ticket/retrieve',dict(event=event,reservation=old_res))[0]==401 and a.req('/api/report/summary',dict(event=event))[0]==401)
 complete=True
except Exception as exc:
 print("visual QA stopped: "+type(exc).__name__,flush=True)
 raise
finally:
 OUT.parent.mkdir(exist_ok=True);OUT.write_text(json.dumps({'scope':'actual local CA TLS Nginx PHP-FPM PostgreSQL and Chromium staff ticket and report visuals; no owner or public checkout, recovery or host deployment','checks':checks,'all_pass':complete and all(x['passed'] for x in checks)},indent=2));

if not complete or not all(x['passed'] for x in checks):raise SystemExit(1)
