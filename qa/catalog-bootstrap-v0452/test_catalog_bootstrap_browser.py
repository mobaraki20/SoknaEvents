"""One disposable DB, real Bootstrap, staff and anonymous Chromium contexts.
No route mocks, production services, account registration or public checkout.
"""
import base64, datetime as dt, json, os, pathlib, re, socket, subprocess, tempfile, time, urllib.request
from zoneinfo import ZoneInfo
from playwright.sync_api import sync_playwright, expect
R=pathlib.Path.cwd(); out=pathlib.Path(os.environ['RUNNER_TEMP'])/'catalog-browser-evidence';out.mkdir(exist_ok=True)
checks=[]; errors=[]; complete=False

def check(name,condition):
    checks.append(dict(name=name,passed=bool(condition)))
    print(name,bool(condition),flush=True)
    assert condition,name

def admin(action):
    subprocess.run(['php',str(R/'qa/catalog_admin.php'),action],check=True)

def response(page,path,action):
    with page.expect_response(lambda r:r.url==origin+path and r.request.method=='POST') as pending:action()
    r=pending.value
    check(path+' actual HTTP success',r.status==200)
    return r.json()

dsn=os.environ.get('SOKNA_PDO_DSN','')
assert os.getenv('SOKNA_DISPOSABLE_DB')=='YES' and re.fullmatch(r'pgsql:host=127\.0\.0\.1;port=[0-9]+;dbname=sokna_events_qa_ci',dsn)
try:
    with tempfile.TemporaryDirectory() as td:
        d=pathlib.Path(td); sessions=d/'sessions';sessions.mkdir(mode=0o700)
        with socket.socket() as sock:sock.bind(('127.0.0.1',0));port=sock.getsockname()[1]
        origin=f'http://127.0.0.1:{port}';cfg=d/'config.json'
        base=dict(mode='disposable-http-pdo',origin=origin,dsn=dsn,db_user='events_runtime',db_password='disposable-runtime-only',ticket_key=base64.b64encode(os.urandom(32)).decode(),key_version='catalog-journey',dummy_hash=subprocess.check_output(['php','-r','echo password_hash(bin2hex(random_bytes(32)),PASSWORD_ARGON2ID);'],text=True),session_dir=str(sessions))
        def config(**extra):
            target=d/'config.tmp';target.write_text(json.dumps(dict(base,**extra)));target.chmod(0o600);target.replace(cfg)
        config(catalog_db_password='disposable-catalog-only')
        env=dict(os.environ,SOKNA_HTTP_PDO_CONFIG=str(cfg),SOKNA_HTTP_PDO_QA='YES')
        server=subprocess.Popen(['php','-S',f'127.0.0.1:{port}','-t',str(R/'public'),str(R/'qa/lab_router.php')],env=env,stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
        try:
            for i in range(60):
                try:
                    with urllib.request.urlopen(origin+'/api/session',timeout=2) as res:check('actual bootstrap ready',res.status==200 and json.load(res)['authenticated'] is False)
                    break
                except OSError:
                    if i==59:raise
                    time.sleep(.1)
            with sync_playwright() as pw:
                browser=pw.chromium.launch()
                staff=browser.new_context(viewport={'width':390,'height':844}); public=browser.new_context(viewport={'width':390,'height':844})
                page=staff.new_page(); visitor=public.new_page()
                for p in (page,visitor):p.set_default_timeout(15000);p.on('pageerror',lambda e:errors.append(type(e).__name__))
                page.on('dialog',lambda dialog:dialog.accept())
                page.goto(origin+'/events.html');expect(page.locator('#login')).to_be_visible();page.fill('#username','qa-staff');page.fill('#password','disposable-staff-only')
                login=response(page,'/api/login',lambda:page.locator('#login button').click());expect(page.locator('#new')).to_be_enabled();check('staff login unchanged',login['authenticated'] is True)
                page.click('#new');expect(page.locator('#editor')).to_be_visible()
                start=(dt.datetime.now(ZoneInfo('Asia/Tehran'))+dt.timedelta(days=1)).replace(second=0,microsecond=0);end=start+dt.timedelta(hours=2)
                page.evaluate("([s,e])=>{calendar('start-date',s);calendar('end-date',e)}",[start.isoformat(),end.isoformat()])
                title='کارگاه آزمایشی سکنا';slug='qa-catalog-journey';detail='/api/public/catalog/'+slug
                for sel,val in {'title':title,'venue':'سالن آزمایشی','slug':slug,'summary':'معرفی ساختگی <b>بدون HTML</b>','start-time':start.strftime('%H:%M'),'end-time':end.strftime('%H:%M'),'capacity':'۳','price':'۱۵۰۰۰۰'}.items():page.fill('#'+sel,val)
                created=response(page,'/api/manage/save',lambda:page.click('#save'));event=created['id'];check('draft version 1',created['version']==1)
                card=page.locator('#cards article').filter(has_text=title);expect(card).to_be_visible()
                def get():return public.request.get(origin+detail)
                before=set(sessions.glob('sess_*'));r=get();check('unpublished draft hidden without session',r.status==404 and 'set-cookie' not in r.headers and set(sessions.glob('sess_*'))==before)
                for button,version in [('آماده‌سازی رویداد',2),('انتشار عمومی',3),('باز کردن ثبت‌نام',4)]:
                    result=response(page,'/api/manage/action',lambda:card.get_by_role('button',name=button,exact=True).click());check(button,result==dict(id=event,version=version))
                expect(card.get_by_role('button',name='بستن ثبت‌نام',exact=True)).to_be_enabled()
                r=get();data=r.json();check('anonymous detail 200 and same event',r.status==200 and data['id']==event and data['slug']==slug)
                check('exact projection and tariff',set(data)=={'id','slug','title','venue','starts_at','ends_at','summary','group_min','group_percent','gift_paid','gift_free','registration_state','types'} and len(data['types'])==1 and data['types'][0]['price_irr']=='1500000' and set(data['types'][0])=={'id','name','price_irr'})
                check('detail no cookie and no session',not public.cookies() and 'set-cookie' not in r.headers and set(sessions.glob('sess_*'))==before)
                check('no-store and security headers','no-store' in r.headers['cache-control'] and r.headers['referrer-policy']=='no-referrer' and r.headers['x-content-type-options']=='nosniff')
                visitor.goto(origin+'/events-public.html');link=visitor.get_by_role('link',name='جزئیات رویداد');expect(link).to_be_visible();expect(visitor.get_by_role('heading',name=title)).to_be_visible();visitor.screenshot(path=str(out/'01-list.png'),full_page=True)
                link.click();expect(visitor.get_by_role('heading',name='تعرفه‌های بلیت')).to_be_visible();expect(visitor.get_by_text('بازه ثبت‌نام باز است',exact=True)).to_be_visible();expect(visitor.get_by_text('۱۵۰٬۰۰۰ تومان',exact=True)).to_be_visible()
                check('real UI renders literal summary safely',visitor.get_by_text('معرفی ساختگی <b>بدون HTML</b>',exact=True).count()==1 and visitor.locator('.event-summary b').count()==0)
                check('public purchase disabled',visitor.get_by_text('در این نسخه آزمایشی، خرید و رزرو فعال نیست.',exact=False).count()==1 and visitor.get_by_role('button',name=re.compile('خرید|رزرو')).count()==0)
                visitor.screenshot(path=str(out/'02-detail.png'),full_page=True)
                check('invalid catalog write denied',public.request.post(origin+detail,data={}).status==405)
                check('query rejected',public.request.get(origin+detail+'?quantity=2').status==404)
                # Missing/malformed credentials and overprivilege must isolate the optional feature.
                for label,extra in [('missing',{}),('wrong',{'catalog_db_password':'wrong-disposable'}),('invalid',{'catalog_db_password':[]})]:
                    config(**extra);check(label+' optional config fails closed',get().status==503)
                    check(label+' leaves staff authenticated',staff.request.get(origin+'/api/session').json()['authenticated'] is True)
                    check(label+' leaves public list available',public.request.get(origin+'/api/public/events').status==200)
                config(catalog_db_password='disposable-catalog-only')
                for kind in ['table','column','function','membership','revoke']:
                    admin(kind+'-on')
                    try:
                        check(kind+' unsafe or missing privilege rejected',get().status==503)
                        check(kind+' staff still authenticated',staff.request.get(origin+'/api/session').json()['authenticated'] is True)
                    finally:admin(kind+'-off')
                    check(kind+' recovered without restart',get().status==200)
                config();visitor.reload();expect(visitor.locator('#catalog-retry')).to_be_visible();check('browser shows retry, not stale tariff',visitor.locator('#public-events article').count()==0)
                config(catalog_db_password='disposable-catalog-only');visitor.click('#catalog-retry');expect(visitor.get_by_role('heading',name='تعرفه‌های بلیت')).to_be_visible();check('retry recovers real detail',visitor.get_by_text('۱۵۰٬۰۰۰ تومان',exact=True).is_visible())
                # Actual staff reservation with the optional feature disabled.
                config()
                page.goto(origin+'/registration.html');expect(page.locator('#event option[value="'+event+'"]')).to_be_attached();page.select_option('#event',event);expect(page.locator('#hold')).to_be_visible()
                page.fill('#first','آزمایشی');page.fill('#last','مخاطب');page.fill('#quantity','۲');page.select_option('#source','in_person');expect(page.locator('#submit-hold')).to_be_enabled()
                hold=response(page,'/api/hold',lambda:page.click('#submit-hold'));check('staff hold still uses exact server tariff',hold['quantity']==2 and hold['amount_irr']=='3000000' and hold['status']=='held')
                config(catalog_db_password='disposable-catalog-only')
                page.goto(origin+'/events.html');card=page.locator('#cards article').filter(has_text=title);expect(card).to_be_visible()
                result=response(page,'/api/manage/action',lambda:card.get_by_role('button',name='بستن ثبت‌نام',exact=True).click());check('staff closes registration',result['id']==event)
                visitor.reload();expect(visitor.get_by_text('ثبت‌نام بسته است',exact=True)).to_be_visible();check('closed event stays visible and closed',get().json()['registration_state']=='closed');visitor.screenshot(path=str(out/'03-closed.png'),full_page=True)
                result=response(page,'/api/manage/action',lambda:card.get_by_role('button',name='خروج از انتشار',exact=True).click());check('staff unpublishes event',result['id']==event)
                visitor.reload();expect(visitor.get_by_text('رویداد در دسترس نیست.',exact=True)).to_be_visible();check('unpublished detail removed',get().status==404 and visitor.locator('#public-events article').count()==0)
                visitor.goto(origin+'/events-public.html');expect(visitor.get_by_text('فعلاً رویدادی منتشر نشده است.',exact=True)).to_be_visible()
                check('no uncaught browser JS errors',not errors);check('no horizontal overflow',visitor.evaluate('document.documentElement.scrollWidth<=innerWidth'))
                staff.close();public.close();browser.close();complete=True
        finally:server.terminate();server.wait(timeout=5)
finally:
    (out/'results.json').write_text(json.dumps({'scope':'real disposable Chromium/PHP Bootstrap/PostgreSQL catalog and staff writes; no public checkout','checks':checks,'all_pass':complete and bool(checks) and all(c['passed'] for c in checks)},indent=2))
