import json,os,secrets,uuid,base64,struct,zlib,hashlib,re
from datetime import datetime,timedelta
from zoneinfo import ZoneInfo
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
  if prefix in ['/restore-test','/emergency-test']:continue
  b=settings["form"];tag=prefix or "/"
  api(ctx,prefix,"session",status=503)
  api(ctx,prefix,"release",status=503)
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
  # The workflow supplies independent expected identity from the exact extracted package and explicit profile.
  expected=settings["expected_release"];anchored=expected["sequence"] is not None
  assert set(expected)=={"release","product_version","build_id","sequence"} and (expected["sequence"]==0 if anchored else expected["release"]=="shared-host-first-use-qa1")
  release=ctx.request.get(origin+prefix+"/api/release")
  cache_directives={v.strip().lower() for v in release.headers.get("cache-control","").split(",")}
  assert release.ok and cache_directives=={"no-store"},(release.status,sorted(cache_directives))
  assert release.json()==expected
  if anchored:
   assert release.headers.get("x-sokna-ui-release")==expected["release"]
   stale=ctx.request.get(origin+prefix+"/api/release",headers={"X-Sokna-UI-Release":"qa-stale-release"})
   assert stale.status==409 and stale.headers.get("x-sokna-reload")=="required"
  else:assert "x-sokna-ui-release" not in release.headers
  assert ctx.request.post(origin+prefix+"/api/release",data={}).status!=200
  check(tag+" exact release metadata matches independently declared "+("anchored" if anchored else "legacy")+" package",True)
  check(tag+" browser first-use installed",True)
  check(tag+" repeat installation denied","already_installed" in form(ctx,prefix,b,409))
  s=api(ctx,prefix,"session");check(tag+" initial session unauthenticated",s["authenticated"] is False)
  result=api(ctx,prefix,"login",{"username":b["admin_user"],"password":b["admin_password"]},s["csrf"])
  csrf=result["csrf"]
  check(tag+" new administrator login",result["authenticated"] and api(ctx,prefix,"session")["staff_lifecycle"])
  check(tag+" initial brand and empty catalog",api(ctx,prefix,"public/brand")["display_name"]==b["brand"] and api(ctx,prefix,"registration/events",{},csrf)["events"]==[])
  check(tag+" private paths inaccessible",all(ctx.request.get(origin+prefix+"/"+x).status in [403,404] for x in ["bootstrap.php","private-location.php","core/schema.sql","config.json","install-token.json","MANIFEST.json"]))
  page.goto(origin+prefix+"/");expect(page).to_have_url(origin+prefix+"/events-public.html");expect(page.locator("#public-status")).to_have_text("فعلاً رویدادی منتشر نشده است.");expect(page.locator("#manage-entry")).to_be_visible();page.locator("#manage-entry").click();expect(page.locator("#logout")).to_be_visible()
  page.goto(origin+prefix+"/users.html");expect(page.locator("#work")).to_be_visible()
  check(tag+" existing UI opens after installer",True)
  page.close()
 check("root and subfolder use independent administrator and brand",api(ctx,"","public/brand")["display_name"]!=api(ctx,"/events-test","public/brand")["display_name"])
 # Source is the root installation built and installed above, not a seeded QA schema.
 b=cfg[""]["form"];s=api(ctx,"","session");csrf=s["csrf"];event=str(uuid.uuid4())
 start=datetime.now(ZoneInfo("Asia/Tehran"))+timedelta(days=2)
 e={"id":event,"version":0,"title":"Recovery QA","venue":"Synthetic venue","starts_at":start.strftime("%Y-%m-%dT%H:%M"),"ends_at":(start+timedelta(hours=2)).strftime("%Y-%m-%dT%H:%M"),"capacity":10,"slug":"recovery-qa","summary":"Synthetic","price_irr":"125000"}
 api(ctx,"","manage/save",e,csrf)
 def chunk(kind,data):return struct.pack(">I",len(data))+kind+data+struct.pack(">I",zlib.crc32(kind+data)&0xffffffff)
 width=1024;height=1024;pixels=secrets.token_bytes(width*height*3);raw=b"".join(b"\x00"+pixels[y*width*3:(y+1)*width*3] for y in range(height))
 png=b"\x89PNG\r\n\x1a\n"+chunk(b"IHDR",struct.pack(">IIBBBBB",width,height,8,2,0,0,0))+chunk(b"IDAT",zlib.compress(raw,1))+chunk(b"IEND",b"")
 brand={"revision":1,"display_name":"QA Historical","product_name":"Events","palette":"navy","phone":"","email":"","logo_action":"replace","image":base64.b64encode(png).decode()}
 api(ctx,"","brand/save",brand,csrf)
 api(ctx,"","manage/action",{"id":event,"version":1,"action":"schedule"},csrf)
 api(ctx,"","manage/action",{"id":event,"version":2,"action":"open"},csrf)
 catalog=api(ctx,"","registration/catalog",{"event":event},csrf)
 h=api(ctx,"","hold",{"event":event,"type":catalog["types"][0]["id"],"first":"QA","last":"Recovery","phone":None,"source":"in_person","quantity":2,"key":secrets.token_hex(16)},csrf)
 res=h["reservation_id"]
 (Path(os.environ["RUNNER_TEMP"])/"migration-ids.json").write_text(json.dumps([event,res]))
 api(ctx,"","confirm",{"event":event,"reservation":res,"amount_irr":"250000","method":"cash","reference":None,"key":secrets.token_hex(16)},csrf)
 ticket=api(ctx,"","ticket/retrieve",{"event":event,"reservation":res},csrf)
 report=api(ctx,"","report/summary",{"event":event},csrf)
 roles=api(ctx,"","iam/list",{},csrf)["roles"]
 viewerpass=secrets.token_hex(20)
 api(ctx,"","iam/create",{"manager_username":b["admin_user"],"manager_password":b["admin_password"],"username":"qa-recovery-viewer","password":viewerpass,"role":next(r["id"] for r in roles if r["name"]=="stage-report-reader"),"events":[event]},csrf)
 viewer=browser.new_context(ignore_https_errors=True)
 v=api(viewer,"","session")
 v=api(viewer,"","login",{"username":"qa-recovery-viewer","password":viewerpass},v["csrf"])
 pw="Separate archive phrase 1405 synthetic!"
 fields={"csrf":csrf,"username":b["admin_user"],"password":b["admin_password"],"backup_password":pw}
 def backup(context,fields,expected,origin_header=origin):
  rr=context.request.post(origin+"/api/maintenance/backup",form=fields,headers={"Origin":origin_header})
  assert rr.status==expected,(rr.status,rr.text()[:100])
  return rr
 backup(viewer,fields|{"csrf":v["csrf"],"username":"qa-recovery-viewer","password":viewerpass},403)
 api(viewer,"","maintenance/backup-request",{"action":"prepare","mode":"fresh"},v["csrf"],status=403)
 api(ctx,"","maintenance/backup-request",{"action":"prepare","mode":"fresh"},"bad",status=403)
 check("backup denied to scoped report viewer",not api(viewer,"","session")["maintenance"])
 # Independent role-specific shell checks on real pages; no extra login/manager reauthentication.
 for width,height in [(1440,1000),(390,844),(320,740)]:
  scoped=viewer.new_page();scoped.set_viewport_size({'width':width,'height':height});scoped.goto(origin+'/reports.html');expect(scoped.locator('#work')).to_be_visible()
  if width<1024:scoped.locator('.shell-toggle').click()
  expect(scoped.locator('.product-nav-link[aria-label="گزارش‌ها"]')).to_be_visible()
  expect(scoped.locator('.product-nav-link[aria-label="سایت رویدادها"]')).to_be_visible()
  expect(scoped.locator('.product-nav-link:not([hidden])')).to_have_count(2)
  for label in ['رویدادها','ثبت‌نام‌ها','پذیرش','کاربران و دسترسی','هویت سامانه','نگهداری']:
   expect(scoped.locator('.product-nav-link[aria-label="'+label+'"]')).to_be_hidden()
  if width<1024:
   expect(scoped.locator('.product-sidebar')).to_have_attribute('aria-modal','true');scoped.keyboard.press('Escape');expect(scoped.locator('.shell-toggle')).to_be_focused()
  check('G01 report reader scoped navigation at '+str(width),scoped.evaluate('document.documentElement.scrollWidth<=innerWidth+1'))
  scoped.close()
 backup(ctx,fields|{"csrf":"bad"},403)
 backup(ctx,fields,403,"https://outside.invalid")
 check("backup rejects CSRF and foreign Origin",True)
 backup(ctx,fields|{"password":"wrong password"},403)
 check("backup requires fresh manager password",True)
 page=ctx.new_page();page.goto(origin+"/events.html?manage=1");expect(page.locator('.product-nav-link[aria-label="نگهداری"]')).to_be_visible();expect(page.locator('#new')).to_be_enabled();page.wait_for_function("window.SoknaPage.current().state()==='ready'")
 page.locator('.product-nav-link[aria-label="نگهداری"]').click();expect(page.locator("#backup")).to_be_visible();expect(page.locator("#health")).not_to_be_empty()
 # An armed request that never reaches the native form must not be cleared by a stale health read.
 prior=api(ctx,"","maintenance/status",{},csrf)
 armed=api(ctx,"","maintenance/backup-request",{"action":"prepare","mode":"fresh"},csrf)
 # A second tab shares the same authenticated PHP session; it must see the same command and cannot arm another.
 parallel=ctx.new_page();parallel.goto(origin+"/maintenance.html");expect(parallel.locator('#backup-retry')).to_be_visible(timeout=15000)
 assert api(ctx,"","maintenance/status",{},csrf)['backup_request']['id']==armed['id']
 api(ctx,"","maintenance/backup-request",{"action":"prepare","mode":"fresh"},csrf,status=409)
 check('backup command is shared across tabs and a racing prepare is rejected',True);parallel.close()
 # A disconnected status read and page reload must not erase the server-side command.
 page.route('**/api/maintenance/status',lambda route:route.abort('failed'))
 page.reload();expect(page.locator('#health-result')).to_contain_text('ناموفق بود',timeout=15000)
 page.unroute('**/api/maintenance/status');page.locator('#refresh-health').click();expect(page.locator('#backup-retry')).to_be_visible(timeout=15000)
 expect(page.locator('#backup button[type=submit]')).to_be_disabled();expect(page.locator('#offsite-form')).to_be_hidden()
 check('backup state survives failed status transport and reload without opening a duplicate request',api(ctx,"","maintenance/status",{},csrf)['backup_request']['id']==armed['id'])
 page.route('**/api/maintenance/status',lambda route:route.fulfill(status=200,json=prior))
 page.locator('#refresh-health').click();expect(page.locator('#health-result')).to_contain_text('ناموفق بود');expect(page.locator('#backup button[type=submit]')).to_be_disabled();expect(page.locator('#backup-received')).to_be_hidden()
 page.unroute('**/api/maintenance/status');page.locator('#refresh-health').click();expect(page.locator('#backup-retry')).to_be_enabled();expect(page.locator('#backup button[type=submit]')).to_be_disabled()
 api(ctx,"","maintenance/backup-request",{"action":"prepare","mode":"fresh"},csrf,status=409)
 page.once('dialog',lambda d:d.accept());page.locator('#backup-retry').click();expect(page.locator('#backup button[type=submit]')).to_be_enabled()
 backup(ctx,fields|{"backup_request":armed['id']},409)
 assert api(ctx,"","maintenance/status",{},csrf)['last_portable']==prior['last_portable']
 check('backup armed but not submitted: stale read cannot release lock; explicit retry fences late command',True)
 for k in ["username","password","backup_password"]:page.locator("[name='"+k+"']").fill(fields[k])
 # Verify the original destination policy and the actual native form request; do not log form data.
 expect(page.locator('meta[name=referrer]')).to_have_attribute('content','same-origin')
 with page.expect_download(timeout=60000) as downloaded:
  with page.expect_response(lambda response:response.request.method=='POST' and response.url.endswith('/api/maintenance/backup'),timeout=20000) as backup_response:
   page.locator("#backup button").click()
  rr=backup_response.value;check("soft navigation backup request preserves same-origin and succeeds",rr.request.header_value('origin')==origin and rr.status==200)
 archive=Path(os.environ["RUNNER_TEMP"])/"recovery-test.skb";downloaded.value.save_as(archive)
 check("browser streaming encrypted backup downloaded",archive.read_bytes()[:11]==b"SOKNA-SKB1\n")
 expect(page.locator('#backup [name=password]')).to_have_value('');expect(page.locator('#backup [name=backup_password]')).to_have_value('');expect(page.locator('#refresh-health')).to_be_visible();check("G02 native download clears local secrets only after submission and requests read-only receipt refresh",True)
 expect(page.locator('#backup button[type=submit]')).to_be_disabled();expect(page.locator('#offsite-form [name=offsite_username]')).to_have_value(fields['username']);expect(page.locator('#offsite-form [name=offsite_password]')).to_have_value('')
 page.locator('#refresh-health').click();expect(page.locator('#backup-received')).to_be_visible();expect(page.locator('#backup button[type=submit]')).to_be_disabled();expect(page.locator('#offsite-form')).to_be_hidden()
 actual_sha=hashlib.sha256(archive.read_bytes()).hexdigest();generated=api(ctx,"","maintenance/status",{},csrf)['backup_request'];assert generated['state']=='generated' and generated['receipt']['sha256']==actual_sha and generated['receipt']['bytes']==archive.stat().st_size
 api(ctx,"","maintenance/offsite",{"username":fields["username"],"password":fields["password"],"sha256":actual_sha,"confirmed":True},csrf,status=409)
 check("offsite attestation is blocked until exact generated receipt is acknowledged",True)
 expect(page.locator('#portable-info')).to_contain_text(actual_sha);expect(page.locator('#backup-request-file')).to_contain_text(downloaded.value.suggested_filename)
 page.locator('#backup-received').click();expect(page.locator('#refresh-health')).to_be_hidden();expect(page.locator('#backup button[type=submit]')).to_be_enabled();expect(page.locator('#offsite-form')).to_be_visible()
 closed=api(ctx,"","maintenance/status",{},csrf)['backup_request'];assert closed['id']==generated['id'] and closed['state']=='closed' and closed['outcome']=='received'
 check('backup duplicate submission locked until exact generated receipt and explicit local receipt acknowledgement; username only carried to attestation',True)
 pending=api(ctx,"","maintenance/backup-request",{"action":"prepare","mode":"fresh"},csrf)
 logged_out=api(ctx,"","logout",{},csrf);assert logged_out["authenticated"] is False and logged_out["csrf"]!=csrf
 anonymous=api(ctx,"","session");assert anonymous["authenticated"] is False and anonymous["csrf"]==logged_out["csrf"]
 relogin=api(ctx,"","login",{"username":fields["username"],"password":fields["password"]},anonymous["csrf"]);csrf=relogin["csrf"];fields["csrf"]=csrf
 after_login=api(ctx,"","maintenance/status",{},csrf);assert after_login["backup_request"] is None
 api(ctx,"","maintenance/backup-request",{"action":"received","id":pending["id"]},csrf,status=409)
 api(ctx,"","maintenance/offsite",{"username":fields["username"],"password":fields["password"],"sha256":actual_sha,"confirmed":True},csrf,status=409)
 check("logout rotates the manager session; old backup command and receipt cannot be acknowledged or attested",True)
 page.goto(origin+"/maintenance.html");expect(page.locator("#backup")).to_be_visible()
 cut=api(ctx,"","maintenance/backup-request",{"action":"prepare","mode":"fresh"},csrf);page.reload();expect(page.locator("#backup-retry")).to_be_visible(timeout=15000)
 cdp=ctx.new_cdp_session(page);cdp.send("Network.enable");cdp.send("Network.emulateNetworkConditions",{"offline":False,"latency":100,"downloadThroughput":131072,"uploadThroughput":131072,"connectionType":"cellular2g"})
 try:
  partial=page.evaluate("""async f=>{const controller=new AbortController();const response=await fetch('api/maintenance/backup',{method:'POST',credentials:'same-origin',cache:'no-store',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:new URLSearchParams(f),signal:controller.signal});const length=Number(response.headers.get('content-length')||0),reader=response.body.getReader(),first=await reader.read(),bytes=first.value?.byteLength||0;controller.abort();try{await reader.cancel();}catch{}return {status:response.status,length,bytes,sha:response.headers.get('x-backup-sha256')};}""",{"csrf":csrf,"username":fields["username"],"password":fields["password"],"backup_password":pw,"mode":"fresh","backup_request":cut["id"]})
 finally:
  cdp.send("Network.emulateNetworkConditions",{"offline":False,"latency":0,"downloadThroughput":-1,"uploadThroughput":-1,"connectionType":"wifi"});cdp.detach()
 assert partial["status"]==200 and partial["length"]>100000 and 0<partial["bytes"]<partial["length"] and re.fullmatch(r"[a-f0-9]{64}",partial["sha"])
 cut_state=api(ctx,"","maintenance/status",{},csrf)["backup_request"];assert cut_state["state"]=="generated" and cut_state["receipt"]["sha256"]==partial["sha"] and cut_state["receipt"]["bytes"]==partial["length"]
 api(ctx,"","maintenance/offsite",{"username":fields["username"],"password":fields["password"],"sha256":partial["sha"],"confirmed":True},csrf,status=409)
 page.reload();expect(page.locator("#backup-received")).to_be_visible(timeout=15000);expect(page.locator("#offsite-form")).to_be_hidden();expect(page.locator("#backup-retry")).to_be_visible()
 page.once("dialog",lambda d:d.accept());page.locator("#backup-retry").click();expect(page.locator("#backup button[type=submit]")).to_be_enabled()
 retried=api(ctx,"","maintenance/status",{},csrf)["backup_request"];assert retried["id"]==cut["id"] and retried["state"]=="closed" and retried["outcome"]=="retry"
 backup(ctx,fields|{"backup_request":cut["id"]},409)
 api(ctx,"","maintenance/offsite",{"username":fields["username"],"password":fields["password"],"sha256":partial["sha"],"confirmed":True},csrf,status=409)
 check("real browser stream abort preserves generated-not-received state, blocks offsite, and explicit retry fences late request",True)
 for k in ["username","password","backup_password"]:page.locator("[name='"+k+"']").fill(fields[k])
 with page.expect_download(timeout=60000) as retried_download:
  with page.expect_response(lambda response:response.request.method=='POST' and response.url.endswith('/api/maintenance/backup'),timeout=20000) as retried_response:
   page.locator("#backup button").click()
 rr= retried_response.value;check("explicit retry after interrupted stream starts a fresh authorized download",rr.status==200 and rr.request.header_value('origin')==origin)
 retry_archive=Path(os.environ["RUNNER_TEMP"])/"recovery-retry.skb";retried_download.value.save_as(retry_archive)
 retry_sha=hashlib.sha256(retry_archive.read_bytes()).hexdigest();assert retry_archive.read_bytes()[:11]==b"SOKNA-SKB1\\n"
 page.locator("#refresh-health").click();expect(page.locator("#backup-received")).to_be_visible(timeout=15000)
 retry_generated=api(ctx,"","maintenance/status",{},csrf)["backup_request"];assert retry_generated["state"]=="generated" and retry_generated["receipt"]["sha256"]==retry_sha and retry_generated["receipt"]["bytes"]==retry_archive.stat().st_size
 page.locator("#backup-received").click();expect(page.locator("#offsite-form")).to_be_visible()
 retry_closed=api(ctx,"","maintenance/status",{},csrf)["backup_request"];assert retry_closed["id"]==retry_generated["id"] and retry_closed["state"]=="closed" and retry_closed["outcome"]=="received"
 check("successful retry after real stream interruption has exact SHA and separate explicit receipt acknowledgement",True)
 d=cfg["/restore-test"]["form"];prefix="/restore-test"
 api(ctx,prefix,"session",status=503)
 params={k:d[k] for k in ["token","db_host","db_port","db_name","db_user","db_password"]};params["backup_password"]=pw
 def restore_request(values,expected):
  r=ctx.request.post(origin+prefix+"/restore.php",multipart=values|{"archive":{"name":"recovery.skb","mimeType":"application/octet-stream","buffer":archive.read_bytes()}},headers={"Origin":origin})
  assert r.status==expected,(r.status,r.text()[:200])
  return r.text()
 restore_request(params|{"backup_password":"wrong archive phrase 1405!"},400)
 api(ctx,prefix,"session",status=503)
 check("wrong backup password leaves target unpublished",True)
 check("restore refuses populated database","database_not_empty" in restore_request(params|{"db_name":"sokna_nonempty_qa"},400))
 page.goto(origin+prefix+"/install.php");page.get_by_role("link",name="بازیابی پشتیبان در نصب مستقل").click()
 for k,val in params.items():page.locator("[name='"+k+"']").fill(val)
 page.locator("[name='archive']").set_input_files(archive)
 page.locator("form button").click();page.wait_for_load_state("domcontentloaded")
 if page.locator("#error").count():raise AssertionError("restore: "+page.locator("#error").inner_text())
 expect(page.locator("#restored")).to_be_visible(timeout=60000)
 check("fresh restore through browser succeeds",True)
 check("restore cannot repeat or overwrite published instance","already_installed" in restore_request(params,409))
 s=api(ctx,prefix,"session");check("restored session requires login",not s["authenticated"])
 csrf2=api(ctx,prefix,"login",{"username":b["admin_user"],"password":b["admin_password"]},s["csrf"])["csrf"]
 recovered=api(ctx,prefix,"ticket/retrieve",{"event":event,"reservation":res},csrf2)
 check("restored historical ticket and logo exactly match source",recovered==ticket)
 r2=api(ctx,prefix,"report/summary",{"event":event},csrf2)
 check("restored finance and participant counts match",r2["finance"]==report["finance"] and r2["confirmed_people"]==2)
 check("source and unrelated installation preserved",api(ctx,"","ticket/retrieve",{"event":event,"reservation":res},csrf)==ticket and api(ctx,"/events-test","public/brand")["display_name"]=="QA sub")
 # Additional boundary cases run only on the already independent disposable restored installation.
 # No reset/bypass of the manager's five-attempt window; the source's remaining budget is unchanged.
 negative=ctx.new_page();negative.goto(origin+prefix+"/maintenance.html");expect(negative.locator('#backup button[type=submit]')).to_be_enabled()
 def restored_status():return api(ctx,prefix,"maintenance/status",{},csrf2)
 def fill_backup(password):
  negative.locator('#backup [name=username]').fill(b['admin_user']);negative.locator('#backup [name=password]').fill(password);negative.locator('#backup [name=backup_password]').fill(pw)
 def finish_retry():
  negative.once('dialog',lambda d:d.accept());negative.locator('#backup-retry').click();expect(negative.locator('#backup button[type=submit]')).to_be_enabled()
 old=restored_status()['last_portable'];fill_backup('wrong password')
 with negative.expect_response(lambda response:response.request.method=='POST' and response.url.endswith('/api/maintenance/backup'),timeout=20000) as rejected:
  negative.locator('#backup button[type=submit]').click()
 assert rejected.value.status==303
 expect(negative.locator('#backup-request-note')).to_contain_text('درخواست پذیرفته نشد');assert restored_status()['backup_request']['state']=='rejected' and restored_status()['last_portable']==old
 expect(negative.locator('#offsite-form')).to_be_hidden();expect(negative.locator('#backup-received')).to_be_hidden();finish_retry()
 check('backup browser rejected manager password returns to exact rejected request without claiming old receipt',True)
 # The relay receives the actual generated attachment and loses the response before the browser obtains it.
 # Only synthetic backup bytes are read here by the QA fixture, not by product JS.
 lost=[]
 def lose_attachment(route):
  response=route.fetch(max_redirects=0);assert response.status==200
  digest=hashlib.sha256(response.body()).hexdigest();assert response.headers['x-backup-sha256']==digest
  lost.append(digest);route.abort('failed')
 negative.route('**/api/maintenance/backup',lose_attachment);fill_backup(b['admin_password']);negative.locator('#backup button[type=submit]').click()
 # Navigate back if the browser displays its navigation-error page; the same session owns the command.
 for _ in range(100):
  if lost:break
  negative.wait_for_timeout(100)
 assert len(lost)==1
 negative.unroute('**/api/maintenance/backup');negative.goto(origin+prefix+"/maintenance.html")
 expect(negative.locator('#backup-received')).to_be_visible();expect(negative.locator('#offsite-form')).to_be_hidden();expect(negative.locator('#backup button[type=submit]')).to_be_disabled()
 current=restored_status();assert current['backup_request']['state']=='generated' and current['backup_request']['receipt']['sha256']==lost[0] and current['offsite_confirmation'] is None
 finish_retry();assert restored_status()['backup_request']['outcome']=='retry';expect(negative.locator('#offsite-form')).to_be_hidden()
 check('backup actual generated attachment lost before browser receipt; no offsite assertion and explicit retry',True)
 fill_backup(b['admin_password'])
 with negative.expect_download(timeout=60000) as retry_download:negative.locator('#backup button[type=submit]').click()
 retry_bytes=Path(retry_download.value.path()).read_bytes();retry_sha=hashlib.sha256(retry_bytes).hexdigest();assert retry_sha!=lost[0] and retry_bytes[:11]==b'SOKNA-SKB1\n'
 negative.locator('#refresh-health').click();expect(negative.locator('#backup-received')).to_be_visible();assert restored_status()['backup_request']['receipt']['sha256']==retry_sha
 negative.locator('#backup-received').click();expect(negative.locator('#backup button[type=submit]')).to_be_enabled();expect(negative.locator('#offsite-form')).to_be_visible();assert restored_status()['offsite_confirmation'] is None
 check('backup retry after lost attachment produces one distinct exact received archive, not offsite proof',True);negative.close()
 # Real source cookie changes from manager to restricted reader without a new admin login.
 # This runs after all source mutations and the independent restore checks.
 brand_page=ctx.new_page();brand_page.goto(origin+"/brand.html");expect(brand_page.locator('#brand-form')).to_be_visible();brand_page.wait_for_function("window.SoknaPage.current().state()==='ready'")
 brand_page.locator('#brand-name').fill('Synthetic private draft');
 old=api(ctx,"","session");anon=api(ctx,"","logout",{},old['csrf']);check("G01 source logout rotates real session",not anon['authenticated'] and anon['csrf']!=old['csrf'])
 signed=api(ctx,"","login",{"username":"qa-recovery-viewer","password":viewerpass},anon['csrf']);check("G01 different real account has a new session",signed['authenticated'] and signed['csrf']!=old['csrf'])
 brand_page.bring_to_front();brand_page.evaluate("document.dispatchEvent(new Event('visibilitychange'))");expect(brand_page.locator('#brand-form')).to_have_count(0);expect(brand_page.locator('.product-nav-link[aria-label="هویت سامانه"]')).to_be_hidden();expect(brand_page.locator('.product-nav-link[aria-label="نگهداری"]')).to_be_hidden();check("G01 account switch removes prior manager DOM and navigation",brand_page.get_by_text('Synthetic private draft').count()==0)
 brand_page.goto(origin+"/brand.html");expect(brand_page.locator('#brand-form')).to_be_hidden();check("G01 restricted direct brand access remains denied",not api(ctx,"","session")['brand_settings']);brand_page.close()
 archive.unlink()
 # IAM-03: use the already installed independent Legacy subdirectory only.
 # The Anchored subdirectory is reserved for its existing payment-migration fixture.
 # Exactly five manager reauthentications (create, password, role, disable, reenable).
 if cfg["/events-test"]["expected_release"]["sequence"] is None:
  prefix="/events-test";sub=cfg[prefix]["form"];sc=api(ctx,prefix,"session")["csrf"]
  eid=str(uuid.uuid4());start=datetime.now(ZoneInfo("Asia/Tehran"))+timedelta(days=3)
  api(ctx,prefix,"manage/save",dict(e,id=eid,title="QA lifecycle",slug="qa-lifecycle",starts_at=start.strftime("%Y-%m-%dT%H:%M"),ends_at=(start+timedelta(hours=2)).strftime("%Y-%m-%dT%H:%M")),sc)
  for version,action in [(1,"schedule"),(2,"open")]:api(ctx,prefix,"manage/action",{"id":eid,"version":version,"action":action},sc)
  roles={r["name"]:r["id"] for r in api(ctx,prefix,"iam/lifecycle/list",{},sc)["roles"]}
  username="qa-lifecycle-browser";initial=secrets.token_hex(20);rotated=secrets.token_hex(20);renewed=secrets.token_hex(20)
  manager=ctx.new_page();manager.goto(origin+prefix+"/users.html");expect(manager.locator("#work")).to_be_visible()
  evidence=Path(os.environ["RUNNER_TEMP"])/"iam-lifecycle-visual";evidence.mkdir(exist_ok=True)
  def shot_iam(label):
   for width in (390,1440):
    manager.set_viewport_size({"width":width,"height":844 if width==390 else 1000})
    assert manager.evaluate("document.documentElement.scrollWidth<=innerWidth+1")
    manager.screenshot(path=str(evidence/(label+"-"+str(width)+".png")),animations="disabled")
   manager.set_viewport_size({"width":390,"height":844})
  def submit(expected):
   search_before=manager.locator("#search").input_value();status_before=manager.locator("#status").input_value()
   manager.locator("#manager-name").fill(sub["admin_user"]);manager.locator("#manager-pass").fill(sub["admin_password"]);manager.locator("#submit").click()
   expect(manager.locator("#editor")).to_be_hidden();expect(manager.locator("#note")).to_contain_text("ثبت قطعی تغییر حساب؛ "+expected)
   expect(manager.locator("#note")).to_contain_text(username)
   expect(manager.locator("#search")).to_have_value(search_before);expect(manager.locator("#status")).to_have_value(status_before)
   expect(manager.locator("#rows article").filter(has_text=username)).to_be_focused()
   expect(manager.locator("#new-pass")).to_have_value("");expect(manager.locator("#manager-pass")).to_have_value("")
  def account():
   return next(u for u in api(ctx,prefix,"iam/lifecycle/list",{},sc)["users"] if u["username"]==username)
  contexts=[]
  def signed(password,screen,cap):
   child=browser.new_context(ignore_https_errors=True,viewport={"width":390,"height":844});contexts.append(child)
   cp=child.new_page();cp.goto(origin+prefix+"/"+screen);expect(cp.locator("#login")).to_be_visible()
   cp.locator("#username").fill(username);cp.locator("#password").fill(password);cp.locator("#login button").click();expect(cp.locator("#work")).to_be_visible()
   session=api(child,prefix,"session");assert session["authenticated"] and session[cap] and not session["staff_lifecycle"];return child,cp,session
  def revoked(prior,route):
   child,cp,s=prior
   api(child,prefix,route,{},s["csrf"],status=401)
   assert not api(child,prefix,"session")["authenticated"]
   cp.reload();expect(cp.locator("#login")).to_be_visible();expect(cp.locator("#work")).to_be_hidden()
  try:
   manager.locator("#add").click();manager.locator("#new-name").fill(username);manager.locator("#new-pass").fill(initial)
   manager.locator("#role").select_option(roles["stage-admission"]);manager.locator("#scopes input").check();submit("حساب ایجاد شد");manager.locator("#search").fill(username)
   row=manager.locator("#rows article").filter(has_text=username);expect(row).to_have_count(1);assert account()["epoch"]=="1"
   first=signed(initial,"staff.html","nav_admission");second=signed(initial,"staff.html","nav_admission")
   row.get_by_role("button",name="تغییر رمز",exact=True).click();shot_iam("password-before")
   manager.locator("#new-pass").fill(rotated);submit("رمز حساب تغییر کرد");assert account()["epoch"]=="2";shot_iam("password-confirmed")
   revoked(first,"staff/events");revoked(second,"staff/events")
   third=signed(rotated,"staff.html","nav_admission")
   check("IAM-03 actual password change revokes two independent previous browser sessions",True)
   row.get_by_role("button",name="نقش و رویدادها",exact=True).click();shot_iam("role-before")
   manager.locator("#role").select_option(roles["stage-report-reader"]);submit("نقش و رویدادهای مجاز تغییر کردند")
   assert account()["epoch"]=="3" and account()["roles"]==["stage-report-reader"] and account()["event_ids"]==[eid]
   revoked(third,"staff/events");fourth=signed(rotated,"reports.html","nav_reports");assert not fourth[2]["nav_admission"]
   assert api(fourth[0],prefix,"report/summary",{"event":eid},fourth[2]["csrf"])["finance"] is None
   assert api(fourth[0],prefix,"staff/events",{},fourth[2]["csrf"])=={"events":[]}
   api(fourth[0],prefix,"qr/preview",{"event":eid,"token":"a"*64},fourth[2]["csrf"],status=403)
   check("IAM-03 actual role change revokes old session and grants only report scope",True);shot_iam("role-confirmed")
   row.get_by_role("button",name="غیرفعال‌کردن",exact=True).click();shot_iam("disable-before");submit("حساب غیرفعال شد")
   assert account()["epoch"]=="4" and not account()["enabled"];revoked(fourth,"report/summary");shot_iam("disabled")
   row.get_by_role("button",name="فعال‌سازی مجدد",exact=True).click();shot_iam("reenable-before")
   manager.locator("#new-pass").fill(renewed);submit("حساب دوباره فعال شد")
   assert account()["epoch"]=="5" and account()["enabled"];fifth=signed(renewed,"reports.html","nav_reports")
   assert all(not api(old[0],prefix,"session")["authenticated"] for old in (first,second,third,fourth))
   check("IAM-03 actual disable and reenable never revive previous sessions",True);shot_iam("reenabled")
  finally:
   for child in contexts:child.close()
   manager.close()
 browser.close()
print("FIRST_USE_WEB_QA_PASS; NOT PRODUCTION")
