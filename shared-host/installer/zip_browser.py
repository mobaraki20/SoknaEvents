"""Visual acceptance from real HTTP installs of exact synthetic ZIP only."""
import os,re,json,uuid,hashlib
from pathlib import Path
from datetime import datetime,timedelta
from zoneinfo import ZoneInfo
from playwright.sync_api import sync_playwright,expect

def exercise(port,fields,out,check):
 out.mkdir(exist_ok=True,parents=True);errors=[];metrics=[];files=[];origin=f'https://main.qa.invalid:{port}'
 def screenshot(page,name,full=True):
  font=page.evaluate("async()=>{await document.fonts.load('400 16px Vazirmatn','رویداد');await document.fonts.ready;return [...document.fonts].some(f=>f.family==='Vazirmatn'&&f.status==='loaded')}");g=page.evaluate("({width:innerWidth,scroll:document.documentElement.scrollWidth,dir:document.documentElement.dir})");check(name+' actual Persian font and RTL without horizontal overflow',font and g['dir']=='rtl' and g['scroll']<=g['width']+1);metrics.append({'page':name,**g,'font_loaded':font});page.screenshot(path=str(out/(name+'.png')),full_page=full,animations='disabled');files.append(name+'.png')
 def fill(page,cfg,keys):
  for n in keys:page.locator(f'[name="{n}"]').fill(cfg[n])
 with sync_playwright() as p:
  args=['--no-sandbox','--no-proxy-server','--host-resolver-rules=MAP *.qa.invalid 127.0.0.1, EXCLUDE localhost'];kw={'args':args,'headless':True}
  if os.getenv('SOKNA_CHROMIUM'):kw['executable_path']=os.environ['SOKNA_CHROMIUM']
  browser=p.chromium.launch(**kw)
  for label,width in [('desktop',1440),('mobile',390)]:
   ctx=browser.new_context(ignore_https_errors=True,viewport={'width':width,'height':1000 if width==1440 else 844},device_scale_factor=1,color_scheme='light');page=ctx.new_page();page.set_default_timeout(20000);page.on('pageerror',lambda e:errors.append(str(e)));root=origin+'/browser-'+label;cfg=fields('sz_browser_'+label)
   resp=page.goto(root+'/guide.php',wait_until='domcontentloaded');check(label+' actual guide HTTP encoding',resp.status==200 and 'charset=utf-8' in resp.headers.get('content-type','').lower());expect(page.locator('h1')).to_have_text('راه‌اندازی و نگهداری سامانه');screenshot(page,'guide-before-'+label)
   page.goto(root+'/',wait_until='domcontentloaded');expect(page.locator('[data-step="0"]')).to_be_visible();screenshot(page,'01-welcome-'+label)
   page.locator('#next').click();expect(page.locator('[data-step="1"]')).to_be_visible();screenshot(page,'02-requirements-'+label)
   page.locator('#next').click();expect(page.locator('[data-step="2"]')).to_be_visible();expect(page.locator('#route-status')).to_have_text('مسیریابی و حفاظت فایل‌ها تأیید شد');expect(page.locator('[data-step="2"]')).to_contain_text('.user.ini');screenshot(page,'03-destination-'+label)
   page.locator('#next').click();expect(page.locator('[data-step="3"]')).to_be_visible();expect(page.locator('#route-status')).to_have_text('مسیریابی و حفاظت فایل‌ها تأیید شد');fill(page,cfg,['db_host','db_port','db_name','db_user','db_password'])
   if label=='mobile':
    expect(page.locator('#choose-install-key')).to_have_text('انتخاب فایل مجوز نصب');expect(page.locator('#install-key-file')).to_be_hidden();check('Persian file chooser button accessible and native label hidden',page.locator('#choose-install-key').is_visible())
    page.locator('#install-key-file').set_input_files({'name':'wrong.txt','mimeType':'text/plain','buffer':b'not a license'});expect(page.locator('#key-status')).to_contain_text('معتبر نیست');expect(page.locator('[name=token]')).to_have_value('')
    page.locator('#install-key-file').set_input_files({'name':'install-token.txt','mimeType':'text/plain','buffer':cfg['token'].encode()});expect(page.locator('#key-status')).to_contain_text('خوانده شد');expect(page.locator('[name=token]')).to_have_value(cfg['token']);check('owner license file read locally without named upload field',page.locator('#install-key-file').get_attribute('name') is None);expect(page.locator('#choose-install-key')).to_have_text('تغییر فایل مجوز نصب');check('local license input cleared after read',page.locator('#install-key-file').input_value()=='')
   else:fill(page,cfg,['token'])
   if label=='desktop':
    page.locator('[name="db_password"]').fill('wrong');page.locator('#db-test').click();expect(page.locator('#client-code')).to_have_text('database_connection');screenshot(page,'error-database-desktop');page.locator('[name="db_password"]').fill(cfg['db_password'])
   page.locator('#db-test').click();expect(page.locator('#db-result')).to_have_class(re.compile(r'\bsuccess\b'));screenshot(page,'04-database-'+label)
   if label=='mobile':
    for testwidth in (320,430,390):
     page.set_viewport_size({'width':testwidth,'height':844});g=page.evaluate('({width:innerWidth,scroll:document.documentElement.scrollWidth})');check('database wizard responsive '+str(testwidth),g['scroll']<=g['width']+1)
   page.locator('#next').click();expect(page.locator('[data-step="4"]')).to_be_visible();fill(page,cfg,['brand','admin_user','admin_password']);screenshot(page,'05-manager-'+label)
   page.locator('#next').click();expect(page.locator('[data-step="5"]')).to_be_visible();screenshot(page,'06-review-'+label)
   page.locator('#install-submit').click();expect(page.locator('.install-progress li.running').first).to_be_visible(timeout=20000);screenshot(page,'06-progress-'+label);expect(page.locator('#enter')).to_be_visible(timeout=45000);expect(page.locator('#final-heading')).to_have_text('سامانه آماده است.');expect(page.locator('.install-progress li.done')).to_have_count(3);screenshot(page,'07-complete-'+label)
   check(label+' real multi-step wizard installation completed',page.locator('input[name="token"]').input_value()=='' and page.locator('input[name="db_password"]').input_value()=='')
   page.locator('#enter').click();expect(page.locator('#login')).to_be_visible();screenshot(page,'08-login-'+label)
   page.locator('#username').fill(cfg['admin_user']);page.locator('#password').fill(cfg['admin_password']);page.locator('#login button').click();expect(page.locator('body')).to_have_class(re.compile(r'\bproduct-auth\b'))
   def api(name,body=None,csrf=None):
    r=page.evaluate("async({url,body,csrf})=>{const r=await fetch(url,body===null?{credentials:'same-origin'}:{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json','X-CSRF-Token':csrf||''},body:JSON.stringify(body)});return {ok:r.ok,status:r.status,data:await r.json()}}",{'url':root+'/api/'+name,'body':body,'csrf':csrf});assert r['ok'],(name,r['status']);return r['data']
   csrf=api('session')['csrf'];eid=str(uuid.uuid4());start=datetime.now(ZoneInfo('Asia/Tehran'))+timedelta(days=2)
   api('manage/save',{'id':eid,'version':0,'title':'ورکشاپ آزمایشی عطرسازی','venue':'سالن آزمایشی سکنا','starts_at':start.strftime('%Y-%m-%dT%H:%M'),'ends_at':(start+timedelta(hours=2)).strftime('%Y-%m-%dT%H:%M'),'capacity':24,'slug':'zip-installed-event','summary':'داده مصنوعی برای پذیرش نصاب جدید','price_irr':'6500000'},csrf)
   for ver,a in enumerate(('schedule','open','publish'),1):api('manage/action',{'id':eid,'version':ver,'action':a},csrf)
   cat=api('registration/catalog',{'event':eid},csrf)
   for first,last,qty in [('مریم','آزمایشی',2),('آرمان','نمونه',1)]:
    h=api('hold',{'event':eid,'type':cat['types'][0]['id'],'first':first,'last':last,'phone':None,'source':'in_person','quantity':qty,'key':uuid.uuid4().hex},csrf);api('confirm',{'event':eid,'reservation':h['reservation_id'],'amount_irr':str(6500000*qty),'method':'cash','reference':None,'key':uuid.uuid4().hex},csrf)
   check(label+' real installed product report',api('report/summary',{'event':eid},csrf)['confirmed_people']==3)
   for name in ('events','registration','staff','reports','users','brand','maintenance','events-public'):
    page.goto(root+'/'+name+'.html'+('?manage=1' if name=='events' else ''),wait_until='domcontentloaded')
    if name!='events-public':expect(page.locator('body')).to_have_class(re.compile(r'\bproduct-auth\b'))
    if name in ('registration','staff','reports'):page.locator('#event').select_option(eid)
    if name=='events':expect(page.locator('#cards')).to_contain_text('ورکشاپ آزمایشی عطرسازی')
    if name=='registration':expect(page.locator('.ticket-open').first).to_be_visible()
    if name=='reports':expect(page.locator('#report')).to_be_visible()
    if name=='brand':expect(page.locator('#brand-form')).to_be_visible();expect(page.locator('#brand-name')).to_have_value(cfg['brand'])
    if name=='events-public':expect(page.locator('#public-events')).to_contain_text('ورکشاپ آزمایشی عطرسازی')
    screenshot(page,'product-'+name+'-'+label)
    if name=='events':
     page.locator('#venue-open').click();expect(page.locator('#venue-panel')).to_be_visible();screenshot(page,'product-hall-'+label);page.locator('#venue-close').click()
   resp=page.goto(root+'/guide.php',wait_until='domcontentloaded');check(label+' installed guide HTTP encoding',resp.status==200 and 'charset=utf-8' in resp.headers.get('content-type','').lower());expect(page.locator('h1')).to_have_text('راه‌اندازی و نگهداری سامانه');screenshot(page,'guide-after-'+label)
   ctx.close()
  ctx=browser.new_context(ignore_https_errors=True,viewport={'width':390,'height':844});page=ctx.new_page();page.goto(f'https://routing.qa.invalid:{port}/setup.php',wait_until='domcontentloaded');page.locator('#next').click();page.locator('#next').click();expect(page.locator('#client-code')).to_have_text('routing_unverified');screenshot(page,'error-routing-mobile');
  with page.expect_download() as downloaded:page.locator('#diagnostic-download').click()
  report=json.loads(downloaded.value.path().read_text());assert downloaded.value.suggested_filename=='SOKNA-INSTALL-DIAGNOSTIC.json' and report['format']=='sokna-install-diagnostic-v2' and report['code']=='routing_unverified' and report['checks']['initial_route_1_match'] is False
  page.goto(origin+'/host-conflict/setup.php',wait_until='domcontentloaded');expect(page.locator('#server-error')).to_contain_text('.htaccess');screenshot(page,'error-host-conflict-mobile');page.goto(origin+'/legacy-conflict/setup.php',wait_until='domcontentloaded');expect(page.locator('#server-error')).to_contain_text('sokna-install.php');screenshot(page,'error-legacy-conflict-mobile');page.goto(f'https://sodium.qa.invalid:{port}/setup.php',wait_until='domcontentloaded');expect(page.locator('#server-error')).to_contain_text('sodium_missing');screenshot(page,'error-sodium-mobile');page.goto(f'https://unsafe.qa.invalid:{port}/setup.php',wait_until='domcontentloaded');expect(page.locator('#server-error')).to_contain_text('private_unavailable');screenshot(page,'error-private-mobile');ctx.close();browser.close()
 check('actual browser runs without JS errors',not errors);receipt={'outputs':[{'name':n,'sha256':hashlib.sha256((out/n).read_bytes()).hexdigest()} for n in files],'measurements':metrics,'errors':errors};(out/'visual-receipt.json').write_text(json.dumps(receipt,ensure_ascii=False,indent=2));return receipt
