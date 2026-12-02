"""Disposable PostgreSQL -> actual PHP router -> actual Chromium UI -> PNG -> decoded QR -> acceptance.
No API interception, fake browser transport, production connection, physical camera or publication.
Artifact PNG screenshots mask the QR. Downloaded ticket and credential stay in disposable process.
"""
import base64, datetime as dt, hashlib, json, os, pathlib, re, socket, subprocess, tempfile, time, urllib.request
from zoneinfo import ZoneInfo
import cv2
import numpy as np
from playwright.sync_api import sync_playwright, expect
from pyzbar.pyzbar import decode, ZBarSymbol

R=pathlib.Path.cwd(); out=pathlib.Path(os.environ['RUNNER_TEMP'])/'staff-browser-evidence';out.mkdir(exist_ok=True)
checks=[]; errors=[]; evidence={}; complete=False

def check(name,condition):
    checks.append(dict(name=name,passed=bool(condition)))
    print(name,bool(condition),flush=True)
    assert condition,name

def read_png(download,expected_name):
    data=pathlib.Path(download.path()).read_bytes()
    image=cv2.imdecode(np.frombuffer(data,np.uint8),cv2.IMREAD_COLOR)
    check('actual '+expected_name+' PNG download',download.suggested_filename==expected_name and data.startswith(b'\x89PNG\r\n\x1a\n') and image is not None)
    cv_token=cv2.QRCodeDetector().detectAndDecode(image)[0]
    zbar=decode(cv2.cvtColor(image,cv2.COLOR_BGR2GRAY),symbols=[ZBarSymbol.QRCODE])
    token=zbar[0].data.decode('ascii') if len(zbar)==1 else ''
    check('independent ZBar decode '+expected_name,bool(re.fullmatch('[a-f0-9]{64}',token)))
    check('OpenCV never yields conflicting QR '+expected_name,not cv_token or cv_token==token)
    evidence[expected_name]={'sha256':hashlib.sha256(data).hexdigest(),'width':int(image.shape[1]),'height':int(image.shape[0]),'opencv_decoded':bool(cv_token),'zbar_decoded':bool(token)}
    return token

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
        cfg.write_text(json.dumps(dict(mode='disposable-http-pdo',origin=origin,dsn=dsn,db_user='events_runtime',db_password='disposable-runtime-only',ticket_key=base64.b64encode(os.urandom(32)).decode(),key_version='browser-journey',dummy_hash=subprocess.check_output(['php','-r','echo password_hash(bin2hex(random_bytes(32)),PASSWORD_ARGON2ID);'],text=True),session_dir=str(sessions))));cfg.chmod(0o600)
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
                context=browser.new_context(viewport={'width':390,'height':844},accept_downloads=True)
                page=context.new_page();page.set_default_timeout(15000);page.on('pageerror',lambda e:errors.append(type(e).__name__))
                page.on('dialog',lambda dialog:dialog.accept())
                page.goto(origin+'/events.html');expect(page.locator('#login')).to_be_visible();check('unauthenticated management hidden',page.locator('#work').is_hidden())
                page.fill('#username','qa-staff');page.fill('#password','disposable-staff-only')
                login=response(page,'/api/login',lambda:page.locator('#login button').click());expect(page.locator('#new')).to_be_enabled();check('real UI login',login['authenticated'] is True and page.input_value('#password')=='')
                page.click('#new');expect(page.locator('#editor')).to_be_visible()
                start=(dt.datetime.now(ZoneInfo('Asia/Tehran'))+dt.timedelta(minutes=3)).replace(second=0,microsecond=0);end=start+dt.timedelta(hours=1)
                # Use production date widget and actual form submission, no injected transport.
                page.evaluate("([s,e])=>{calendar('start-date',s);calendar('end-date',e)}",[start.isoformat(),end.isoformat()])
                for sel,val in {'title':'رویداد آزمایشی یکپارچه','venue':'سالن آزمایشی','slug':'qa-browser-journey','summary':'صرفاً داده ساختگی','start-time':start.strftime('%H:%M'),'end-time':end.strftime('%H:%M'),'capacity':'۳','price':'۱۰۰۰۰'}.items():page.fill('#'+sel,val)
                created=response(page,'/api/manage/save',lambda:page.click('#save'));event=created['id'];check('draft version 1',created['version']==1)
                card=page.locator('#cards article').filter(has_text='رویداد آزمایشی یکپارچه');expect(card).to_be_visible()
                for button,version in [('آماده‌سازی رویداد',2),('انتشار عمومی',3),('باز کردن ثبت‌نام',4)]:
                    result=response(page,'/api/manage/action',lambda:card.get_by_role('button',name=button,exact=True).click());check(button,result==dict(id=event,version=version))
                expect(card.get_by_role('button',name='بستن ثبت‌نام',exact=True)).to_be_enabled();check('real event capacity, tariff and publication shown','۳ نفر' in card.inner_text() and 'ثبت‌نام باز' in card.inner_text() and 'منتشرشده' in card.inner_text());page.screenshot(path=str(out/'01-event.png'),full_page=True)
                page.goto(origin+'/registration.html');expect(page.locator('#event option[value="'+event+'"]')).to_be_attached();check('same authenticated browser session',page.locator('#login').is_hidden());page.select_option('#event',event);expect(page.locator('#hold')).to_be_visible()
                page.fill('#first','آزمایشی');page.fill('#last','مخاطب');page.fill('#quantity','۲');page.select_option('#source','in_person');expect(page.locator('#submit-hold')).to_be_enabled()
                hold=response(page,'/api/hold',lambda:page.click('#submit-hold'));reservation=hold['reservation_id'];check('actual two seats at server tariff',hold['quantity']==2 and hold['amount_irr']=='200000' and hold['status']=='held')
                row=page.locator('.reservation-row').filter(has_text='آزمایشی مخاطب');expect(row.locator('.confirm-open')).to_be_enabled();page.screenshot(path=str(out/'02-reservation.png'),full_page=True)
                row.locator('.confirm-open').click();expect(page.locator('#confirm')).to_be_visible();page.fill('#received','۲۰۰۰۰');page.select_option('#method','cash');page.check('#ack');expect(page.locator('#submit-confirm')).to_be_enabled()
                issued=response(page,'/api/confirm',lambda:page.click('#submit-confirm'));check('same reservation confirmed and issued',issued['reservation_id']==reservation and issued['quantity']==2 and issued['amount_irr']=='200000' and issued['status']=='confirmed')
                expect(row.locator('.ticket-open')).to_be_enabled();material=response(page,'/api/ticket/retrieve',lambda:row.locator('.ticket-open').click());expect(page.locator('#ticket-card')).to_be_visible();check('material bound to issued event/reservation',material['event']==event and material['reservation']==reservation and material['display']['quantity']==2)
                # No screenshot or artifact contains the usable QR or raw token.
                page.locator('#ticket-capture').screenshot(path=str(out/'03-ticket-redacted.png'),mask=[page.locator('#ticket-qr')],mask_color='#d8d8d8')
                with page.expect_download() as dl:page.click('#ticket-download')
                qr=read_png(dl.value,'sokna-ticket-qr.png')
                with page.expect_download() as dl:page.click('#ticket-full')
                decoded=read_png(dl.value,'sokna-ticket.png');check('both downloaded images contain exactly issued QR',qr==decoded==material['token']);del material,qr
                check('raw token not rendered in page or persisted',decoded not in page.inner_text('body') and page.evaluate('(token)=>!JSON.stringify(sessionStorage).includes(token)&&!JSON.stringify(localStorage).includes(token)',decoded))
                page.click('#ticket-close');check('ticket cleared on close',page.locator('#ticket-card').is_hidden() and page.locator('#ticket-qr').evaluate('el=>el.width===1&&el.height===1'))
                page.goto(origin+'/staff.html');expect(page.locator('#event option[value="'+event+'"]')).to_be_attached();page.select_option('#event',event)
                # Independent decoded PNG is the only value entered in admission UI; not a fake camera.
                check('event still within admission start window',dt.datetime.now(ZoneInfo('Asia/Tehran'))<start)
                def scan():
                    page.fill('#token',decoded)
                    return response(page,'/api/qr/preview',lambda:page.locator('#scan button[type=submit]').click())
                preview=scan();check('before start rejects admission',preview['status']=='closed');expect(page.locator('#admit')).to_be_hidden()
                time.sleep(max(0,(start-dt.datetime.now(ZoneInfo('Asia/Tehran'))).total_seconds()+1))
                preview=scan();check('decoded PNG permits preview for exact reservation',preview['status']=='valid' and preview['remaining']==2);expect(page.locator('#admit')).to_be_visible();page.fill('#qty','۱')
                admitted=response(page,'/api/qr/admit',lambda:page.locator('#admit button').click());check('partial acceptance',admitted['remaining']==1 and admitted['admitted']==1)
                preview=scan();check('same QR reports one remaining',preview['status']=='partial' and preview['remaining']==1);page.fill('#qty','۱')
                admitted=response(page,'/api/qr/admit',lambda:page.locator('#admit button').click());check('complete acceptance',admitted['remaining']==0 and admitted['admitted']==2)
                preview=scan();check('used QR cannot be admitted again',preview['status']=='used' and preview['remaining']==0);expect(page.locator('#admit')).to_be_hidden();page.screenshot(path=str(out/'04-admission.png'),full_page=True,mask=[page.locator('#token')],mask_color='#d8d8d8');del decoded
                check('no uncaught browser JS errors',not errors);check('no horizontal overflow',page.evaluate('document.documentElement.scrollWidth<=innerWidth'))
                context.close();browser.close();complete=True
        finally:server.terminate();server.wait(timeout=5)
finally:
    (out/'results.json').write_text(json.dumps({'scope':'exact 0.4.50 UI / PHP / PostgreSQL synthetic real browser, independent downloaded PNG decode, manual QR entry, no physical camera or production','checks':checks,'all_pass':complete and bool(checks) and all(c['passed'] for c in checks),'images':evidence},indent=2))
