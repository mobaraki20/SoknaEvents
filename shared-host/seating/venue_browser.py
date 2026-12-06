"""Exercise the actual candidate installer UI, not a mock. Only disposable packages."""
import os,re,uuid,json
from datetime import datetime,timedelta
from zoneinfo import ZoneInfo
from playwright.sync_api import sync_playwright,expect

def exercise(port,form,out,check,sales_enabled=False):
 origin=f'https://root.qa.invalid:{port}'
 with sync_playwright() as p:
  browser=p.chromium.launch(headless=True,executable_path=os.environ.get('SOKNA_CHROMIUM') or None,args=['--no-sandbox','--no-proxy-server','--host-resolver-rules=MAP root.qa.invalid 127.0.0.1'])
  ctx=browser.new_context(ignore_https_errors=True,viewport={'width':1440,'height':1000},color_scheme='light');page=ctx.new_page();page.set_default_timeout(12000);errors=[];page.on('pageerror',lambda e:errors.append(str(e)))
  # Browser network requests use the disposable Apache virtual host. No provider traffic.
  page.goto(origin+'/events.html?manage=1');expect(page.locator('#login')).to_be_visible()
  page.locator('#username').fill(form['admin_user']);page.locator('#password').fill(form['admin_password']);page.locator('#login button').click();expect(page.locator('#venue-open')).to_be_visible();page.set_viewport_size({'width':390,'height':844});page.locator('#venue-open').click();expect(page.locator('#venue-panel')).to_be_visible();expect(page.locator('#venue-empty')).to_be_visible();expect(page.locator('#venue-map-scroll')).to_be_hidden();expect(page.locator('#venue-row-tools')).to_be_hidden();expect(page.locator('#venue-save-tools')).to_be_hidden();page.screenshot(path=str(out/'venue-empty-390.png'),full_page=True);check('mobile initial hall creation displays guidance and no irrelevant canvas or row tool',True)
  def fill(n,v):page.locator('#venue-'+n).fill(str(v))
  def click(n):page.locator('#venue-'+n).click()
  fill('name','سالن تئاتر آزمایشی سکنا');fill('location','سالن نمونه · داده آزمایشی');fill('section-name','جایگاه اصلی');click('section-add');expect(page.locator('#venue-row-tools')).to_be_visible();expect(page.locator('#venue-row-count')).to_be_focused();expect(page.locator('#venue-section-select-field')).to_be_hidden();fill('row-count',2);fill('seat-count',10);page.locator('#venue-placement summary').click();fill('aisle-after',5);click('rows-add');expect(page.locator('#venue-row-label')).to_have_value('C');click('rows-add');expect(page.locator('#venue-row-label')).to_have_value('E');check('two successive automatic row batches continue labels and avoid overlap',True)
  expect(page.locator('.venue-seat')).to_have_count(40);expect(page.locator('#venue-map-scroll')).to_be_visible();expect(page.locator('#venue-save-tools')).to_be_visible();expect(page.locator('#venue-seat-status-tools')).to_be_hidden();expect(page.locator('#venue-floor-field')).to_be_hidden();page.locator('.venue-seat').first.click();expect(page.locator('#venue-seat-status-tools')).to_be_visible();click('seats-block');expect(page.locator('.venue-seat.blocked')).to_have_count(1);expect(page.locator('.venue-seat.blocked')).to_have_attribute('aria-label',re.compile('مسدود'));click('clear-select');expect(page.locator('#venue-seat-status-tools')).to_be_hidden();check('map actions depend on selection; blocked state has accessible text',True)
  if not page.locator('#venue-section-tools').evaluate('el=>el.open'):page.locator('#venue-section-tools summary').click()
  page.locator('#venue-kind').select_option('general');fill('section-name','ایستاده');fill('section-cap',20);page.locator('#venue-position-manual').check();fill('x',2);fill('y',8);click('section-add');expect(page.locator('.venue-general')).to_have_count(1)
  page.locator('details').filter(has_text='صحنه، راهرو، ورودی و خروجی').locator('summary').click();click('marker-add');expect(page.locator('.venue-marker.stage')).to_have_count(1);click('save');expect(page.locator('#note')).to_contain_text('ذخیره شد');check('actual browser creates and stores mixed venue',True)
  page.evaluate('document.fonts.ready');check('actual Vazirmatn loaded',page.evaluate("document.fonts.check('16px Vazirmatn')"))
  findings=[]
  for w in (1440,390,320,430):
   page.set_viewport_size({'width':w,'height':1000 if w==1440 else 844});page.wait_for_timeout(200);page.locator('#venue-map').scroll_into_view_if_needed();geo=page.evaluate('({width:innerWidth,scroll:document.documentElement.scrollWidth})');findings.append(geo);check('venue page no horizontal document overflow '+str(w),geo['scroll']<=w+1)
   if w<=430:
    layout=page.evaluate("""()=>{const y=id=>document.getElementById(id).getBoundingClientRect().top+scrollY;return {map_y:y('venue-map-heading'),save_y:y('venue-save-tools'),advanced_y:y('venue-placement'),row_y:y('venue-row-edit-tools'),page_height:document.documentElement.scrollHeight}}""");geo.update(layout);check('map and save precede specialist tools on mobile '+str(w),layout['map_y']<layout['advanced_y'] and layout['save_y']<layout['row_y'])
   if w in (1440,390):page.locator('.venue-map-scroll').screenshot(path=str(out/f'venue-map-{w}.png'));page.screenshot(path=str(out/f'venue-editor-{w}.png'),full_page=True)
  page.set_viewport_size({'width':1440,'height':1000});click('close');page.locator('#venue-open').click();expect(page.locator('#venue-panel')).to_be_visible();page.locator('#venue-picker').select_option(index=1);expect(page.locator('.venue-seat')).to_have_count(40);expect(page.locator('#venue-row-label')).to_have_value('E');check('reopening stored hall derives next row label from selected section',True);click('close')
  # Create an existing draft and existing tariff using authenticated real API. UI binds hall and sets price assignment.
  def api(name,body=None,csrf=None):
   v=page.evaluate('''async ({name,body,csrf})=>{const r=await fetch('api/'+name,body===null?{}:{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},body:JSON.stringify(body)});return [r.status,await r.json()]}''',{'name':name,'body':body,'csrf':csrf});assert v[0]==200,(name,v);return v[1]
  csrf=api('session')['csrf'];event=str(uuid.uuid4());start=datetime.now(ZoneInfo('Asia/Tehran'))+timedelta(days=2)
  api('manage/save',{'id':event,'version':0,'title':'اجرای آزمایشی تئاتر','venue':'سالن تئاتر آزمایشی سکنا','starts_at':start.strftime('%Y-%m-%dT%H:%M'),'ends_at':(start+timedelta(hours=2)).strftime('%Y-%m-%dT%H:%M'),'capacity':60,'slug':'synthetic-venue-browser','summary':'نمونه آزمایشی','price_irr':'2000000'},csrf)
  # See exact tariff endpoint contract in PortableWeb::manage.
  api('manage/action',{'id':event,'version':1,'action':'tariff_save','type_id':None,'name':'ردیف ویژه','price_irr':'3500000','enabled':True},csrf)
  page.reload();page.get_by_role('button',name='نقشه و جایگاه',exact=True).click();expect(page.locator('#venue-panel')).to_be_visible();page.locator('#venue-picker').select_option(index=1);expect(page.locator('.venue-seat')).to_have_count(40)
  page.locator('#venue-price-extra summary').click();page.locator('#venue-price-type').select_option(value=page.locator('#venue-price-type option').filter(has_text='ردیف ویژه').get_attribute('value'));page.locator('#venue-rule-target').select_option(index=2);click('rule-apply');click('save');expect(page.locator('#note')).to_contain_text('نقشه و تعرفه ذخیره شد');st=api('venues/event',{'event':event},csrf);check('actual UI persists existing tariff assignment and capacity',st['venue']['capacity']==59 and len(st['rules'])==1 and st['sales_enabled'] is sales_enabled)
  for w in (1440,390):
   page.set_viewport_size({'width':w,'height':1000 if w==1440 else 844});page.wait_for_timeout(150);page.locator('#venue-price-panel').scroll_into_view_if_needed();page.screenshot(path=str(out/f'venue-tariff-{w}.png'),full_page=True)
  check('browser no script errors',not errors);(out/'venue-visual-metrics.json').write_text(json.dumps({'measurements':findings,'errors':errors,'synthetic':True,'seat_sales_enabled':sales_enabled},indent=2));browser.close()
