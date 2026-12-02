"""Disposable real Chromium -> PHP Bootstrap -> PostgreSQL account continuity + owned ticket reads.
No external SMS, no mock transport, no public checkout or claim. Test administrator explicitly
assigns ownership to two tickets actually issued by staff; an unassigned phone match stays invisible.
"""
import cv2, numpy as np
from pyzbar.pyzbar import decode, ZBarSymbol
import base64, datetime as dt, hashlib, hmac, json, os, pathlib, re, secrets, socket, subprocess, tempfile, time, urllib.request
from zoneinfo import ZoneInfo
from playwright.sync_api import sync_playwright, expect
R=pathlib.Path.cwd();out=pathlib.Path(os.environ['RUNNER_TEMP'])/'owner-material-evidence';out.mkdir(exist_ok=True)
checks=[]; errors=[]; complete=False

def save_progress():
    target=out/'results.tmp';target.write_text(json.dumps({'scope':'disposable actual Chromium/PHP Bootstrap/PostgreSQL audience continuity and explicit synthetic ownership; optional owner material with actual PNG; no checkout or SMS','checks':checks,'all_pass':complete and bool(checks) and all(c['passed'] for c in checks)},indent=2));target.replace(out/'results.json')
save_progress()

def check(name,v):
    checks.append(dict(name=name,passed=bool(v)));save_progress();print(name,bool(v),flush=True);assert v,name

def admin(action,*args):subprocess.run(['php',str(R/'qa/audience_admin.php'),action,*args],check=True,timeout=10,stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
def response(page,path,action,status=200):
    with page.expect_response(lambda r:r.url==origin+path and r.request.method=='POST',timeout=15000) as pending:action()
    r=pending.value;check(path+' expected HTTP '+str(status),r.status==status)
    # The cancelled run stopped here after HTTP 400. Error bodies are not consumed by
    # the real UI. Observe the actual UI state instead of an unbounded Response.json.
    # Check the generic error body separately using a bounded APIRequestContext below.
    return r.json() if status==200 else None

dsn=os.environ.get('SOKNA_PDO_DSN','');assert os.getenv('SOKNA_DISPOSABLE_DB')=='YES' and re.fullmatch(r'pgsql:host=127\.0\.0\.1;port=[0-9]+;dbname=sokna_events_qa_ci',dsn)
try:
    with tempfile.TemporaryDirectory() as td:
        d=pathlib.Path(td);sessions=d/'sessions';sink=d/'sink';sessions.mkdir(mode=0o700);sink.mkdir(mode=0o700)
        with socket.socket() as sock:sock.bind(('127.0.0.1',0));port=sock.getsockname()[1]
        origin=f'http://127.0.0.1:{port}';cfg=d/'config.json';key=os.urandom(32)
        base=dict(mode='disposable-http-pdo',origin=origin,dsn=dsn,db_user='events_runtime',db_password='disposable-runtime-only',ticket_key=base64.b64encode(os.urandom(32)).decode(),key_version='audience-journey',dummy_hash=subprocess.check_output(['php','-r','echo password_hash(bin2hex(random_bytes(32)),PASSWORD_ARGON2ID);'],text=True),session_dir=str(sessions),catalog_db_password='disposable-catalog-only')
        optional=dict(audience_db_password='disposable-account-only',audience_key=base64.b64encode(key).decode(),audience_sink_dir=str(sink))
        def config(extra):
            target=d/'config.tmp';target.write_text(json.dumps(dict(base,**extra)));target.chmod(0o600);target.replace(cfg)
        config({});env=dict(os.environ,SOKNA_HTTP_PDO_CONFIG=str(cfg),SOKNA_HTTP_PDO_QA='YES')
        server=subprocess.Popen(['php','-S',f'127.0.0.1:{port}','-t',str(R/'public'),str(R/'qa/lab_router.php')],env=env,stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
        try:
            for i in range(60):
                try:
                    with urllib.request.urlopen(origin+'/api/session',timeout=2) as res:check('actual staff bootstrap ready',res.status==200 and json.load(res)['authenticated'] is False)
                    break
                except OSError:
                    if i==59:raise
                    time.sleep(.1)
            with sync_playwright() as pw:
                browser=pw.chromium.launch()
                contexts=[browser.new_context(viewport={'width':390,'height':844},accept_downloads=True) for _ in range(4)]
                staff,A,B,C=contexts;page,ap,bp,cp=[x.new_page() for x in contexts]
                for p in (page,ap,bp,cp):p.set_default_timeout(15000);p.on('pageerror',lambda e:errors.append(type(e).__name__))
                page.on('dialog',lambda dialog:dialog.accept())
                material_cfg=dict(optional,audience_material_db_password='disposable-material-only')
                def get(ctx,path):return ctx.request.get(origin+path,timeout=10000)
                def sess(ctx):return get(ctx,'/api/account/session')
                def post(ctx,path,body,csrf=None,site=origin):
                    if csrf is None:csrf=sess(ctx).json()['csrf']
                    return ctx.request.post(origin+'/api/account/'+path,data=body,headers={'Origin':site,'X-CSRF':csrf,'Content-Type':'application/json'},timeout=10000)
                check('audience disabled by default',get(A,'/audience.html').status==404 and sess(A).status==503)
                ap.goto(origin+'/events-public.html');check('catalog account navigation absent when disabled',ap.locator('#audience-entry').count()==0)
                page.goto(origin+'/events.html');expect(page.locator('#login')).to_be_visible();page.fill('#username','qa-staff');page.fill('#password','disposable-staff-only')
                check('staff login unchanged',response(page,'/api/login',lambda:page.locator('#login button').click())['authenticated'] is True);expect(page.locator('#new')).to_be_enabled()
                config(optional)
                check('staff does not establish audience session',sess(staff).json()['authenticated'] is False)
                # Qualify the exact 0.4.57 loopback catalog entry, without enabling checkout.
                for width in (320,390,1280):
                    ap.set_viewport_size({'width':width,'height':844});ap.goto(origin+'/events-public.html')
                    entry=ap.locator('#audience-entry');expect(entry).to_be_visible()
                    check('catalog unique audience navigation '+str(width),entry.count()==1 and entry.get_attribute('href')=='audience.html')
                    check('catalog no horizontal overflow '+str(width),ap.evaluate('document.documentElement.scrollWidth <= innerWidth'))
                    entry.focus();entry.press('Enter');ap.wait_for_url(origin+'/audience.html');expect(ap.locator('#phone-form')).to_be_visible()
                    check('actual account navigation '+str(width),ap.url==origin+'/audience.html')
                    ap.get_by_role('link',name='مشاهده رویدادها').click();ap.wait_for_url(origin+'/events-public.html')
                    check('actual return navigation '+str(width),ap.locator('#audience-entry').is_visible())
                ap.set_viewport_size({'width':390,'height':844});ap.locator('#audience-entry').click();expect(ap.locator('#phone-form')).to_be_visible()
                for ctx,p in [(B,bp),(C,cp)]:p.goto(origin+'/audience.html');expect(p.locator('#phone-form')).to_be_visible()
                check('independent unauthenticated audience',all(sess(x).json()['authenticated'] is False for x in (A,B,C)))
                check('no foreign origin',post(A,'request',{'mobile':'09000000511'},site='https://invalid.example').status==403)
                check('no missing CSRF',post(A,'request',{'mobile':'09000000511'},csrf='').status==403)
                check('non-fixture phone refused',post(A,'request',{'mobile':'09123456789'}).status==400 and not list(sink.iterdir()))
                check('no legacy login or checkout endpoint',post(A,'otp-only',{}).status==404 and post(A,'checkout',{}).status==404 and post(A,'material',{}).status==404)
                check('anonymous tickets denied',post(A,'tickets',{'after':None}).status==403)
                def challenge(p,m):
                    p.fill('#mobile',m);r=response(p,'/api/account/request',lambda:p.click('#request'));expect(p.locator('#code-form')).to_be_visible();check('OTP challenge contains no secret or code',set(r)=={'challenge'} and re.fullmatch('[a-f0-9-]{36}',r['challenge']) is not None)
                    f=sink/(r['challenge']+'.otp');check('private synthetic sink',f.is_file() and (f.stat().st_mode&0o777)==0o600);code=f.read_text();f.unlink();assert re.fullmatch('[0-9]{6}',code)
                    return r['challenge'],code
                def login(p,m,secret=None,status=200):
                    cid,code=challenge(p,m);p.fill('#code',code)
                    if secret is None:p.click('#generate');secret=p.input_value('#secret');check('independent generated secret',re.fullmatch('[a-f0-9]{32}',secret) is not None)
                    else:p.fill('#secret',secret)
                    r=response(p,'/api/account/login',lambda:p.click('#verify'),status)
                    if status==200:expect(p.locator('#account')).to_be_visible();check('login response has no credential',r=={'authenticated':True} and p.input_value('#code')=='' and p.input_value('#secret')=='')
                    else:
                        expect(p.locator('#note')).to_have_text('کد یا کلید مستقل معتبر نیست؛ کد جدید درخواست کنید.',timeout=10000)
                        expect(p.locator('#account')).to_be_hidden(timeout=10000)
                        check('wrong independent proof denied',p.input_value('#code')=='' and p.input_value('#secret')=='')
                    return secret,cid,code
                ma,mb='09000000511','09000000512';sa,ca,codea=login(ap,ma);issued_at=time.monotonic();sb,cb,codeb=login(bp,mb)
                check('different independent secrets',sa!=sb)
                check('account cookies scoped and HttpOnly',all(any(c['name']==n and c['httpOnly'] and c['sameSite']=='Strict' and c['path']=='/api/account/' for c in x.cookies()) for x in (A,B) for n in ('sokna_audience_nonce_qa','sokna_audience_token_qa')))
                check('audience session not staff login',get(A,'/api/session').json()['authenticated'] is False and get(B,'/api/session').json()['authenticated'] is False)
                check('no credentials in web storage',ap.evaluate('(v)=>!JSON.stringify(localStorage).includes(v)&&!JSON.stringify(sessionStorage).includes(v)',sa))
                check('empty initial owned list',post(A,'tickets',{'after':None}).json()=={'rows':[],'next':None})
                check('no accessible fake sink',get(A,'/'+ca+'.otp').status==404)
                # Create a real event and issue three tickets through the staff UI. Two explicit fixture ownerships; one unowned legacy phone match.
                page.click('#new');expect(page.locator('#editor')).to_be_visible()
                start=(dt.datetime.now(ZoneInfo('Asia/Tehran'))+dt.timedelta(days=1)).replace(second=0,microsecond=0);end=start+dt.timedelta(hours=2)
                page.evaluate("([s,e])=>{calendar('start-date',s);calendar('end-date',e)}",[start.isoformat(),end.isoformat()])
                title='رویداد آزمایشی حساب مخاطب'
                for sel,val in {'title':title,'venue':'سالن آزمایشی','slug':'qa-audience-journey','summary':'داده ساختگی','start-time':start.strftime('%H:%M'),'end-time':end.strftime('%H:%M'),'capacity':'۶','price':'۱۰۰۰۰'}.items():page.fill('#'+sel,val)
                created=response(page,'/api/manage/save',lambda:page.click('#save'));event=created['id'];card=page.locator('#cards article').filter(has_text=title);expect(card).to_be_visible()
                for button,version in [('آماده‌سازی رویداد',2),('انتشار عمومی',3),('باز کردن ثبت‌نام',4)]:check(button,response(page,'/api/manage/action',lambda:card.get_by_role('button',name=button,exact=True).click())==dict(id=event,version=version))
                check('same catalog still serves event',get(B,'/api/public/catalog/qa-audience-journey').json()['id']==event)
                page.goto(origin+'/registration.html');expect(page.locator('#event option[value="'+event+'"]').first).to_be_attached();page.select_option('#event',event);expect(page.locator('#hold')).to_be_visible()
                def issue(last,m):
                    page.fill('#first','آزمایشی');page.fill('#last',last);page.fill('#phone',m);page.fill('#quantity','۱');page.select_option('#source','in_person');expect(page.locator('#submit-hold')).to_be_enabled()
                    held=response(page,'/api/hold',lambda:page.click('#submit-hold'));rid=held['reservation_id'];check('actual hold server tariff',held['amount_irr']=='100000' and held['quantity']==1)
                    row=page.locator('.reservation-row').filter(has_text='آزمایشی '+last);expect(row.locator('.confirm-open')).to_be_enabled();row.locator('.confirm-open').click();expect(page.locator('#confirm')).to_be_visible();page.fill('#received','۱۰۰۰۰');page.select_option('#method','cash');page.check('#ack');expect(page.locator('#submit-confirm')).to_be_enabled();issued=response(page,'/api/confirm',lambda:page.click('#submit-confirm'));check('actual same reservation issued',issued['reservation_id']==rid and issued['status']=='confirmed');expect(row.locator('.ticket-open')).to_be_enabled();return rid
                ra=issue('الف',ma);rb=issue('ب',ma);legacy=issue('قدیمی',ma)
                check('matching phone alone grants nothing',post(A,'tickets',{'after':None}).json()=={'rows':[],'next':None})
                def tag(m):return hmac.new(key,('sokna-otp-lab-v1|phone|+98'+m[1:]).encode(),hashlib.sha256).hexdigest()
                admin('attach-fixture',ra,tag(ma));admin('attach-fixture',rb,tag(mb))
                def rows(ctx):return post(ctx,'tickets',{'after':None}).json()['rows']
                check('A sees only explicitly owned ticket',[(x['id'],x['ticket_status']) for x in rows(A)]==[(ra,'issued')]);check('B sees only explicitly owned ticket with same phone snapshot',[(x['id'],x['ticket_status']) for x in rows(B)]==[(rb,'issued')])
                check('exact private projection',set(rows(A)[0])=={'id','booking_code','quantity','status','event_status','title','venue','starts_at','ticket_status'})
                own=post(A,'detail',{'reservation':ra});check('owner reads same event and reservation, no material',own.status==200 and own.json()['event']==event and own.json()['reservation']==ra and own.json()['remaining']==1 and own.json()['image_available'] is False and 'token' not in own.json())
                foreign=post(B,'detail',{'reservation':ra});missing=post(B,'detail',{'reservation':'a1000000-0000-4000-8000-000000000099'});check('foreign and unknown detail indistinguishable',foreign.status==missing.status==404 and foreign.json()==missing.json());check('unassigned phone match detail denied',post(A,'detail',{'reservation':legacy}).status==404)
                check('foreign cursor denied',post(B,'tickets',{'after':ra}).status==403)
                for ctx,p in [(A,ap),(B,bp)]:p.bring_to_front();p.click('#tickets-open');expect(p.locator('#tickets-rows article')).to_have_count(1);expect(p.get_by_text('بلیت صادر شده',exact=True)).to_be_visible();p.get_by_role('button',name='جزئیات بلیت').click();expect(p.get_by_text('تعداد باقیمانده: ۱ نفر',exact=False)).to_be_visible();check('actual owned ticket UI visible and no QR button',p.locator('#tickets-rows article').count()==1 and p.get_by_role('button',name=re.compile('QR|دانلود')).count()==0);p.screenshot(path=str(out/('01-owner-A.png' if ctx==A else '02-owner-B.png')),full_page=True)
                # Optional failure and grants: staff remains available, audience refuses unsafe roles.
                for label,extra in [('missing',{}),('wrong',dict(optional,audience_db_password='wrong-fixture')),('invalid',dict(optional,audience_key='invalid'))]:
                    config(extra);check(label+' audience fails closed',sess(A).status==503);check(label+' staff remains authenticated',get(staff,'/api/session').json()['authenticated'] is True);check(label+' catalog remains readable',get(B,'/api/public/catalog/qa-audience-journey').status==200)
                config(optional)
                for kind in ['table','column','function','membership','revoke','temp']:
                    admin(kind+'-on')
                    try:check(kind+' unsafe or incomplete role denied',sess(A).status==503);check(kind+' staff still authenticated',get(staff,'/api/session').json()['authenticated'] is True)
                    finally:admin(kind+'-off')
                    check(kind+' audience recovers without restart',sess(A).json()['authenticated'] is True)
                # Material opt-in is separate from the account's exact six-function role.
                config(material_cfg)
                body={'event':event,'reservation':ra}
                def material(ctx,b=body,**kw):return post(ctx,'material',b,**kw)
                check('anonymous owner material denied',material(C).status==403)
                check('owner material requires CSRF and same origin',material(A,csrf='').status==403 and material(A,site='https://invalid.example').status==403)
                foreign=material(B);missing=material(B,{'event':event,'reservation':'a1000000-0000-4000-8000-000000000099'})
                check('foreign material indistinguishable from unknown',foreign.status==missing.status==404 and foreign.json()==missing.json()=={'error':'unavailable'})
                check('phone match without explicit owner cannot retrieve material',material(A,{'event':event,'reservation':legacy}).status==404)
                check('wrong event scope denied',material(A,{'event':'a1000000-0000-4000-8000-000000000099','reservation':ra}).status==404)
                check('material request rejects extra fields',material(A,dict(body,extra=True)).status==400)
                check('eligible owner detail offers image',post(A,'detail',{'reservation':ra}).json()['image_available'] is True)
                # Compare material retrieved via the real staff UI to the owner's already-issued ticket.
                page.bring_to_front();row=page.locator('.reservation-row').filter(has_text='آزمایشی الف')
                staff_material=response(page,'/api/ticket/retrieve',lambda:row.locator('.ticket-open').click())
                expect(page.locator('#ticket-card')).to_be_visible();page.click('#ticket-close')
                own_material=material(A);check('owner material same issued ticket and token as staff',own_material.status==200 and own_material.json()==staff_material and set(own_material.json())=={'event','reservation','token','display'})
                check('material response private and no-store','no-store' in own_material.headers.get('cache-control','') and 'private' in own_material.headers.get('cache-control',''))
                other=material(B,{'event':event,'reservation':rb});check('B receives distinct authorized token',other.status==200 and other.json()['reservation']==rb and other.json()['token']!=staff_material['token'])
                for kind in ['material-table','material-revoke']:
                    admin(kind+'-on')
                    try:
                        check(kind+' prevents owner material',material(A).status==503)
                        check(kind+' preserves account and hides advisory image',sess(A).json()['authenticated'] is True and rows(A)[0]['id']==ra and post(A,'detail',{'reservation':ra}).json()['image_available'] is False)
                        check(kind+' preserves staff and catalog',get(staff,'/api/session').json()['authenticated'] and get(B,'/api/public/catalog/qa-audience-journey').status==200)
                    finally:admin(kind+'-off')
                    check(kind+' recovers without restart',material(A).status==200)
                config(dict(material_cfg,audience_material_db_password='wrong-fixture'))
                check('wrong material credentials fail independently',material(A).status==503 and sess(A).json()['authenticated'] and post(A,'detail',{'reservation':ra}).json()['image_available'] is False)
                config(material_cfg)
                ap.bring_to_front();ap.click('#tickets-open');expect(ap.locator('#tickets-rows article')).to_have_count(1)
                ap.get_by_role('button',name='جزئیات بلیت').click();expect(ap.get_by_role('button',name='نمایش و دانلود بلیت')).to_be_visible()
                owner=response(ap,'/api/account/material',lambda:ap.get_by_role('button',name='نمایش و دانلود بلیت').click());expect(ap.locator('#ticket-card')).to_be_visible()
                check('real audience UI opens exact staff material',owner==staff_material and ap.locator('#ticket-copy').is_hidden())
                ap.wait_for_timeout(350)
                for button,name in [('#ticket-download','sokna-ticket-qr.png'),('#ticket-full','sokna-ticket.png')]:
                    with ap.expect_download(timeout=10000) as dl:ap.click(button)
                    download=dl.value;png=pathlib.Path(download.path()).read_bytes();check('owner actual download '+name,download.suggested_filename==name and png.startswith(b'\x89PNG\r\n\x1a\n'))
                    im=cv2.imdecode(np.frombuffer(png,np.uint8),cv2.IMREAD_COLOR);assert im is not None
                    qr=decode(cv2.cvtColor(im,cv2.COLOR_BGR2GRAY),symbols=[ZBarSymbol.QRCODE]);check('owner PNG independently decoded '+name,len(qr)==1 and qr[0].data.decode('ascii')==staff_material['token']);cv=cv2.QRCodeDetector().detectAndDecode(im)[0];check('OpenCV no conflicting owner QR '+name,not cv or cv==staff_material['token'])
                    download.delete()
                check('owner token not in DOM or browser storage',ap.evaluate('(v)=>!document.body.innerText.includes(v)&&!JSON.stringify(localStorage).includes(v)&&!JSON.stringify(sessionStorage).includes(v)',owner['token']))
                # Evidence is deliberately redacted: no reusable QR/token in artifact.
                ap.locator('#ticket-card').screenshot(path=str(out/'03-owner-ticket-redacted.png'),mask=[ap.locator('#ticket-qr')])
                ap.click('#ticket-close');check('owner closes card and clears QR',ap.locator('#ticket-card').is_hidden() and ap.locator('#ticket-qr').evaluate('e=>e.width===1&&e.height===1') and ap.locator('#ticket-details').inner_text()=='')
                # Disabled optional configuration must not permit material; account still works.
                config(optional);check('disabled material still unavailable, owner read preserved',material(A).status==404 and rows(A)[0]['id']==ra)
                config(material_cfg)
                # Actual cooldown, no time mutation. Valid OTP with wrong independent secret must not inherit the owner.
                time.sleep(max(0,61-(time.monotonic()-issued_at)));cp.bring_to_front();_,cc,codec=login(cp,ma,secrets.token_hex(16),400);wrong_time=time.monotonic()
                check('failed continuity cannot use tickets',post(C,'tickets',{'after':None}).status==403)
                replay=post(C,'login',{'challenge':cc,'mobile':ma,'code':codec,'secret':sa});check('correct proof cannot replay consumed challenge',replay.status==400 and replay.json()=={'error':'invalid'})
                check('owner A stays authenticated',sess(A).json()['authenticated'] is True and rows(A)[0]['id']==ra)
                check('B remains independent',rows(B)[0]['id']==rb)
                # Repeat with valid proof after the real cooldown, in the new browser.
                time.sleep(max(0,61-(time.monotonic()-wrong_time)));cp.reload();expect(cp.locator('#phone-form')).to_be_visible();login(cp,ma,sa);check('same ownership restored by independent proof in new browser',rows(C)[0]['id']==ra)
                # Revoke the current C session using the real API without a page navigation.
                # Its rendered private list must be removed after the next rejected detail request.
                cp.bring_to_front();cp.click('#tickets-open');expect(cp.locator('#tickets-rows article')).to_have_count(1)
                check('C logout revokes actual server session',post(C,'logout',{}).json()=={'authenticated':False})
                check('revoked owner session cannot retrieve material',material(C).status==403)
                response(cp,'/api/account/detail',lambda:cp.get_by_role('button',name='جزئیات بلیت').click(),403)
                expect(cp.locator('#account')).to_be_hidden();expect(cp.locator('#refresh')).to_be_visible()
                check('revoked session clears all old private rows and offers refresh',cp.locator('#tickets-rows article').count()==0)
                cp.click('#refresh');expect(cp.locator('#phone-form')).to_be_visible();check('revoked session recheck is anonymous',not sess(C).json()['authenticated'])
                # Logout from A and verify other sessions and staff are not logged out.
                ap.bring_to_front();ap.click('#logout');expect(ap.locator('#phone-form')).to_be_visible();check('logout clears A list and server session',not sess(A).json()['authenticated'] and ap.locator('#tickets-rows article').count()==0 and post(A,'tickets',{'after':None}).status==403)
                check('logout preserves B and staff sessions',sess(B).json()['authenticated'] and get(staff,'/api/session').json()['authenticated']);check('no uncaught browser JS errors',not errors);check('no horizontal overflow',bp.evaluate('document.documentElement.scrollWidth<=innerWidth'))
                for x in contexts:x.close()
                browser.close();complete=True
        finally:server.terminate();server.wait(timeout=5)
except Exception as exc:
    # No raw credential/OTP/request data in failure evidence.
    print('audience scenario failed: '+type(exc).__name__+'; last check: '+(checks[-1]['name'] if checks else 'none'),flush=True)
finally:
    save_progress()
if not complete:raise SystemExit(1)
