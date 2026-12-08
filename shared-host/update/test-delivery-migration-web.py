import json,os,subprocess,secrets,uuid
from datetime import datetime,timedelta
from zoneinfo import ZoneInfo
from pathlib import Path
from playwright.sync_api import sync_playwright,expect
temp=Path(os.environ["RUNNER_TEMP"]);cfg=json.loads((temp/"install-browser.json").read_text())
origin="https://localhost:8443";src="/payment-clean-test";root="/var/lib/sokna-first-payment-clean";key=(temp/"payment-package/update-recovery-key.txt").read_text()
pkg=temp/"signed-delivery-migration.zip";b=cfg[src]["form"];pw="Synthetic delivery migration recovery 1405!"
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
 clean="/delivery-clean-test";d=cfg[clean]["form"]
 page.goto(origin+clean+"/install.php")
 for k,v in d.items():page.locator("[name='"+k+"']").fill(v)
 page.locator("form button").click();page.wait_for_load_state("domcontentloaded")
 expect(page.locator("#installed")).to_be_visible(timeout=60000)
 check("28-table exact ZIP installs independently",api(clean,"public/brand")["display_name"]==d["brand"])
 check("28-table customer service remains disabled on clean install",ctx.request.get(origin+clean+"/api/customer/session").status==404)
 cs=api(clean,"session");ccsrf=api(clean,"login",{"username":d["admin_user"],"password":d["admin_password"]},cs["csrf"])["csrf"]
 page.goto(origin+clean+"/maintenance.html");expect(page.locator("#provider-panel")).to_be_visible(timeout=15000)
 form=page.locator("#provider-form")
 if not form.is_visible():page.locator("#provider-panel > summary").click()
 expect(form).to_be_visible();expect(form.locator("[name=kind]")).to_have_value("sms");expect(form.locator("[name=action]")).to_have_value("configure")
 form.locator("[name=api_key]").fill("Q"*32);form.locator("[name=otp_template]").fill("qa-template");form.locator("[name=sender]").fill("12345")
 expect(form.locator("button")).to_be_enabled()
 initial=api(clean,"providers/status",{},ccsrf)["version"]
 page.route("**/api/providers/status",lambda route:route.abort())
 form.locator("[name=provider_username]").fill(d["admin_user"]);form.locator("[name=provider_password]").fill(d["admin_password"]);form.locator("button").click()
 expect(page.locator("#provider-result")).to_contain_text("تنظیمات ثبت شد",timeout=15000)
 expect(page.locator("#provider-read-note")).to_contain_text("بازخوانی ناموفق")
 expect(form.locator("button")).to_be_disabled()
 assert api(clean,"providers/status",{},ccsrf)["version"]==initial+1
 page.unroute("**/api/providers/status");page.locator("#provider-refresh").click()
 expect(page.locator("#provider-read-note")).to_contain_text("وضعیت بازخوانی شد")
 expect(page.locator("#provider-result")).to_contain_text("تنظیمات ثبت شد")
 check("provider exact committed revision survives read failure and read-only retry",api(clean,"providers/status",{},ccsrf)["version"]==initial+1)
 expect(page.locator("#provider-enable")).to_be_disabled()
 check("actual manager provider form stages synthetic settings without opening the customer gate",ctx.request.get(origin+clean+"/api/customer/session").status==404)
 s=api(src,"session");csrf=api(src,"login",{"username":b["admin_user"],"password":b["admin_password"]},s["csrf"])["csrf"]
 event=str(uuid.uuid4());start=datetime.now(ZoneInfo("Asia/Tehran"))+timedelta(days=2)
 api(src,"manage/save",{"id":event,"version":0,"title":"QA delivery migration","venue":"Synthetic","starts_at":start.strftime("%Y-%m-%dT%H:%M"),"ends_at":(start+timedelta(hours=2)).strftime("%Y-%m-%dT%H:%M"),"capacity":10,"slug":"delivery-migration-qa","summary":"Synthetic","price_irr":"125000"},csrf)
 api(src,"manage/action",{"id":event,"version":1,"action":"schedule"},csrf);api(src,"manage/action",{"id":event,"version":2,"action":"open"},csrf)
 cat=api(src,"registration/catalog",{"event":event},csrf)
 h=api(src,"hold",{"event":event,"type":cat["types"][0]["id"],"first":"QA","last":"Historic","phone":None,"source":"in_person","quantity":2,"key":secrets.token_hex(16)},csrf);res=h["reservation_id"]
 api(src,"confirm",{"event":event,"reservation":res,"amount_irr":"250000","method":"cash","reference":None,"key":secrets.token_hex(16)},csrf)
 ticket=api(src,"ticket/retrieve",{"event":event,"reservation":res},csrf);report=api(src,"report/summary",{"event":event},csrf)
 filt={"event":event,"reservation":res,"before":None,"before_id":None,"limit":20}
 check("SMS report disabled before delivery migration",ctx.request.post(origin+src+"/api/sms/report",data=filt,headers={"Origin":origin,"X-CSRF-Token":csrf}).status==404)
 check("signed delivery upgrade stages without closing source",act("stage",pkg)["phase"]=="staged" and api(src,"session")["authenticated"])
 st=act("prepare");check("delivery migration pins source and blocks requests",st["migration_phase"]=="checkpoint" and st["migration_next"]==0 and st["recovery_recorded"] and ctx.request.get(origin+src+"/api/session").status==503)
 control("probe",400)
 st=act("migrate");check("one additive DDL checkpoint",st["migration_next"]==1 and st["migration_phase"]=="schema_complete" and ctx.request.get(origin+src+"/api/session").status==503)
 control("rollback",400)
 st=act("probe");check("28-table candidate publishes without schema rollback",st["current"]=="qa-delivery-five" and st["phase"]=="ready" and st["previous"] is None and st["migration_phase"] is None)
 check("existing QR and finance unchanged",api(src,"ticket/retrieve",{"event":event,"reservation":res},csrf)==ticket and api(src,"report/summary",{"event":event},csrf)["finance"]==report["finance"])
 rr=api(src,"sms/report",filt,csrf);check("installed SMS report distinguishes issued ticket from absent delivery evidence",rr["ticket_state"]=="active" and rr["counts"]["attempts"]==0)
 page.goto(origin+src+"/reports.html");expect(page.locator("#sms-open")).to_be_visible(timeout=15000)
 page.locator("#event").select_option(event);page.locator("#sms-open").click();expect(page.locator("#sms-history")).to_be_visible(timeout=15000)
 expect(page.locator("[data-sms-note]")).to_contain_text("سابقه پیامکی ثبت نشده")
 check("installed report UI displays no fabricated delivery",True)
 expect(page.locator("#payment-worklist")).to_be_visible(timeout=15000)
 page.locator("#payment-load").click()
 expect(page.locator("#payment-work-note")).to_contain_text("تراکنشی در این فهرست نیست",timeout=15000)
 check("installed finance worklist does not fabricate online payment for manual sale",page.locator("#external-refund-form").is_hidden())
 control("stage",400,pkg);control("rollback",400)
 check("customer provider remains disabled",ctx.request.get(origin+src+"/api/customer/session").status==404)
 subprocess.run(["sudo","-u","www-data","php8.3",root+"/control/worker.php"],check=True)
 subprocess.run(["sudo","-u","www-data","python","-c","import json,os;from pathlib import Path;r=Path('/var/lib/sokna-first-payment-clean');d=r/'releases/qa-delivery-five';(d/'core/PortableWeb.php').write_text('<?php // damaged QA core');(d/'engine/Control.php').write_text('<?php // damaged QA engine');p=r/'config.json';c=json.loads(p.read_text());c['db']['db_name']='qa_unavailable_db';t=r/'qa-config-temp';t.write_text(json.dumps(c));t.chmod(0o600);os.replace(t,p)"],check=True)
 check("damaged 28-table runtime closed",ctx.request.get(origin+src+"/api/session").status==503)
 ctx=browser.new_context(ignore_https_errors=True,accept_downloads=True);page=ctx.new_page()
 r=ctx.request.post(origin+src+"/emergency.php",form={"recovery_key":key,"backup_password":pw,"mode":"automatic"},headers={"Origin":origin})
 assert r.ok,(r.status,r.text()[:150])
 archive=temp/"delivery-emergency.skb";archive.write_bytes(r.body())
 check("fixed rescue exports 28-table snapshot without source DB",r.body()[:11]==b"SOKNA-SKB1\n" and r.headers["x-backup-kind"]=="automatic")
 target="/delivery-restore-test";d=cfg[target]["form"];page.goto(origin+target+"/restore.php")
 params={k:d[k] for k in ["token","db_host","db_port","db_name","db_user","db_password"]};params["backup_password"]=pw
 for k,v in params.items():page.locator("[name='"+k+"']").fill(v)
 page.locator("[name='archive']").set_input_files(archive);page.locator("form button").click();page.wait_for_load_state("domcontentloaded")
 expect(page.locator("#restored")).to_be_visible(timeout=60000)
 s=api(target,"session");check("independent 28-table restoration requires fresh login",not s["authenticated"])
 csrf=api(target,"login",{"username":b["admin_user"],"password":b["admin_password"]},s["csrf"])["csrf"]
 check("28-table emergency restore preserves ticket and financial report",api(target,"ticket/retrieve",{"event":event,"reservation":res},csrf)==ticket and api(target,"report/summary",{"event":event},csrf)["finance"]==report["finance"])
 check("28-table recovery retains report and disabled customer provider",api(target,"sms/report",filt,csrf)==rr and ctx.request.get(origin+target+"/api/customer/session").status==404)
 # Actual installed maintenance UI: no external effects in this manual-only fixture.
 page.goto(origin+target+"/maintenance.html")
 expect(page.locator("#recovery-panel")).to_be_visible(timeout=15000)
 if not page.locator("#recovery-list").is_visible():page.locator("#recovery-panel > summary").click()
 expect(page.locator("#recovery-list")).to_be_visible()
 expect(page.locator("#recovery-summary")).to_contain_text("فعال‌سازی خدمات خارجی هنوز مسدود")
 # Wait for the actual initial read to finish, not merely the earlier summary text.
 expect(page.locator("#recovery-list")).to_be_enabled(timeout=15000)
 with page.expect_response(lambda r:r.url.split("?")[0].endswith("/api/providers/recovery-review") and r.request.method=="POST" and r.request.post_data_json.get("review",{}).get("action")=="inventory",timeout=15000) as response:
  page.locator("#recovery-list").click()
 inventory=response.value
 try:body=inventory.json()
 except Exception:body=None
 # Safe diagnostics: only status and structural counts, never request bodies, account IDs or secrets.
 print("recovery inventory observation",json.dumps({"http":inventory.status,"kind":body.get("kind") if isinstance(body,dict) else None,"rows":len(body["rows"]) if isinstance(body,dict) and isinstance(body.get("rows"),list) else None,"next_is_null":isinstance(body,dict) and "next" in body and body["next"] is None,"note":page.locator("#recovery-inventory-note").inner_text()}),flush=True)
 check("recovery inventory exact empty API contract",inventory.ok and body=={"kind":"payment","rows":[],"next":None})
 expect(page.locator("#recovery-inventory")).to_have_text("رکوردی در این فهرست وجود ندارد.");expect(page.locator("#recovery-next")).to_be_hidden();expect(page.locator("#recovery-copy")).to_be_visible()
 with page.expect_download() as downloaded:page.locator("#recovery-copy").click()
 export=Path(downloaded.value.path());assert json.loads(export.read_text())=={"kind":"payment","rows":[],"next":None};check("readable recovery empty state preserves exact JSON export",True)
 review=api(target,"providers/recovery-review",{"review":{"action":"status"},"username":None,"password":None},csrf)
 check("installed recovery view exposes authenticated cutoff and empty external inventory",review["counts"]=={"payment":0,"refund":0,"sms":0} and not review["full_history_required"] and len(review["source"]["archive_sha256"])==64)
 # A mistaken external reference is persisted and keeps the existing gate closed.
 page.locator("#recovery-compare").locator("..").locator("summary").click()
 cmp=page.locator("#recovery-compare");cmp.locator("[name=compare_account]").fill("zarinpal:"+"a"*64)
 cmp.locator("[name=compare_reference]").fill("UNRELATED-QA-ROW");cmp.locator("[name=compare_amount]").fill("125000")
 cmp.locator("[name=compare_receipt]").fill("54321");cmp.locator("button").click()
 expect(page.locator("#recovery-compare-result")).to_contain_text("رکورد در نسخه بازیابی‌شده نیست")
 # The receipt appears before the automatic read finishes; wait for its real completion.
 expect(cmp.locator("button")).to_be_enabled(timeout=15000)
 expect(page.locator("#recovery-findings")).to_contain_text("مغایرت ثبت‌شده باز: 1")
 expect(page.locator("#recovery-confirm button")).to_be_disabled()
 check("installed missing external comparison persists and blocks confirmation",len(api(target,"providers/recovery-review",{"review":{"action":"status"},"username":None,"password":None},csrf)["open_findings"])==1)
 page.locator("#recovery-dismiss-panel summary").click()
 dis=page.locator("#recovery-dismiss");dis.locator("[name=dismiss_reason]").fill("Synthetic unrelated row not belonging to this installation")
 dis.locator("[name=dismiss_confirmed]").check();dis.locator("[name=dismiss_username]").fill(b["admin_user"]);dis.locator("[name=dismiss_password]").fill(b["admin_password"]);dis.locator("button").click()
 expect(page.locator("#recovery-result")).to_contain_text("اصلاح ورودی ثبت شد")
 expect(page.locator("#recovery-confirm button")).to_be_enabled()
 form=page.locator("#recovery-confirm")
 form.locator("[name=payment_report]").set_input_files({"name":"qa-payment.json","mimeType":"application/json","buffer":b'{"synthetic":true,"external_payments":[],"refunds":[]}'})
 form.locator("[name=sms_report]").set_input_files({"name":"qa-sms.json","mimeType":"application/json","buffer":b'{"synthetic":true,"sms":[]}'})
 from datetime import timezone
 form.locator("[name=covered_through]").fill(datetime.now(timezone.utc).isoformat(timespec="seconds"))
 form.locator("[name=external_unmatched]").fill("0")
 for n in ["source_stopped","all_accounts","confirmed"]:form.locator("[name="+n+"]").check()
 form.locator("[name=review_username]").fill(b["admin_user"]);form.locator("[name=review_password]").fill(b["admin_password"]);form.locator("button").click()
 expect(page.locator("#recovery-result")).to_contain_text("اظهار تطبیق ثبت شد",timeout=15000)
 expect(page.locator("#recovery-summary")).to_contain_text("اظهار تطبیق ثبت شده",timeout=15000)
 expect(page.locator("#recovery-refresh")).to_be_enabled(timeout=15000)
 done=api(target,"providers/recovery-review",{"review":{"action":"status"},"username":None,"password":None},csrf)
 check("installed manager records hashed synthetic statements without activation",done["completed"] and done["receipt"]["dismissed_findings"]==1 and ctx.request.get(origin+target+"/api/customer/session").status==404)
 archive.unlink();browser.close()
