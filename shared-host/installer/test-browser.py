import json,os,secrets
from pathlib import Path
from playwright.sync_api import sync_playwright,expect
cfg=json.loads(Path(os.environ["INSTALL_QA_CONFIG"]).read_text())
origin="https://localhost:8443"
def check(label,ok):
 if not ok:raise AssertionError(label)
 print("PASS",label,flush=True)
def api(ctx,prefix,route,body=None,csrf=None,status=200):
 url=origin+prefix+"/api/"+route
 r=ctx.request.get(url) if body is None else ctx.request.post(url,data=body,headers={"Origin":origin,"X-CSRF-Token":csrf or "","Content-Type":"application/json"})
 if r.status!=status:raise AssertionError(f"{prefix}/{route} expected {status} got {r.status} {r.text()[:150]}")
 return r.json()
def form(ctx,prefix,b,status=200):
 r=ctx.request.post(origin+prefix+"/install.php",form=b,headers={"Origin":origin})
 assert r.status==status,(r.status,r.text()[:500])
 return r.text()
with sync_playwright() as p:
 browser=p.chromium.launch(headless=True)
 ctx=browser.new_context(ignore_https_errors=True)
 for prefix,settings in cfg.items():
  b=settings["form"];tag=prefix or "/"
  api(ctx,prefix,"session",status=503)
  check(tag+" API closed before install",True)
  page=ctx.new_page();page.goto(origin+prefix+"/")
  expect(page).to_have_url(origin+prefix+"/install.php")
  expect(page.locator("form")).to_be_visible()
  bad=b|{"token":"0"*64}
  check(tag+" wrong installation token rejected","invalid_token" in form(ctx,prefix,bad,400))
  bad=b|{"db_name":"sokna_nonempty_qa"}
  check(tag+" existing database rejected without adoption","database_not_empty" in form(ctx,prefix,bad,400))
  for k,v in b.items():page.locator("[name='"+k+"']").fill(v)
  page.locator("form button").click()
  page.wait_for_load_state("domcontentloaded")
  # Surface only the bounded safe error code, not form values or credentials.
  if page.locator("#error").count():raise AssertionError("installer: "+page.locator("#error").inner_text())
  expect(page.locator("#installed")).to_be_visible(timeout=12000)
  check(tag+" browser first-use installed",True)
  check(tag+" repeat installation denied","already_installed" in form(ctx,prefix,b,409))
  s=api(ctx,prefix,"session");check(tag+" initial session unauthenticated",s["authenticated"] is False)
  result=api(ctx,prefix,"login",{"username":b["admin_user"],"password":b["admin_password"]},s["csrf"])
  csrf=result["csrf"]
  check(tag+" new administrator login",result["authenticated"] and api(ctx,prefix,"session")["staff_lifecycle"])
  check(tag+" initial brand and empty catalog",api(ctx,prefix,"public/brand")["display_name"]==b["brand"] and api(ctx,prefix,"registration/events",{},csrf)["events"]==[])
  check(tag+" private paths inaccessible",all(ctx.request.get(origin+prefix+"/"+x).status in [403,404] for x in ["bootstrap.php","private-location.php","core/schema.sql","config.json","install-token.json","MANIFEST.json"]))
  page.goto(origin+prefix+"/");expect(page).to_have_url(origin+prefix+"/events.html");expect(page.locator("#logout")).to_be_visible()
  page.goto(origin+prefix+"/users.html");expect(page.locator("#work")).to_be_visible()
  check(tag+" existing UI opens after installer",True)
  page.close()
 check("root and subfolder use independent administrator and brand",api(ctx,"","public/brand")["display_name"]!=api(ctx,"/events-test","public/brand")["display_name"])
 browser.close()
print("FIRST_USE_WEB_QA_PASS; NOT PRODUCTION")
