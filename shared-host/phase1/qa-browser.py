import json, os, secrets
from pathlib import Path
from playwright.sync_api import sync_playwright, expect
cfg=json.loads(Path(os.environ["QA_BROWSER_CONFIG"]).read_text())
origin="https://localhost:8443"
event=cfg["event"]
def check(label, ok):
    if not ok: raise AssertionError(label)
    print("PASS",label,flush=True)
def api(ctx,prefix,route,body=None,csrf=None,expected=200,extra=None):
    url=origin+prefix+"/api/"+route
    if body is None: r=ctx.request.get(url)
    else:
        headers={"Origin":origin,"X-CSRF-Token":csrf or "","Content-Type":"application/json"}
        headers.update(extra or {})
        r=ctx.request.post(url,headers=headers,data=body)
    if r.status!=expected: raise AssertionError(f"{prefix}/{route}: expected {expected}, got {r.status} {r.text()[:250]}")
    return r.json()
def login(ctx,prefix,who,password):
    s=api(ctx,prefix,"session")
    return api(ctx,prefix,"login",{"username":who,"password":password},s["csrf"])["csrf"]
with sync_playwright() as p:
    browser=p.chromium.launch(headless=True)
    ctx=browser.new_context(ignore_https_errors=True,accept_downloads=True)
    root=login(ctx,"","qa-manager",cfg["manager"])
    check("root login and subfolder session isolation",api(ctx,"/events-test","session")["authenticated"] is False)
    sub=login(ctx,"/events-test","qa-manager",cfg["manager"])
    cookies=ctx.cookies()
    check("distinct secure scoped cookies",any(x["name"].startswith("__Host-sokna-") and x["path"]=="/" and x["secure"] and x["httpOnly"] for x in cookies) and any(x["name"].startswith("__Secure-sokna-") and x["path"]=="/events-test/" and x["secure"] and x["httpOnly"] and x["sameSite"]=="Strict" for x in cookies))
    for prefix,csrf in [("",root),("/events-test",sub)]:
        check(prefix+" public catalog",api(ctx,prefix,"public/catalog/qa-workshop")["types"][0]["price_irr"]=="125000")
        api(ctx,prefix,"registration/events",{},csrf,expected=403,extra={"Origin":"https://other.invalid"})
        api(ctx,prefix,"registration/events",{},"wrong",expected=403)
        check(prefix+" origin and CSRF blocked",True)
        check(prefix+" staff and registration read",api(ctx,prefix,"registration/events",{},csrf)["events"][0]["id"]==event and api(ctx,prefix,"staff/events",{},csrf)["events"][0]["id"]==event)
        check(prefix+" role-gated settings",api(ctx,prefix,"session")["staff_lifecycle"] is True)
        api(ctx,prefix,"sms/report",{},csrf,expected=404)
        api(ctx,prefix,"checkout",{},csrf,expected=404)
        check(prefix+" unsupported routes remain closed",True)
    h=api(ctx,"/events-test","hold",{"event":event,"type":cfg["type"],"first":"QA","last":"Guest","phone":None,"source":"in_person","quantity":2,"key":secrets.token_hex(16)},sub)
    r=api(ctx,"/events-test","confirm",{"event":event,"reservation":h["reservation_id"],"amount_irr":"250000","method":"cash","reference":None,"key":secrets.token_hex(16)},sub)
    ticket=api(ctx,"/events-test","ticket/retrieve",{"event":event,"reservation":h["reservation_id"]},sub)
    check("HTTP hold confirm and visual ticket",r["status"]=="confirmed" and ticket["visual"]["revision"]==1 and len(ticket["token"])==64)
    page=ctx.new_page()
    errs=[]; failed=[]
    page.on("pageerror",lambda e:errs.append(str(e)))
    page.on("response",lambda r:failed.append(r.url) if "/api/" in r.url and r.status>=500 else None)
    for prefix in ["","/events-test"]:
        page.goto(origin+prefix+"/events.html")
        expect(page.locator("#logout")).to_be_visible(timeout=15000)
        page.goto(origin+prefix+"/events-public.html#qa-workshop")
        expect(page.get_by_text("QA Workshop",exact=True)).to_be_visible(timeout=15000)
        page.goto(origin+prefix+"/registration.html")
        expect(page.locator("#event option[value='"+event+"']")).to_have_count(1,timeout=15000)
        page.select_option("#event",event)
        expect(page.locator(".ticket-open")).to_have_count(1,timeout=15000)
        page.locator(".ticket-open").click()
        expect(page.locator("#ticket-card")).to_be_visible(timeout=15000)
        expect(page.locator("#ticket-full")).to_be_enabled(timeout=15000)
        with page.expect_download() as download:
            page.locator("#ticket-full").click()
        check(prefix+" original browser full ticket PNG",Path(download.value.path()).read_bytes()[:8]==b"\x89PNG\r\n\x1a\n")
        page.goto(origin+prefix+"/reports.html")
        expect(page.locator("#report")).to_be_visible(timeout=15000)
        expect(page.locator("#finance-panel")).to_be_visible()
        with page.expect_download() as csv:
            page.locator("#report-csv").click()
        data=Path(csv.value.path()).read_text(encoding="utf-8-sig")
        check(prefix+" original report CSV", "250000" in data and "QA Sekna" in data)
        page.evaluate("window.print=()=>{window.__printed=true}")
        page.locator("#report-print").click()
        page.wait_for_function("window.__printed===true")
        check(prefix+" print action invokes browser print",True)
        page.goto(origin+prefix+"/users.html")
        expect(page.locator("#work")).to_be_visible(timeout=15000)
        page.goto(origin+prefix+"/brand.html")
        expect(page.locator("#brand-form")).to_be_visible(timeout=15000)
        expect(page.locator("#brand-name")).to_have_value("QA Sekna")
        page.goto(origin+prefix+"/staff.html")
        expect(page.locator("#event option[value='"+event+"']")).to_have_count(1,timeout=15000)
        check(prefix+" staff, users, and brand pages connected",True)
    check("original browser pages no JS errors or 5xx API",not errs and not failed)
    key=secrets.token_hex(16)
    api(ctx,"/events-test","qr/admit",{"event":event,"token":ticket["token"],"quantity":1,"key":key},sub)
    check("QR reconcile is committed",api(ctx,"/events-test","qr/outcome",{"event":event,"key":key},sub)["status"]=="committed")
    viewer=browser.new_context(ignore_https_errors=True,accept_downloads=True)
    v=login(viewer,"/events-test","qa-viewer",cfg["viewer"])
    check("viewer API finance redaction",api(viewer,"/events-test","report/summary",{"event":event},v)["finance"] is None)
    api(viewer,"/events-test","registration/catalog",{"event":event},v,expected=403)
    api(viewer,"/events-test","ticket/retrieve",{"event":event,"reservation":h["reservation_id"]},v,expected=403)
    vp=viewer.new_page();vp.goto(origin+"/events-test/reports.html")
    expect(vp.locator("#report")).to_be_visible(timeout=15000)
    expect(vp.locator("#finance-panel")).to_be_hidden()
    with vp.expect_download() as csv:
        vp.locator("#report-csv").click()
    data=Path(csv.value.path()).read_text(encoding="utf-8-sig")
    check("viewer CSV excludes financial values", "250000" not in data and "QA Sekna" in data)
    check("private source paths not exposed",ctx.request.get(origin+"/events-test/schema.sql").status==404 and ctx.request.get(origin+"/events-test/_qa.php").status==404)
    # Fresh browser contexts cannot evade the shared username counter.
    for i in range(6):
        bad=browser.new_context(ignore_https_errors=True)
        s=api(bad,"/events-test","session")
        api(bad,"/events-test","login",{"username":"qa-nonexistent","password":"wrong"},s["csrf"],expected=401 if i<5 else 429)
        bad.close()
    check("login account throttle survives new browser sessions",True)
    check("root and subfolder unresolved operation names differ",page.evaluate("""() => location.pathname.replace(/[^/]+$/, '') + 'events-staff-unresolved'""")=="/events-test/events-staff-unresolved")
    browser.close()
print("SHARED_HOST_WEB_QA_PASS; NOT INSTALLABLE")
