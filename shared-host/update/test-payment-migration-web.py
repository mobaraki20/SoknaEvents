import json,os,subprocess,secrets,uuid
from datetime import datetime,timedelta
from zoneinfo import ZoneInfo
from pathlib import Path
from playwright.sync_api import sync_playwright,expect
temp=Path(os.environ["RUNNER_TEMP"]);cfg=json.loads((temp/"install-browser.json").read_text())
origin="https://localhost:8443";src="/events-test";root="/var/lib/sokna-first-sub";key=(temp/"sub-package/update-recovery-key.txt").read_text()
pkg=temp/"signed-payment-migration.zip";b=cfg[src]["form"];pw="Synthetic payment migration recovery 1405!"
def check(n,v):
 if not v:raise AssertionError(n)
 print("PASS",n,flush=True)
with sync_playwright() as p:
 browser=p.chromium.launch(headless=True);ctx=browser.new_context(ignore_https_errors=True,accept_downloads=True);page=ctx.new_page()
 def api(prefix,name,body=None,csrf=None):
  r=ctx.request.get(origin+prefix+"/api/"+name) if body is None else ctx.request.post(origin+prefix+"/api/"+name,data=body,headers={"Origin":origin,"X-CSRF-Token":csrf or "","Content-Type":"application/json"})
  assert r.ok,(name,r.status,r.text()[:150]);return r.json()
 def control(action,status=200,file=None):
  fields={"action":action,"recovery_key":key}
  if file:fields["archive"]={"name":"migration.zip","mimeType":"application/zip","buffer":file.read_bytes()}
  r=ctx.request.post(origin+src+"/update.php",multipart=fields,headers={"Origin":origin})
  assert r.status==status,(action,r.status,r.text()[:300])
 def act(action,file=None):
  page.goto(origin+src+"/update.php");page.locator("[name='recovery_key']").fill(key)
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
 clean="/payment-clean-test";d=cfg[clean]["form"]
 page.goto(origin+clean+"/install.php")
 for k,v in d.items():page.locator("[name='"+k+"']").fill(v)
 page.locator("form button").click();page.wait_for_load_state("domcontentloaded")
 if page.locator("#error").count():raise AssertionError("installer: "+page.locator("#error").inner_text())
 expect(page.locator("#installed")).to_be_visible(timeout=60000)
 check("27-table frozen ZIP installs through browser",api(clean,"public/brand")["display_name"]==d["brand"])
 check("installed customer endpoint remains closed without authorized provider configuration",ctx.request.get(origin+clean+"/api/customer/session").status==404)
 check("installed customer private storage exists",subprocess.run(["sudo","test","-f","/var/lib/sokna-first-payment-clean/customer/otp/challenges.json"]).returncode==0)
 s=api(src,"session");csrf=api(src,"login",{"username":b["admin_user"],"password":b["admin_password"]},s["csrf"])["csrf"]
 event=str(uuid.uuid4());start=datetime.now(ZoneInfo("Asia/Tehran"))+timedelta(days=2)
 api(src,"manage/save",{"id":event,"version":0,"title":"QA payment migration","venue":"Synthetic","starts_at":start.strftime("%Y-%m-%dT%H:%M"),"ends_at":(start+timedelta(hours=2)).strftime("%Y-%m-%dT%H:%M"),"capacity":10,"slug":"payment-migration-qa","summary":"Synthetic","price_irr":"125000"},csrf)
 api(src,"manage/action",{"id":event,"version":1,"action":"schedule"},csrf);api(src,"manage/action",{"id":event,"version":2,"action":"open"},csrf)
 cat=api(src,"registration/catalog",{"event":event},csrf)
 h=api(src,"hold",{"event":event,"type":cat["types"][0]["id"],"first":"QA","last":"Historic","phone":None,"source":"in_person","quantity":2,"key":secrets.token_hex(16)},csrf);res=h["reservation_id"]
 api(src,"confirm",{"event":event,"reservation":res,"amount_irr":"250000","method":"cash","reference":None,"key":secrets.token_hex(16)},csrf)
 ticket=api(src,"ticket/retrieve",{"event":event,"reservation":res},csrf);report=api(src,"report/summary",{"event":event},csrf)
 check("signed 27-table upgrade stages while legacy runtime remains available",act("stage",pkg)["phase"]=="staged" and api(src,"session")["authenticated"])
 st=act("prepare");check("payment migration pins recovery and closes runtime",st["migration_phase"]=="checkpoint" and st["migration_next"]==0 and st["recovery_recorded"] and ctx.request.get(origin+src+"/api/session").status==503)
 control("probe",400)
 for n in range(1,4):
  st=act("migrate");check("payment DDL checkpoint "+str(n),st["migration_next"]==n and st["migration_phase"]==("schema_complete" if n==3 else "checkpoint") and ctx.request.get(origin+src+"/api/session").status==503)
  control("rollback",400)
 st=act("probe");check("27-table candidate publishes without legacy rollback",st["current"]=="qa-payment-four" and st["phase"]=="ready" and st["previous"] is None and st["migration_phase"] is None)
 check("migrated customer storage provisioned but endpoint disabled",subprocess.run(["sudo","test","-f",root+"/customer/otp/challenges.json"]).returncode==0 and ctx.request.get(origin+src+"/api/customer/session").status==404)
 check("historical ticket unchanged after payment migration",api(src,"ticket/retrieve",{"event":event,"reservation":res},csrf)==ticket)
 rr=api(src,"report/summary",{"event":event},csrf);check("payment migration preserves finance and participant count",rr["finance"]==report["finance"] and rr["confirmed_people"]==2)
 check("online finance report absent on legacy and zero on new manual-only site","online_payments" not in report and rr["online_payments"]["total"]==0 and rr["online_payments"]["receipts_irr"]=="0")
 page.goto(origin+src+"/reports.html");expect(page.locator("#online-payments")).to_be_visible(timeout=15000)
 with page.expect_download() as dl:page.locator("#report-csv").click()
 csv=Path(dl.value.path()).read_text(encoding="utf-8-sig")
 check("installed online payment summary appears in report and authorized CSV","دریافتی آنلاین قطعی" in csv and "نیازمند بررسی" in csv)
 # Exercise actual installed manager UI. No external delivery.
 def denied(route,body,status):
  r=ctx.request.post(origin+src+"/api/"+route,data=body,headers={"Origin":origin,"X-CSRF-Token":csrf,"Content-Type":"application/json"})
  assert r.status==status,(route,r.status,r.text()[:150])
 old=ticket
 denied("ticket/reissue",{"event":event,"reservation":res,"ticket_version":1,"reason":"QA old endpoint","key":secrets.token_hex(16)},404)
 check("installed legacy reissue without reauthentication stays closed",True)
 page.goto(origin+src+"/registration.html")
 expect(page.locator("#event")).to_be_enabled(timeout=15000)
 page.locator("#event").select_option(event)
 page.locator(".reissue-open").click()
 expect(page.locator("#reissue-fields")).to_be_visible(timeout=15000)
 page.locator("#reissue-reason").fill("Synthetic replacement")
 page.locator("#reissue-user").fill(b["admin_user"])
 page.locator("#reissue-password").fill("not-the-manager-password")
 page.locator("#reissue-ack").check()
 page.locator("#reissue-submit").click()
 expect(page.locator("#note")).to_contain_text("معتبر نیست",timeout=15000)
 check("wrong fresh password does not replace existing QR",api(src,"ticket/retrieve",{"event":event,"reservation":res},csrf)==old)
 expect(page.locator("#reissue-fields")).to_be_visible();expect(page.locator("#reissue-password")).to_have_value("");expect(page.locator("#reissue-user")).to_have_value("");expect(page.locator("#reissue-ack")).not_to_be_checked()
 pending=api(src,"ticket/manage",{"event":event,"reservation":res},csrf)["pending_reissue"]
 check("rejected fresh authentication retains original pending key and version",pending["ticket_version"]==1)
 page.locator("#reissue-user").fill(b["admin_user"]);page.locator("#reissue-password").fill(b["admin_password"]);page.locator("#reissue-ack").check();page.locator("#reissue-submit").click()
 expect(page.locator("#reissue-result")).to_contain_text("رسید قطعی",timeout=15000)
 review=api(src,"ticket/reissue-review",{"event":event,"reservation":res,"key":pending["key"],"release":False},csrf)
 check("corrected credentials commit exactly the original prepared command",review["recorded"] and review["ticket_version"]==2 and review["pending"] and review["key"]==pending["key"])
 page.locator("#reissue-release").click();expect(page.locator("#ticket-management")).to_be_hidden(timeout=15000)
 ticket=api(src,"ticket/retrieve",{"event":event,"reservation":res},csrf)
 check("installed manager UI issues replacement only after fresh authentication",ticket["token"]!=old["token"] and ticket["display"]==old["display"] and ticket["visual"]==old["visual"])
 check("prior QR is invalid and finance unchanged",api(src,"qr/preview",{"event":event,"token":old["token"]},csrf)["status"]=="invalid" and api(src,"report/summary",{"event":event},csrf)["finance"]==report["finance"])
 control("stage",400,pkg);control("rollback",400)
 check("27-table clean site unaffected",api(clean,"public/brand")["display_name"]==d["brand"])
 subprocess.run(["sudo","-u","www-data","php8.3",root+"/control/worker.php"],check=True)
 subprocess.run(["sudo","-u","www-data","python","-c","import json,os;from pathlib import Path;r=Path('/var/lib/sokna-first-sub');d=r/'releases/qa-payment-four';(d/'core/PortableWeb.php').write_text('<?php // damaged QA core');(d/'engine/Control.php').write_text('<?php // damaged QA engine');p=r/'config.json';c=json.loads(p.read_text());c['db']['db_name']='qa_unavailable_db';t=r/'qa-config-temp';t.write_text(json.dumps(c));t.chmod(0o600);os.replace(t,p)"],check=True)
 check("migrated runtime fails closed when damaged",ctx.request.get(origin+src+"/api/session").status==503)
 ctx=browser.new_context(ignore_https_errors=True,accept_downloads=True);page=ctx.new_page()
 r=ctx.request.post(origin+src+"/emergency.php",form={"recovery_key":key,"backup_password":pw,"mode":"automatic"},headers={"Origin":origin})
 assert r.ok,(r.status,r.text()[:150])
 archive=temp/"payment-emergency.skb";archive.write_bytes(r.body())
 check("fixed rescue exports current 27-table snapshot without source DB",r.body()[:11]==b"SOKNA-SKB1\n" and r.headers["x-backup-kind"]=="automatic")
 target="/payment-restore-test";d=cfg[target]["form"];page.goto(origin+target+"/restore.php")
 params={k:d[k] for k in ["token","db_host","db_port","db_name","db_user","db_password"]};params["backup_password"]=pw
 for k,v in params.items():page.locator("[name='"+k+"']").fill(v)
 page.locator("[name='archive']").set_input_files(archive);page.locator("form button").click();page.wait_for_load_state("domcontentloaded")
 if page.locator("#error").count():raise AssertionError("restore: "+page.locator("#error").inner_text())
 expect(page.locator("#restored")).to_be_visible(timeout=60000)
 s=api(target,"session");check("independent 27-table restoration requires fresh login",not s["authenticated"])
 csrf=api(target,"login",{"username":b["admin_user"],"password":b["admin_password"]},s["csrf"])["csrf"]
 check("27-table emergency restore preserves exact historical ticket",api(target,"ticket/retrieve",{"event":event,"reservation":res},csrf)==ticket)
 rr=api(target,"report/summary",{"event":event},csrf)
 check("27-table emergency restore preserves ledger",rr["finance"]==report["finance"] and rr["confirmed_people"]==2)
 archive.unlink();browser.close()
