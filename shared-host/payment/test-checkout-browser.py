#!/usr/bin/env python3
"""Separate disposable loopback browser fixture, exact package UI and business classes.
All provider calls are in-process fixtures. Browser external navigation is intercepted."""
import hashlib,http.client,http.server,json,os,socket,ssl,subprocess,tempfile,threading,time,shlex,re
from pathlib import Path
from playwright.sync_api import sync_playwright,expect
here=Path(__file__).resolve().parent
def check(n,v):
 if not v:raise AssertionError(n)
 checks.append(n);print("PASS",n,flush=True)
def port():
 with socket.socket() as s:s.bind(("127.0.0.1",0));return s.getsockname()[1]
root=Path(os.environ["CHECKOUT_PRIVATE"]).resolve()
evidence=Path(os.environ["RUNNER_TEMP"])/"buyer-visual"
assert os.environ.get("GITHUB_ACTIONS")=="true" and os.environ.get("SOKNA_DISPOSABLE_DB")=="YES"
evidence.mkdir(exist_ok=True)
outputs=[];checks=[]
php_cmd=shlex.split(os.environ.get("SOKNA_QA_PHP","php8.3"));php_version=subprocess.check_output([*php_cmd,"-r","echo PHP_VERSION;"],text=True)
if os.environ.get("SOKNA_QA_EXPECT_PHP"):assert php_version.startswith(os.environ["SOKNA_QA_EXPECT_PHP"]+".")
seat_mode=os.environ.get("SOKNA_QA_SEAT_CHECKOUT")=="1"
def capture(page,name,focus_selector=None):
 for width in (1440,390):
  page.set_viewport_size({"width":width,"height":1000 if width==1440 else 844})
  page.evaluate("document.fonts.ready")
  # Resize triggers the mobile drawer's CSS transition. Wait for the actual stable layout.
  page.wait_for_function("!document.body.classList.contains('product-menu-open')")
  page.evaluate("Promise.all(document.getAnimations().filter(a=>Number.isFinite(a.effect?.getComputedTiming().endTime)).map(a=>a.finished.catch(()=>{})))")
  selector={"staff-map":"#seat-selection","seating-report":"#seat-report-map","staff-reservation":"#rows","buyer-ticket":"#ticket-card","buyer-ticket-actions":"#ticket-full","buyer-map":"#customer-seat-selection","buyer-checkout":"#customer-consent","buyer-payment-recovered":"#customer-result","buyer-payment-chooser":"#customer-return-choices","buyer-uncertain-hold":"#customer-consent","seating-groups":"#seat-report-groups","staff-ticket":"#ticket-capture","staff-seat-change":"#reissue-seat-options","large-map":"#seat-selection .seat-viewport","large-ticket":"#ticket-card"}.get(name)
  if name.startswith("sms-page-two-error-"):selector="#sms-history [data-sms-note]"
  elif name.startswith("sms-page-two-"):selector="#sms-history [data-sms-rows]"
  if name=="buyer-capacity-rejected":selector="#customer-quote-note"
  elif name=="buyer-expired-reservation":selector="#customer-booking"
  elif name in ("buyer-payment-review","buyer-payment-failed","buyer-payment-uncertain"):selector="#customer-payment-note"
  elif name=="buyer-ticket-fallback":selector="#ticket-message"
  if selector: page.locator(selector).scroll_into_view_if_needed()
  if focus_selector:
   target=page.locator(focus_selector);expect(target).to_be_focused();target.scroll_into_view_if_needed()
   assert target.evaluate("e=>{const r=e.getBoundingClientRect();return r.width>0&&r.height>0&&r.left>=-1&&r.right<=innerWidth+1&&r.top>=-1&&r.bottom<=innerHeight+1&&document.documentElement.scrollWidth<=innerWidth+1}")
   if target.evaluate("e=>e.matches('input')"):
    assert target.evaluate("e=>e.matches(':focus-visible')&&getComputedStyle(e).outlineStyle!=='none'&&parseFloat(getComputedStyle(e).outlineWidth)>=2")
  fn=f"{name}-{width}.png";page.screenshot(path=str(evidence/fn));outputs.append(fn)
 page.set_viewport_size({"width":1440,"height":1000})
with tempfile.TemporaryDirectory(prefix="sokna-checkout-browser-") as tmp:
 fixture=Path(tmp);fixture.chmod(0o700);backend=port()
 class Proxy(http.server.BaseHTTPRequestHandler):
  def log_message(self,*a):pass
  def forward(self):
   conn=http.client.HTTPConnection("127.0.0.1",backend,timeout=20)
   headers={k:v for k,v in self.headers.items() if k.lower() not in ("connection","transfer-encoding")}
   try:
    conn.request(self.command,self.path,body=self.rfile.read(int(self.headers.get("Content-Length","0"))),headers=headers)
    r=conn.getresponse();data=r.read();self.send_response(r.status)
    for k,v in r.getheaders():
     if k.lower() not in ("connection","transfer-encoding","content-length","date","server"):self.send_header(k,v)
    self.send_header("Content-Length",str(len(data)));self.end_headers();self.wfile.write(data)
   finally:conn.close()
  do_GET=forward;do_POST=forward
 server=http.server.ThreadingHTTPServer(("127.0.0.1",0),Proxy);origin=f"https://localhost:{server.server_port}";base=origin+"/events"
 cert=fixture/"cert.pem";key=fixture/"tls.key"
 subprocess.run(["openssl","req","-x509","-newkey","rsa:2048","-nodes","-days","1","-subj","/CN=localhost","-addext","subjectAltName=DNS:localhost","-keyout",str(key),"-out",str(cert)],stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL,check=True)
 tls=ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER);tls.load_cert_chain(cert,key);server.socket=tls.wrap_socket(server.socket,server_side=True)
 env=os.environ|{"SOKNA_QA_ROOT":str(root),"SOKNA_QA_ORIGIN":origin,"SOKNA_QA_FIXTURE":str(fixture)}
 # A fixture-only override points the actual bootstrap at its private sibling.
 web=root.parent/"web";assert web.is_dir()
 (web/"private-location.php").write_text("<?php return "+json.dumps(str(root))+";")
 manager=json.loads(subprocess.check_output([*php_cmd,str(here/"qa-checkout-fixture.php"),str(root),os.environ["CHECKOUT_TOKEN_FILE"],origin],env=env))
 with (fixture/"php.log").open("w+") as log:
  php=subprocess.Popen([*php_cmd,"-d","display_errors=0","-S",f"127.0.0.1:{backend}",str(here/"qa-checkout-router.php")],env=env,stdout=log,stderr=log)
  thread=threading.Thread(target=server.serve_forever,daemon=True);thread.start()
  try:
   for _ in range(100):
    try:
     with socket.create_connection(("127.0.0.1",backend),timeout=.1):break
    except OSError:time.sleep(.02)
   with sync_playwright() as p:
    browser=p.chromium.launch(headless=True,executable_path=os.environ.get("SOKNA_CHROMIUM") or None,args=["--no-sandbox","--no-proxy-server"])
    ctx=browser.new_context(ignore_https_errors=True,accept_downloads=True)
    external=[]
    def route(r):
     u=r.request.url
     if u.startswith(base+"/"):r.continue_()
     elif u=="https://www.zarinpal.com/pg/StartPay/A"+"7"*35:
      external.append(u);r.fulfill(status=302,headers={"Location":base+"/events-public.html?Authority=untrusted&Status=OK"},body="")
     else:r.abort()
    ctx.route("**/*",route)
    page=ctx.new_page()
    def login_customer(page,mobile):
     expect(page.locator("#customer-login")).to_be_visible(timeout=15000)
     page.locator("#customer-mobile").fill(mobile);page.locator("#customer-login button").click()
     expect(page.locator("#customer-verify")).to_be_visible(timeout=15000)
     otp=json.loads((fixture/"otp.json").read_text());assert otp["mobile"]==mobile
     page.locator("#customer-code").fill(otp["code"]);page.locator("#customer-verify button[type=submit]").click()
     expect(page.locator("#customer-private")).to_be_visible(timeout=15000)
    def api(context,path,b=None,csrf=None):
     r=context.request.get(base+"/api/"+path) if b is None else context.request.post(base+"/api/"+path,data=b,headers={"Origin":origin,"X-CSRF-Token":csrf or "","Content-Type":"application/json"})
     assert r.ok,(path,r.status,r.text()[:150]);return r.json()
    # Empty catalog and media failures are response fixtures only; checkout is installed product.
    page.route("**/api/public/events",lambda r:r.fulfill(status=200,content_type="application/json",body='{"events":[]}'))
    page.goto(base+"/events-public.html");expect(page.locator("#public-status")).to_contain_text("فعلاً رویدادی منتشر نشده است");expect(page.locator("#public-events article")).to_have_count(0);expect(page.locator("#catalog-retry")).to_have_text("بررسی دوباره رویدادها");expect(page.locator("#catalog-retry")).to_be_visible();capture(page,"buyer-empty-catalog");page.unroute("**/api/public/events");page.locator("#catalog-retry").click();expect(page.locator("#public-events article")).not_to_have_count(0);check("G03 empty catalog has read-only retry and recovers actual events",True)
    # PUB-01: actual multi-event list, explicit keyboard navigation, focused retry and exact return.
    actual_catalog=api(ctx,"public/events")["events"]
    assert len(actual_catalog)>=(2 if seat_mode else 1)
    expect(page.locator("#public-events article")).to_have_count(len(actual_catalog))
    assert page.locator("#public-events article h2").all_text_contents()==[e["title"] for e in actual_catalog]
    expect(page.locator(".public-intro h1")).to_be_focused()
    for e in actual_catalog:
     expect(page.locator('#public-events a[href="#'+e["slug"]+'"]')).to_have_attribute("aria-label","مشاهده جزئیات "+e["title"])
    page.evaluate("window.scrollTo(0,0)");capture(page,"buyer-catalog-list")
    catalog_link=page.locator('#public-events a[href="#qa-checkout-browser"]')
    catalog_detail_route="**/api/public/catalog/qa-checkout-browser"
    catalog_writes=[]
    def trace_catalog(req):
     if req.method=="POST":catalog_writes.append(req.url)
    page.on("request",trace_catalog)
    page.route(catalog_detail_route,lambda r:r.fulfill(status=503,content_type="application/json",body='{"error":"temporary"}'))
    catalog_link.press("Enter");expect(page.locator("#catalog-retry")).to_be_focused()
    expect(page.locator("#public-status")).to_contain_text("دریافت اطلاعات ممکن نیست")
    page.unroute(catalog_detail_route);page.locator("#catalog-retry").press("Enter")
    expect(page.locator("#public-events h1")).to_be_focused();expect(page.locator("#customer-panel")).to_be_hidden()
    capture(page,"buyer-catalog-detail-focus","#public-events h1")
    page.locator("#all").press("Enter");expect(catalog_link).to_be_focused();expect(page.locator("#public-events article")).to_have_count(len(actual_catalog))
    assert catalog_link.evaluate("e=>e.matches(':focus-visible')&&getComputedStyle(e).outlineStyle!=='none'&&parseFloat(getComputedStyle(e).outlineWidth)>=2")
    capture(page,"buyer-catalog-return-focus",'#public-events a[href="#qa-checkout-browser"]')
    assert not catalog_writes and not (fixture/"otp.json").exists()
    check("PUB-01 actual catalog list, keyboard detail retry and exact card focus with no mutation",True)
    page.remove_listener("request",trace_catalog)
    # Independent session-outage scenario must start a fresh document, not a hash-only navigation.
    page.close();page=ctx.new_page()
    page.route("**/api/public/media",lambda r:r.fulfill(status=503,content_type="application/json",body='{"error":"temporary"}'))
    # Transient outage is recoverable without a silently empty checkout.
    page.route("**/api/customer/session",lambda r:r.fulfill(status=503,content_type="application/json",body='{"error":"temporary"}'))
    response=page.goto(base+"/events-public.html#qa-checkout-browser")
    expect(page.locator("#customer-open-lookup")).to_be_visible(timeout=15000)
    expect(page.locator("#customer-panel")).to_be_hidden();expect(page.locator("[data-checkout-action]")).to_be_visible()
    check("G03 browsing detail does not expose a login or purchase form",True);capture(page,"buyer-detail-browse")
    expect(page.locator("#media-status")).to_be_visible();expect(page.locator("#media-retry")).to_be_visible();capture(page,"buyer-media-unavailable")
    page.locator("#media-retry").press("Enter");expect(page.locator("#media-status")).to_be_visible();expect(page.locator("#media-retry")).to_be_focused()
    page.locator("[data-checkout-action]").click()
    expect(page.locator("#customer-service-error")).to_be_visible(timeout=15000)
    check("active checkout precedes full catalog in DOM and screen order",page.locator("#customer-panel").evaluate("e=>!!(e.compareDocumentPosition(document.getElementById('public-events')) & Node.DOCUMENT_POSITION_FOLLOWING) && e.getBoundingClientRect().bottom<=document.getElementById('public-events').getBoundingClientRect().top+1"))
    capture(page,"buyer-session-error")
    page.unroute("**/api/customer/session");page.locator("#customer-service-retry").click()
    expect(page.locator("#customer-login")).to_be_visible()
    check("actual customer session outage exposes retry and recovers",True)
    page.unroute("**/api/public/media");page.route("**/api/public/media",lambda r:r.fulfill(status=200,content_type="application/json",body=json.dumps({"images":[{"id":"00000000-0000-4000-8000-000000000057","slug":"qa-checkout-browser","role":"cover","sort_order":0}]})));image_route=lambda u:'/api/media/image?' in u or 'route=media%2Fimage' in u or 'route=media/image' in u
    page.route(image_route,lambda r:r.abort("failed"));page.locator("#customer-mobile").fill("09120000000");page.locator("#media-retry").click();page.locator("#public-events").scroll_into_view_if_needed();expect(page.locator("#media-status")).to_be_visible();expect(page.locator("#public-events")).to_contain_text("تصویر در دسترس نیست");expect(page.locator("#customer-login")).to_be_visible();expect(page.locator("#customer-mobile")).to_have_value("09120000000");capture(page,"buyer-broken-image");page.unroute(image_route);page.unroute("**/api/public/media");page.locator("#media-retry").click();expect(page.locator("#public-events")).not_to_contain_text("تصویر در دسترس نیست");expect(page.locator("#media-status")).to_be_hidden();expect(page.locator("#customer-login")).to_be_visible();expect(page.locator("#customer-mobile")).to_have_value("09120000000");check("G03 independent media retry preserves active customer task and draft without OTP",not (fixture/"otp.json").exists())
    expect(page.locator("#public-events h1")).to_be_focused();capture(page,"buyer-media-recovered-focus","#public-events h1");check("PUB-01 explicit media retry failure and recovery focus preserve customer draft without OTP",not (fixture/"otp.json").exists())
    page.locator("#customer-close-task").click();expect(page.locator("#customer-panel")).to_be_hidden();expect(page.locator("[data-checkout-action]")).to_be_focused()
    page.locator("#customer-open-lookup").click();expect(page.locator("#customer-login")).to_be_visible();expect(page.locator("#customer-task-title")).to_have_text("پیگیری رزرو و بلیت")
    page.locator("#customer-close-task").click();expect(page.locator("#customer-open-lookup")).to_be_focused()
    page.locator("[data-checkout-action]").click();expect(page.locator("#customer-login")).to_be_visible();expect(page.locator("#customer-task-title")).to_have_text("ثبت‌نام رویداد")
    check("G03 explicit purchase and recovery entry, close and focus without OTP",not (fixture/"otp.json").exists())
    check("installed asset entrypoint release stamp",response.headers.get("x-sokna-ui-release")=="baseline" and page.locator('meta[name="sokna-ui-release"]').get_attribute("content")=="baseline")
    stale=ctx.request.get(base+"/api/customer/session",headers={"X-Sokna-UI-Release":"stale"})
    check("installed customer dispatcher rejects stale client before composition",stale.status==409 and stale.headers.get("x-sokna-reload")=="required" and not (fixture/"otp.json").exists())
    expect(page.locator("#public-events")).to_contain_text("تعرفه‌های بلیت")
    expect(page.locator("#public-events")).to_contain_text("ورکشاپ آزمایشی عطرسازی")
    capture(page,"buyer-detail")
    # Lose the actual OTP request response, then the actual verify response.
    # Only authoritative session reads may recover either operation.
    otp_calls=[];verify_calls=[]
    def lose_otp(r):
     assert not otp_calls
     result=r.fetch(timeout=20000,max_redirects=0);assert result.ok;otp_calls.append(1);r.abort("failed")
    page.route("**/api/customer/request",lose_otp)
    page.locator("#customer-mobile").fill("09120000000");page.locator("#customer-login button[type=submit]").click()
    expect(page.locator("#customer-verify")).to_be_visible(timeout=15000)
    expect(page.locator("#customer-code")).to_be_focused();assert otp_calls==[1]
    expect(page.locator('#customer-pending-mobile')).to_contain_text('+98912*****00');expect(page.locator('#customer-otp-time')).to_contain_text('مهلت تقریبی')
    page.unroute("**/api/customer/request")
    check("lost OTP request response recovered by session read without duplicate provider send",True)
    # Returning from an abandoned number edit must not consume or resend the pending challenge.
    pending_otp=(fixture/"otp.json").read_bytes();unexpected_otp=[]
    def reject_unexpected_otp(r):
     unexpected_otp.append(r.request.url);r.abort("failed")
    page.route("**/api/customer/request",reject_unexpected_otp)
    page.route("**/api/customer/verify",reject_unexpected_otp)
    page.locator("#customer-change-mobile").click();expect(page.locator("#customer-mobile")).to_be_focused();expect(page.locator("#customer-keep-mobile")).to_be_visible()
    page.locator("#customer-mobile").fill("09120000001");capture(page,"buyer-otp-edit","#customer-mobile")
    page.locator("#customer-keep-mobile").click();expect(page.locator("#customer-code")).to_be_focused();expect(page.locator("#customer-login")).to_be_hidden();expect(page.locator("#customer-keep-mobile")).to_be_hidden()
    check("abandoned mobile edit returns to same pending OTP without request or verify",not unexpected_otp and (fixture/"otp.json").read_bytes()==pending_otp)
    page.unroute("**/api/customer/request",reject_unexpected_otp);page.unroute("**/api/customer/verify",reject_unexpected_otp)
    # A rejected code is a determinate result, not a second OTP request.
    otp=json.loads((fixture/"otp.json").read_text());assert otp["mobile"]=="09120000000"
    wrong="000000" if otp["code"]!="000000" else "111111"
    page.locator("#customer-code").fill(wrong);page.locator("#customer-verify button[type=submit]").click()
    expect(page.locator("#customer-note")).to_contain_text("کد نادرست است");expect(page.locator("#customer-code")).to_have_value("");expect(page.locator("#customer-code")).to_be_focused()
    capture(page,"buyer-otp-invalid","#customer-code")
    check("PUB-02 installed OTP edit and rejected-code focused controls in mobile and desktop",True)
    def lose_verify(r):
     assert not verify_calls
     result=r.fetch(timeout=20000,max_redirects=0);assert result.ok;verify_calls.append(1);r.fulfill(response=result,body="invalid-json") # deliver rotated cookie, lose the usable body
    page.route("**/api/customer/verify",lose_verify)
    page.locator("#customer-code").fill(otp["code"]);page.locator("#customer-verify button[type=submit]").click()
    expect(page.locator("#customer-private")).to_be_visible(timeout=15000);assert verify_calls==[1]
    expect(page.locator("#customer-code")).to_have_value("");expect(page.locator("#customer-otp-check")).to_be_hidden()
    page.unroute("**/api/customer/verify")
    check("lost OTP verification JSON with rotated cookie recovered by authoritative authenticated session",True)
    cs=api(ctx,"customer/session");check("exact package UI authenticates customer through fake provider",cs["authenticated"] and cs["payment_ready"] and cs["sms_ready"])
    expect(page.locator("#customer-quote")).to_be_visible();expect(page.locator("#customer-lookup")).to_be_hidden()
    # Independent actual installed session, two unused synthetic phone numbers. No real SMS.
    switchctx=browser.new_context(ignore_https_errors=True);sp=switchctx.new_page();sp.goto(base+'/events-public.html#qa-checkout-browser');sp.locator('[data-checkout-action]').click()
    sp.locator('#customer-mobile').fill('09130000000');sp.locator('#customer-login button[type=submit]').click();expect(sp.locator('#customer-pending-mobile')).to_contain_text('+98913*****00')
    first_otp=json.loads((fixture/'otp.json').read_text());assert first_otp['mobile']=='09130000000'
    sp.locator('#customer-change-mobile').click();sp.locator('#customer-mobile').fill('09140000001');sp.locator('#customer-login button[type=submit]').click();expect(sp.locator('#customer-pending-mobile')).to_contain_text('+98914*****01')
    changed_otp=json.loads((fixture/'otp.json').read_text());assert changed_otp['mobile']=='09140000001'
    switch_session=api(switchctx,'customer/session');check('installed customer changes pending phone with server mask and bounded lifetime',switch_session['pending'] and 0<switch_session['pending_seconds']<=180 and not switch_session['authenticated'])
    if first_otp['code']!=changed_otp['code']:
     sp.locator('#customer-code').fill(first_otp['code']);sp.locator('#customer-verify button[type=submit]').click();expect(sp.locator('#customer-note')).to_contain_text('کد نادرست است')
    sp.locator('#customer-code').fill(changed_otp['code']);sp.locator('#customer-verify button[type=submit]').click();expect(sp.locator('#customer-private')).to_be_visible();expect(sp.locator('#customer-mobile-mask')).to_have_text('+98914*****01');check('replacement OTP authenticates only the new mobile',api(switchctx,'customer/session')['mobile_mask']=='+98914*****01');switchctx.close()
    # Let an independent real server challenge age while unrelated checkout assertions execute.
    # No fake browser clock, altered server time, session mutation or real external provider.
    expiryctx=browser.new_context(ignore_https_errors=True,viewport={"width":390,"height":844})
    expiryctx.route("**/*",lambda r:r.continue_() if r.request.url.startswith(base+"/") else r.abort())
    ep=expiryctx.new_page();ep.goto(base+"/events-public.html#qa-checkout-browser");ep.locator("[data-checkout-action]").click()
    expiry_writes=[]
    def expiry_trace(req):
     if req.method=="POST" and req.url.rsplit("/",1)[-1] in ("request","verify") and "/api/customer/" in req.url:expiry_writes.append(req.url.rsplit("/",1)[-1])
    ep.on("request",expiry_trace)
    ep.locator("#customer-mobile").fill("09160000003");ep.locator("#customer-login button[type=submit]").click()
    expect(ep.locator("#customer-verify")).to_be_visible(timeout=15000)
    expect(ep.locator("#customer-pending-mobile")).to_be_visible();expect(ep.locator("#customer-pending-number")).to_have_text("+98916*****03");expect(ep.locator("#customer-pending-number")).to_have_css("direction","ltr");expect(ep.locator("#customer-pending-number")).to_have_css("unicode-bidi","isolate")
    expect(ep.locator("#customer-otp-time")).to_contain_text("مهلت تقریبی")
    expiry_otp=json.loads((fixture/"otp.json").read_text());assert expiry_otp["mobile"]=="09160000003"
    fresh_session=api(expiryctx,"customer/session");assert fresh_session["pending"] and 0<fresh_session["pending_seconds"]<=180 and not fresh_session["authenticated"]
    assert expiry_writes==["request"];capture(ep,"buyer-otp-clock-pending")
    check("G03 authenticated purchase excludes unrelated lookup form",True)
    page.locator("#customer-first").fill("مریم");page.locator("#customer-last").fill("آزمایشی")
    if seat_mode:
     for place in manager["places"][:2]:page.locator(f'#customer-seat-selection [data-place="{place}"]').click()
     expect(page.locator("#customer-seat-selection .seat-summary")).to_contain_text("۱۲٬۵۰۰")
     expect(page.locator("#customer-seat-selection .seat-row-label").first).to_be_visible()
     capture(page,"buyer-map")
    # PUB-03: distinguish actual invalid coupon from a capacity response fault; never create a hold.
    selection_calls=[]
    def trace_selection(req):
     if req.method=="POST" and req.url.endswith(("/api/customer/quote","/api/customer/hold")):selection_calls.append(req.url.rsplit("/",1)[-1])
    page.on("request",trace_selection)
    page.locator("#customer-discount-panel summary").click()
    page.locator("#customer-discount").fill("bad")
    page.locator("#customer-quote button[type=submit]").click()
    expect(page.locator("#customer-quote-note")).to_contain_text("۳ تا ۳۲");expect(page.locator("#customer-discount")).to_be_focused()
    assert not selection_calls
    page.locator("#customer-discount").fill("QA-NOT-FOUND-115")
    page.locator("#customer-quote button[type=submit]").click()
    expect(page.locator("#customer-quote-note")).to_contain_text("کد تخفیف قابل استفاده نیست");expect(page.locator("#customer-discount")).to_be_focused()
    assert selection_calls==["quote"];expect(page.locator("#customer-consent")).to_be_hidden()
    capture(page,"buyer-invalid-discount","#customer-discount")
    page.locator("#customer-discount").fill("")
    # UI transport fault fixture only, not a new database-capacity acceptance.
    page.route("**/api/customer/quote",lambda r:r.fulfill(status=409,content_type="application/json",body='{"error":"capacity insufficient"}'))
    page.locator("#customer-quote button[type=submit]").click()
    expect(page.locator("#customer-quote-note")).to_contain_text("ظرفیت یا جایگاه")
    expect(page.locator("#customer-event" if seat_mode else "#customer-quantity")).to_be_focused()
    expect(page.locator("#customer-first")).to_have_value("مریم");expect(page.locator("#customer-last")).to_have_value("آزمایشی")
    expect(page.locator("#customer-consent")).to_be_hidden();assert selection_calls==["quote","quote"]
    assert page.locator("#customer-quote-note").evaluate("(e,assigned)=>assigned?e.previousElementSibling.id==='customer-event':e.previousElementSibling.classList.contains('customer-tariff-fields')",seat_mode)
    capture(page,"buyer-capacity-rejected","#customer-event" if seat_mode else "#customer-quantity")
    page.unroute("**/api/customer/quote");page.remove_listener("request",trace_selection)
    check("PUB-03 invalid coupon real rejection and capacity response fixture preserve inputs with no hold",True)
    page.locator("#customer-quote button[type=submit]").click();expect(page.locator("#customer-consent")).to_be_visible()
    expect(page.locator('#customer-price .customer-price-total strong')).not_to_be_empty();expect(page.locator('#customer-price .customer-price-breakdown dt')).to_have_text(['قیمت پایه','تخفیف','تعداد نفرات']);expect(page.locator('#customer-price .customer-price-total')).to_contain_text('مبلغ نهایی');expect(page.locator('#customer-key')).to_have_attribute('readonly','');expect(page.locator('#customer-copy-key')).to_have_attribute('aria-label','کپی کد پیگیری');check('EUX23 exact amount hierarchy, discount and private tracking code controls',True)
    capture(page,"buyer-checkout")
    # PUB-04 edit is a new quote, not an accidental hold or reuse of stale proof.
    old_quote_key=page.locator("#customer-key").input_value();edit_writes=[]
    def trace_edit(req):
     if req.method=="POST" and req.url.endswith(("/api/customer/hold","/api/customer/payment-start")):edit_writes.append(req.url)
    page.on("request",trace_edit)
    page.locator("#customer-edit-quote").click();expect(page.locator("#customer-quote")).to_be_visible();expect(page.locator("#customer-consent")).to_be_hidden()
    expect(page.locator("#customer-first")).to_have_value("مریم");expect(page.locator("#customer-last")).to_have_value("آزمایشی")
    expect(page.locator("#customer-key")).to_have_value("");expect(page.locator("#customer-event")).to_be_focused();capture(page,"buyer-edit-selection","#customer-event")
    page.locator("#customer-quote button[type=submit]").click();expect(page.locator("#customer-consent")).to_be_visible()
    assert page.locator("#customer-key").input_value()!=old_quote_key and not edit_writes
    page.remove_listener("request",trace_edit);check("PUB-04 explicit edit discards only uncommitted quote proof and requests a fresh quote without hold",True)
    booking_key=page.locator("#customer-key").input_value();assert len(booking_key)==32
    committed=[]
    def lose_hold(r):
     assert not committed
     res=r.fetch(timeout=20000,max_redirects=0);assert res.ok;committed.append(res.json()["reservation_id"]);r.abort("failed")
    page.route("**/api/customer/hold",lose_hold)
    page.locator("#customer-confirm").click();expect(page.locator("#customer-check-hold")).to_be_visible()
    expect(page.locator("#customer-check-hold")).to_be_enabled();expect(page.locator("#customer-key")).to_have_value(booking_key);expect(page.locator("#customer-check-hold")).to_be_focused();check("customer read-only recovery is before retry in keyboard and visual order",page.locator("#customer-check-hold").evaluate("e=>!!(e.compareDocumentPosition(document.getElementById(\'customer-confirm\')) & Node.DOCUMENT_POSITION_FOLLOWING)"))
    cta=page.locator("[data-checkout-action]");expect(cta).to_have_text("بررسی رزرو نامطمئن");expect(cta).not_to_have_class(re.compile(r"\bprimary\b"));cta.click();expect(page.locator("#customer-check-hold")).to_be_focused();check("public action leads to pending reservation instead of starting another",len(committed)==1)
    page.locator("#customer-open-lookup").click();expect(page.locator("#customer-check-hold")).to_be_focused();expect(page.locator("#customer-key")).to_have_value(booking_key);expect(page.locator("#customer-lookup")).to_be_hidden();expect(page.locator("#customer-close-task")).to_be_hidden()
    check("G03 unrelated recovery entry cannot abandon unresolved hold",len(committed)==1)
    capture(page,"buyer-uncertain-hold")
    page.unroute("**/api/customer/hold");page.locator("#customer-check-hold").click();expect(page.locator("#customer-pay")).to_be_visible()
    check("actual customer hold committed but response lost; read-only lookup recovers same booking",len(committed)==1 and api(ctx,"customer/lookup",{"key":booking_key},cs["csrf"])["reservation_id"]==committed[0])
    # The committed result itself owns the private proof and a read-only refresh.
    expect(page.locator("#customer-booking-key")).to_have_value(booking_key);expect(page.locator("#customer-booking-key")).to_have_attribute("readonly", "");expect(page.locator("#customer-copy-booking-key")).to_be_visible()
    refresh_reads=[]
    def result_read(req):
     if "/api/customer/" in req.url:refresh_reads.append(req.url.split("/api/customer/",1)[1].split("?",1)[0])
    page.on("request",result_read);page.route("**/api/customer/lookup",lambda r:r.abort("failed"));page.locator("#customer-booking-refresh").click();expect(page.locator("#customer-note")).to_contain_text("درخواست انجام نشد");expect(page.locator("#customer-booking-key")).to_have_value(booking_key);expect(page.locator("#customer-result")).to_be_visible()
    page.unroute("**/api/customer/lookup");page.locator("#customer-booking-refresh").click();expect(page.locator("#customer-note")).to_contain_text("وضعیت همین رزرو بازخوانی شد");expect(page.locator("#customer-pay")).to_be_visible();expect(page.locator("#customer-result-title")).to_be_focused();expect(page.locator("#customer-booking-key")).to_have_value(booking_key)
    page.remove_listener("request",result_read);check("G03 result preserves private proof through read outage and refreshes exact booking without mutation",refresh_reads==["lookup","lookup","payment-status"] and len(committed)==1 and not external)
    capture(page,"buyer-booking-refresh")
    # Expired/review/failed are explicit read-response fixtures over this real synthetic booking.
    # No change to the installed database or gateway, and restore the authoritative read after each.
    booking_amount=api(ctx,"customer/lookup",{"key":booking_key},cs["csrf"])["amount_irr"]
    negative_writes=[]
    def trace_negative(req):
     if req.method=="POST" and req.url.endswith(("/api/customer/hold","/api/customer/payment-start","/api/customer/payment-refresh")):negative_writes.append(req.url)
    page.on("request",trace_negative)
    def expired_lookup(route):
     response=route.fetch();assert response.ok;data=response.json();assert data["reservation_id"]==committed[0]
     data["status"]="expired";route.fulfill(response=response,json=data)
    page.route("**/api/customer/lookup",expired_lookup);page.locator("#customer-booking-refresh").click()
    expect(page.locator("#customer-booking")).to_contain_text("مهلت رزرو پایان یافته");expect(page.locator("#customer-pay")).to_be_hidden();expect(page.locator("#customer-new-booking")).to_be_visible()
    expect(page.locator("#customer-booking-key")).to_have_value(booking_key);capture(page,"buyer-expired-reservation")
    page.unroute("**/api/customer/lookup");page.locator("#customer-booking-refresh").click();expect(page.locator("#customer-pay")).to_be_visible()
    for state,caption in (("review","پرداخت نیازمند بررسی"),("failed","پرداخت ناموفق")):
     def negative_status(route):
      response=route.fetch();assert response.ok;data=response.json();assert data["reservation"]==committed[0]
      data.update(state=state,review=state=="review",amount_irr=booking_amount,redirect=None)
      route.fulfill(response=response,json=data)
     page.route("**/api/customer/payment-status",negative_status);page.locator("#customer-booking-refresh").click()
     expect(page.locator("#customer-payment-note")).to_contain_text(caption);expect(page.locator("#customer-pay")).to_be_hidden()
     expect(page.locator("#customer-booking-key")).to_have_value(booking_key);capture(page,"buyer-payment-"+state)
     page.unroute("**/api/customer/payment-status");page.locator("#customer-booking-refresh").click();expect(page.locator("#customer-pay")).to_be_visible()
    assert not negative_writes and not external
    page.remove_listener("request",trace_negative);check("PUB-04/05 expired, review and failed read response fixtures fence payment and preserve exact proof without mutation",True)
    page.route("**/api/customer/payment-start",lambda r:r.abort("failed"))
    page.locator("#customer-pay").click();expect(page.locator("#customer-payment-note")).to_contain_text("نتیجه پرداخت قطعی نیست")
    expect(page.locator("#customer-pay")).to_be_hidden();expect(page.locator("#customer-booking-refresh")).to_be_focused();expect(page.locator("#customer-note")).to_contain_text("درخواست پرداخت تازه‌ای ارسال نکنید");expect(page.locator("#customer-note")).not_to_contain_text("دوباره تلاش کنید");capture(page,"buyer-payment-uncertain","#customer-booking-refresh");page.unroute("**/api/customer/payment-start")
    page.locator("#customer-payment-refresh").click();expect(page.locator("#customer-payment-note")).to_contain_text("درخواست پرداخت ثبت نشده است")
    expect(page.locator("#customer-pay")).to_be_visible();check("read-only no-intent result enables only same booking payment after pre-dispatch failure",not external)
    # Exercise the actual 15s client deadline with a stalled read-only payment refresh.
    page.evaluate("""()=>{const realFetch=window.fetch.bind(window),realTimer=window.setTimeout.bind(window);window.__qaRealFetch=window.fetch;window.__qaRealSetTimeout=window.setTimeout;window.__qaTimedPaymentRefresh=0;window.setTimeout=(fn,ms,...args)=>realTimer(fn,ms===15000?40:ms,...args);window.fetch=(url,options={})=>{if(String(url).endsWith('api/customer/payment-refresh')){window.__qaTimedPaymentRefresh++;return new Promise((resolve,reject)=>{const signal=options.signal;if(signal?.aborted)reject(new DOMException('Aborted','AbortError'));else signal?.addEventListener('abort',()=>reject(new DOMException('Aborted','AbortError')),{once:true});});}return realFetch(url,options);};}""")
    page.locator("#customer-payment-refresh").click();expect(page.locator("#customer-payment-note")).to_contain_text("نتیجه پرداخت قطعی نیست",timeout=5000);expect(page.locator("#customer-pay")).to_be_hidden();expect(page.locator("#customer-payment-refresh")).to_be_visible();expect(page.locator("#customer-booking-key")).to_have_value(booking_key)
    assert page.evaluate("window.__qaTimedPaymentRefresh===1")
    page.evaluate("window.fetch=window.__qaRealFetch;window.setTimeout=window.__qaRealSetTimeout;delete window.__qaRealFetch;delete window.__qaRealSetTimeout;delete window.__qaTimedPaymentRefresh")
    page.locator("#customer-payment-refresh").click();expect(page.locator("#customer-payment-note")).to_contain_text("درخواست پرداخت ثبت نشده است");expect(page.locator("#customer-pay")).to_be_visible()
    check("bounded payment-refresh timeout keeps same booking uncertain, never starts a new payment, and recovers on read retry",not external and not (fixture/"payment-start.json").exists())
    # Real gateway preparation commits once, then its HTTP response is lost.
    started=[]
    def lose_payment(r):
     assert not started
     reply=r.fetch(timeout=20000,max_redirects=0);assert reply.ok;started.append(reply.json());assert started[0]['state']=='pending';r.abort("failed")
    page.route("**/api/customer/payment-start",lose_payment);page.locator("#customer-pay").click();expect(page.locator("#customer-payment-note")).to_contain_text("نتیجه پرداخت قطعی نیست");page.unroute("**/api/customer/payment-start")
    assert len(started)==1 and (fixture/"payment-start.json").is_file() and not (fixture/"payment-verify.json").exists() and not external
    page.reload();expect(page.locator("#customer-open-lookup")).to_be_visible();expect(page.locator("#customer-panel")).to_be_hidden();page.locator("#customer-open-lookup").click();expect(page.locator("#customer-private")).to_be_visible();expect(page.locator("#customer-lookup")).to_be_visible();expect(page.locator("#customer-quote")).to_be_hidden();page.locator("#customer-lookup-key").fill(booking_key);page.locator("#customer-lookup button[type=submit]").click();expect(page.locator("#customer-pay")).to_have_text("ادامه پرداخت همین رزرو")
    local=api(ctx,"customer/payment-status",{"reservation":committed[0],"key":booking_key},cs["csrf"]);assert local["intent"]==started[0]["intent"] and local["state"]=="pending" and local["redirect"] is None and not (fixture/"payment-verify.json").exists()
    check("actual dispatch response lost; reload with private proof reads same intent without gateway verification or redispatch",True)
    expect(page.locator("#customer-quote")).to_be_hidden();expect(page.locator("#customer-result-title")).to_be_focused();expect(page.locator("#customer-new-booking")).to_be_hidden()
    for w in (1440,390,320,430):
     page.set_viewport_size({"width":w,"height":1000 if w==1440 else 844});page.locator("#customer-result-title").scroll_into_view_if_needed();geometry=page.evaluate("()=>{const r=document.getElementById('customer-result-title').getBoundingClientRect();return {w:innerWidth,doc:document.documentElement.scrollWidth,top:r.top,bottom:r.bottom}}")
     check("active payment workspace visible and no document overflow "+str(w),geometry["doc"]<=w+1 and geometry["top"]>=0 and geometry["bottom"]<= (1000 if w==1440 else 844))
    expect(page.locator("[data-checkout-action]")).to_have_text("پیگیری رزرو قبلی");expect(page.locator("#customer-new-hint")).to_contain_text("برای همین رویداد ابتدا رزرو فعال را تعیین تکلیف کنید")
    contrast=page.locator("[data-checkout-action]").evaluate(r"""el=>{const s=getComputedStyle(el);const lum=v=>{const c=v.match(/\d+(?:\.\d+)?/g).slice(0,3).map(Number).map(x=>x/255).map(x=>x<=.04045?x/12.92:((x+.055)/1.055)**2.4);return .2126*c[0]+.7152*c[1]+.0722*c[2]};const a=lum(s.color),b=lum(s.backgroundColor);return (Math.max(a,b)+.05)/(Math.min(a,b)+.05)}""")
    check("secondary public follow-up action readable in actual browser",contrast>=4.5)
    capture(page,"buyer-payment-recovered")
    page.locator("#customer-pay").click();expect(page.locator("#customer-return-choices")).to_be_visible(timeout=30000)
    expect(page.locator("#customer-return-title")).to_be_focused();assert not (fixture/"payment-verify.json").exists()
    choices=page.locator("#customer-return-rows button");expect(choices).to_have_count(1);expect(choices.first).to_contain_text(committed[0][-8:]);assert booking_key not in page.locator("#customer-return-choices").inner_text()
    capture(page,"buyer-payment-chooser")
    choices.first.click();expect(page.locator("#customer-ticket")).to_be_visible(timeout=30000)
    check("browser callback is only a hint; stored gateway authority verified",len(external)==1 and (fixture/"payment-verify.json").is_file() and "Authority" not in page.url and booking_key not in external[0])
    found=api(ctx,"customer/lookup",{"key":booking_key},cs["csrf"]);res=found["reservation_id"]
    if seat_mode:check("verified buyer has two allocated seats",len(found["seats"])==2)
    mgr=browser.new_context(ignore_https_errors=True,accept_downloads=True);st=api(mgr,"session");st=api(mgr,"login",{"username":manager["username"],"password":manager["password"]},st["csrf"]);csrf=st["csrf"]
    if seat_mode:check("official installed schema enables seating through unchanged staff dispatcher",api(mgr,"venues/event",{"event":manager["event"]},csrf)["sales_enabled"] is True)
    check("exact package financial report confirms one online credit",found["status"]=="confirmed" and api(mgr,"report/summary",{"event":manager["event"]},csrf)["online_payments"]["receipts_irr"]=="125000")
    f={"event":manager["event"],"reservation":res,"before":None,"before_id":None,"limit":20}
    expect(page.locator("#customer-sms-note")).to_contain_text("درخواست پیامک پذیرفته شده است")
    expect(page.locator("#customer-sms-send")).to_be_hidden()
    check('opted-in payment credit automatically claims and sends ticket SMS',api(mgr,"sms/report",f,csrf)["counts"]["attempts"]==1 and (fixture/"send.json").exists())
    repeated=api(ctx,"customer/payment-refresh",{"reservation":res,"key":booking_key},cs["csrf"])
    check('repeated payment verification does not resend ticket SMS',repeated['state']=='credited' and repeated['ticket_sms']['state']=='accepted' and api(mgr,"sms/report",f,csrf)["counts"]["attempts"]==1)
    report=api(mgr,"sms/report",f,csrf);link=json.loads((fixture/"send.json").read_text())["link"]
    if seat_mode:check("synthetic delivery contains both seat labels",json.loads((fixture/"send.json").read_text())["seat_labels"] is True)
    check("automatic one-attempt ticket link; accepted is not delivered",report["counts"]["attempts"]==1 and report["counts"]["accepted"]==1 and report["counts"]["delivered"]==0 and link.endswith("#ticket="+booking_key))
    assert api(ctx,'customer/sms-status',{'reservation':res,'key':booking_key},cs['csrf'])=={'state':'accepted','review':False,'retry_allowed':False}
    sms_mutations=[]
    def observe_sms_write(req):
     if req.method=='POST' and req.url.endswith(('/api/customer/sms-send','/api/customer/sms-refresh')):sms_mutations.append(True)
    page.on('request',observe_sms_write)
    try:
     page.locator('#customer-booking-refresh').click();expect(page.locator('#customer-sms-note')).to_contain_text('درخواست پیامک پذیرفته شده است')
     expect(page.locator('#customer-sms-send')).to_be_hidden()
     assert not sms_mutations and api(mgr,'sms/report',f,csrf)==report
     check('confirmed booking refresh displays persisted SMS receipt without provider call or mutation',True)
    finally:page.remove_listener('request',observe_sms_write)
    page.locator("#customer-ticket").click();expect(page.locator("#ticket-card")).to_be_visible();expect(page.locator("#customer-ticket-title")).to_be_focused()
    expect(page.locator('#ticket-full[data-ready="true"]')).to_be_visible(timeout=15000);expect(page.locator('#ticket-text-file')).to_be_hidden()
    page.locator('#customer-ticket-alternatives summary').click();expect(page.locator('#ticket-text-file')).to_be_visible();expect(page.locator('#ticket-copy')).to_be_visible();expect(page.locator('#ticket-download')).to_be_visible()
    capture(page,"buyer-ticket-actions");page.locator('#customer-ticket-alternatives summary').click();expect(page.locator('#ticket-text-file')).to_be_hidden()
    check("G03 primary ticket image and explicit alternate outputs remain accessible",True)
    check("ticket is adjacent to active checkout before the full catalog",page.locator("#ticket-card").evaluate("e=>e.previousElementSibling.id==='customer-panel' && e.nextElementSibling.id==='public-events'"))
    with page.expect_download() as dl:page.locator("#ticket-full").click()
    jpg=Path(dl.value.path()).read_bytes();check("paid owner downloads real JPEG",dl.value.suggested_filename=="sokna-ticket.jpg" and jpg[:2]==b"\xff\xd8" and jpg[-2:]==b"\xff\xd9")
    (evidence/"buyer-ticket.jpg").write_bytes(jpg);outputs.append("buyer-ticket.jpg")
    # PUB-06: failure in actual browser JPEG encoding only; real authorized QR/text remain usable.
    page.locator("#ticket-close").click()
    page.evaluate("()=>{window.__euxCanvasBlob=HTMLCanvasElement.prototype.toBlob;HTMLCanvasElement.prototype.toBlob=function(cb,type,...rest){if(type==='image/jpeg'){queueMicrotask(()=>cb(null));return;}return window.__euxCanvasBlob.call(this,cb,type,...rest);};}")
    try:
     page.locator("#customer-ticket").click();expect(page.locator("#ticket-card")).to_be_visible()
     expect(page.locator("#ticket-message")).to_contain_text("تصویر کامل آماده نیست")
     expect(page.locator("#ticket-full")).to_have_attribute("data-ready","false")
     expect(page.locator("#ticket-text-file")).to_be_visible();expect(page.locator("#ticket-download")).to_be_visible()
     page.locator("#ticket-full").press("Enter");expect(page.locator("#ticket-text-file")).to_be_focused()
     assert page.locator("#ticket-text-file").evaluate("e=>e.matches(':focus-visible')&&getComputedStyle(e).outlineStyle!=='none'&&parseFloat(getComputedStyle(e).outlineWidth)>=2")
     capture(page,"buyer-ticket-fallback","#ticket-text-file")
     with page.expect_download() as dl:page.locator("#ticket-text-file").click()
     text_out=Path(dl.value.path()).read_text(encoding="utf-8-sig");assert dl.value.suggested_filename=="sokna-ticket-complete.txt" and "کد پذیرش (محرمانه)" in text_out
     with page.expect_download() as dl:page.locator("#ticket-download").click()
     assert dl.value.suggested_filename=="sokna-ticket-qr.png" and Path(dl.value.path()).read_bytes()[:8]==bytes.fromhex("89504e470d0a1a0a")
     check("PUB-06 JPEG encoding failure exposes actual authorized text and PNG QR output without provider send",api(mgr,"sms/report",f,csrf)==report)
     # Actual authorized QR encoder failure, not a server/provider simulation.
     page.evaluate("()=>{HTMLCanvasElement.prototype.toBlob=function(cb,type,...rest){if(this.id==='ticket-qr'&&type==='image/png'){queueMicrotask(()=>cb(null));return;}return window.__euxCanvasBlob.call(this,cb,type,...rest);};}")
     page.locator("#ticket-download").press("Enter");expect(page.locator("#ticket-message")).to_contain_text("ساخت تصویر QR ممکن نشد");expect(page.locator("#ticket-text-file")).to_be_focused()
     capture(page,"buyer-qr-fallback","#ticket-text-file")
     assert api(mgr,"sms/report",f,csrf)==report
     check("PUB-06 failed QR encoder exposes authorized text fallback with no provider call",True)
    finally:
     page.evaluate("()=>{HTMLCanvasElement.prototype.toBlob=window.__euxCanvasBlob;delete window.__euxCanvasBlob;}")
    page.locator("#ticket-close").click();page.locator("#customer-ticket").click();expect(page.locator('#ticket-full[data-ready="true"]')).to_be_visible(timeout=15000)
    capture(page,"buyer-ticket")
    if seat_mode:
     expect(page.locator("#ticket-details")).to_contain_text("سالن اصلی / A / 1")
     manager_page=mgr.new_page();manager_page.goto(base+"/registration.html");expect(manager_page.locator("#event")).to_be_visible(timeout=15000);manager_page.locator("#event").select_option(manager["event"]);expect(manager_page.locator("#seat-selection")).to_be_visible();capture(manager_page,"staff-map")
     place=manager_page.locator(f'#seat-selection [data-place="{manager["places"][2]}"]')
     place.click();expect(place).to_have_attribute("aria-pressed","true")
     manager_page.once("dialog",lambda d:d.dismiss());manager_page.locator("#event").select_option(manager["large_event"])
     expect(manager_page.locator("#event")).to_have_value(manager["event"]);expect(place).to_have_attribute("aria-pressed","true")
     manager_page.once("dialog",lambda d:d.accept());manager_page.locator("#event").select_option(manager["large_event"])
     expect(manager_page.locator("#event")).to_have_value(manager["large_event"])
     expect(manager_page.locator("#seat-selection [data-place]").first).to_be_visible(timeout=15000)
     manager_page.locator("#event").select_option(manager["event"]);expect(place).to_have_attribute("aria-pressed","false")
     before_preview=api(mgr,"registration/page",{"event":manager["event"],"after":None,"limit":20},csrf)
     place.click()
     if not manager_page.locator("#sale-options").evaluate("e=>e.open"):manager_page.locator("#sale-options summary").click()
     with manager_page.expect_response(lambda r:r.url.endswith("/api/registration/code-quote") and r.request.method=="POST") as preview:
      manager_page.locator("#code-preview").click()
     assert preview.value.ok and preview.value.json()=={"event":manager["event"],"quantity":1,"gross_irr":"75000","discount_irr":"0","amount_irr":"75000","code_applied":None}
     expect(manager_page.locator("#quote")).to_contain_text("بدون تخفیف")
     check("REG-01 seated draft cancel preserves selection, confirmed switch discards; REG-03 exact read-only seat preview",api(mgr,"registration/page",{"event":manager["event"],"after":None,"limit":20},csrf)==before_preview)
     place.click()
     if manager_page.locator("#sale-options").evaluate("e=>e.open"):manager_page.locator("#sale-options summary").click()
     staff_holds=[]
     def lose_staff_hold(r):
      assert not staff_holds
      res=r.fetch(timeout=20000,max_redirects=0);assert res.ok;staff_holds.append(res.json()["reservation_id"]);r.abort("failed")
     manager_page.route("**/api/hold",lose_staff_hold)
     manager_page.locator(f'#seat-selection [data-place="{manager["places"][2]}"]').click();manager_page.locator("#first").fill("مهمان");manager_page.locator("#last").fill("آزمایش");manager_page.locator("#submit-hold").click()
     expect(manager_page.locator("#pending-review-check")).to_be_enabled();expect(manager_page.locator("#submit-hold")).to_be_disabled();expect(manager_page.locator("#pending-review-check")).to_be_focused();check("staff pending receipt action focused",manager_page.locator("#pending-review-check").evaluate("e=>e.getBoundingClientRect().top>=0&&e.getBoundingClientRect().bottom<=innerHeight"))
     capture(manager_page,"staff-uncertain-hold")
     manager_page.unroute("**/api/hold");manager_page.locator("#pending-review-check").click()
     expect(manager_page.locator("#pending-review")).to_be_hidden();expect(manager_page.locator("#rows")).to_contain_text("مهمان آزمایش",timeout=15000)
     check("actual staff hold receipt lookup recovers one committed hold",len(staff_holds)==1 and manager_page.locator("#search-query").input_value()==staff_holds[0]);capture(manager_page,"staff-reservation")
     row=manager_page.locator('.reservation-row').filter(has_text='مهمان آزمایش');row.locator('.confirm-open').click()
     staff_quote=api(mgr,"registration/page",{"event":manager["event"],"after":None,"limit":20},csrf)
     staff_row=next(r for r in staff_quote['rows'] if r['first']=='مهمان' and r['last']=='آزمایش')
     rial=int(staff_row['amount_irr']);manager_page.locator("#received").fill(str(rial//10)+(f'.{rial%10}' if rial%10 else ''));manager_page.locator("#method").select_option('cash');manager_page.locator("#ack").check()
     staff_confirms=[]
     def lose_staff_confirm(r):
      assert not staff_confirms
      res=r.fetch(timeout=20000,max_redirects=0);assert res.ok;staff_confirms.append(res.json()["reservation_id"]);r.abort("failed")
     manager_page.route("**/api/confirm",lose_staff_confirm);manager_page.locator("#submit-confirm").click()
     expect(manager_page.locator("#pending-review-check")).to_be_enabled();expect(manager_page.locator("#submit-hold")).to_be_disabled();expect(manager_page.locator("#pending-review-check")).to_be_focused();check("staff pending receipt action focused",manager_page.locator("#pending-review-check").evaluate("e=>e.getBoundingClientRect().top>=0&&e.getBoundingClientRect().bottom<=innerHeight"))
     capture(manager_page,"staff-uncertain-confirm")
     manager_page.unroute("**/api/confirm");manager_page.locator("#pending-review-check").click()
     expect(manager_page.locator("#pending-review")).to_be_hidden()
     check("actual staff confirm receipt lookup recovers one committed ticket",staff_confirms==staff_holds)
     expect(row.locator('.ticket-open')).to_be_visible(timeout=15000);row.locator('.ticket-open').click();expect(manager_page.locator('#ticket-full[data-ready="true"]')).to_be_visible(timeout=15000)
     with manager_page.expect_download() as dl:manager_page.locator("#ticket-full").click()
     png=Path(dl.value.path()).read_bytes();check("staff downloads real PNG with seat label",png.startswith(b"\x89PNG\r\n\x1a\n") and manager_page.locator('#ticket-details').inner_text().find('سالن اصلی')>=0)
     (evidence/'staff-ticket.png').write_bytes(png);outputs.append('staff-ticket.png');capture(manager_page,"staff-ticket")
     # Use the same confirmed reservation. Fail browser PNG encoding only.
     manager_page.locator("#ticket-close").click()
     manager_page.evaluate("()=>{window.__euxCanvasBlob=HTMLCanvasElement.prototype.toBlob;HTMLCanvasElement.prototype.toBlob=function(cb,type,...rest){if(type==='image/png'){queueMicrotask(()=>cb(null));return;}return window.__euxCanvasBlob.call(this,cb,type,...rest);};}")
     try:
      row.locator(".ticket-open").click();expect(manager_page.locator("#ticket-card")).to_be_visible()
      expect(manager_page.locator("#ticket-message")).to_contain_text("تصویر کامل آماده نیست")
      manager_page.locator("#ticket-full").press("Enter");expect(manager_page.locator("#ticket-text-file")).to_be_focused()
      capture(manager_page,"staff-ticket-fallback","#ticket-text-file")
      with manager_page.expect_download() as dl:manager_page.locator("#ticket-text-file").click()
      text_out=Path(dl.value.path()).read_text(encoding="utf-8-sig");assert dl.value.suggested_filename=="sokna-ticket-complete.txt" and "کد پذیرش (محرمانه)" in text_out
      manager_page.locator("#ticket-download").press("Enter");expect(manager_page.locator("#ticket-message")).to_contain_text("ساخت تصویر QR ممکن نشد");expect(manager_page.locator("#ticket-text-file")).to_be_focused()
      check("REG-07 staff PNG and QR encoding failure exposes authorized text fallback",True)
     finally:
      manager_page.evaluate("()=>{HTMLCanvasElement.prototype.toBlob=window.__euxCanvasBlob;delete window.__euxCanvasBlob;}")
     manager_page.locator("#ticket-close").click();row.locator(".ticket-open").click();expect(manager_page.locator('#ticket-full[data-ready="true"]')).to_be_visible(timeout=15000)
     old=api(mgr,"ticket/retrieve",{"event":manager["event"],"reservation":staff_row["id"]},csrf)
     manager_page.locator("#ticket-close").click();row.locator(".reissue-open").click();expect(manager_page.locator("#reissue-seat-map")).to_be_visible(timeout=15000)
     manager_page.locator(f'#reissue-seat-map [data-place="{manager["places"][2]}"]').click();manager_page.locator(f'#reissue-seat-map [data-place="{manager["places"][3]}"]').click();capture(manager_page,"staff-seat-change")
     # Forward the actual replacement once, then discard only the committed HTTP response.
     replacements=[];requests=[]
     def track_reissue(req):
      if req.method=="POST" and req.url.endswith("/api/ticket/reissue-authorized"):requests.append(req.post_data_json["key"])
     def lose_reissue(route):
      assert not replacements
      response=route.fetch(timeout=20000,max_redirects=0);assert response.ok;replacements.append(response.json());route.abort("failed")
     manager_page.on("request",track_reissue);manager_page.route("**/api/ticket/reissue-authorized",lose_reissue)
     manager_page.locator("#reissue-reason").fill("آزمون تغییر صندلی هم‌تعرفه");manager_page.locator("#reissue-user").fill(manager["username"]);manager_page.locator("#reissue-password").fill(manager["password"]);manager_page.locator("#reissue-ack").check();manager_page.locator("#reissue-submit").click()
     expect(manager_page.locator("#reissue-review")).to_be_visible(timeout=20000);expect(manager_page.locator("#reissue-fields")).to_be_hidden();expect(manager_page.locator("#reissue-password")).to_have_value("");expect(manager_page.locator("#reissue-user")).to_have_value("");assert len(replacements)==len(requests)==1
     key=requests[0];expect(manager_page.locator("#reissue-state")).to_contain_text(key);capture(manager_page,"staff-reissue-uncertain")
     manager_page.unroute("**/api/ticket/reissue-authorized");manager_page.locator("#reissue-close").click();row.locator(".reissue-open").click();expect(manager_page.locator("#reissue-state")).to_contain_text(key);expect(manager_page.locator("#reissue-fields")).to_be_hidden();manager_page.locator("#reissue-close").click()
     manager_page.reload();expect(manager_page.locator("#event")).to_be_visible(timeout=15000);manager_page.locator("#event").select_option(manager["event"]);expect(row).to_be_visible(timeout=15000)
     row.locator(".reissue-open").click();expect(manager_page.locator("#reissue-state")).to_contain_text(key);expect(manager_page.locator("#reissue-fields")).to_be_hidden()
     # Independent tab, no browser-side pending data shared by the product.
     other=mgr.new_page()
     try:
      other.goto(base+"/registration.html");expect(other.locator("#event")).to_be_visible(timeout=15000);other.locator("#event").select_option(manager["event"]);other.locator('.reservation-row').filter(has_text='مهمان آزمایش').locator('.reissue-open').click();expect(other.locator("#reissue-state")).to_contain_text(key);expect(other.locator("#reissue-fields")).to_be_hidden();other.locator("#reissue-check").click();expect(other.locator("#reissue-result")).to_contain_text(replacements[0]["ticket_id"]);expect(other.locator("#reissue-result")).to_contain_text("رسید قطعی صدور مجدد")
     finally:other.close()
     manager_page.locator("#reissue-check").click();expect(manager_page.locator("#reissue-result")).to_contain_text(replacements[0]["ticket_id"]);expect(manager_page.locator("#reissue-result")).to_contain_text("رسید قطعی صدور مجدد");capture(manager_page,"staff-reissue-exact-receipt")
     manager_page.locator("#reissue-release").click();expect(manager_page.locator("#ticket-management")).to_be_hidden();expect(manager_page.locator("#note")).to_contain_text("رسید قطعی صدور مجدد",timeout=15000);assert requests==[key];manager_page.remove_listener("request",track_reissue)
     check("REG-07 committed replacement survives close reopen reload and another tab; exact read and acknowledgement never repeat replacement",True)
     fresh=api(mgr,"ticket/retrieve",{"event":manager["event"],"reservation":staff_row["id"]},csrf)
     check("actual browser seat change reissues and invalidates prior QR",fresh["token"]!=old["token"] and fresh["display"]["seats"][0]["label"].endswith("B / 1") and api(mgr,"qr/preview",{"event":manager["event"],"token":old["token"]},csrf)=={"status":"invalid"})
     valid=api(mgr,"qr/preview",{"event":manager["event"],"token":fresh["token"]},csrf);check("replacement QR resolves new seat and same group size",valid["quantity"]==1 and valid["seats"]==fresh["display"]["seats"])
     # SE-PAM QR P0: use actual issued ticket PNG; only camera hardware/native detector are synthetic.
     # No mocked preview, admit, decoder, or DB. Same event and ticket, explicit staff confirmation.
     row.locator(".ticket-open").click();expect(manager_page.locator('#ticket-full[data-ready="true"]')).to_be_visible(timeout=15000);capture(manager_page,"staff-reissued-ticket")
     with manager_page.expect_download() as qr_dl:manager_page.locator("#ticket-download").click()
     qr_png=Path(qr_dl.value.path()).read_bytes();assert qr_png.startswith(b"\x89PNG\r\n\x1a\n")
     manager_page.locator("#ticket-close").click()
     import base64
     qp=mgr.new_page()
     try:
      qp.add_init_script("""Object.defineProperty(window,'BarcodeDetector',{configurable:true,value:class{static async getSupportedFormats(){return ['qr_code']}detect(){window.__pamNativeCalls=(window.__pamNativeCalls||0)+1;return new Promise(resolve=>setTimeout(()=>resolve([{rawValue:'f'.repeat(64)}]),2200));}}});""")
      qp.goto(base+"/staff.html");expect(qp.locator("#event")).to_be_visible(timeout=15000);qp.locator("#event").select_option(manager["event"])
      qp.locator("#scan-alternatives > summary").click()
      qp.locator("#qr-image").set_input_files({"name":"issued-qr.png","mimeType":"image/png","buffer":qr_png})
      expect(qp.locator("#result")).to_be_visible(timeout=15000);expect(qp.locator("#ticket-status")).to_have_text("معتبر")
      expect(qp.locator("#guest")).to_contain_text("مهمان آزمایش")
      check("PAM-QR-001 actual issued PNG fallback and preview without admission",qp.evaluate("window.__pamNativeCalls===1") and api(mgr,"qr/preview",{"event":manager["event"],"token":fresh["token"]},csrf)["admitted"]==0)
      capture(qp,"pam-qr-image-preview")
      # A synthetic camera stream supplies the same real product QR pixels; actual browser jsQR decodes them.
      qp.locator("#next-manual").click()
      qp.evaluate("""async raw=>{const image=new Image();image.src='data:image/png;base64,'+raw;await image.decode();const canvas=document.createElement('canvas');canvas.width=640;canvas.height=640;const ctx=canvas.getContext('2d');const draw=()=>{ctx.fillStyle='white';ctx.fillRect(0,0,640,640);ctx.imageSmoothingEnabled=false;ctx.drawImage(image,64,64,512,512);};draw();const stream=canvas.captureStream(10);window.__pamStream=stream;const interval=setInterval(()=>{if(stream.getTracks().every(t=>t.readyState==='ended'))clearInterval(interval);else draw();},100);Object.defineProperty(navigator.mediaDevices,'getUserMedia',{configurable:true,value:async()=>stream});}""",base64.b64encode(qr_png).decode("ascii"))
      qp.locator("#camera").click();expect(qp.locator("#result")).to_be_visible(timeout=15000);expect(qp.locator("#ticket-status")).to_have_text("معتبر")
      expect(qp.locator("#guest")).to_contain_text("مهمان آزمایش")
      qp.wait_for_function("window.__pamStream.getTracks().every(t=>t.readyState==='ended')")
      check("PAM-QR-001 camera stream decoded by fallback and stopped",qp.evaluate("window.__pamNativeCalls>=2"))
      qp.wait_for_timeout(2400) # Deliberately observe late detector result, not a readiness wait.
      expect(qp.locator("#ticket-status")).to_have_text("معتبر")
      check("PAM-QR-001 late native result cannot auto-admit",api(mgr,"qr/preview",{"event":manager["event"],"token":fresh["token"]},csrf)["admitted"]==0)
      capture(qp,"pam-qr-camera-preview")
      qp.locator("#admit button[type=submit]").click()
      expect(qp.locator("#ticket-status")).to_have_text("ورود ثبت شد",timeout=15000)
      check("PAM-QR-001 explicit admission persisted exactly once",api(mgr,"qr/preview",{"event":manager["event"],"token":fresh["token"]},csrf)["admitted"]==1)
      capture(qp,"pam-qr-admitted")
      qp.locator("#next-manual").click();qp.locator("#qr-image").set_input_files({"name":"issued-qr.png","mimeType":"image/png","buffer":qr_png})
      expect(qp.locator("#ticket-status")).to_have_text("استفاده شده",timeout=15000);expect(qp.locator("#admit")).to_be_hidden()
      check("PAM-QR-001 repeat scan is read-only and does not admit again",api(mgr,"qr/preview",{"event":manager["event"],"token":fresh["token"]},csrf)["admitted"]==1)
      capture(qp,"pam-qr-repeat")
     finally:qp.close()
     manager_page.goto(base+"/reports.html");expect(manager_page.locator("#seat-report")).to_be_visible(timeout=15000);capture(manager_page,"seating-report");capture(manager_page,"seating-groups")
     # Actual 1,200-seat persisted venue, not a client-injected mock. Check scrolling, zoom and keyboard in the ordinary staff UI.
     manager_page.goto(base+"/registration.html");expect(manager_page.locator("#event")).to_be_visible(timeout=15000);manager_page.locator("#event").select_option(manager["large_event"]);expect(manager_page.locator("#seat-selection .seat-place")).to_have_count(1200,timeout=20000)
     viewport=manager_page.locator("#seat-selection .seat-viewport");zoom=manager_page.locator('#seat-selection select[aria-label="بزرگ‌نمایی نقشه"]')
     for width in (1440,390,320,430):
      manager_page.set_viewport_size({"width":width,"height":900});viewport.scroll_into_view_if_needed();zoom.select_option('64');geo=viewport.evaluate("e=>{e.scrollLeft=500;e.scrollTop=500;return {x:e.scrollLeft,y:e.scrollTop,sw:e.scrollWidth,cw:e.clientWidth,sh:e.scrollHeight,ch:e.clientHeight,doc:document.documentElement.scrollWidth,w:innerWidth}}")
      check("large map local pan and bounded document "+str(width),geo['x']>0 and geo['y']>0 and geo['sw']>geo['cw'] and geo['sh']>geo['ch'] and geo['doc']<=geo['w']+1);zoom.select_option('36');zoom.select_option('48')
      if width in (1440,390):fn=f'large-map-{width}.png';viewport.screenshot(path=str(evidence/fn));outputs.append(fn)
     viewport.focus();check("large map keyboard focus",viewport.evaluate("e=>document.activeElement===e"));manager_page.set_viewport_size({"width":1440,"height":1000})
     # The same persisted published 1,200-seat map in the real public purchase UI, before staff allocation.
     densectx=browser.new_context(ignore_https_errors=True,viewport={"width":390,"height":844});densectx.route("**/*",lambda r:r.continue_() if r.request.url.startswith(base+"/") else r.abort())
     dp=densectx.new_page();dp.goto(base+"/events-public.html#qa-large-hall");expect(dp.locator("[data-checkout-action]")).to_be_visible(timeout=15000);dp.locator("[data-checkout-action]").click();login_customer(dp,"09150000002")
     expect(dp.locator("#customer-seat-selection .seat-place")).to_have_count(1200,timeout=20000)
     dview=dp.locator("#customer-seat-selection .seat-viewport");dzoom=dp.locator('#customer-seat-selection select[aria-label="بزرگ‌نمایی نقشه"]')
     for width in (320,390,430,1440):
      dp.set_viewport_size({"width":width,"height":844});dview.scroll_into_view_if_needed();dzoom.select_option('64');geo=dview.evaluate("e=>{e.scrollLeft=500;e.scrollTop=500;return {x:e.scrollLeft,y:e.scrollTop,sw:e.scrollWidth,cw:e.clientWidth,sh:e.scrollHeight,ch:e.clientHeight,doc:document.documentElement.scrollWidth,w:innerWidth}}")
      check("public dense map scroll stays local "+str(width),geo['x']>0 and geo['y']>0 and geo['sw']>geo['cw'] and geo['sh']>geo['ch'] and geo['doc']<=geo['w']+1);dzoom.select_option('36');dzoom.select_option('48')
     dp.set_viewport_size({"width":390,"height":844})
     for choice in (manager["large_places"][0],manager["large_places"][-1]):
      seat=dp.locator(f'#customer-seat-selection [data-place="{choice["place"]}"]');seat.scroll_into_view_if_needed();seat.focus();expect(seat).to_be_focused();seat.press("Space")
     expect(dp.locator("#customer-seat-selection .seat-summary")).to_contain_text("۲۰۰")
     dp.locator("#customer-first").fill("آزمون");dp.locator("#customer-last").fill("نقشه بزرگ");dp.locator("#customer-quote button[type=submit]").click();expect(dp.locator("#customer-consent")).to_be_visible();expect(dp.locator("#customer-price")).to_contain_text("R1 / 1");expect(dp.locator("#customer-price")).to_contain_text("R30 / 40");expect(dp.locator("#customer-price .customer-price-total")).to_contain_text("۲۰۰")
     check("public keyboard selects first and last dense seats with exact real quote and no reservation",api(mgr,"report/summary",{"event":manager["large_event"]},csrf)["held_people"]==0);capture(dp,"buyer-dense-selection");densectx.close()
     # Staff bulk booking at the full supported maximum. Public online purchase limit remains ten.
     import uuid
     key=lambda:uuid.uuid4().hex
     group=api(mgr,"hold",{"event":manager["large_event"],"places":manager["large_places"],"quantity":1200,"first":"گروه","last":"آزمایشی بزرگ","phone":None,"source":"in_person","key":key()},csrf)
     check("full 1200-seat group reserved by official staff endpoint",group['quantity']==1200 and group['amount_irr']=='1200000')
     api(mgr,"confirm",{"event":manager["large_event"],"reservation":group['reservation_id'],"amount_irr":group['amount_irr'],"method":"cash","reference":None,"key":key()},csrf)
     material=api(mgr,"ticket/retrieve",{"event":manager["large_event"],"reservation":group['reservation_id']},csrf)
     check("full large group has 1200 exact historical labels",len(material['display']['seats'])==1200 and sum(x['quantity'] for x in material['display']['seats'])==1200)
     manager_page.locator("#first-page").click();large_row=manager_page.locator('.reservation-row').filter(has_text='گروه آزمایشی بزرگ');expect(large_row).to_be_visible(timeout=15000);large_row.locator('.ticket-open').click();expect(manager_page.locator('#ticket-full[data-ready="true"]')).to_be_visible(timeout=30000);expect(manager_page.locator('#ticket-pages')).to_be_visible();pages=manager_page.locator('#ticket-page option').count();check("large group paginated image output",1<pages<=1200)
     check("staff group ticket page selector, download and close precede full preview",manager_page.locator('#ticket-card').evaluate("e=>['ticket-page','ticket-full','ticket-close'].every(id=>!!(document.getElementById(id).compareDocumentPosition(document.getElementById('ticket-capture')) & Node.DOCUMENT_POSITION_FOLLOWING))"))
     capture(manager_page,"large-ticket")
     for idx in (0,pages-1):
      manager_page.locator('#ticket-page').select_option(str(idx));expect(manager_page.locator('#ticket-full[data-ready="true"]')).to_be_visible(timeout=15000)
      with manager_page.expect_download() as dl:manager_page.locator('#ticket-full').click()
      raw=Path(dl.value.path()).read_bytes();check("large ticket page real PNG and bounded canvas "+str(idx),raw.startswith(b'\x89PNG\r\n\x1a\n') and int.from_bytes(raw[20:24],'big')<=6400 and dl.value.suggested_filename==f'sokna-ticket-{idx+1}-of-{pages}.png')
      fn=f'large-ticket-page-{idx+1}.png';(evidence/fn).write_bytes(raw);outputs.append(fn)
     with manager_page.expect_download() as dl:manager_page.locator('#ticket-text-file').click()
     txt=Path(dl.value.path()).read_text(encoding='utf-8-sig');check("complete group text contains every seat and same QR",dl.value.suggested_filename=='sokna-ticket-complete.txt' and all(x['label'] in txt for x in material['display']['seats']) and material['token'] in txt)
     # Do not publish the text with the token. Synthetic PNG/JPG already contain QR by design.
     # Actual dense report and CSV after allocating all 1,200 seats. Role is an officially delegated report-reader, not a second manager.
     import csv as csvlib,io
     def dense_report(context,token,financial):
      sr=api(context,"report/summary",{"event":manager["large_event"]},token)
      groups=sr["seating"]["groups"];assert len(groups["section"])==1 and len(groups["row"])==30 and len(groups["tariff"])==1
      for dim in ("section","row","tariff"):
       assert sum(x["capacity"] for x in groups[dim])==sum(x["confirmed"] for x in groups[dim])==sum(x["occupied"] for x in groups[dim])==1200
       if financial:assert sum(int(x["sales_irr"]) for x in groups[dim])==1200000
       else:assert all("sales_irr" not in x for x in groups[dim])
      assert (sr["finance"] is not None)==financial
      rp=context.new_page();rp.goto(base+"/reports.html");expect(rp.locator("#event")).to_be_visible(timeout=15000);rp.locator("#event").select_option(manager["large_event"]);expect(rp.locator("#seat-report-map .seat-place")).to_have_count(1200,timeout=20000)
      section=rp.locator("#seat-report-groups > details");expect(section).to_have_count(3);expect(section.nth(1)).not_to_have_attribute("open","")
      section.nth(1).locator("summary").click();expect(section.nth(1).locator(".report-metric")).to_have_count(30)
      # "غیرقابل فروش" is a non-financial seat count, not the monetary sales field.
      for group in range(3):
       cards=section.nth(group).locator(".report-metric small")
       texts=cards.all_text_contents();assert len(texts)==len(groups[("section","row","tariff")[group]])
       for t in texts:
        assert "غیرقابل فروش " in t
        assert (" · فروش " in t)==financial and ("تومان" in t)==financial,t
      if not financial:expect(rp.locator("#finance")).to_be_hidden()
      with rp.expect_download() as dl:rp.locator("#report-csv").click()
      rows={a:(b,c) for a,b,c in list(csvlib.reader(io.StringIO(Path(dl.value.path()).read_text(encoding="utf-8-sig"))))[1:]}
      for dim,title in (("section","جایگاه"),("row","ردیف"),("tariff","تعرفه")):
       for x in groups[dim]:
        prefix=title+" / "+x["label"]+" / "
        for name,k in (("ظرفیت","capacity"),("قطعی","confirmed"),("اشغال","occupied"),("آزاد فیزیکی","physical_free"),("غیرقابل فروش","blocked")):assert rows[prefix+name]==(str(x[k]),"نفر")
        if financial:assert rows[prefix+"فروش قطعی"]==(x["sales_irr"],"ریال")
        else:assert prefix+"فروش قطعی" not in rows
      if not financial:assert all(unit!="ریال" for value,unit in rows.values())
      rp.evaluate("()=>{window.print=()=>{const s=document.getElementById('report-print-snapshot');window.__densePrint={groups:[...s.querySelectorAll('details')].filter(e=>e.open).length,text:s.textContent};window.dispatchEvent(new Event('afterprint'));};}")
      rp.locator("#report-print").click();rp.wait_for_function("window.__densePrint!==undefined");snapshot=rp.evaluate("window.__densePrint")
      assert snapshot["groups"]>=3 and groups["row"][-1]["label"] in snapshot["text"] and ((("دریافتی خالص" in snapshot["text"])==financial))
      assert (" · فروش " in snapshot["text"])==financial and ("تومان" in snapshot["text"] if financial else " · فروش " not in snapshot["text"])
      check("actual dense report, full CSV and print groups with finance="+str(financial),True);capture(rp,"dense-report-manager" if financial else "dense-report-reader")
      # Actual accepted (not delivered yet) ticket SMS attempt on the smaller event; no provider call through report.
      rp.locator("#event").select_option(manager["event"]);rp.locator("#sms-open").click();expect(rp.locator("#sms-history")).to_be_visible();expect(rp.locator("#sms-history [data-sms-rows]")).to_contain_text("پذیرفته‌شده");expect(rp.locator("#sms-history [data-sms-rows]")).to_contain_text("0912*****00")
      assert "09120000000" not in rp.locator("#sms-history").inner_text();check("actual SMS history masks recipient and distinguishes accepted status with finance="+str(financial),True);rp.close()
     dense_report(mgr,csrf,True)
     rctx=browser.new_context(ignore_https_errors=True,accept_downloads=True);rs=api(rctx,"session");rs=api(rctx,"login",manager["reader"],rs["csrf"]);dense_report(rctx,rs["csrf"],False);rctx.close()
     manager_page.close()
    other=browser.new_context(ignore_https_errors=True);other.route("**/*",lambda r:r.continue_() if r.request.url.startswith(base+"/") else r.abort())
    op=other.new_page();op.goto(link);login_customer(op,"09120000001")
    expect(op.locator("#customer-note")).to_contain_text("در دسترس نیست")
    check("other verified phone cannot open ticket link",op.locator("#customer-result").is_hidden() and "#ticket=" not in op.url)
    other.close()
    page.goto(link);expect(page.locator("#customer-ticket")).to_be_visible(timeout=15000)
    check("owner link restores booking without storing recovery key",page.locator("#customer-lookup-key").input_value()==booking_key and "#ticket=" not in page.url and not page.evaluate("(k)=>JSON.stringify({l:{...localStorage},s:{...sessionStorage}}).includes(k)",booking_key))
    time.sleep(31)
    page.locator("#customer-sms-refresh").click();expect(page.locator("#customer-sms-note")).to_contain_text("تحویل پیامک تأیید شده است")
    check("browser status refresh reconciles synthetic delivery",api(mgr,"sms/report",f,csrf)["counts"]["delivered"]==1 and (fixture/"status.json").is_file())
    page.evaluate("location.hash='qa-checkout-browser'");expect(page.locator("[data-checkout-action]")).to_have_text("پیگیری رزرو قبلی");expect(page.locator("#customer-new-booking")).to_be_visible()
    page.once('dialog',lambda d:d.dismiss());page.locator("#customer-new-booking").click();expect(page.locator("#customer-result")).to_be_visible();expect(page.locator("#customer-lookup-key")).to_have_value(booking_key)
    page.once('dialog',lambda d:d.accept());page.locator("#customer-new-booking").click();expect(page.locator("#customer-quote")).to_be_visible();expect(page.locator("#customer-lookup-key")).to_have_value("");expect(page.locator("[data-checkout-action]")).to_have_text("انتخاب بلیت و ثبت‌نام")
    page.locator("#customer-first").fill("خرید");page.locator("#customer-last").fill("مستقل")
    if seat_mode:page.locator(f'#customer-seat-selection [data-place="{manager["places"][4]}"]').click()
    page.locator("#customer-quote button[type=submit]").click();expect(page.locator("#customer-consent")).to_be_visible();second_key=page.locator("#customer-key").input_value();assert second_key!=booking_key
    page.locator("#customer-confirm").click();expect(page.locator("#customer-result")).to_be_visible();second=api(ctx,"customer/lookup",{"key":second_key},cs["csrf"]);assert second['reservation_id']!=res and second['status']=='held' and api(ctx,"customer/lookup",{"key":booking_key},cs["csrf"])['status']=='confirmed' and len(external)==1
    check("explicit independent second booking preserves earlier confirmed ticket and does not dispatch a new payment",True);capture(page,"buyer-independent-booking")
    page.locator("#customer-open-lookup").click();expect(page.locator("#customer-lookup")).to_be_visible();expect(page.locator("#customer-result")).to_be_hidden();expect(page.locator("#customer-resume-booking")).to_be_visible();page.locator("#customer-resume-booking").click();expect(page.locator("#customer-result")).to_be_visible();expect(page.locator("#customer-result-title")).to_be_focused()
    page.locator("#customer-open-lookup").click();page.locator("#customer-lookup-key").fill(booking_key);page.locator("#customer-lookup button[type=submit]").click();expect(page.locator("#customer-ticket")).to_be_visible();check("previous purchase recoverable by private proof after second booking",True)
    page.locator("#customer-logout").click();expect(page.locator("#customer-login")).to_be_visible()
    check("logout drops payment pointer and ticket proof",not api(ctx,"customer/session")["payment_return"] and page.locator("#customer-lookup-key").input_value()=="")
    if seat_mode:
     # A genuine cancelled synthetic online purchase, after all buyer delivery checks.
     prior=api(mgr,"adjustment/detail",{"event":manager["event"],"reservation":res},csrf)
     api(mgr,"adjustment/change",{"event":manager["event"],"reservation":res,"version":prior["version"],"operation":"cancel","reason":"Synthetic finance review","key":uuid.uuid4().hex},csrf)
     fin=mgr.new_page();fin.goto(base+"/reports.html");expect(fin.locator("#report")).to_be_visible(timeout=15000);fin.locator("#event").select_option(manager["event"])
     expect(fin.locator("#payment-work-note")).to_contain_text("نمایش تراکنش‌ها")
     fin.route("**/api/payment/worklist",lambda route:route.abort("failed"));fin.locator("#payment-load").click();expect(fin.locator("#payment-read-retry")).to_be_visible();expect(fin.locator("#payment-rows .report-metric")).to_have_count(0);fin.unroute("**/api/payment/worklist");fin.locator("#payment-read-retry").click();expect(fin.locator("#payment-read-retry")).to_be_hidden();row=fin.locator("#payment-rows .report-metric").filter(has_text=res);expect(row).to_have_count(1);check("payment worklist retry restores exact filter without mutation",True)
     # REP-04 actual review-note audit and independent detail read outage on the existing verified payment.
     before_note=api(mgr,"payment/detail",{"event":manager["event"],"intent":started[0]["intent"]},csrf)
     money_before=api(mgr,"report/summary",{"event":manager["event"]},csrf)["online_payments"]
     row.get_by_role("button",name="جزئیات و یادداشت بررسی",exact=True).click()
     expect(fin.locator("#payment-detail-title")).to_be_focused();expect(fin.locator("#payment-evidence")).to_contain_text("دریافتی قطعی")
     expect(fin.locator("#payment-review-note")).to_be_visible()
     # The provider is not qualified in this installation; do not activate or mock the privileged dispatcher.
     if not api(mgr,"session").get("payment_poll",False):expect(fin.locator("#payment-reconcile-form")).to_be_hidden()
     note_requests=[]
     def trace_note(req):
      if req.method=="POST" and req.url.endswith("/api/payment/review-note"):note_requests.append(req.post_data_json["key"])
     fin.on("request",trace_note)
     fin.locator('#payment-review-note [name=review_reason]').fill("QA بررسی رسید بدون تغییر مالی")
     fin.route("**/api/payment/detail",lambda route:route.abort("failed"))
     fin.locator("#payment-review-note button[type=submit]").click()
     expect(fin.locator("#payment-work-note")).to_contain_text("یادداشت ثبت شد؛ وضعیت و مبالغ مالی تغییر نکرد.")
     expect(fin.locator("#payment-detail-retry")).to_be_visible();expect(fin.locator("#payment-detail-retry")).to_be_focused()
     expect(fin.locator("#payment-review-note")).to_be_hidden();assert len(note_requests)==1
     capture(fin,"finance-note-read-outage")
     fin.unroute("**/api/payment/detail");fin.locator("#payment-detail-retry").click()
     expect(fin.locator("#payment-detail-retry")).to_be_hidden();expect(fin.locator("#payment-evidence")).to_contain_text("QA بررسی رسید بدون تغییر مالی")
     expect(fin.locator("#payment-detail-title")).to_be_focused()
     after_note=api(mgr,"payment/detail",{"event":manager["event"],"intent":started[0]["intent"]},csrf)
     assert len(note_requests)==1 and len(after_note["notes"])==len(before_note["notes"])+1
     assert after_note["state"]==before_note["state"] and after_note["review"]==before_note["review"] and after_note["observations"]==before_note["observations"]
     assert api(mgr,"report/summary",{"event":manager["event"]},csrf)["online_payments"]==money_before
     check("REP-04 actual confirmed review note survives detail outage; only same read retried; financial evidence unchanged",True)
     capture(fin,"finance-note-confirmed");fin.remove_listener("request",trace_note)
     row.get_by_role("button",name="ثبت برگشت انجام‌شده",exact=True).click();f=fin.locator("#external-refund-form")
     expect(f).to_be_visible();expect(fin.locator("#external-refund-title")).to_be_focused();expect(f.locator('[name=method]')).to_have_value("");expect(fin.locator("#external-refund-submit")).to_be_disabled()
     check("external refund requires explicit real method and acknowledgement",True)
     fin.locator('#external-refund-full').click();expect(f.locator('[name=method]')).to_be_focused();expect(f.locator('[name=confirmed]')).not_to_be_checked();expect(fin.locator('#external-refund-submit')).to_be_disabled()
     worklist=api(mgr,"payment/worklist",{"event":manager["event"],"filter":fin.locator("#payment-filter").input_value(),"after":None,"limit":30},csrf)
     target_refund=next(x for x in worklist["rows"] if x["id"]==started[0]["intent"] and x["reservation_id"]==res)
     assert fin.evaluate("SoknaMoney.tomanToRial(document.querySelector('#external-refund-form [name=amount]').value)")==target_refund["remaining_irr"]
     assert api(mgr,"report/summary",{"event":manager["event"]},csrf)["online_payments"]==money_before
     check("full external refund amount is exact read-only preparation and requires separate acknowledgement",True)
     f.locator('[name=amount]').fill("0");f.locator('[name=method]').select_option("cash");f.locator('[name=reference]').fill("QA-EXT-1405");f.locator('[name=reason]').fill("Synthetic receipt");f.locator('[name=refund_username]').fill(manager["username"]);f.locator('[name=refund_password]').fill(manager["password"]);f.locator('[name=confirmed]').check()
     changes=[]
     fin.on("request",lambda req:changes.append(1) if req.method=="POST" and req.url.endswith("/api/payment/external-refund") else None)
     fin.locator("#external-refund-submit").click();expect(fin.locator("#external-refund-feedback")).to_contain_text("مبلغ تومان معتبر نیست");expect(f.locator('[name=amount]')).to_be_focused();assert not changes
     f.locator('[name=amount]').fill("1234.1");expect(f.locator('[name=confirmed]')).not_to_be_checked();expect(fin.locator("#external-refund-submit")).to_be_disabled();f.locator('[name=confirmed]').check()
     # The refund response itself is genuine. Only the subsequent report read fails.
     fin.route("**/api/report/summary",lambda route:route.abort("failed"))
     fin.locator("#external-refund-submit").click();expect(fin.locator("#finance-receipt")).to_be_visible();expect(fin.locator("#finance-receipt-success")).to_contain_text("برگشت انجام‌شده در دفتر مالی ثبت شد");expect(fin.locator("#finance-read-error")).to_be_visible();expect(fin.locator("#finance-read-retry")).to_be_focused()
     expect(f).to_be_hidden();assert changes==[1]
     after=api(mgr,"report/summary",{"event":manager["event"]},csrf);assert after["online_payments"]["refunds_irr"]=="12341"
     fin.unroute("**/api/report/summary")
     check("committed external refund receipt is not presented as failed after read outage; exact ledger remains",True)
     capture(fin,"finance-refund-read-outage")
     fin.locator("#finance-read-retry").click();expect(fin.locator("#report")).to_be_visible(timeout=15000);expect(fin.locator("#finance-read-error")).to_be_hidden();expect(fin.locator("#finance-receipt-success")).to_be_visible();expect(fin.locator("#finance-receipt-dismiss")).to_be_focused();assert changes==[1]
     row=fin.locator("#payment-rows .report-metric").filter(has_text=res);expect(row).to_contain_text("برگشت: ۱٬۲۳۴٫۱ تومان")
     check("fresh finance worklist shows exact committed external refund",True);capture(fin,"finance-refund-reconciled")
     # Leave the receipt displayed for the separate failed-logout protection test.
     expect(fin.locator("#finance-receipt-dismiss")).to_be_visible()
     fin.route("**/api/logout",lambda route:route.abort("failed"));fin.locator("#logout").click();expect(fin.locator("#finance-receipt")).to_be_hidden();expect(fin.locator("#work")).to_be_hidden();assert changes==[1];check("failed logout hides previous financial receipt and never repeats refund",True);fin.close()
    # The browser timer must expire with the installed server challenge, without a second send.
    ep.bring_to_front();expect(ep.locator("#customer-otp-check")).to_be_visible(timeout=205000)
    expect(ep.locator("#customer-otp-time")).to_contain_text("پایان یافته")
    expect(ep.locator("#customer-code")).to_be_disabled();expect(ep.locator("#customer-verify button[type=submit]")).to_be_disabled()
    expect(ep.locator("#customer-otp-check")).to_be_focused();assert expiry_writes==["request"]
    expired=api(expiryctx,"customer/session");assert not expired["pending"] and expired["pending_seconds"]==0 and expired["pending_mobile_mask"] is None and not expired["authenticated"]
    capture(ep,"buyer-otp-clock-expired")
    # Independent read outage must keep the original command blocked and never resend.
    ep.route("**/api/customer/session",lambda r:r.abort("failed"));ep.locator("#customer-otp-check").click()
    expect(ep.locator("#customer-note")).to_contain_text("وضعیت ورود هنوز مشخص نیست")
    expect(ep.locator("#customer-code")).to_be_disabled();assert expiry_writes==["request"]
    ep.unroute("**/api/customer/session");ep.locator("#customer-otp-check").click()
    expect(ep.locator("#customer-login")).to_be_visible();expect(ep.locator("#customer-mobile")).to_be_focused()
    expect(ep.locator("#customer-verify")).to_be_hidden();expect(ep.locator("#customer-otp-check")).to_be_hidden();expect(ep.locator("#customer-pending-number")).to_have_text("");expect(ep.locator("#customer-pending-mobile")).to_be_hidden()
    assert expiry_writes==["request"]
    # Explicit direct attempt with the now-expired synthetic code must be refused by the real server.
    denied=expiryctx.request.post(base+"/api/customer/verify",data={"code":expiry_otp["code"]},headers={"Origin":origin,"X-CSRF-Token":expired["csrf"],"Content-Type":"application/json"})
    assert denied.status==403 and denied.json()["error"]=="invalid code" and not api(expiryctx,"customer/session")["authenticated"]
    check("installed OTP clock expires at real server lifetime, locks verification and recovers read-only",True)
    ep.locator("#customer-mobile").fill("09160000003");ep.locator("#customer-login button[type=submit]").click()
    expect(ep.locator("#customer-verify")).to_be_visible();new_code=json.loads((fixture/"otp.json").read_text())
    assert new_code["mobile"]=="09160000003" and expiry_writes==["request","request"]
    ep.locator("#customer-code").fill(new_code["code"]);ep.locator("#customer-verify button[type=submit]").click()
    expect(ep.locator("#customer-private")).to_be_visible();assert expiry_writes==["request","request","verify"] and api(expiryctx,"customer/session")["authenticated"]
    check("expired customer challenge requires explicit new OTP and authenticates only after new verification",True)
    # PUB-03: preserve the previously prepared helper and integrate with verified APIs.
    from pub03_coupon_db_check import check_coupon_unavailable
    from zoneinfo import ZoneInfo
    import uuid
    assert manager["coupon_preflight"] is True
    coupon_event=manager["coupon_event"];coupon_type=manager["coupon_type"]
    coupon_selection={"event":coupon_event,"type":coupon_type,"quantity":1,"code":None}
    coupon_customer=api(expiryctx,"customer/session");assert coupon_customer["authenticated"]
    coupon_before=next(e for e in api(mgr,"manage/list",{},csrf)["events"] if e["id"]==coupon_event)
    coupon_codes={c["code"]:c for c in coupon_before["discount_codes"]}
    assert coupon_codes["QA-EXPIRED-118"]["expires_at"]==manager["coupon_short_expires"] and all(c["enabled"] and c["used"]==0 and c["max_uses"]==1 for c in coupon_codes.values())
    coupon_report=api(mgr,"report/summary",{"event":coupon_event},csrf);assert coupon_report["confirmed_bookings"]==0 and coupon_report["held_bookings"]==0
    consumed=api(mgr,"code-hold",{"event":coupon_event,"type":coupon_type,"first":"آزمایش","last":"مصرف تخفیف","phone":None,"source":"in_person","quantity":1,"key":uuid.uuid4().hex,"code":"QA-EXHAUSTED-118"},csrf)
    assert consumed["amount_irr"]=="100000" and consumed["discount_irr"]=="25000" and consumed["status"]=="held"
    receipt=api(mgr,"confirm",{"event":coupon_event,"reservation":consumed["reservation_id"],"amount_irr":consumed["amount_irr"],"method":"cash","reference":None,"key":uuid.uuid4().hex},csrf)
    assert receipt["status"]=="confirmed" and receipt["amount_irr"]=="100000"
    coupon_after=api(mgr,"report/summary",{"event":coupon_event},csrf)
    assert coupon_after["confirmed_bookings"]==1 and coupon_after["confirmed_people"]==1 and coupon_after["held_bookings"]==0 and coupon_after["available"]==7 and coupon_after["finance"]["receipts_irr"]=="100000"
    check("PUB-03 coupon was valid before natural expiry and one actual confirmed synthetic booking exhausted quota",True)
    check_coupon_unavailable(base=base,origin=origin,mgr=mgr,ctx=expiryctx,staff_csrf=csrf,buyer_csrf=coupon_customer["csrf"],event=coupon_event,selection=coupon_selection,expired_code="QA-EXPIRED-118",exhausted_code="QA-EXHAUSTED-118",expiry_timezone=ZoneInfo("Asia/Tehran"),check=check)
    # REP-05: populate ordinary confirmed reservations via the actual installed
    # customer and staff routes. The separate fake transport cannot contact a provider.
    if seat_mode:
     import uuid
     history_event=manager["sms_event"];history_type=manager["sms_type"]
     history_body={"event":history_event,"reservation":None,"before":None,"before_id":None,"limit":20}
     customer=api(expiryctx,"customer/session");assert customer["authenticated"]
     for n in range(21):
      selection={"event":history_event,"type":history_type,"quantity":1,"code":None}
      quote=api(expiryctx,"customer/quote",selection,customer["csrf"]);assert quote["amount_irr"]=="0"
      key=uuid.uuid4().hex
      held=api(expiryctx,"customer/hold",dict(selection,first="آزمایش",last="سوابق "+str(n),key=key,event_version=quote["event_version"],expected_amount_irr="0"),customer["csrf"])
      rid=held["reservation_id"]
      if held["status"]!="confirmed":
       api(mgr,"confirm",{"event":history_event,"reservation":rid,"amount_irr":"0","method":"none","reference":None,"key":uuid.uuid4().hex},csrf)
      sms=api(expiryctx,"customer/sms-send",{"reservation":rid,"key":key},customer["csrf"])
      assert sms["state"]=="accepted" and not sms["review"]
     head=api(mgr,"sms/report",history_body,csrf);assert head["counts"]["attempts"]==21 and head["counts"]["accepted"]==21 and len(head["rows"])==20
     tail_body=dict(history_body,before=head["rows"][-1]["created_at"],before_id=head["rows"][-1]["id"])
     tail=api(mgr,"sms/report",tail_body,csrf);assert len(tail["rows"])==1 and tail["rows"][0]["id"] not in {x["id"] for x in head["rows"]}
     assert len(list(fixture.glob("history-receipt-*.json")))==21
     before_finance=api(mgr,"report/summary",{"event":history_event},csrf)["online_payments"]
     def unobscured(target):
      expect(target).to_be_focused()
      target.page.wait_for_function("e=>{const r=e.getBoundingClientRect(),h=document.querySelector('.product-admin .topbar');return r.top>=(h?h.getBoundingClientRect().bottom:0)-1&&r.bottom<=innerHeight+1&&r.left>=-1&&r.right<=innerWidth+1}",arg=target.element_handle())
     def sms_pages(context,token,role):
      assert api(context,"sms/report",history_body,token)==head and api(context,"sms/report",tail_body,token)==tail
      rp=context.new_page();rp.goto(base+"/reports.html")
      expect(rp.locator("#event")).to_be_visible(timeout=15000);rp.locator("#event").select_option(history_event)
      rp.locator("#sms-open").click();root=rp.locator("#sms-history");rows=root.locator("[data-sms-rows] .reservation-row")
      expect(rows).to_have_count(20);expect(rows.first).to_contain_text("0916*****03");expect(root.locator("h2")).to_contain_text("صفحه ۱");expect(root.locator("h2")).to_be_focused()
      requested=[];fail=[True];mutations=[]
      def trace(req):
       if req.method=="POST" and req.url.endswith(("/api/sms/refresh","/api/customer/sms-send","/api/customer/sms-refresh")):mutations.append(req.url)
      rp.on("request",trace)
      def report_route(route):
       payload=route.request.post_data_json;requested.append(payload)
       if payload==tail_body and fail[0]:fail[0]=False;route.abort("failed");return
       route.continue_()
      rp.route("**/api/sms/report",report_route)
      root.locator("[data-sms-next]").click();expect(root.locator("[data-sms-refresh]")).to_be_focused()
      expect(root.locator("[data-sms-note]")).to_contain_text("فقط همین صفحه")
      expect(rows).to_have_count(0);expect(root.locator("[data-sms-summary] .report-metric")).to_have_count(0);expect(root.locator("h2")).to_contain_text("صفحه ۲")
      capture(rp,"sms-page-two-error-"+role)
      root.locator("[data-sms-refresh]").click();expect(rows).to_have_count(1);expect(root.locator("h2")).to_contain_text("صفحه ۲")
      assert requested==[tail_body,tail_body]
      expect(rows.first).to_contain_text("0916*****03");expect(root.locator("[data-sms-first]")).to_be_visible()
      capture(rp,"sms-page-two-"+role)
      root.locator("[data-sms-refresh]").click();expect(rows).to_have_count(1);assert requested[-1]==tail_body
      root.locator("[data-sms-prev]").click();expect(rows).to_have_count(20);assert requested[-1]==history_body;expect(root.locator("h2")).to_be_focused();expect(root.locator("[data-sms-prev]")).to_be_hidden()
      root.locator("[data-sms-next]").click();expect(rows).to_have_count(1);assert requested[-1]==tail_body
      root.locator("[data-sms-first]").click();expect(rows).to_have_count(20);assert requested[-1]==history_body
      expect(root.locator("h2")).to_contain_text("صفحه ۱");expect(root.locator("h2")).to_be_focused()
      root.locator("[data-sms-next]").click();expect(rows).to_have_count(1)
      expect(root.locator("h2")).to_contain_text("صفحه ۲");expect(root.locator("h2")).to_be_focused();expect(root.locator("[data-sms-next]")).to_be_hidden()
      for width in (320,390,430):
       rp.set_viewport_size({"width":width,"height":844})
       root.locator("[data-sms-prev]").click();expect(rows).to_have_count(20);unobscured(root.locator("h2"))
       root.locator("[data-sms-next]").click();expect(rows).to_have_count(1);unobscured(root.locator("h2"))
       if width==390:
        # Capture the actual focused state before any screenshot helper scrolls to the rows.
        fn=f"sms-page-two-focus-{role}-390.png";rp.screenshot(path=str(evidence/fn));outputs.append(fn)
        root.locator("[data-sms-rows]").scroll_into_view_if_needed()
        assert root.locator("h2").inner_text().endswith("صفحه ۲") and rows.count()==1
        fn=f"sms-page-two-ordinary-scroll-{role}-390.png";rp.screenshot(path=str(evidence/fn));outputs.append(fn)
      rp.set_viewport_size({"width":1440,"height":1000})
      check("REP-05 actual sticky shell never covers focused page heading at 320/390/430 with "+role,True)
      rp.locator("#event").select_option(manager["event"]);expect(root).to_be_hidden();expect(rows).to_have_count(0)
      rp.locator("#sms-open").click();expect(rows).to_have_count(1);expect(root.locator("h2")).to_contain_text("صفحه ۱")
      assert requested[-1]==dict(history_body,event=manager["event"])
      expect(rows.first).to_contain_text("0912*****00")
      assert "09160000003" not in root.inner_text() and not mutations
      check("REP-05 installed exact SMS page retry and event isolation with "+role,True)
      check("REP-05 visible page number and successful keyboard focus across exact pages with "+role,True)
      before_close=list(requested);root.locator("[data-sms-close]").click();expect(root).to_be_hidden();expect(rp.locator("#sms-open")).to_be_focused();expect(rows).to_have_count(0)
      assert requested==before_close and not mutations
      check("REP-05 closes to original opener without additional read or mutation with "+role,True)
      rp.close()
     sms_pages(mgr,csrf,"manager")
     sc=browser.new_context(ignore_https_errors=True,accept_downloads=True);ss=api(sc,"session");ss=api(sc,"login",manager["reader"],ss["csrf"])
     try:sms_pages(sc,ss["csrf"],"report-reader")
     finally:sc.close()
     # REG-05: existing confirmed reservations and real SMS rows, no additional writes.
     staff_history=mgr.new_page();staff_history.goto(base+"/registration.html")
     expect(staff_history.locator("#event")).to_be_visible(timeout=15000);staff_history.locator("#event").select_option(history_event)
     expect(staff_history.locator("#rows .reservation-row")).to_have_count(20)
     reservation_rows=api(mgr,"registration/page",{"event":history_event,"after":None,"limit":20},csrf)["rows"]
     assert len(reservation_rows)==20 and all(x["status"]=="confirmed" for x in reservation_rows)
     history_root=staff_history.locator("#sms-history");history_rows=history_root.locator("[data-sms-rows] .reservation-row");history_reads=[];history_posts=[]
     def trace_history(req):
      if req.method=="POST":
       history_posts.append(req.url)
       if req.url.endswith("/api/sms/report"):history_reads.append(req.post_data_json)
     staff_history.on("request",trace_history)
     for index,entry in enumerate(reservation_rows[:2]):
      label=entry["first"]+" "+entry["last"];opener=staff_history.locator("#rows .reservation-row").filter(has=staff_history.get_by_text(label,exact=True)).locator(".sms-open")
      expect(opener).to_have_count(1);opener.press("Enter")
      expect(history_root.locator("h2")).to_contain_text(label);expect(history_root.locator("h2")).to_be_focused()
      expect(history_rows).to_have_count(1);expect(history_rows.first).to_contain_text("0916*****03")
      assert history_reads[-1]==dict(history_body,reservation=entry["id"])
      if index==0:capture(staff_history,"staff-sms-open","#sms-history h2")
      before_close=list(history_reads);history_root.locator("[data-sms-close]").press("Enter")
      expect(history_root).to_be_hidden();expect(opener).to_be_focused();expect(history_rows).to_have_count(0)
      assert history_reads==before_close and opener.evaluate("e=>e.matches(':focus-visible')&&getComputedStyle(e).outlineStyle!=='none'&&parseFloat(getComputedStyle(e).outlineWidth)>=2")
      if index==0:capture(staff_history,"staff-sms-closed","#rows .sms-open:focus")
     assert len(history_reads)==2 and len(history_posts)==2 and all(u.endswith("/api/sms/report") for u in history_posts)
     check("REG-05 installed exact reservation SMS opener restores focus with two distinct rows and no extra reads or mutation",True)
     staff_history.close()
     assert api(mgr,"sms/report",history_body,csrf)==head and api(mgr,"sms/report",tail_body,csrf)==tail
     assert api(mgr,"report/summary",{"event":history_event},csrf)["online_payments"]==before_finance and len(list(fixture.glob("history-receipt-*.json")))==21
     check("REP-05 reads preserve actual SMS counts and finance without provider mutation",True)
    expiryctx.close()
    pkg=Path(os.environ["CHECKOUT_TOKEN_FILE"]).parent/"SOKNA-EVENTS-SHARED-HOST-FIRST-USE-QA.zip"
    (evidence/"buyer-receipt.json").write_text(json.dumps({"source_commit":os.environ["GITHUB_SHA"],"run_id":os.environ["GITHUB_RUN_ID"],"run_attempt":os.environ["GITHUB_RUN_ATTEMPT"],"zip_sha256":hashlib.sha256(pkg.read_bytes()).hexdigest(),"synthetic_data":True,"provider_calls":"in-process synthetic only","jpeg":"PASS","php_version":php_version,"seat_profile":seat_mode,"checks":checks,"outputs":{n:hashlib.sha256((evidence/n).read_bytes()).hexdigest() for n in outputs},"production_authorized":False},indent=2))
    browser.close()
  finally:
   server.shutdown();server.server_close();php.terminate();php.wait(timeout=5);thread.join(timeout=5)
