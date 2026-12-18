#!/usr/bin/env python3
"""Actual installed 28-table delivery-clean UI. Disposable CI data only, no provider calls."""
import hashlib,json,os,secrets,subprocess,uuid
from datetime import datetime,timedelta
from zoneinfo import ZoneInfo
from pathlib import Path
from playwright.sync_api import sync_playwright,expect
temp=Path(os.environ["RUNNER_TEMP"]);out=temp/"product-visual";out.mkdir(exist_ok=True)
prefix="/delivery-clean-test";origin="https://localhost:8443";root=origin+prefix
cfg=json.loads((temp/"install-browser.json").read_text())[prefix]["form"]
pkg=temp/"delivery-package/SOKNA-EVENTS-SHARED-HOST-FIRST-USE-QA.zip"
metrics=[];errors=[];findings=[];outputs=[]
def check(name,value):
 if not value:raise AssertionError(name)
 print("PASS",name,flush=True)
def write_receipt():
 (out/"visual-receipt.json").write_text(json.dumps({"source_commit":os.environ["GITHUB_SHA"],"zip_sha256":hashlib.sha256(pkg.read_bytes()).hexdigest(),"run_id":os.environ["GITHUB_RUN_ID"],"run_attempt":os.environ["GITHUB_RUN_ATTEMPT"],"origin":"disposable Apache HTTPS delivery-clean installation","provider_calls":"none","synthetic_data":True,"measurements":metrics,"page_errors":errors,"findings":findings,"outputs":outputs,"production_authorized":False},ensure_ascii=False,indent=2))
try:
 with sync_playwright() as p:
  browser=p.chromium.launch(headless=True);ctx=browser.new_context(ignore_https_errors=True,accept_downloads=True,viewport={"width":1440,"height":1000},color_scheme="light")
  def api(name,body=None,csrf=None):
   r=ctx.request.get(root+"/api/"+name) if body is None else ctx.request.post(root+"/api/"+name,data=body,headers={"Origin":origin,"X-CSRF-Token":csrf or "","Content-Type":"application/json"})
   assert r.ok,(name,r.status,r.text()[:150]);return r.json()
  s=api("session");csrf=api("login",{"username":cfg["admin_user"],"password":cfg["admin_password"]},s["csrf"])["csrf"]
  check("actual clean customer gate remains closed",ctx.request.get(root+"/api/customer/session").status==404)
  event=str(uuid.uuid4());start=datetime.now(ZoneInfo("Asia/Tehran"))+timedelta(days=2)
  api("manage/save",{"id":event,"version":0,"title":"ورکشاپ آزمایشی عطرسازی","venue":"سالن آزمایشی سکنا","starts_at":start.strftime("%Y-%m-%dT%H:%M"),"ends_at":(start+timedelta(hours=2)).strftime("%Y-%m-%dT%H:%M"),"capacity":24,"slug":"synthetic-perfume-workshop","summary":"داده نمونه برای ارزیابی محصول نصب‌شده؛ ثبت‌نام واقعی نیست.","price_irr":"6500000"},csrf)
  api("manage/action",{"id":event,"version":1,"action":"schedule"},csrf);api("manage/action",{"id":event,"version":2,"action":"open"},csrf);api("manage/action",{"id":event,"version":3,"action":"publish"},csrf)
  cat=api("registration/catalog",{"event":event},csrf)
  for first,last,qty in [("مریم","آزمایشی",2),("آرمان","نمونه",1),("سارا","آزمایشی",3)]:
   h=api("hold",{"event":event,"type":cat["types"][0]["id"],"first":first,"last":last,"phone":None,"source":"in_person","quantity":qty,"key":secrets.token_hex(16)},csrf)
   api("confirm",{"event":event,"reservation":h["reservation_id"],"amount_irr":str(6500000*qty),"method":"cash","reference":None,"key":secrets.token_hex(16)},csrf)
  check("real report contains six synthetic confirmed participants",api("report/summary",{"event":event},csrf)["confirmed_people"]==6)
  page=ctx.new_page();page.set_default_timeout(15000)
  page.on("pageerror",lambda e:errors.append(str(e)))
  for name in ("events","registration","staff","reports","users","brand","maintenance","events-public"):
   page.set_viewport_size({"width":1440,"height":1000});page.goto(root+"/"+name+".html"+("?manage=1" if name=="events" else ""),wait_until="domcontentloaded");print("VISUAL",name,flush=True)
   if name!="events-public":expect(page.locator("body")).to_have_class(__import__("re").compile(r"\bproduct-auth\b"))
   if name in ("registration","staff","reports"):
    page.locator("#event").select_option(event)
   if name=="events":expect(page.locator("#cards")).to_contain_text("ورکشاپ آزمایشی عطرسازی")
   if name=="events-public":expect(page.locator("#public-events")).to_contain_text("ورکشاپ آزمایشی عطرسازی")
   if name=="registration":expect(page.locator(".ticket-open").first).to_be_visible()
   if name=="reports":expect(page.locator("#report")).to_be_visible()
   if name=="maintenance":
    expect(page.locator("#backup")).to_be_visible();expect(page.locator("#health")).not_to_be_empty();page.wait_for_function("window.SoknaPage.current().state()==='ready'");expect(page.locator("#refresh-health")).to_be_hidden();expect(page.locator("#maintenance-independent")).not_to_have_attribute("open", "");expect(page.locator("#routine-note")).not_to_contain_text("در حال بررسی");check("maintenance routine route reports actual readiness",page.locator("#routine-link").is_visible() or bool(page.locator("#routine-note").inner_text().strip()))
    release=api("release");check("actual release has version",bool(release.get("product_version")));expect(page.locator("#product-info")).to_have_text(release["product_version"]);expect(page.locator("#provider-panel")).to_be_visible();expect(page.locator("#sms-form")).to_be_hidden()
    # Independent forms use the same authorized settings, with no mutation or credential carryover.
    page.locator('#sms-settings-open').click();expect(page.locator('#sms-form')).to_be_visible();expect(page.locator('#sms-task-title')).to_have_text('پیامک و اطلاع‌رسانی');expect(page.locator('#sms-form option[value=enable]')).to_be_disabled()
    page.locator('[name=api_key]').fill('synthetic-unsaved-credential');page.once('dialog',lambda d:d.dismiss());page.locator('#payment-settings-open').click();expect(page.locator('#sms-task')).to_be_visible();expect(page.locator('[name=api_key]')).to_have_value('synthetic-unsaved-credential')
    page.once('dialog',lambda d:d.accept());page.locator('#payment-settings-open').click();expect(page.locator('#payment-task-title')).to_have_text('تنظیم درگاه پرداخت');expect(page.locator('#payment-form')).to_be_visible();expect(page.locator('#sms-form')).to_be_hidden();expect(page.locator('[name=api_key]')).to_have_value('');expect(page.locator('#provider-payment-fields')).to_be_visible()
    expect(page.locator('#backup')).to_be_hidden()
    for width in (1440,390):
     page.set_viewport_size({"width":width,"height":1000 if width==1440 else 844});page.wait_for_timeout(150)
     fn=f"payment-settings-{width}.png";page.screenshot(path=str(out/fn),full_page=True);outputs.append(fn)
    page.locator('#sms-settings-open').click();expect(page.locator('#sms-task-title')).to_have_text('پیامک و اطلاع‌رسانی');expect(page.locator('#backup')).to_be_hidden();check('service task selection protects unsaved credentials and prevents cross-provider reuse',True)
    for width in (1440,390):
     page.set_viewport_size({"width":width,"height":1000 if width==1440 else 844});page.wait_for_timeout(150)
     fn=f"provider-settings-{width}.png";page.screenshot(path=str(out/fn),full_page=True);outputs.append(fn)
    page.set_viewport_size({"width":1440,"height":1000});page.locator("#provider-back").click()
    # Initial state reads automatically; deliberately fail only the status read, then retry.
    page.route("**/api/maintenance/status",lambda route:route.abort());page.reload();expect(page.locator("#refresh-health")).to_be_visible();expect(page.locator("#refresh-health")).to_be_enabled();expect(page.locator("#health-result")).to_have_text("دریافت وضعیت ناموفق بود. دوباره بررسی کنید.")
    page.unroute("**/api/maintenance/status");page.locator("#refresh-health").click();expect(page.locator("#health-result")).to_have_text("وضعیت به‌روز شد.");expect(page.locator("#refresh-health")).to_be_hidden();check("maintenance ordinary view has no global refresh; failed status permits read-only recovery",True)
    check("maintenance overview exposes independent update and emergency routes",all(ctx.request.get(root+"/"+path).status==200 for path in ("update.php","emergency.php")))
    with page.expect_download() as dl:page.locator('#support-download').click()
    download=dl.value;check('manager support report filename',download.suggested_filename=='sokna-events-support.json')
    report=json.loads(Path(download.path()).read_text());check('manager report bounded exact top-level whitelist',set(report)=={'format','generated_at','php','extensions','limits','product','control','database','backup','providers','storage'} and report['format']=='sokna-events-manager-support-v1' and len(json.dumps(report))<32768)
    storage=report['storage'];check('manager report bounded storage diagnostics',set(storage)=={'disk_free_bytes','private_root_writable','session_storage_writable','media_storage_writable','private_permissions_restricted','upload_temp_status'} and type(storage['disk_free_bytes']) is int and storage['disk_free_bytes']>=0 and all(storage[k] is True for k in ('private_root_writable','session_storage_writable','media_storage_writable','private_permissions_restricted')) and storage['upload_temp_status'] in ('configured','system','fallback','unavailable','unknown'))
    check('manager report no credentials paths or person/ledger fields',all(x not in json.dumps(report).lower() for x in ('password','username','credentials','api_key','ticket_token','/var/','reservation_id','control_installation','last_portable','offsite_confirmation')))
    check('manager report requires correct CSRF',ctx.request.post(root+'/api/maintenance/support',data={},headers={'Origin':origin,'X-CSRF-Token':'0'*64,'Content-Type':'application/json'}).status==403)
    anonymous=browser.new_context(ignore_https_errors=True)
    try:
     anon=anonymous.request.get(root+'/api/session').json();check('ordinary support denied to anonymous session',anonymous.request.post(root+'/api/maintenance/support',data={},headers={'Origin':origin,'X-CSRF-Token':anon['csrf'],'Content-Type':'application/json'}).status==401)
    finally:anonymous.close()
    for width in (1440,390):
     page.set_viewport_size({'width':width,'height':1000 if width==1440 else 844});fn=f'field-support-{width}.png';page.locator('section[aria-labelledby=support-title]').screenshot(path=str(out/fn));outputs.append(fn)
    page.set_viewport_size({'width':1440,'height':1000})

   font=page.evaluate("""async()=>{await document.fonts.load('400 16px Vazirmatn','رویداد');await document.fonts.ready;return Array.from(document.fonts).map(f=>({family:f.family,status:f.status,weight:f.weight}))}""")
   check(name+" actual Vazirmatn loaded",any(f["family"]=="Vazirmatn" and f["status"]=="loaded" for f in font))
   for width in (1440,390,320,430):
    page.set_viewport_size({"width":width,"height":1000 if width==1440 else 844});page.wait_for_timeout(150)
    geo=page.evaluate("({viewport:innerWidth,client:document.documentElement.clientWidth,scroll:document.documentElement.scrollWidth,dir:document.documentElement.dir,font:getComputedStyle(document.body).fontFamily})")
    metrics.append({"page":name,"width":width,"geometry":geo,"font":font})
    if geo["scroll"]>geo["viewport"]+1 or geo["dir"]!="rtl":findings.append({"page":name,"width":width,"geometry":geo})
    if width in (1440,390):
     fn=f"{name}-{width}.png";page.screenshot(path=str(out/fn));outputs.append(fn)
   page.set_viewport_size({"width":1440,"height":1000})
   if name=="events":
    page.set_viewport_size({"width":390,"height":844});page.locator(".shell-toggle").click();expect(page.locator(".product-sidebar")).to_be_visible();page.wait_for_function("()=>{const r=document.querySelector('.product-sidebar').getBoundingClientRect();return r.left>=-1&&r.right<=innerWidth+1&&r.right>=innerWidth-16}");page.screenshot(path=str(out/"mobile-menu.png"));outputs.append("mobile-menu.png");page.keyboard.press("Escape");expect(page.locator(".shell-toggle")).to_have_attribute("aria-expanded","false")
    page.set_viewport_size({"width":1440,"height":1000})
    page.get_by_role("button",name="ویرایش",exact=True).first.click();expect(page.locator("#editor")).to_be_visible()
    for width in (1440,390):
     page.set_viewport_size({"width":width,"height":1000 if width==1440 else 844});fn=f"event-editor-{width}.png";page.locator("#editor").screenshot(path=str(out/fn));outputs.append(fn)
    page.locator("#cancel").click();page.set_viewport_size({"width":1440,"height":1000})
   if name=="registration":
    page.locator(".ticket-open").first.click();expect(page.locator("#ticket-full")).to_have_attribute("data-ready","true")
    with page.expect_download() as dl:page.locator("#ticket-full").click()
    fn="staff-ticket.png";dl.value.save_as(out/fn);png=(out/fn).read_bytes();check("real staff ticket download PNG",dl.value.suggested_filename=="sokna-ticket.png" and png.startswith(b"\x89PNG\r\n\x1a\n") and png.endswith(b"IEND\xaeB\x60\x82"));outputs.append(fn)
   if name=="reports":
    page.evaluate("window.print=()=>{window.__qaPrint=true}");page.locator("#report-print").click();page.wait_for_function("window.__qaPrint===true")
    page.emulate_media(media="print");snap=page.locator("#report-print-snapshot");expect(snap).to_be_visible();expect(snap).to_contain_text("ورکشاپ آزمایشی عطرسازی");check("authorized print snapshot contains live metrics",snap.locator(".report-metric").count()>=14)
    fn="sample-report.pdf";page.pdf(path=str(out/fn),format="A4",print_background=True,prefer_css_page_size=True)
    data=(out/fn).read_bytes();pdftext=subprocess.check_output(["pdftotext","-layout",str(out/fn),"-"],text=True);fonts=subprocess.check_output(["pdffonts",str(out/fn)],text=True)
    check("authorized print PDF contains real Persian text and embedded font",data.startswith(b"%PDF") and len(data)>8000 and sum("\u0600"<=c<="\u06ff" for c in pdftext)>100 and "Vazirmatn" in fonts and ("۶" in pdftext or "6" in pdftext))
    outputs.append(fn);page.emulate_media(media="screen")
   if name=="events-public":
    page.locator("#public-events a").first.click();expect(page.locator("#public-events")).to_contain_text("تعرفه‌های بلیت");expect(page.locator("#public-events")).to_contain_text("ورکشاپ آزمایشی عطرسازی");expect(page.locator("#public-events a.catalog-cta")).to_have_count(0)
    for width in (1440,390):
     page.set_viewport_size({"width":width,"height":1000 if width==1440 else 844});page.evaluate("document.fonts.ready");fn=f"public-detail-{width}.png";page.screenshot(path=str(out/fn));outputs.append(fn)
   write_receipt()
  browser.close()
 check("no browser errors",not errors);check("no document overflow or wrong direction",not findings)
finally:write_receipt()
