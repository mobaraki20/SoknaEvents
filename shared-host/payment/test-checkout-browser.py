#!/usr/bin/env python3
"""Separate disposable loopback browser fixture, exact package UI and business classes.
All provider calls are in-process fixtures. Browser external navigation is intercepted."""
import hashlib,http.client,http.server,json,os,socket,ssl,subprocess,tempfile,threading,time
from pathlib import Path
from playwright.sync_api import sync_playwright,expect
here=Path(__file__).resolve().parent
def check(n,v):
 if not v:raise AssertionError(n)
 print("PASS",n,flush=True)
def port():
 with socket.socket() as s:s.bind(("127.0.0.1",0));return s.getsockname()[1]
root=Path(os.environ["CHECKOUT_PRIVATE"]).resolve()
evidence=Path(os.environ["RUNNER_TEMP"])/"buyer-visual"
assert os.environ.get("GITHUB_ACTIONS")=="true" and os.environ.get("SOKNA_DISPOSABLE_DB")=="YES"
evidence.mkdir(exist_ok=True)
outputs=[]
seat_mode=os.environ.get("SOKNA_QA_SEAT_CHECKOUT")=="1"
def capture(page,name):
 for width in (1440,390):
  page.set_viewport_size({"width":width,"height":1000 if width==1440 else 844})
  page.evaluate("document.fonts.ready")
  # Resize triggers the mobile drawer's CSS transition. Wait for the actual stable layout.
  page.wait_for_function("!document.body.classList.contains('product-menu-open')")
  page.evaluate("Promise.all(document.getAnimations().filter(a=>Number.isFinite(a.effect?.getComputedTiming().endTime)).map(a=>a.finished.catch(()=>{})))")
  selector={"staff-map":"#seat-selection","seating-report":"#seat-report-map","staff-reservation":"#rows","buyer-map":"#customer-seat-selection","buyer-checkout":"#customer-consent","seating-groups":"#seat-report-groups","staff-ticket":"#ticket-capture"}.get(name)
  if selector: page.locator(selector).scroll_into_view_if_needed()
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
 manager=json.loads(subprocess.check_output(["php8.3",str(here/"qa-checkout-fixture.php"),str(root),os.environ["CHECKOUT_TOKEN_FILE"],origin],env=env))
 with (fixture/"php.log").open("w+") as log:
  php=subprocess.Popen(["php8.3","-d","display_errors=0","-S",f"127.0.0.1:{backend}",str(here/"qa-checkout-router.php")],env=env,stdout=log,stderr=log)
  thread=threading.Thread(target=server.serve_forever,daemon=True);thread.start()
  try:
   for _ in range(100):
    try:
     with socket.create_connection(("127.0.0.1",backend),timeout=.1):break
    except OSError:time.sleep(.02)
   with sync_playwright() as p:
    browser=p.chromium.launch(headless=True)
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
     page.locator("#customer-code").fill(otp["code"]);page.locator("#customer-verify button").click()
     expect(page.locator("#customer-private")).to_be_visible(timeout=15000)
    def api(context,path,b=None,csrf=None):
     r=context.request.get(base+"/api/"+path) if b is None else context.request.post(base+"/api/"+path,data=b,headers={"Origin":origin,"X-CSRF-Token":csrf or "","Content-Type":"application/json"})
     assert r.ok,(path,r.status,r.text()[:150]);return r.json()
    response=page.goto(base+"/events-public.html#qa-checkout-browser")
    check("installed asset entrypoint release stamp",response.headers.get("x-sokna-ui-release")=="baseline" and page.locator('meta[name="sokna-ui-release"]').get_attribute("content")=="baseline")
    stale=ctx.request.get(base+"/api/customer/session",headers={"X-Sokna-UI-Release":"stale"})
    check("installed customer dispatcher rejects stale client before composition",stale.status==409 and stale.headers.get("x-sokna-reload")=="required" and not (fixture/"otp.json").exists())
    expect(page.locator("#public-events")).to_contain_text("تعرفه‌های بلیت")
    expect(page.locator("#public-events")).to_contain_text("ورکشاپ آزمایشی عطرسازی")
    capture(page,"buyer-detail")
    login_customer(page,"09120000000")
    cs=api(ctx,"customer/session");check("exact package UI authenticates customer through fake provider",cs["authenticated"] and cs["payment_ready"] and cs["sms_ready"])
    expect(page.locator("#customer-quote")).to_be_visible()
    page.locator("#customer-first").fill("مریم");page.locator("#customer-last").fill("آزمایشی")
    if seat_mode:
     for place in manager["places"][:2]:page.locator(f'#customer-seat-selection [data-place="{place}"]').click()
     expect(page.locator("#customer-seat-selection .seat-summary")).to_contain_text("۱۲٬۵۰۰")
     expect(page.locator("#customer-seat-selection .seat-row-label").first).to_be_visible()
     capture(page,"buyer-map")
    page.locator("#customer-quote button[type=submit]").click();expect(page.locator("#customer-consent")).to_be_visible()
    capture(page,"buyer-checkout")
    booking_key=page.locator("#customer-key").input_value();assert len(booking_key)==32
    page.locator("#customer-confirm").click();expect(page.locator("#customer-pay")).to_be_visible()
    page.locator("#customer-pay").click();expect(page.locator("#customer-ticket")).to_be_visible(timeout=30000)
    check("browser callback is only a hint; stored gateway authority verified",len(external)==1 and (fixture/"payment-verify.json").is_file() and "Authority" not in page.url and booking_key not in external[0])
    found=api(ctx,"customer/lookup",{"key":booking_key},cs["csrf"]);res=found["reservation_id"]
    if seat_mode:check("verified buyer has two allocated seats",len(found["seats"])==2)
    mgr=browser.new_context(ignore_https_errors=True,accept_downloads=True);st=api(mgr,"session");st=api(mgr,"login",{"username":manager["username"],"password":manager["password"]},st["csrf"]);csrf=st["csrf"]
    check("exact package financial report confirms one online credit",found["status"]=="confirmed" and api(mgr,"report/summary",{"event":manager["event"]},csrf)["online_payments"]["receipts_irr"]=="125000")
    f={"event":manager["event"],"reservation":res,"before":None,"before_id":None,"limit":20}
    report=api(mgr,"sms/report",f,csrf);link=json.loads((fixture/"send.json").read_text())["link"]
    if seat_mode:check("synthetic delivery contains both seat labels",json.loads((fixture/"send.json").read_text())["seat_labels"] is True)
    check("automatic one-attempt ticket link; accepted is not delivered",report["counts"]["attempts"]==1 and report["counts"]["accepted"]==1 and report["counts"]["delivered"]==0 and link.endswith("#ticket="+booking_key))
    page.locator("#customer-ticket").click();expect(page.locator("#ticket-card")).to_be_visible()
    expect(page.locator('#ticket-full[data-ready="true"]')).to_be_visible(timeout=15000)
    with page.expect_download() as dl:page.locator("#ticket-full").click()
    jpg=Path(dl.value.path()).read_bytes();check("paid owner downloads real JPEG",dl.value.suggested_filename=="sokna-ticket.jpg" and jpg[:2]==b"\xff\xd8" and jpg[-2:]==b"\xff\xd9")
    (evidence/"buyer-ticket.jpg").write_bytes(jpg);outputs.append("buyer-ticket.jpg")
    capture(page,"buyer-ticket")
    if seat_mode:
     expect(page.locator("#ticket-details")).to_contain_text("سالن اصلی / A / 1")
     manager_page=mgr.new_page();manager_page.goto(base+"/registration.html");expect(manager_page.locator("#event")).to_be_visible(timeout=15000);manager_page.locator("#event").select_option(manager["event"]);expect(manager_page.locator("#seat-selection")).to_be_visible();capture(manager_page,"staff-map")
     manager_page.locator(f'#seat-selection [data-place="{manager["places"][2]}"]').click();manager_page.locator("#first").fill("مهمان");manager_page.locator("#last").fill("آزمایش");manager_page.locator("#submit-hold").click();expect(manager_page.locator("#rows")).to_contain_text("مهمان آزمایش",timeout=15000);capture(manager_page,"staff-reservation")
     row=manager_page.locator('.reservation-row').filter(has_text='مهمان آزمایش');row.locator('.confirm-open').click()
     staff_quote=api(mgr,"registration/page",{"event":manager["event"],"after":None,"limit":20},csrf)
     staff_row=next(r for r in staff_quote['rows'] if r['first']=='مهمان' and r['last']=='آزمایش')
     rial=int(staff_row['amount_irr']);manager_page.locator("#received").fill(str(rial//10)+(f'.{rial%10}' if rial%10 else ''));manager_page.locator("#method").select_option('cash');manager_page.locator("#ack").check();manager_page.locator("#submit-confirm").click()
     expect(row.locator('.ticket-open')).to_be_visible(timeout=15000);row.locator('.ticket-open').click();expect(manager_page.locator('#ticket-full[data-ready="true"]')).to_be_visible(timeout=15000)
     with manager_page.expect_download() as dl:manager_page.locator("#ticket-full").click()
     png=Path(dl.value.path()).read_bytes();check("staff downloads real PNG with seat label",png.startswith(b"\x89PNG\r\n\x1a\n") and manager_page.locator('#ticket-details').inner_text().find('سالن اصلی')>=0)
     (evidence/'staff-ticket.png').write_bytes(png);outputs.append('staff-ticket.png');capture(manager_page,"staff-ticket")
     manager_page.goto(base+"/reports.html");expect(manager_page.locator("#seat-report")).to_be_visible(timeout=15000);capture(manager_page,"seating-report");capture(manager_page,"seating-groups");manager_page.close()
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
    page.locator("#customer-logout").click();expect(page.locator("#customer-login")).to_be_visible()
    check("logout drops payment pointer and ticket proof",not api(ctx,"customer/session")["payment_return"] and page.locator("#customer-lookup-key").input_value()=="")
    pkg=Path(os.environ["CHECKOUT_TOKEN_FILE"]).parent/"SOKNA-EVENTS-SHARED-HOST-FIRST-USE-QA.zip"
    (evidence/"buyer-receipt.json").write_text(json.dumps({"source_commit":os.environ["GITHUB_SHA"],"run_id":os.environ["GITHUB_RUN_ID"],"run_attempt":os.environ["GITHUB_RUN_ATTEMPT"],"zip_sha256":hashlib.sha256(pkg.read_bytes()).hexdigest(),"synthetic_data":True,"provider_calls":"in-process synthetic only","jpeg":"PASS","outputs":{n:hashlib.sha256((evidence/n).read_bytes()).hexdigest() for n in outputs},"production_authorized":False},indent=2))
    browser.close()
  finally:
   server.shutdown();server.server_close();php.terminate();php.wait(timeout=5);thread.join(timeout=5)
