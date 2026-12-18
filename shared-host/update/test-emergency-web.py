import hashlib,json,os,subprocess
from pathlib import Path
from playwright.sync_api import sync_playwright,expect
temp=Path(os.environ["RUNNER_TEMP"]);cfg=json.loads((temp/"install-browser.json").read_text())
origin="https://localhost:8443";root="/var/lib/sokna-first-root";key=(temp/"root-package/update-recovery-key.txt").read_text()
pw="Synthetic pre-DDL recovery archive 1405!"
event,res=json.loads((temp/"migration-ids.json").read_text())
def check(n,v):
 if not v:raise AssertionError(n)
 print("PASS",n,flush=True)
with sync_playwright() as p:
 browser=p.chromium.launch(headless=True);ctx=browser.new_context(ignore_https_errors=True,accept_downloads=True);page=ctx.new_page()
 def api(prefix,name,body=None,csrf=None):
  r=ctx.request.get(origin+prefix+"/api/"+name) if body is None else ctx.request.post(origin+prefix+"/api/"+name,data=body,headers={"Origin":origin,"X-CSRF-Token":csrf or "","Content-Type":"application/json"})
  assert r.ok,(name,r.status,r.text()[:100]);return r.json()
 def isolate_login_rate_window():
  # Synthetic CI fixture only. Age rate-limit windows without changing application limits.
  assert os.environ.get("GITHUB_ACTIONS")=="true"
  subprocess.run(["sudo","-u","www-data","php8.3","-r",r'''
   $root="/var/lib/sokna-first-root";require $root."/core/TransactionCore.php";require $root."/core/Installer.php";
   $i=new \SoknaEvents\Install\Installer($root);$cfg=$i->readPrivate("config.json");$p=$i::connect($cfg["db"]);
   if($p->query("SELECT DATABASE()")->fetchColumn()!=="sokna_shared_qa")throw new RuntimeException("QA database required");
   $p->exec("UPDATE login_windows SET opened_at=UTC_TIMESTAMP(6)-INTERVAL 6 MINUTE");
  '''],check=True)
 isolate_login_rate_window()
 print("PASS QA login rate-window isolated for independent emergency recovery test",flush=True)
 b=cfg[""]["form"];s=api("","session");csrf=api("","login",{"username":b["admin_user"],"password":b["admin_password"]},s["csrf"])["csrf"]
 ticket=api("","ticket/retrieve",{"event":event,"reservation":res},csrf);report=api("","report/summary",{"event":event},csrf)
 # Destroy the active code and versioned engine only in this disposable installation.
 subprocess.run(["sudo","-u","www-data","python","-c","from pathlib import Path; r=Path('/var/lib/sokna-first-root/releases/qa-migration-three'); (r/'core/PortableWeb.php').write_text('<?php // damaged QA core'); (r/'engine/Control.php').write_text('<?php // damaged QA engine')"],check=True)
 check("application and UI unavailable with both current core and engine corrupted",ctx.request.get(origin+"/api/session").status==503 and ctx.request.get(origin+"/events.html").status==503)
 # Disable DB access in source configuration to prove export needs no DB.
 subprocess.run(["sudo","-u","www-data","python","-c","import json,os;from pathlib import Path;p=Path('/var/lib/sokna-first-root/config.json'); d=json.loads(p.read_text()); d['db']['db_name']='qa_unavailable_db'; t=p.with_name('qa-config-temp');t.write_text(json.dumps(d));t.chmod(0o600);os.replace(t,p)"],check=True)
 r=ctx.request.post(origin+"/emergency.php",form={"recovery_key":"0"*64,"backup_password":pw},headers={"Origin":origin});check("emergency export denies wrong key",r.status==403)
 r=ctx.request.post(origin+"/emergency.php",form={"recovery_key":key,"backup_password":pw},headers={"Origin":"https://other.invalid"});check("emergency export denies foreign origin",r.status==400)
 # No application login, use independent credential in a new browser session.
 ctx=browser.new_context(ignore_https_errors=True,accept_downloads=True);page=ctx.new_page();page.goto(origin+"/emergency.php")
 page.locator("[name='recovery_key']").fill(key);page.locator("[name='backup_password']").fill(pw)
 with page.expect_download(timeout=60000) as dl:page.locator("form button").click()
 archive=temp/"pre-ddl-emergency.skb";dl.value.save_as(archive)
 check("actual emergency download succeeds without working application or database",archive.read_bytes()[:11]==b"SOKNA-SKB1\n")
 prefix="/emergency-test";d=cfg[prefix]["form"]
 page.goto(origin+prefix+"/restore.php")
 params={k:d[k] for k in ["token","db_host","db_port","db_name","db_user","db_password"]};params["backup_password"]=pw
 for k,val in params.items():page.locator("[name='"+k+"']").fill(val)
 page.locator("[name='archive']").set_input_files(archive);page.locator("form button").click();page.wait_for_load_state("domcontentloaded")
 if page.locator("#error").count():raise AssertionError("restore: "+page.locator("#error").inner_text())
 expect(page.locator("#restored")).to_be_visible(timeout=60000)
 check("actual pinned pre-DDL snapshot restored into separate compatible installation",True)
 s=api(prefix,"session");check("recovered installation requires fresh session",not s["authenticated"])
 csrf=api(prefix,"login",{"username":b["admin_user"],"password":b["admin_password"]},s["csrf"])["csrf"]
 # The restored baseline does not provide external payment/SMS reconciliation.
 session=api(prefix,"session")
 check("restored legacy installation exposes maintenance but not provider settings",session["authenticated"] and session["maintenance"] is True and session.get("provider_settings",False) is False)
 page.goto(origin+prefix+"/maintenance.html",wait_until="domcontentloaded")
 expect(page.locator("#backup")).to_be_visible(timeout=30000)
 expect(page.locator("#maintenance-independent")).to_be_visible()
 expect(page.locator("#provider-panel")).to_be_hidden()
 expect(page.locator("#recovery-panel")).to_be_hidden()
 page.locator("#maintenance-independent > summary").click()
 expect(page.locator('#maintenance-independent a[href="emergency.php"]')).to_be_visible()
 visual_dir=temp/"emergency-recovery-visual";visual_dir.mkdir(exist_ok=True)
 viewports=[]
 for width,height in ((390,844),(1440,1000)):
  page.set_viewport_size({"width":width,"height":height})
  page.evaluate("()=>document.fonts.ready")
  geo=page.evaluate("({viewport:innerWidth,client:document.documentElement.clientWidth,scroll:document.documentElement.scrollWidth,dir:document.documentElement.dir})")
  check("legacy restored maintenance RTL and no horizontal overflow "+str(width),geo["dir"]=="rtl" and geo["scroll"]<=geo["viewport"]+1)
  name=f"emergency-recovery-{width}.png";page.screenshot(path=str(visual_dir/name),full_page=True,animations="disabled")
  viewports.append({"width":width,"height":height,"geometry":geo,"file":name,"sha256":hashlib.sha256((visual_dir/name).read_bytes()).hexdigest()})
 (visual_dir/"recovery-visual-receipt.json").write_text(json.dumps({"format":1,"run_id":os.environ["GITHUB_RUN_ID"],"run_attempt":os.environ["GITHUB_RUN_ATTEMPT"],"commit":os.environ["GITHUB_SHA"],"destination":prefix,"schema_profile":"legacy-v1","actual_restored_installation":True,"provider_settings_available":False,"archive_sha256":hashlib.sha256(archive.read_bytes()).hexdigest(),"synthetic_data":True,"viewports":viewports,"production_authorized":False},ensure_ascii=False,indent=2)+"\n")
 check("legacy restored maintenance visual screenshots and receipt saved",len(viewports)==2)
 check("pre-DDL recovery preserves historical QR and image",api(prefix,"ticket/retrieve",{"event":event,"reservation":res},csrf)==ticket)
 rr=api(prefix,"report/summary",{"event":event},csrf)
 check("pre-DDL recovery preserves financial report and participant count",rr["finance"]==report["finance"] and rr["confirmed_people"]==report["confirmed_people"])
 check("unrelated installation unaffected by disaster",ctx.request.get(origin+"/events-test/api/public/events").status==200)
 # Explicit current-schema automatic export is independent of the pinned old-schema point.
 r=ctx.request.post(origin+"/emergency.php",form={"recovery_key":key,"backup_password":pw,"mode":"automatic"},headers={"Origin":origin})
 assert r.ok,(r.status,r.text()[:100])
 check("emergency automatic export independent of broken core and DB",r.body()[:11]==b"SOKNA-SKB1\n" and r.headers["x-backup-kind"]=="automatic")
 (temp/"emergency-auto.skb").write_bytes(r.body())
 check("automatic export declares a different schema than old pinned restore",r.headers["x-backup-schema"]!=subprocess.check_output(["sudo","python","-c","import json;print(json.load(open('/var/lib/sokna-first-emergency/config.json'))['schema'])"],text=True).strip())
 archive.unlink();browser.close()
