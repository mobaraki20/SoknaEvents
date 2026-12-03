import json,os,secrets,subprocess
from pathlib import Path
from playwright.sync_api import sync_playwright
cfg=json.loads(Path(os.environ["QA_BROWSER_CONFIG"]).read_text())
origin="https://localhost:8443";root="/var/lib/sokna-shared-qa"
def check(name,ok):
 if not ok:raise AssertionError(name)
 print("PASS",name,flush=True)
with sync_playwright() as p:
 browser=p.chromium.launch(headless=True)
 ctx=browser.new_context(ignore_https_errors=True)
 def api(op,body=None,csrf=None,status=200,prefix="",customer=True):
  url=origin+prefix+"/api/"+("customer/" if customer else "")+op
  r=ctx.request.get(url) if body is None else ctx.request.post(url,data=body,headers={"Origin":origin,"X-CSRF-Token":csrf or "","Content-Type":"application/json"})
  assert r.status==status,(op,r.status,r.text()[:200]);return r.json()
 s=api("session");csrf=s["csrf"];selection={"event":cfg["event"],"type":cfg["type"],"quantity":2,"code":None}
 api("quote",selection,csrf,401);check("customer cannot quote before mobile verification",True)
 check("OTP request pending only",api("request",{"mobile":"09120000000"},csrf,202)=={"pending":True})
 code=json.loads(subprocess.check_output(["sudo","cat",root+"/root-customer/sink"],text=True))["code"]
 v=api("verify",{"code":code},csrf);csrf=v["csrf"]
 check("customer authenticated by synthetic OTP over Apache HTTPS",v["authenticated"] and "+989120000000" not in str(v) and not api("session",customer=False)["authenticated"])
 quote=api("quote",selection,csrf);check("real database quote in integer rials",quote["amount_irr"]=="250000" and quote["quantity"]==2)
 body=selection|{"first":"Public","last":"QA","key":secrets.token_hex(16),"event_version":quote["event_version"],"expected_amount_irr":quote["amount_irr"]}
 api("hold",body|{"expected_amount_irr":"1"},csrf,409);check("customer price tamper rejected by actual database",True)
 r=api("hold",body,csrf);check("actual public hold commits through authenticated HTTP",r["status"]=="held" and r["amount_irr"]==quote["amount_irr"])
 check("actual HTTP retry returns original reservation",api("hold",body,csrf)==r)
 lookup={"reservation":r["reservation_id"],"key":body["key"]}
 check("private reservation status matches actual database",api("status",lookup,csrf)["amount_irr"]=="250000")
 api("ticket",lookup,csrf,404);check("unconfirmed customer reservation has no ticket material",True)
 api("status",lookup|{"key":"0"*32},csrf,404);check("wrong booking key does not expose reservation",True)
 sub=api("session",prefix="/events-test");api("status",lookup,sub["csrf"],401,prefix="/events-test")
 check("customer root and subfolder session isolation",not sub["authenticated"])
 # Verify staff and customer sessions remain independent and staff can see/confirm the held row.
 st=api("session",customer=False);st=api("login",{"username":"qa-manager","password":cfg["manager"]},st["csrf"],customer=False)
 check("staff login leaves verified customer session unchanged",st["authenticated"] and api("session")["authenticated"])
 result=api("confirm",{"event":cfg["event"],"reservation":r["reservation_id"],"amount_irr":"250000","method":"cash","reference":None,"key":secrets.token_hex(16)},st["csrf"],customer=False)
 check("customer status follows existing staff confirmation without online payment",result["status"]=="confirmed" and api("status",lookup,csrf)["status"]=="confirmed")
 ticket=api("ticket/retrieve",{"event":cfg["event"],"reservation":r["reservation_id"]},st["csrf"],customer=False)
 check("existing staff ticket issue and retrieval remain valid for public origin",len(ticket["token"])==64 and ticket["visual"]["revision"]==1)
 owned=api("ticket",lookup,csrf)
 check("verified owner retrieves identical historic ticket material",owned==ticket)
 api("ticket",lookup|{"key":"0"*32},csrf,404)
 check("wrong original booking key denies material",True)
 reissue={"event":cfg["event"],"reservation":r["reservation_id"],"ticket_version":1,"reason":"Synthetic lost ticket","key":secrets.token_hex(16)}
 result=api("ticket/reissue",reissue,st["csrf"],customer=False)
 check("privileged reissue returns safe IDs only",result["ticket_version"]==2 and "token" not in result)
 check("exact reissue HTTP retry returns same replacement",api("ticket/reissue",reissue,st["csrf"],customer=False)==result)
 replacement=api("ticket",lookup,csrf)
 check("owner obtains new QR and immutable historic appearance",replacement["token"]!=owned["token"] and replacement["display"]==owned["display"] and replacement["visual"]==owned["visual"])
 check("old QR rejected by existing admission engine",api("qr/preview",{"event":cfg["event"],"token":owned["token"]},st["csrf"],customer=False)["status"]=="invalid")
 api("ticket/reissue",reissue|{"key":secrets.token_hex(16)},st["csrf"],409,customer=False)
 check("stale ticket version rejects second replacement",True)
 api("qr/admit",{"event":cfg["event"],"token":replacement["token"],"quantity":1,"key":secrets.token_hex(16)},st["csrf"],customer=False)
 api("ticket/reissue",reissue|{"ticket_version":2,"key":secrets.token_hex(16)},st["csrf"],409,customer=False)
 check("partial admission blocks replacement",True)
 api("qr/admit",{"event":cfg["event"],"token":replacement["token"],"quantity":1,"key":secrets.token_hex(16)},st["csrf"],customer=False)
 api("ticket",lookup,csrf,404);check("fully admitted owner cannot retrieve QR",True)
 out=api("logout",{},csrf);check("customer logout does not log staff out",not out["authenticated"] and api("session",customer=False)["authenticated"])
 browser.close()
