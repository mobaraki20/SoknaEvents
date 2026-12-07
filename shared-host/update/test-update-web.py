import json,os,subprocess,zipfile
from pathlib import Path
from playwright.sync_api import sync_playwright,expect
temp=Path(os.environ["RUNNER_TEMP"]);cfg=json.loads((temp/"install-browser.json").read_text())
origin="https://localhost:8443";root="/var/lib/sokna-first-root";key=(temp/"root-package/update-recovery-key.txt").read_text()
pkg=temp/"signed-update.zip";b=cfg[""]["form"]
def check(label,ok):
 if not ok:raise AssertionError(label)
 print("PASS",label,flush=True)
with sync_playwright() as p:
 browser=p.chromium.launch(headless=True);ctx=browser.new_context(ignore_https_errors=True)
 page=ctx.new_page()
 def control(action,token=key,file=None,status=200,foreign=False):
  fields={"action":action,"recovery_key":token}
  if file:fields["archive"]={"name":"update.zip","mimeType":"application/zip","buffer":file.read_bytes()}
  r=ctx.request.post(origin+"/update.php",multipart=fields,headers={"Origin":"https://other.invalid" if foreign else origin})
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
 control("status","0"*64,status=403);control("status",foreign=True,status=400)
 check("independent maintenance rejects wrong key and foreign Origin",True)
 check("status available with no ordinary session",act("status")["current"]=="baseline")
 expect(page.locator("#phase-title")).to_have_text("آماده");expect(page.locator("#result pre")).to_have_count(0)
 check("maintenance status renders human-readable Persian instead of raw JSON",True)
 # Before any update there is a scheduled snapshot but no pinned recovery point.
 # The choice of archive type is explicit; a missing pin is not silently replaced.
 params={"recovery_key":key,"backup_password":"Synthetic emergency archive before update!"}
 absent=ctx.request.post(origin+"/emergency.php",form=params|{"mode":"pinned"},headers={"Origin":origin})
 check("missing recovery pin does not silently substitute automatic snapshot",absent.status==400)
 automatic=ctx.request.post(origin+"/emergency.php",form=params|{"mode":"automatic"},headers={"Origin":origin})
 check("automatic emergency export works before first update with no pin",automatic.ok and automatic.headers["x-backup-kind"]=="automatic" and automatic.body()[:11]==b"SOKNA-SKB1\n")

 # Rebuild a copy with a changed UI entry but original signature/manifest.
 bad=temp/"tampered-update.zip"
 with zipfile.ZipFile(pkg) as src,zipfile.ZipFile(bad,"w") as dst:
  for info in src.infolist():
   data=src.read(info.filename)
   if info.filename=="ui/events.js":data=bytes([data[0]^1])+data[1:]
   dst.writestr(info,data)
 control("stage",file=bad,status=400)
 check("signed bundle with tampered UI bytes rejected without staging",act("status")["current"]=="baseline" and act("status")["phase"]=="ready")
 oldtab=ctx.new_page();oldtab.goto(origin+"/events.html?manage=1");expect(oldtab.locator('meta[name="sokna-ui-release"]')).to_have_attribute("content","baseline")
 check("signed update staged via actual browser",act("stage",pkg)["phase"]=="staged")
 expect(page.locator("#phase-title")).to_have_text("بسته آماده است")
 check("normal installed API remains available while staged",ctx.request.get(origin+"/api/session").status==200)
 check("staging leaves old UI active","QA-UI-TWO" not in ctx.request.get(origin+"/events.html").text())
 check("pre-update encrypted recovery recorded and runtime closed",act("prepare")["recovery_recorded"] and ctx.request.get(origin+"/api/session").status==503)
 check("unrelated installation remains available",ctx.request.get(origin+"/events-test/api/public/events").status==200)
 s=act("probe");check("browser health probe switches current and previous",s["current"]=="qa-core-two" and s["previous"]=="baseline" and s["phase"]=="ready")
 check("fixed runtime actually serves newly selected core",ctx.request.get(origin+"/api/session").json()["qa_update_marker"]=="qa-core-two")
 stale_asset=ctx.request.get(origin+"/events.js?sokna_release=baseline")
 check("old HTML cannot load script from a different release",stale_asset.status==409 and stale_asset.headers["x-sokna-reload"]=="required")
 oldsession=ctx.request.get(origin+"/api/session").json()
 rejected=ctx.request.post(origin+"/api/login",headers={"Origin":origin,"X-CSRF-Token":oldsession["csrf"],"X-Sokna-UI-Release":"baseline","Content-Type":"application/json"},data={"username":b["admin_user"],"password":b["admin_password"]})
 check("stale release write rejected before session mutation",rejected.status==409 and rejected.json()["error"]=="ui_reload_required" and not ctx.request.get(origin+"/api/session").json()["authenticated"])
 r=oldtab.evaluate("async()=>{const r=await fetch('api/session');return [r.status,r.headers.get('X-Sokna-Reload')]}")
 expect(oldtab.locator("#sokna-reload-required")).to_be_visible()
 check("actual old browser tab displays reload warning and blocks calls",r==[409,"required"])
 oldtab.locator("#sokna-reload-required button").click();oldtab.wait_for_load_state("domcontentloaded")
 expect(oldtab.locator('meta[name="sokna-ui-release"]')).to_have_attribute("content","qa-core-two")
 check("explicit reload binds the tab to the newly active release",oldtab.evaluate("async()=> (await fetch('api/release')).status")==200)
 oldtab.close()
 check("signed new engine actually executed candidate probe",s["qa_engine_marker"]=="QA-ENGINE-TWO")
 check("signed UI and script served from same new slot","QA-UI-TWO" in ctx.request.get(origin+"/events.html").text() and "QA-JS-TWO" in ctx.request.get(origin+"/events.js").text())
 page.goto(origin+"/events.html?manage=1");expect(page.locator("#qa-release-marker")).to_have_text("QA-UI-TWO")
 check("actual browser renders versioned UI",True)
 ses=ctx.request.get(origin+"/api/session").json()
 login=ctx.request.post(origin+"/api/login",headers={"Origin":origin,"X-CSRF-Token":ses["csrf"],"Content-Type":"application/json"},data={"username":b["admin_user"],"password":b["admin_password"]})
 check("administrator login preserved after core switch",login.ok)
 # simulate damaged current core in the isolated QA installation only
 subprocess.run(["sudo","-u","www-data","python","-c","from pathlib import Path; Path('/var/lib/sokna-first-root/releases/qa-core-two/core/PortableWeb.php').write_text('<?php // damaged QA slot'); Path('/var/lib/sokna-first-root/releases/qa-core-two/engine/Control.php').write_text('<?php // damaged QA engine')"],check=True)
 check("corrupted active core blocks application before require",ctx.request.get(origin+"/api/session").status==503)
 check("independent status detects corrupted current",not act("status")["current_files_verified"])
 check("independent browser rollback succeeds without loading broken core",act("rollback")["current"]=="baseline")
 check("old UI and engine restored by same rollback", "QA-UI-TWO" not in ctx.request.get(origin+"/events.html").text() and "QA-JS-TWO" not in ctx.request.get(origin+"/events.js").text())
 check("normal API resumes exact original core",ctx.request.get(origin+"/api/session").status==200 and "qa_update_marker" not in ctx.request.get(origin+"/api/session").json())
 control("stage",file=pkg,status=400)
 check("replayed signed ZIP rejected after rollback",True)
 subprocess.run(["sudo","-u","www-data","mv",root+"/control",root+"/control-qa-held"],check=True)
 try:
  missing=ctx.request.get(origin+"/api/session");assert missing.status==503,(missing.status,missing.text()[:100])
  check("missing fixed control fails closed rather than loading baseline",True)
 finally:subprocess.run(["sudo","-u","www-data","mv",root+"/control-qa-held",root+"/control"],check=True)
 browser.close()
