import json,os,hashlib,subprocess
from pathlib import Path
from playwright.sync_api import sync_playwright,expect,TimeoutError as PlaywrightTimeoutError
cfg=json.loads(Path(os.environ["INSTALL_QA_CONFIG"]).read_text())[""]["form"]
origin="https://localhost:8443"
with sync_playwright() as p:
 browser=p.chromium.launch(headless=True)
 ctx=browser.new_context(ignore_https_errors=True,accept_downloads=True)
 s=ctx.request.get(origin+"/api/session").json()
 login=ctx.request.post(origin+"/api/login",headers={"Origin":origin,"X-CSRF-Token":s["csrf"],"Content-Type":"application/json"},data={"username":cfg["admin_user"],"password":cfg["admin_password"]})
 assert login.ok
 csrf=login.json()["csrf"]
 r=ctx.request.post(origin+"/api/maintenance/status",headers={"Origin":origin,"X-CSRF-Token":csrf,"Content-Type":"application/json"},data={})
 assert r.ok
 h=r.json();assert h["worker_active"] and h["worker_status"]=="not_due" and h["automatic_export_available"] and h["count"]==4 and h["offsite_due"]
 def advance_reauth_window():
  # Synthetic CI fixture only: isolate the five-minute manager reauthentication window.
  # The application limit is never disabled or relaxed.
  assert os.environ.get("GITHUB_ACTIONS")=="true"
  subprocess.run(["sudo","-u","www-data","php8.3","-r",r'''
   $root="/var/lib/sokna-first-root";require $root."/core/TransactionCore.php";require $root."/core/Installer.php";
   $i=new \SoknaEvents\Install\Installer($root);$cfg=$i->readPrivate("config.json");$p=$i::connect($cfg["db"]);
   if($p->query("SELECT DATABASE()")->fetchColumn()!=="sokna_shared_qa")throw new RuntimeException("QA database required");
   $p->exec("UPDATE iam_reauth_window SET opened_at=UTC_TIMESTAMP(6)-INTERVAL 6 MINUTE");
  '''],check=True)
 advance_reauth_window()
 print("PASS QA reauthentication window isolated before automatic backup export",flush=True)
 page=ctx.new_page();page.goto(origin+"/maintenance.html")
 expect(page.locator("#health")).not_to_be_empty();expect(page.locator("#auto-option")).to_be_enabled()
 page.locator("[name='mode']").select_option("automatic")
 page.locator("[name='username']").fill(cfg["admin_user"]);page.locator("[name='password']").fill(cfg["admin_password"])
 page.locator("[name='backup_password']").fill("Independent portable QA archive phrase!")
 expect(page.locator("#backup button[type=submit]")).to_be_enabled(timeout=15000)
 backup_trace={}
 def backup_response(response):
  if response.request.method=="POST" and response.url.endswith("/api/maintenance/backup"):
   backup_trace.update({"status":response.status,"content_type":response.headers.get("content-type",""),"attachment":response.headers.get("content-disposition","").startswith("attachment;")})
 page.on("response",backup_response)
 try:
  with page.expect_response(lambda response:response.request.method=="POST" and response.url.endswith("/api/maintenance/backup"),timeout=20000) as backup_response_info:
   with page.expect_download(timeout=60000) as downloaded:
    page.locator("#backup button[type=submit]").click()
  response=backup_response_info.value
  assert response.status==200 and backup_trace.get("attachment"),("automatic backup response",response.status,backup_trace)
  archive=Path(os.environ["RUNNER_TEMP"])/"automatic-export.skb";downloaded.value.save_as(archive)
 except PlaywrightTimeoutError:
  diagnostic={"http_status":backup_trace.get("status"),"content_type":backup_trace.get("content_type"),"attachment":backup_trace.get("attachment"),"submit_enabled":page.locator("#backup button[type=submit]").is_enabled(),"note":page.locator("#backup-request-note").inner_text()[:240]}
  try:
   state=ctx.request.post(origin+"/api/maintenance/status",headers={"Origin":origin,"X-CSRF-Token":csrf,"Content-Type":"application/json"},data={},timeout=5000)
   if state.ok:
    h=state.json();c=h.get("backup_request")
    diagnostic.update({"command_state":c.get("state") if isinstance(c,dict) else None,"command_mode":c.get("mode") if isinstance(c,dict) else None,"receipt_present":bool(c.get("receipt")) if isinstance(c,dict) else False,"worker_status":h.get("worker_status"),"automatic_export_available":h.get("automatic_export_available")})
   else:diagnostic["status_http"]=state.status
  except Exception:diagnostic["status_read"]="failed"
  print("automatic backup browser diagnostic",json.dumps(diagnostic,ensure_ascii=False),flush=True)
  raise
 finally:page.remove_listener("response",backup_response)

 assert archive.read_bytes()[:11]==b"SOKNA-SKB1\n"
 print("PASS manager downloads automatic snapshot rewrapped with independent password",flush=True)
 def post(path,body,token=csrf,context=ctx):
  return context.request.post(origin+"/api/maintenance/"+path,headers={"Origin":origin,"X-CSRF-Token":token,"Content-Type":"application/json"},data=body)
 sha=hashlib.sha256(archive.read_bytes()).hexdigest()
 fields={"username":cfg["admin_user"],"password":cfg["admin_password"],"sha256":sha,"confirmed":True}
 assert post("offsite",fields).status==409
 print("PASS offsite attestation is denied until the exact generated receipt is explicitly acknowledged",flush=True)
 h=post("status",{}).json()
 assert h["offsite_due"] and h["offsite_confirmation"] is None and h["last_portable"]["sha256"]==sha
 expect(page.locator('#refresh-health')).to_be_visible();page.locator('#refresh-health').click();expect(page.locator('#backup-received')).to_be_visible();expect(page.locator('#offsite-form')).to_be_hidden()
 assert h['backup_request']['state']=='generated' and h['backup_request']['receipt']['sha256']==sha
 page.locator('#backup-received').click();expect(page.locator('#offsite-form')).to_be_visible();expect(page.locator('#refresh-health')).to_be_hidden()
 assert post('status',{}).json()['backup_request']['outcome']=='received'
 print("PASS generated portable receipt matches downloaded bytes but is not offsite proof",flush=True)
 assert post("offsite",fields|{"confirmed":False}).status==400
 assert post("offsite",fields,token="bad").status==403
 assert post("offsite",fields|{"sha256":"0"*64}).status==409
 for attempt in range(4):
  assert post("offsite",fields|{"password":"wrong password"}).status==403,("reauth invalid-password attempt",attempt+1)
 assert post("offsite",fields|{"password":"wrong password"}).status==429
 assert post("status",{}).json()["offsite_confirmation"] is None
 advance_reauth_window()
 assert post("offsite",fields|{"password":"wrong password"}).status==403
 assert post("status",{}).json()["offsite_confirmation"] is None
 print("PASS offsite confirmation requires explicit consent, CSRF, matching receipt and manager reauthentication",flush=True)
 # Use the actual Persian management form.
 # Observe the actual responses of this installed reload, not a second health request.
 health_paths={"/api/release","/api/maintenance/routine-bootstrap","/api/maintenance/status"}
 health_trace=[]
 def health_response(response):
  from urllib.parse import urlsplit
  path=urlsplit(response.url).path
  if path in health_paths:health_trace.append({"path":path,"method":response.request.method,"status":response.status})
 def health_failed(request):
  from urllib.parse import urlsplit
  path=urlsplit(request.url).path
  if path in health_paths:health_trace.append({"path":path,"method":request.method,"status":"transport_failure"})
 page.on("response",health_response);page.on("requestfailed",health_failed)
 try:
  page.reload();expect(page.locator("#portable-info")).to_contain_text(sha);expect(page.locator("#refresh-health")).to_be_hidden()
 finally:
  # No response body, cookie, credential, CSRF, identifier, or filesystem path in diagnostics.
  print("worker reload health observation",json.dumps({"responses":health_trace,"retry_visible":page.locator("#refresh-health").is_visible(),"routine_visible":page.locator("#routine-link").is_visible(),"release_details_visible":page.locator("#build-details").is_visible()}),flush=True)
  page.remove_listener("response",health_response);page.remove_listener("requestfailed",health_failed)
 expect(page.locator("#refresh-health")).to_be_hidden()
 expect(page.locator("#refresh-health")).to_be_enabled(timeout=15000)
 expect(page.locator("#offsite-form button")).to_be_enabled(timeout=15000)
 page.locator("#offsite-form [name='offsite_username']").fill(cfg["admin_user"])
 page.locator("#offsite-form [name='offsite_password']").fill(cfg["admin_password"])
 page.locator("#offsite-form [name='confirmed']").check()
 with page.expect_response(lambda response:response.request.method=="POST" and response.url.endswith("/api/maintenance/offsite"),timeout=20000) as offsite_response:
  page.locator("#offsite-form button").click()
 response=offsite_response.value
 assert response.status==200,("offsite confirmation HTTP",response.status)
 receipt=response.json()
 assert receipt.get("confirmed") is True and receipt.get("sha256")==sha
 expect(page.locator("#offsite-result")).to_contain_text("اظهار نگهداری این نسخه ثبت شد",timeout=20000)
 h=post("status",{}).json();assert not h["offsite_due"] and h["offsite_confirmation"]["sha256"]==sha and h["offsite_confirmation"]["created_at"]==h["last_portable"]["created_at"]
 print("PASS explicit browser attestation persists exact snapshot time and checksum",flush=True)
 page.reload();expect(page.locator("#offsite-info")).to_contain_text("آخرین تأیید مدیر")
 print("PASS attestation visible after page reload",flush=True)
 browser.close()
