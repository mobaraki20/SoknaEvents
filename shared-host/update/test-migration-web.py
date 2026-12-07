import json,os,subprocess
from pathlib import Path
from playwright.sync_api import sync_playwright,expect
temp=Path(os.environ["RUNNER_TEMP"]);cfg=json.loads((temp/"install-browser.json").read_text())
origin="https://localhost:8443";root="/var/lib/sokna-first-root";key=(temp/"root-package/update-recovery-key.txt").read_text();pkg=temp/"signed-migration.zip";b=cfg[""]["form"]
def check(label,ok):
 if not ok:raise AssertionError(label)
 print("PASS",label,flush=True)
with sync_playwright() as p:
 browser=p.chromium.launch(headless=True);ctx=browser.new_context(ignore_https_errors=True)
 page=ctx.new_page()
 def control(action,status=200,file=None):
  fields={"action":action,"recovery_key":key}
  if file:fields["archive"]={"name":"migration.zip","mimeType":"application/zip","buffer":file.read_bytes()}
  r=ctx.request.post(origin+"/update.php",multipart=fields,headers={"Origin":origin})
  assert r.status==status,(r.status,r.text()[:300])
  return r
 def act(action,file=None):
  page.goto(origin+"/update.php");page.locator("[name='recovery_key']").fill(key)
  selector=page.locator("[name='action']")
  if action=="status" and file is None:
   expect(selector).to_have_value("status")
  else:
   if not selector.is_visible():page.locator("#advanced-actions > summary").click()
   expect(selector).to_be_visible();selector.select_option(action)
  if file:page.locator("[name='archive']").set_input_files(file)
  page.locator("form button").click();page.wait_for_load_state("domcontentloaded")
  if page.locator("#error").count():raise AssertionError("control: "+page.locator("#error").inner_text())
  expect(page.locator("#result")).to_be_visible(timeout=60000)
  return json.loads(page.locator("#result").get_attribute("data-state"))
 def api(name,body=None,csrf=None):
  r=ctx.request.get(origin+"/api/"+name) if body is None else ctx.request.post(origin+"/api/"+name,data=body,headers={"Origin":origin,"X-CSRF-Token":csrf or "","Content-Type":"application/json"})
  assert r.ok,(name,r.status,r.text()[:200]);return r.json()
 s=api("session");csrf=api("login",{"username":b["admin_user"],"password":b["admin_password"]},s["csrf"])["csrf"]
 # Use exact IDs from the earlier successful synthetic first-use transaction.
 event,res=json.loads((temp/"migration-ids.json").read_text())
 ticket=api("ticket/retrieve",{"event":event,"reservation":res},csrf);report=api("report/summary",{"event":event},csrf)
 check("signed migration stages while source runtime remains available",act("stage",pkg)["phase"]=="staged" and api("session")["authenticated"])
 st=act("prepare");check("real pre-DDL recovery point recorded and runtime blocked",st["migration_phase"]=="checkpoint" and st["migration_next"]==0 and st["recovery_recorded"] and ctx.request.get(origin+"/api/session").status==503)
 control("probe",400);check("publication refused before all DDL steps",True)
 st=act("migrate");check("first actual DDL step durably checkpointed",st["migration_next"]==1 and st["migration_phase"]=="checkpoint")
 expect(page.locator("#phase-title")).to_have_text("تغییر ساختار دیتابیس")
 control("rollback",400);check("old code rollback blocked after actual DDL",True)
 st=act("migrate");check("second actual DDL step complete but API still blocked",st["migration_phase"]=="schema_complete" and ctx.request.get(origin+"/api/session").status==503)
 # Simulate crash after config schema publication but before pointer/journal closure.
 subprocess.run(["sudo","-u","www-data","python","-c","import json,os;from pathlib import Path;r=Path('/var/lib/sokna-first-root');p=r/'config.json';d=json.loads(p.read_text());d['schema']=json.loads((r/'migration-journal.json').read_text())['to'];t=r/'qa-config-temp';t.write_text(json.dumps(d));t.chmod(0o600);os.replace(t,p)"],check=True)
 check("partially published config cannot reopen old runtime",ctx.request.get(origin+"/api/session").status==503)
 st=act("probe");check("coordinated publication resumes after config-only interruption",st["current"]=="qa-migration-three" and st["phase"]=="ready" and st["previous"] is None and st["migration_phase"] is None)
 check("runtime serves original ticket and historical image after migration",api("ticket/retrieve",{"event":event,"reservation":res},csrf)==ticket)
 after=api("report/summary",{"event":event},csrf);check("financial report and counts preserved after actual migration",after["finance"]==report["finance"] and after["confirmed_people"]==report["confirmed_people"])
 control("rollback",400);check("old schema code never eligible after migration publication",True)
 control("stage",400,pkg);check("signed migration replay rejected",True)
 check("other installations remain independent",ctx.request.get(origin+"/events-test/api/public/events").status==200)
 # Current schema backup and subsequent portable export must not select old automatic snapshots.
 page.goto(origin+"/maintenance.html");expect(page.locator("#health")).not_to_be_empty();expect(page.locator("#auto-option")).to_be_disabled()
 check("old-schema automatic export not falsely available",True)
 subprocess.run(["sudo","-u","www-data","php8.3",root+"/control/worker.php"],check=True)
 page.reload();expect(page.locator("#auto-option")).to_be_enabled()
 page.locator("[name='mode']").select_option("automatic")
 page.locator("[name='username']").fill(b["admin_user"]);page.locator("[name='password']").fill(b["admin_password"]);page.locator("[name='backup_password']").fill("Synthetic migrated portable archive 1405!")
 with page.expect_download(timeout=60000) as dl:page.locator("#backup button").click()
 dl.value.save_as(temp/"migrated-export.skb")
 check("post-migration worker and portable download use current schema", (temp/"migrated-export.skb").read_bytes()[:11]==b"SOKNA-SKB1\n")
 browser.close()
