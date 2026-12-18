"""Exercise the actual candidate installer UI, not a mock. Only disposable packages."""
import os,re,uuid,json,urllib.parse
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
  # VEN-02: actual installed editable 1200-seat draft; never save this temporary draft.
  dense_writes=[]
  def dense_trace(req):
   u=urllib.parse.urlsplit(req.url);route=urllib.parse.parse_qs(u.query).get('route',[''])[0] or u.path.split('/api/')[-1]
   if req.method=='POST' and route in ('venues/save','venues/attach','venues/detach','manage/action','manage/save'):dense_writes.append(route)
  page.on('request',dense_trace)
  try:
   fill('name','نقشه متراکم آزمایشی');fill('location','فقط پیش‌نویس');fill('section-name','جایگاه متراکم');click('section-add');fill('row-count',30);fill('seat-count',40);click('rows-add')
   seats=page.locator('#venue-map button[data-place]');expect(seats).to_have_count(1200)
   expect(page.locator('#venue-keyboard-hint')).to_be_visible()
   expect(page.locator('#venue-map button[data-place][tabindex="0"]')).to_have_count(1)
   expect(page.locator('#venue-map button[data-place][tabindex="-1"]')).to_have_count(1199)
   for width in (390,1440):
    page.set_viewport_size({'width':width,'height':900})
    seats.first.focus()
    arrow=seats.nth(1).evaluate("(b)=>b.getBoundingClientRect().left>b.parentElement.querySelector('button[data-place]').getBoundingClientRect().left?'ArrowRight':'ArrowLeft'")
    page.keyboard.press(arrow);expect(seats.nth(1)).to_be_focused()
    page.keyboard.press('ArrowDown');expect(seats.nth(41)).to_be_focused()
    expect(page.locator('#venue-map button[aria-pressed=true]')).to_have_count(0)
    page.keyboard.press('Space');expect(seats.nth(41)).to_have_attribute('aria-pressed','true')
    page.keyboard.press('Enter');expect(page.locator('#venue-map button[aria-pressed=true]')).to_have_count(0)
    page.keyboard.press('End');expect(seats.last).to_be_focused()
    key=seats.last.get_attribute('data-place');assert key
    page.keyboard.press('Tab');assert page.evaluate("!document.activeElement.closest('#venue-map')")
    page.keyboard.press('Shift+Tab');expect(seats.last).to_be_focused()
    page.keyboard.press('Home');expect(seats.first).to_be_focused()
    page.keyboard.press(arrow);expect(seats.nth(1)).to_be_focused()
    focus_key=seats.nth(1).get_attribute('data-place');click('zoom-in')
    expect(page.locator('#venue-map button[tabindex="0"]')).to_have_attribute('data-place',focus_key)
    expect(page.locator('#venue-zoom-in')).to_be_focused()
    page.locator('#venue-map button[tabindex="0"]').focus()
    assert page.evaluate('document.documentElement.scrollWidth<=innerWidth+1')
    page.screenshot(path=str(out/f'venue-dense-keyboard-{width}.png'),animations='disabled')
   assert not dense_writes
   check('VEN-02 actual 1200-seat editable map has one seat tabstop, directional focus, native selection and exit without writes',True)
   page.once('dialog',lambda dialog:dialog.accept());click('new');expect(page.locator('#venue-empty')).to_be_visible();expect(seats).to_have_count(0);expect(page.locator('#venue-keyboard-hint')).to_be_hidden()
   assert not dense_writes
   check('VEN-02 discarding temporary dense map leaves no saved revision or event mutation',True)
  finally:page.remove_listener('request',dense_trace)
  page.set_viewport_size({'width':390,'height':844})
  fill('name','سالن تئاتر آزمایشی سکنا');fill('location','سالن نمونه · داده آزمایشی');fill('section-name','جایگاه اصلی');click('section-add');expect(page.locator('#venue-row-tools')).to_be_visible();expect(page.locator('#venue-row-count')).to_be_focused();expect(page.locator('#venue-section-select-field')).to_be_hidden();fill('row-count',2);fill('seat-count',10);page.locator('#venue-placement summary').click();fill('aisle-after',5);click('rows-add');expect(page.locator('#venue-row-label')).to_have_value('C');click('rows-add');expect(page.locator('#venue-row-label')).to_have_value('E');check('two successive automatic row batches continue labels and avoid overlap',True)
  expect(page.locator('.venue-seat')).to_have_count(40);expect(page.locator('#venue-map-scroll')).to_be_visible();expect(page.locator('#venue-save-tools')).to_be_visible();expect(page.locator('#venue-seat-status-tools')).to_be_hidden();expect(page.locator('#venue-floor-field')).to_be_hidden();page.locator('.venue-seat').first.click();expect(page.locator('#venue-seat-status-tools')).to_be_visible();click('seats-block');expect(page.locator('.venue-seat.blocked')).to_have_count(1);expect(page.locator('.venue-seat.blocked')).to_have_attribute('aria-label',re.compile('مسدود'));click('clear-select');expect(page.locator('#venue-seat-status-tools')).to_be_hidden();check('map actions depend on selection; blocked state has accessible text',True)
  # Local validation must leave the actual draft intact before any versioned write.
  page.locator('#venue-row-edit-tools summary').click();page.locator('#venue-row-select').select_option(index=0);fill('row-edit-label','B');click('row-update');expect(page.locator('#venue-feedback')).to_contain_text('تکراری');expect(page.locator('.venue-row-label').first).to_have_text('A')
  fill('row-edit-label','A');fill('row-edit-y',4);click('row-update');expect(page.locator('#venue-feedback')).to_contain_text('هم‌پوشانی');expect(page.locator('.venue-seat').first).to_have_attribute('aria-label',re.compile('ردیف A'))
  fill('row-edit-y',3);click('row-update');expect(page.locator('#venue-feedback')).to_contain_text('پیش‌نویس اعمال شد');check('duplicate and overlapping row rejected before draft mutation, valid row edit accepted',True)
  page.locator('.venue-seat').first.click();page.locator('#venue-seat-detail summary').click();fill('seat-number','2');click('seat-update');expect(page.locator('#venue-feedback')).to_contain_text('تکراری');expect(page.locator('.venue-seat').first).to_have_text('1')
  fill('seat-number','1');fill('seat-offset',1);click('seat-update');expect(page.locator('#venue-feedback')).to_contain_text('هم‌پوشانی');fill('seat-offset',0);click('seat-update');expect(page.locator('#venue-feedback')).to_contain_text('پیش‌نویس اعمال شد');expect(page.locator('.venue-seat')).to_have_count(40);click('clear-select');check('duplicate or occupied seat edit rejected before local mutation',True)
  if not page.locator('#venue-section-tools').evaluate('el=>el.open'):page.locator('#venue-section-tools summary').click()
  page.locator('#venue-kind').select_option('general');fill('section-name','ایستاده');fill('section-cap',20);page.locator('#venue-position-manual').check();fill('x',2);fill('y',8);click('section-add');expect(page.locator('.venue-general')).to_have_count(1)
  page.locator('details').filter(has_text='صحنه، راهرو، ورودی و خروجی').locator('summary').click();fill('marker-y',3);click('marker-add');expect(page.locator('#venue-feedback')).to_contain_text('هم‌پوشانی');expect(page.locator('.venue-marker')).to_have_count(0);fill('marker-y',0);click('marker-add');expect(page.locator('.venue-marker.stage')).to_have_count(1);check('overlapping marker rejected before draft mutation',True);click('save');expect(page.locator('#venue-feedback')).to_be_visible();expect(page.locator('#venue-feedback')).to_contain_text('ذخیره شد');expect(page.locator('#note')).to_be_hidden();check('actual browser creates and stores mixed venue',True)
  page.evaluate('document.fonts.ready');check('actual Vazirmatn loaded',page.evaluate("document.fonts.check('16px Vazirmatn')"))
  findings=[]
  for w in (1440,390,320,430):
   page.set_viewport_size({'width':w,'height':1000 if w==1440 else 844});page.wait_for_timeout(200);page.locator('#venue-map').scroll_into_view_if_needed();geo=page.evaluate('({width:innerWidth,scroll:document.documentElement.scrollWidth})');findings.append(geo);check('venue page no horizontal document overflow '+str(w),geo['scroll']<=w+1)
   if w<=430:
    layout=page.evaluate("""()=>{const y=id=>document.getElementById(id).getBoundingClientRect().top+scrollY;return {map_y:y('venue-map-heading'),save_y:y('venue-save-tools'),advanced_y:y('venue-placement'),row_y:y('venue-row-edit-tools'),page_height:document.documentElement.scrollHeight}}""");geo.update(layout);check('map and save precede specialist tools on mobile '+str(w),layout['map_y']<layout['advanced_y'] and layout['save_y']<layout['row_y'])
   if w in (1440,390):page.locator('.venue-map-scroll').screenshot(path=str(out/f'venue-map-{w}.png'));page.screenshot(path=str(out/f'venue-editor-{w}.png'),full_page=True)
  page.set_viewport_size({'width':1440,'height':1000});click('close');page.locator('#venue-open').click();expect(page.locator('#venue-panel')).to_be_visible();page.locator('#venue-picker').select_option(index=1);expect(page.locator('.venue-seat')).to_have_count(40);expect(page.locator('#venue-row-label')).to_have_value('E');check('reopening stored hall derives next row label from selected section',True);click('close')
  # New-event UI is exercised separately: save draft, choose existing map, publish explicitly.
  page.locator('#new').click();expect(page.locator('#editor')).to_be_visible();page.locator('#title').fill('اجرای آزمایشی مسیر کامل');page.locator('#venue').fill('سالن آزمایشی');page.locator('#capacity').fill('60');page.locator('#price').fill('200000');page.locator('#save-venue').click();expect(page.locator('#venue-panel')).to_be_visible(timeout=15000)
  fresh=page.evaluate("""async()=>{const s=await (await fetch('api/session')).json();const r=await fetch('api/manage/list',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':s.csrf},body:'{}'});return (await r.json()).events.find(e=>e.title==='اجرای آزمایشی مسیر کامل');}""");assert fresh['status']=='draft' and fresh['version']==1
  page.locator('#venue-picker').select_option(index=1);expect(page.locator('.venue-seat')).to_have_count(40);click('save');expect(page.locator('#venue-feedback')).to_contain_text('نقشه و تعرفه ذخیره شد');click('close')
  fresh_card=page.locator('#cards .event-card').filter(has_text='اجرای آزمایشی مسیر کامل');expect(fresh_card).to_be_visible();page.screenshot(path=str(out/'new-event-venue-attached.png'),full_page=True,animations='disabled')
  fresh_state=page.evaluate("""async id=>{const s=await (await fetch('api/session')).json();const req=async (path,body)=>(await (await fetch('api/'+path,{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':s.csrf},body:JSON.stringify(body)})).json());return {event:(await req('manage/list',{})).events.find(x=>x.id===id),map:await req('venues/event',{event:id})};}""",fresh['id']);assert fresh_state['event']['status']=='draft' and fresh_state['event']['version']==2 and fresh_state['map']['venue']['capacity']==59 and fresh_state['map']['tariffs'][0]['price_irr']=='2000000'
  publish=fresh_card.get_by_role('button',name='انتشار و آغاز ثبت‌نام',exact=True)
  if sales_enabled:
   expect(publish).to_be_visible();page.once('dialog',lambda dialog:dialog.accept());publish.click();expect(fresh_card).to_contain_text('منتشرشده');expect(fresh_card).to_contain_text('ثبت‌نام باز')
  else:expect(publish).to_have_count(0)
  check('new event saved in browser, existing venue and exact tariff attached, explicit publish gate respected',True)
  # Create an existing draft and existing tariff using authenticated real API. UI binds hall and sets price assignment.
  def api(name,body=None,csrf=None):
   v=page.evaluate('''async ({name,body,csrf})=>{const r=await fetch('api/'+name,body===null?{}:{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},body:JSON.stringify(body)});return [r.status,await r.json()]}''',{'name':name,'body':body,'csrf':csrf});assert v[0]==200,(name,v);return v[1]
  csrf=api('session')['csrf'];event=str(uuid.uuid4());start=datetime.now(ZoneInfo('Asia/Tehran'))+timedelta(days=2)
  api('manage/save',{'id':event,'version':0,'title':'اجرای آزمایشی تئاتر','venue':'سالن تئاتر آزمایشی سکنا','starts_at':start.strftime('%Y-%m-%dT%H:%M'),'ends_at':(start+timedelta(hours=2)).strftime('%Y-%m-%dT%H:%M'),'capacity':60,'slug':'synthetic-venue-browser','summary':'نمونه آزمایشی','price_irr':'2000000'},csrf)
  # Create the tariff in the installed UI and lose only the list read after the real commit.
  def is_route(url,name):
   u=urllib.parse.urlsplit(url);return u.path.endswith('/api/'+name) or urllib.parse.parse_qs(u.query).get('route')==[name]
  def list_url(url):return is_route(url,'manage/list')
  page.reload();card=page.locator('#cards .event-card').filter(has_text='اجرای آزمایشی تئاتر');card.get_by_role('button',name='ویرایش',exact=True).click();expect(page.locator('#price-input-field')).to_be_hidden();expect(page.locator('#price-managed')).to_be_visible();expect(page.locator('#price-managed-summary')).to_contain_text('تومان');page.locator('#title').fill('تغییر ذخیره‌نشده آزمایشی');page.once('dialog',lambda dialog:dialog.dismiss());page.locator('#price-managed-open').click();expect(page.locator('#editor')).to_be_visible();expect(page.locator('#title')).to_have_value('تغییر ذخیره‌نشده آزمایشی');page.once('dialog',lambda dialog:dialog.accept());page.locator('#price-managed-open').click();expect(page.locator('#tariff-panel')).to_be_visible();expect(page.locator('#tariff-title')).to_be_focused();original=next(x for x in api('manage/list',{},csrf)['events'] if x['id']==event);check('direct tariff access protects dirty editor and does not mutate event',original['version']==1 and original['title']=='اجرای آزمایشی تئاتر');page.locator('#tariff-close').click();card.get_by_role('button',name='تعرفه‌ها',exact=True).click();expect(page.locator('#tariff-panel')).to_be_visible()
  page.locator('#tariff-select').select_option('');page.locator('#tariff-name').fill('ردیف ویژه');page.locator('#tariff-price').fill('350000');writes=[]
  def event_writes(req):
   if req.method=='POST' and is_route(req.url,'manage/action') and req.post_data_json.get('action') in ('tariff_save','offers','code_create','code_disable'):writes.append(req.post_data_json['action'])
  page.on('request',event_writes);page.route(list_url,lambda route:route.abort('failed'));page.once('dialog',lambda dialog:dialog.accept());page.locator('#tariff-save').click()
  expect(page.locator('#event-write-receipt')).to_be_visible();expect(page.locator('#event-write-message')).to_contain_text('تعرفه ذخیره شد');expect(page.locator('#tariff-save')).to_be_disabled();assert writes==['tariff_save'];page.screenshot(path=str(out/'tariff-read-outage.png'),full_page=True,animations='disabled')
  page.unroute(list_url);page.locator('#event-write-retry').click();expect(page.locator('#event-write-receipt')).to_be_hidden();d=api('manage/action',{'id':event,'version':2,'action':'tariff_list'},csrf);assert d['version']==2 and len(d['tariffs'])==2 and next(t for t in d['tariffs'] if t['name']=='ردیف ویژه')['price_irr']=='3500000' and writes==['tariff_save'];check('real tariff save keeps exact price and does not repeat after read outage',True)
  # The same event's offer and coupon lifecycle uses only authorized version-checked operations.
  card.locator('details > summary').first.click();card.get_by_role('button',name='تخفیف‌ها',exact=True).click();expect(page.locator('#offers-panel')).to_be_visible();page.locator('#group-min').fill('3');page.locator('#group-percent').fill('10');page.route(list_url,lambda route:route.abort('failed'));page.once('dialog',lambda dialog:dialog.accept());page.locator('#offers-save').click();expect(page.locator('#event-write-message')).to_contain_text('پیشنهادهای تشویقی ذخیره شدند');expect(page.locator('#offers-save')).to_be_disabled();assert writes==['tariff_save','offers'];page.unroute(list_url);page.locator('#event-write-retry').click();expect(page.locator('#event-write-receipt')).to_be_hidden();e=next(x for x in api('manage/list',{},csrf)['events'] if x['id']==event);assert e['group_min']==3 and e['group_percent']==10 and e['version']==3 and writes==['tariff_save','offers'];check('real offer configuration survives read outage without second write',True)
  card.locator('details > summary').first.click();card.get_by_role('button',name='تخفیف‌ها',exact=True).click();page.locator('#code-name').fill('QA-GROUP');page.locator('#code-kind').select_option('percent');page.locator('#code-value').fill('15');page.locator('#code-limit').fill('5');page.once('dialog',lambda dialog:dialog.accept());page.locator('#code-create').click();expect(page.locator('#code-list')).to_contain_text('QA-GROUP');page.once('dialog',lambda dialog:dialog.accept());page.locator('#code-list').get_by_role('button',name='غیرفعال کردن کد').click();expect(page.locator('#code-list').get_by_role('button',name='غیرفعال کردن کد')).to_have_count(0);expect(page.locator('#note')).to_contain_text('کد تخفیف به‌روز شد.');e=next(x for x in api('manage/list',{},csrf)['events'] if x['id']==event);c=e['discount_codes'][0];assert e['version']==5 and c['code']=='QA-GROUP' and c['value']=='15' and c['max_uses']==5 and not c['enabled'] and writes==['tariff_save','offers','code_create','code_disable'];check('coupon creation and disable preserve exact historical terms',True);page.locator('#offers-close').click()
  card.get_by_role('button',name='ویرایش',exact=True).click();expect(page.locator('#save-venue')).to_be_visible();page.locator('#save-venue').click();expect(page.locator('#venue-panel')).to_be_visible();e=next(x for x in api('manage/list',{},csrf)['events'] if x['id']==event);check('direct map access from unchanged editor does not write or publish',e['version']==5 and e['status']=='draft');page.locator('#venue-picker').select_option(index=1);expect(page.locator('.venue-seat')).to_have_count(40)
  page.locator('#venue-price-extra summary').click();page.locator('#venue-price-type').select_option(value=page.locator('#venue-price-type option').filter(has_text='ردیف ویژه').get_attribute('value'));page.locator('#venue-rule-target').select_option(index=2);click('rule-apply');click('save');expect(page.locator('#venue-feedback')).to_be_visible();expect(page.locator('#venue-feedback')).to_contain_text('نقشه و تعرفه ذخیره شد');expect(page.locator('#note')).to_be_hidden();st=api('venues/event',{'event':event},csrf);check('actual UI persists existing tariff assignment and capacity',st['venue']['capacity']==59 and len(st['rules'])==1 and st['sales_enabled'] is sales_enabled)
  for w in (1440,390):
   page.set_viewport_size({'width':w,'height':1000 if w==1440 else 844});page.wait_for_timeout(150);page.locator('#venue-price-panel').scroll_into_view_if_needed();page.screenshot(path=str(out/f'venue-tariff-{w}.png'),full_page=True)
  # New independent revision of the same hall: fail only the list read after committed save.
  click('close');page.locator('#venue-open').click();expect(page.locator('#venue-panel')).to_be_visible();page.locator('#venue-picker').select_option(index=1);expect(page.locator('.venue-seat')).to_have_count(40)
  old=api('venues/list',{},csrf)['venues'][0];expect(page.locator('#venue-identity')).not_to_have_attribute('open','');expect(page.locator('#venue-edit')).to_be_hidden();check('saved hall starts with compact identity and specialist controls',page.locator('#venue-identity').evaluate('e=>!e.open') and page.locator('#venue-edit details[open]').count()==0);click('jump-edit');expect(page.locator('#venue-edit')).to_be_visible();expect(page.locator('#venue-edit-heading')).to_be_focused();click('return-map');expect(page.locator('#venue-edit')).to_be_hidden();expect(page.locator('#venue-map-heading')).to_be_focused();check('mobile builder navigation keeps same draft and existing map',page.locator('.venue-seat').count()==40);page.screenshot(path=str(out/'venue-existing-compact-390.png'),full_page=True,animations='disabled');page.locator('#venue-identity summary').click();fill('location','نسخه جدید آزمایشی');writes=[]
  page.remove_listener('request',event_writes);page.on('request',lambda r:writes.append(1) if r.method=='POST' and is_route(r.url,'venues/save') else None)
  def venues_url(url):return is_route(url,'venues/list')
  page.route(venues_url,lambda route:route.abort('failed'));click('save');expect(page.locator('#event-write-receipt')).to_be_visible();expect(page.locator('#event-write-message')).to_contain_text('نقشه ذخیره شد');expect(page.locator('#event-write-retry')).to_be_focused();expect(page.locator('#venue-save')).to_be_disabled();assert writes==[1]
  page.screenshot(path=str(out/'venue-revision-read-outage-390.png'),full_page=True,animations='disabled');page.unroute(venues_url);page.locator('#event-write-retry').click();expect(page.locator('#event-write-receipt')).to_be_hidden();current=api('venues/list',{},csrf)['venues'][0];assert current['id']==old['id'] and current['revision']==old['revision']+1 and writes==[1];retained=api('venues/event',{'event':event},csrf);assert retained['venue']['revision']==old['revision'];check('committed hall revision preserved, read-only recovery, assigned event stays on immutable original revision',True)
  # Copy actual source pricing to a fresh draft after the hall gains a newer revision.
  # Successful receipt recovery returns to the event list.
  expect(page.locator('#cards')).to_be_visible();target=str(uuid.uuid4())
  api('manage/save',{'id':target,'version':0,'title':'پیش‌نویس مقصد کپی تعرفه','venue':'سالن مقصد','starts_at':start.strftime('%Y-%m-%dT%H:%M'),'ends_at':(start+timedelta(hours=2)).strftime('%Y-%m-%dT%H:%M'),'capacity':30,'slug':'synthetic-venue-pricing-copy','summary':'مقصد آزمایشی','price_irr':'1000000'},csrf)
  page.reload();target_card=page.locator('#cards .event-card').filter(has_text='پیش‌نویس مقصد کپی تعرفه')
  expect(target_card).to_be_visible();target_card.get_by_role('button',name='نقشه و جایگاه',exact=True).click()
  expect(page.locator('#venue-pricing-copy-panel')).to_be_visible();expect(page.locator('#venue-pricing-copy')).to_be_disabled()
  copy_writes=[]
  def copy_trace(req):
   if req.method=='POST' and is_route(req.url,'venues/copy-pricing'):copy_writes.append(req.post_data_json)
  page.on('request',copy_trace);page.locator('#venue-pricing-source').select_option(event)
  expect(page.locator('#venue-pricing-copy')).to_be_enabled();page.once('dialog',lambda dialog:dialog.dismiss());click('pricing-copy')
  assert not copy_writes and api('venues/event',{'event':target},csrf)['venue'] is None
  page.once('dialog',lambda dialog:dialog.accept());click('pricing-copy')
  expect(page.locator('#venue-pricing-copy-panel')).to_be_hidden();expect(page.locator('.venue-seat')).to_have_count(40)
  copied=api('venues/event',{'event':target},csrf);src=api('venues/event',{'event':event},csrf)
  assert len(copy_writes)==1 and copy_writes[0]['source']==event and copy_writes[0]['event']==target
  assert copied['version']==2 and src==retained and copied['venue']==src['venue'] and copied['venue']['revision']==old['revision'] and copied['venue']['revision']<current['revision']
  def semantic_tariffs(st):return sorted((t['name'],t['price_irr'],t['enabled'],t['quota']) for t in st['tariffs'])
  assert semantic_tariffs(copied)==semantic_tariffs(src)
  assert {t['id'] for t in copied['tariffs']}.isdisjoint({t['id'] for t in src['tariffs']})
  def semantic_rules(st):
   names={t['id']:t['name'] for t in st['tariffs']}
   return sorted((rule['target'],names[rule['type']]) for rule in st['rules']),names[st['base']]
  assert semantic_rules(copied)==semantic_rules(src)
  target_data=next(x for x in api('manage/list',{},csrf)['events'] if x['id']==target)
  assert target_data['capacity']==59 and target_data['group_min']==0 and target_data['group_percent']==0 and not target_data['discount_codes']
  check('pricing copy requires explicit source, preserves assigned immutable revision and independent tariff ids, excludes discounts',True)
  page.screenshot(path=str(out/'venue-pricing-copy-390.png'),full_page=True,animations='disabled')
  page.remove_listener('request',copy_trace)
  # Official cancellation creates a genuinely immutable event in both planning and sales profiles.
  # The source draft remains independently editable, even though its historical hall revision is pinned.
  before_cancel=api('venues/event',{'event':target},csrf)
  cancelled=api('manage/action',{'id':target,'version':before_cancel['version'],'action':'cancel','reason':'پایان آزمایش نقشه','key':uuid.uuid4().hex},csrf)
  immutable=api('venues/event',{'event':target},csrf)
  assert cancelled['status']=='cancelled' and not immutable['editable'] and immutable['version']==before_cancel['version']+1
  assert immutable['venue']==before_cancel['venue'] and immutable['base']==before_cancel['base'] and immutable['rules']==before_cancel['rules'] and immutable['tariffs']==before_cancel['tariffs']
  page.reload();target_card=page.locator('#cards .event-card').filter(has_text='پیش‌نویس مقصد کپی تعرفه')
  target_card.get_by_role('button',name='مشاهده نقشه و تعرفه',exact=True).click()
  expect(page.locator('#venue-status')).to_contain_text('فقط قابل مشاهده')
  # Viewport evidence, not a full-page screenshot with a sticky header captured mid-scroll.
  # Record the natural result of opening the panel, before the next locator scrolls it.
  def viewport_observation(label,selector):
   observation=page.locator(selector).evaluate("""e=>{
    const rect=n=>{const r=n.getBoundingClientRect();return {top:r.top,bottom:r.bottom,left:r.left,right:r.right,width:r.width,height:r.height}};
    const r=rect(e),header=rect(document.querySelector('.topbar')),active=document.activeElement;
    const hit=document.elementFromPoint(Math.max(0,Math.min(innerWidth-1,(r.left+r.right)/2)),Math.max(0,Math.min(innerHeight-1,(r.top+r.bottom)/2)));
    return {scrollY,viewport:[innerWidth,innerHeight],target:r,header,visible:r.top>=header.bottom-1&&r.bottom<=innerHeight+1&&!!hit&&(hit===e||e.contains(hit)),focus:active.id||active.tagName,hit:hit?.id||hit?.className||null};
   }""")
   findings.append({'label':label,**observation});print('VENUE_VIEWPORT_OBSERVATION',label,json.dumps(observation,ensure_ascii=False),flush=True)
   page.screenshot(path=str(out/('venue-'+label+'.png')),full_page=False,animations='disabled')
   return observation
  opened=viewport_observation('readonly-open-390','#venue-title');assert opened['visible'] and opened['focus']=='venue-title',opened
  head=viewport_observation('readonly-header-390','#venue-panel > .panelhead');assert head['visible'] and head['target']['top']>=head['header']['bottom']+8,head
  expect(page.locator('#venue-caption')).to_contain_text('نسخه تاریخی');expect(page.locator('#venue-pinned-summary')).to_contain_text('نسخه ثبت‌شده');expect(page.locator('#venue-selected-legend')).to_be_hidden()
  expect(page.locator('#venue-picker')).to_have_value(old['id']+':'+str(old['revision']))
  expect(page.locator('#venue-base')).to_have_value(immutable['base'])
  expect(page.locator('#venue-picker')).to_be_disabled();expect(page.locator('#venue-base')).to_be_disabled()
  expect(page.locator('#venue-save-tools')).to_be_hidden();expect(page.locator('#venue-rule-edit')).to_be_hidden()
  expect(page.locator('#venue-clear-select')).to_be_hidden();expect(page.locator('#venue-detach')).to_be_hidden()
  page.locator('#venue-price-extra summary').click()
  expect(page.locator('#venue-rule-list')).to_contain_text('ردیف ویژه')
  expect(page.locator('.venue-seat')).to_have_count(40)
  expect(page.locator('.venue-seat[aria-disabled=true]')).to_have_count(40)
  seat=page.locator('.venue-seat').first;before_label=seat.get_attribute('aria-label')
  assert before_label and 'ردیف' in before_label and 'صندلی' in before_label and 'تومان' in before_label
  seat.focus();expect(seat).to_be_focused();seat.press('Space');assert seat.get_attribute('aria-pressed') is None
  read_writes=[]
  def view_trace(req):
   if req.method=='POST' and any(is_route(req.url,n) for n in ('venues/save','venues/attach','venues/detach','venues/copy-pricing','manage/action')):read_writes.append(req.url)
  page.on('request',view_trace)
  for width in (390,1440):
   page.set_viewport_size({'width':width,'height':844 if width==390 else 1000})
   zoom=page.locator('#venue-zoom-in');expect(zoom).to_have_text('+');expect(zoom).to_have_accessible_name('بزرگ‌نمایی');expect(zoom).to_be_enabled()
   # The map has min-width:100%; on a wide viewport zoom can enlarge seats without increasing the container width.
   old_width=page.locator('.venue-seat').first.evaluate('e=>e.getBoundingClientRect().width')
   old_cell=page.locator('#venue-map').evaluate('e=>parseFloat(getComputedStyle(e).getPropertyValue("--cell"))')
   zoom.focus();expect(zoom).to_be_focused();viewport_observation('readonly-focus-zoom-'+str(width),'#venue-zoom-in');zoom.press('Enter')
   assert page.locator('.venue-seat').first.evaluate('e=>e.getBoundingClientRect().width')>old_width
   assert page.locator('#venue-map').evaluate('e=>parseFloat(getComputedStyle(e).getPropertyValue("--cell"))')>old_cell
   expect(page.locator('.venue-seat').first).to_have_css('cursor','default')
   page.locator('#venue-zoom-out').click();expect(page.locator('#venue-picker')).to_be_disabled();expect(page.locator('#venue-base')).to_have_value(immutable['base'])
   assert page.locator('.venue-seat').first.get_attribute('aria-label')==before_label
   check('immutable venue remains accessible with pinned price and zoom '+str(width),page.evaluate('document.documentElement.scrollWidth<=innerWidth+1'))
   page.screenshot(path=str(out/f'venue-readonly-{width}.png'),full_page=True,animations='disabled')
  assert not read_writes and api('venues/event',{'event':target},csrf)==immutable
  click('close');source_card=page.locator('#cards .event-card').filter(has_text='اجرای آزمایشی تئاتر')
  expect(source_card).to_be_visible();return_button=target_card.get_by_role('button',name='مشاهده نقشه و تعرفه',exact=True);expect(return_button).to_be_focused();assert return_button.evaluate("e=>{const r=e.getBoundingClientRect(),h=document.querySelector('.topbar').getBoundingClientRect();return r.top>=h.bottom-1&&r.bottom<=innerHeight+1&&e.contains(document.elementFromPoint((r.left+r.right)/2,(r.top+r.bottom)/2))}");print('VENUE_VIEWPORT_RETURN_FOCUS actual originating button visible',flush=True)
  source_card.get_by_role('button',name='نقشه و جایگاه',exact=True).click()
  expect(page.locator('#venue-picker')).to_be_enabled();expect(page.locator('#venue-base')).to_be_enabled();expect(page.locator('#venue-pinned-summary')).to_be_hidden();expect(page.locator('#venue-selected-legend')).to_be_visible();expect(page.locator('#venue-save')).to_be_visible();expect(page.locator('#venue-save')).to_be_enabled()
  expect(page.locator('#venue-picker')).to_have_value(old['id']+':'+str(old['revision']));expect(page.locator('.venue-seat[aria-disabled=true]')).to_have_count(0)
  expect(page.locator('.venue-seat').first).to_have_attribute('aria-pressed','false')
  assert not read_writes and api('venues/event',{'event':event},csrf)==src
  check('actual immutable map has no writes; returning to editable draft restores controls without altering either event',True)
  page.remove_listener('request',view_trace)
  # EVT-02: independent synthetic lifecycle; preserve every existing venue and ticket fixture.
  click('close')
  life=str(uuid.uuid4());life_slug='qa-event-lifecycle-122';life_title='رویداد آزمایشی تغییر وضعیت'
  start=datetime.now(ZoneInfo('Asia/Tehran'))+timedelta(days=3)
  api('manage/save',{'id':life,'version':0,'title':life_title,'venue':'سالن آزمایشی','starts_at':start.strftime('%Y-%m-%dT%H:%M'),'ends_at':(start+timedelta(hours=2)).strftime('%Y-%m-%dT%H:%M'),'capacity':5,'slug':life_slug,'summary':'داده مصنوعی','price_irr':'125000','publish_open':True},csrf)
  def life_event():return next(x for x in api('manage/list',{},csrf)['events'] if x['id']==life)
  def life_public():return any(e['slug']==life_slug for e in api('public/events')['events'])
  def life_action(card,label):
   outer=card.locator('details').first
   if not outer.evaluate('e=>e.open'):outer.locator('summary').first.click()
   nested=card.get_by_text('تنظیم جداگانه انتشار و ثبت‌نام',exact=True)
   if not nested.evaluate('e=>e.parentElement.open'):nested.click()
   return card.get_by_role('button',name=label,exact=True)
  page.reload();card=page.locator('#cards .event-card').filter(has_text=life_title)
  expect(card).to_be_visible();original=life_event();assert original['visibility']=='public' and original['registration_status']=='open' and life_public()
  card.get_by_role('button',name='ویرایش',exact=True).click();expect(page.locator('#editor')).to_be_visible()
  page.locator('#title').fill('ویرایش قدیمی آزمایشی')
  # A separate tab legitimately commits unpublish, without closing registration.
  other=ctx.new_page()
  try:
   other.goto(origin+'/events.html?manage=1');other_card=other.locator('#cards .event-card').filter(has_text=life_title)
   expect(other_card).to_be_visible()
   other.once('dialog',lambda dialog:dialog.accept());life_action(other_card,'خروج از انتشار').click()
   expect(other_card).to_contain_text('منتشرنشده');expect(other.locator('#note')).to_contain_text('تغییر وضعیت رویداد ثبت شد')
  finally:other.close()
  page.bring_to_front();expect(page.locator('#save')).to_be_enabled();expect(page.locator('#title')).to_have_value('ویرایش قدیمی آزمایشی')
  unpublished=life_event();assert unpublished['version']==original['version']+1 and unpublished['visibility']=='draft' and unpublished['registration_status']=='open' and not life_public()
  check('EVT-02 actual unpublish changes visibility only and leaves registration status unchanged',True)
  page.locator('#save').click();expect(page.locator('#event-pending')).to_be_visible()
  expect(page.locator('#event-pending-check')).to_be_focused();expect(page.locator('#title')).to_have_value('ویرایش قدیمی آزمایشی');expect(page.locator('#save')).to_be_disabled()
  marker=api('manage/pending',{},csrf)['pending'];assert marker['id']==life and marker['version']==original['version']
  assert life_event()==unpublished and api('manage/receipt',{'key':marker['key']},csrf)['recorded'] is False
  for width in (390,1440):
   page.set_viewport_size({'width':width,'height':900});page.locator('#event-pending-check').scroll_into_view_if_needed()
   assert page.evaluate('document.documentElement.scrollWidth<=innerWidth+1')
   page.screenshot(path=str(out/f'event-stale-edit-{width}.png'),animations='disabled')
  page.locator('#event-pending-details > summary').click();page.once('dialog',lambda dialog:dialog.accept());page.locator('#event-pending-fence').click()
  expect(page.locator('#event-pending')).to_be_hidden();expect(card).to_be_visible()
  assert api('manage/receipt',{'key':marker['key']},csrf)['fenced'] is True and life_event()==unpublished
  check('EVT-02 actual stale edit cannot overwrite newer version, preserves draft while unresolved and fences exact request',True)
  page.once('dialog',lambda dialog:dialog.accept());life_action(card,'انتشار عمومی').click()
  expect(card).to_contain_text('منتشرشده');expect(page.locator('#note')).to_contain_text('تغییر وضعیت رویداد ثبت شد')
  published=life_event();assert published['version']==unpublished['version']+1 and published['registration_status']=='open' and life_public()
  # Ordinary local cash fixture, no real gateway or provider; two real reservations.
  typ=api('registration/catalog',{'event':life},csrf)['types'][0]['id']
  def life_hold(last):return api('hold',{'event':life,'type':typ,'first':'آزمایش','last':last,'phone':None,'source':'in_person','quantity':1,'key':uuid.uuid4().hex},csrf)
  confirmed=life_hold('قطعی');held=life_hold('در انتظار')
  rid=confirmed['reservation_id'];api('confirm',{'event':life,'reservation':rid,'amount_irr':confirmed['amount_irr'],'method':'cash','reference':None,'key':uuid.uuid4().hex},csrf)
  token=api('ticket/retrieve',{'event':life,'reservation':rid},csrf)['token'];before_report=api('report/summary',{'event':life},csrf)
  assert before_report['confirmed_bookings']==1 and before_report['held_bookings']==1 and before_report['finance']['receipts_irr']=='125000'
  cancel_calls=[]
  def cancel_trace(req):
   if req.method=='POST' and is_route(req.url,'manage/action'):
    body=req.post_data_json
    if body.get('id')==life and body.get('action')=='cancel':cancel_calls.append(body)
  def cancel_button():
   outer=card.locator('details').first
   if not outer.evaluate('e=>e.open'):outer.locator('summary').first.click()
   return card.get_by_role('button',name='لغو رویداد',exact=True)
  prompts=[]
  def decline_cancel(dialog):
   prompts.append(dialog.type)
   if dialog.type=='prompt':dialog.accept('علت مصنوعی')
   else:
    assert 'وجه خودکار برنمی‌گردد' in dialog.message;dialog.dismiss()
  page.on('request',cancel_trace);page.on('dialog',decline_cancel)
  try:
   cancel_button().click()
  finally:page.remove_listener('dialog',decline_cancel)
  assert prompts==['prompt','confirm'] and not cancel_calls and all(life_event()[k]==published[k] for k in ('id','version','status','visibility','registration_status'))
  def accept_cancel(dialog):
   if dialog.type=='prompt':dialog.accept('علت مصنوعی')
   else:
    assert 'قابل بازگشت نیست' in dialog.message and 'وجه خودکار برنمی‌گردد' in dialog.message;dialog.accept()
  page.on('dialog',accept_cancel)
  try:
   cancel_button().click()
   expect(card).to_contain_text('لغوشده');expect(page.locator('#note')).to_contain_text('بازپرداخت‌ها را جداگانه بررسی کنید')
  finally:page.remove_listener('dialog',accept_cancel);page.remove_listener('request',cancel_trace)
  assert len(cancel_calls)==1
  cancelled=life_event();assert cancelled['status']=='cancelled' and cancelled['visibility']=='archived' and cancelled['registration_status']=='closed' and cancelled['version']==published['version']+1 and not life_public()
  after_report=api('report/summary',{'event':life},csrf)
  assert after_report['confirmed_bookings']==0 and after_report['held_bookings']==0 and after_report['cancelled_bookings']==2
  for k in ('receipts_irr','refunds_irr','net_irr'):assert after_report['finance'][k]==before_report['finance'][k]
  assert api('qr/preview',{'event':life,'token':token},csrf)['status']=='invalid'
  rows=api('registration/page',{'event':life,'after':None,'limit':20},csrf)['rows']
  assert {x['id']:x['status'] for x in rows}=={rid:'cancelled',held['reservation_id']:'cancelled'}
  expect(card.get_by_role('button',name='ویرایش',exact=True)).to_have_count(0)
  for width in (390,1440):
   page.set_viewport_size({'width':width,'height':900});card.scroll_into_view_if_needed()
   assert page.evaluate('document.documentElement.scrollWidth<=innerWidth+1')
   page.screenshot(path=str(out/f'event-cancelled-{width}.png'),animations='disabled')
  check('EVT-02 actual explicit cancellation revokes QR and cancels held/confirmed bookings, preserves exact receipts and no automatic refund',True)
  check('browser no script errors',not errors);(out/'venue-visual-metrics.json').write_text(json.dumps({'measurements':findings,'errors':errors,'synthetic':True,'seat_sales_enabled':sales_enabled},indent=2));browser.close()
