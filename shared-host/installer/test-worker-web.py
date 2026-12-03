import json,os
from pathlib import Path
from playwright.sync_api import sync_playwright,expect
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
 h=r.json();assert h["worker_active"] and h["worker_status"]=="not_due" and h["automatic_export_available"] and h["count"]==2 and h["offsite_due"]
 print("PASS automatic worker heartbeat visible without claiming offsite confirmation",flush=True)
 page=ctx.new_page();page.goto(origin+"/maintenance.html")
 expect(page.locator("#health")).not_to_be_empty();expect(page.locator("#auto-option")).to_be_enabled()
 page.locator("[name='mode']").select_option("automatic")
 page.locator("[name='username']").fill(cfg["admin_user"]);page.locator("[name='password']").fill(cfg["admin_password"])
 page.locator("[name='backup_password']").fill("Independent portable QA archive phrase!")
 with page.expect_download(timeout=60000) as downloaded:page.locator("#backup button").click()
 archive=Path(os.environ["RUNNER_TEMP"])/"automatic-export.skb";downloaded.value.save_as(archive)
 assert archive.read_bytes()[:11]==b"SOKNA-SKB1\n"
 print("PASS manager downloads automatic snapshot rewrapped with independent password",flush=True)
 browser.close()
