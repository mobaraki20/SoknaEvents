import hashlib,json,os,subprocess,secrets,uuid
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
 form=page.locator("#sms-form")
 if not form.is_visible():page.locator("#sms-settings-open").click()
 expect(form).to_be_visible();expect(form.locator("[name=action]")).to_have_value("configure")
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
 expect(page.locator("#sms-form option[value=enable]")).to_be_disabled()
 check("actual manager provider form stages synthetic settings without opening the customer gate",ctx.request.get(origin+clean+"/api/customer/session").status==404)
 before=api(clean,"providers/status",{},ccsrf);assert not before['sms']['ticket_enabled']
 # Actual read-only refresh must not overwrite an unsaved preference or rebase a stale form.
 form.locator('[name=action]').select_option('ticket-policy');form.locator('[name=ticket_allowed]').check()
 page.locator('#provider-refresh').click();expect(page.locator('#provider-read-note')).to_contain_text('وضعیت بازخوانی شد')
 expect(form.locator('[name=action]')).to_have_value('ticket-policy');expect(form.locator('[name=ticket_allowed]')).to_be_checked();expect(form.locator('button')).to_be_enabled()
 check('provider same revision read preserves unsaved ticket preference without mutation',api(clean,'providers/status',{},ccsrf)==before)
 form.locator('[name=provider_password]').fill(d['admin_password'])
 changed=api(clean,'providers/change',{'username':d['admin_user'],'password':d['admin_password'],'change':{'kind':'payment','action':'configure','version':before['version'],'credentials':{'provider':'zibal','api_key':'Q'*32}}},ccsrf)
 assert changed['version']==before['version']+1 and changed['payment']['provider']=='zibal'
 page.locator('#provider-refresh').click();expect(page.locator('#provider-draft-note')).to_be_visible();expect(form.locator('[name=ticket_allowed]')).to_be_checked();expect(form.locator('[name=provider_password]')).to_have_value('');expect(form.locator('button')).to_be_disabled()
 page.once('dialog',lambda dialog:dialog.dismiss());page.locator('#provider-discard').click();expect(page.locator('#provider-draft-note')).to_be_visible()
 page.once('dialog',lambda dialog:dialog.accept());page.locator('#provider-discard').click();expect(page.locator('#provider-draft-note')).to_be_hidden();expect(form.locator('[name=ticket_allowed]')).not_to_be_checked()
 page.locator('#payment-settings-open').click();expect(page.locator('#payment-form [name=payment_provider]')).to_have_value('zibal');expect(page.locator('#payment-form [name=payment_api_key]')).to_have_value('')
 page.locator('#sms-settings-open').click();expect(form.locator('[name=sms_provider]')).to_have_value('kavenegar')
 check('provider revision conflict blocks stale save, explicit discard and actual provider sync without credential reuse',api(clean,'providers/status',{},ccsrf)==changed)
 # Retain this synthetic inactive account until the lost-response cleanup below.
 before=changed
 for allowed in (True,False):
  form.locator('[name=action]').select_option('ticket-policy');form.locator('[name=ticket_allowed]').set_checked(allowed);form.locator('[name=provider_username]').fill(d['admin_user']);form.locator('[name=provider_password]').fill(d['admin_password']);form.locator('button[type=submit]').click();expect(page.locator('#provider-read-note')).to_contain_text('وضعیت بازخوانی شد')
  policy=api(clean,'providers/status',{},ccsrf);assert policy['version']==before['version']+1 and policy['sms']['ticket_enabled']==allowed and policy['sms']['configured'] and not policy['sms']['active'] and not policy['sms']['ticket_active'] and policy['payment']==before['payment'];before=policy
 check('independent ticket SMS preference toggles exact receipt without enabling provider or payment',True)
 # Lose only the response after forwarding the fifth authentic settings mutation.
 # This stays within the existing five-attempt reauthentication limit, without altering it.
 writes=[]
 def lose_provider(route):
  req=route.request;assert req.method=='POST'
  response=ctx.request.post(req.url,data=req.post_data_json,headers={'Origin':origin,'X-CSRF-Token':ccsrf,'Content-Type':'application/json'})
  assert response.ok;writes.append(response.json());route.abort('failed')
 page.locator('#payment-settings-open').click();payform=page.locator('#payment-form');expect(payform.locator('[name=payment_provider]')).to_have_value('zibal')
 payform.locator('[name=action]').select_option('clear');payform.locator('[name=provider_username]').fill(d['admin_user']);payform.locator('[name=provider_password]').fill(d['admin_password'])
 page.route('**/api/providers/change',lose_provider);page.once('dialog',lambda dialog:dialog.accept());payform.locator('button').click();expect(page.locator('#provider-result')).to_contain_text('نتیجه ثبت قطعی نیست');expect(page.locator('#provider-draft-note')).to_be_visible();expect(payform.locator('button')).to_be_disabled();expect(payform.locator('[name=provider_password]')).to_have_value('');expect(page.locator('#provider-read-note')).to_contain_text('وضعیت بازخوانی شد');page.unroute('**/api/providers/change')
 actual=api(clean,'providers/status',{},ccsrf);check('lost actual provider receipt remains uncertain, revision committed once, repeat blocked',len(writes)==1 and actual==writes[0] and actual['version']==before['version']+1 and not actual['payment']['configured'] and not actual['sms']['ticket_enabled'] and not actual['sms']['active'])
 page.once('dialog',lambda dialog:dialog.accept());page.locator('#provider-discard').click();expect(payform.locator('[name=payment_provider]')).to_have_value('zarinpal');expect(payform.locator('[name=payment_api_key]')).to_have_value('');expect(page.locator('#provider-draft-note')).to_be_hidden()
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
 # Seed only this disposable CI installation via its real core; no live provider call or direct ledger insertion.
 fixture=r"""
 if(PHP_SAPI!=='cli'||getenv('GITHUB_ACTIONS')!=='true'||getenv('SOKNA_DISPOSABLE_DB')!=='YES'||$argv[1]!=='/var/lib/sokna-first-payment-clean')throw new RuntimeException('CI only');
 $root=$argv[1];$core=$root.'/releases/qa-delivery-five/core';
 require $core.'/TransactionCore.php';require $core.'/Installer.php';require_once $core.'/CustomerRuntime.php';require_once $core.'/ProviderSettings.php';
 $cfg=json_decode(file_get_contents($root.'/config.json'),true,512,JSON_THROW_ON_ERROR);
 if($cfg['db']['db_name']!==$argv[2])throw new RuntimeException('fixture database mismatch');
 [$pdo,$payment]=\SoknaEvents\Install\Installer::installedConnection($cfg,$core.'/schema.sql');
 $decisionLoaded=class_exists(\SoknaEvents\Payment\PaymentDecision::class);
 $providerQualification=['sms'=>\SoknaEvents\SmsLab\ProviderSettings::qualified('sms'),'payment'=>\SoknaEvents\SmsLab\ProviderSettings::qualified('payment')];
 if(!$payment||!$decisionLoaded||$providerQualification['sms']||$providerQualification['payment'])throw new RuntimeException('fixture payment composition mismatch: '.json_encode(['payment_candidate'=>$payment,'payment_decision_loaded'=>$decisionLoaded,'provider_qualified'=>$providerQualification],JSON_THROW_ON_ERROR));
 $c=new \SoknaEvents\SharedHost\TransactionCore($pdo,$payment);
 $q=$pdo->prepare('SELECT id,auth_epoch FROM users WHERE username=? AND enabled=1');$q->execute([$argv[3]]);$u=$q->fetch(PDO::FETCH_ASSOC);if(!$u)throw new RuntimeException('fixture manager');
 $actor=$u['id'];$epoch=(string)$u['auth_epoch'];$ring=new \SoknaEvents\TicketKeyring($cfg['keys'],'initial');
 $event='00000000-0000-4000-8000-000000000057';$start=(new DateTimeImmutable('now',new DateTimeZone('Asia/Tehran')))->modify('+2 days');
 $c->saveEvent($actor,$epoch,['id'=>$event,'version'=>0,'title'=>'QA recovery inventory','venue'=>'Synthetic','starts_at'=>$start->format('Y-m-d\TH:i'),'ends_at'=>$start->modify('+2 hours')->format('Y-m-d\TH:i'),'capacity'=>40,'slug'=>'qa-recovery-inventory','summary'=>'Synthetic','price_irr'=>'0']);
 foreach([1=>'schedule',2=>'open',3=>'publish'] as $v=>$action)$c->eventAction($actor,$epoch,$event,$v,$action);
 $type=$c->tariffList($actor,$epoch,$event)['tariffs'][0]['id'];$phone='+989120000000';$account=str_repeat('a',64);$template=str_repeat('b',64);
 for($i=0;$i<31;$i++){
  $sel=['event'=>$event,'type'=>$type,'quantity'=>1,'code'=>null];$quote=$c->quotePublic($sel);$key=bin2hex(random_bytes(16));
  $held=$c->holdPublic($phone,$sel+['first'=>'QA','last'=>'Recovery '.$i,'key'=>$key,'event_version'=>$quote['event_version'],'expected_amount_irr'=>$quote['amount_irr']]);$res=$held['reservation_id'];
  if($held['status']!=='confirmed')$c->confirmManual($actor,$epoch,['event'=>$event,'reservation'=>$res,'amount_irr'=>'0','method'=>'none','reference'=>null,'key'=>bin2hex(random_bytes(16))],$ring->activeCrypto());
  $claim=$c->claimTicketSms($phone,$res,$key,'kavenegar',$account,$template);if(!$claim['claimed'])throw new RuntimeException('fixture duplicate');
  $receipt=\SoknaEvents\SmsLab\SmsContract::result('kavenegar','delivered',(string)(900000+$i),'10');
  if($c->observeTicketSms($claim['id'],$claim['version'],$account,$template,$receipt)['state']!=='delivered')throw new RuntimeException('fixture receipt');
 }
 if((int)$pdo->query('SELECT COUNT(*) FROM ticket_sms_attempts')->fetchColumn()!==31)throw new RuntimeException('fixture count');
 """
 subprocess.run(["sudo","-u","www-data","env","GITHUB_ACTIONS=true","SOKNA_DISPOSABLE_DB=YES","php8.3","-r",fixture,root,b["db_name"],b["admin_user"]],check=True)
 check("31 synthetic ticket SMS receipts created through installed core without provider calls",True)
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
 # Actual installed maintenance UI: independent restore with synthetic SMS evidence, no external effects.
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
 check("installed recovery view exposes authenticated cutoff and populated SMS inventory",review["counts"]=={"payment":0,"refund":0,"sms":31} and review["unresolved_sms"]==0 and not review["full_history_required"] and len(review["source"]["archive_sha256"])==64)
 # The previous and next actions are read-only and preserve the last exact page on a failed read.
 def inventory_click(selector):
  with page.expect_response(lambda r:r.url.split("?")[0].endswith("/api/providers/recovery-review") and r.request.method=="POST" and r.request.post_data_json.get("review",{}).get("action")=="inventory",timeout=15000) as obs:
   page.locator(selector).click()
  assert obs.value.ok;expect(page.locator("#recovery-list")).to_be_enabled();return obs.value.json()
 page.locator("#recovery-kind").select_option("sms");expect(page.locator("#recovery-copy")).to_be_hidden()
 first=inventory_click("#recovery-list");assert first["kind"]=="sms" and len(first["rows"])==30 and first["next"]==first["rows"][-1]["id"]
 expect(page.locator("#recovery-inventory details")).to_have_count(30);expect(page.locator("#recovery-prev")).to_be_hidden();expect(page.locator("#recovery-next")).to_be_visible()
 second=inventory_click("#recovery-next");assert second["kind"]=="sms" and len(second["rows"])==1 and second["next"] is None
 expect(page.locator("#recovery-inventory details")).to_have_count(1);expect(page.locator("#recovery-next")).to_be_hidden();expect(page.locator("#recovery-prev")).to_be_visible()
 # Prepare the comparison from an actual local record, without asserting any external evidence.
 row=second['rows'][0];entry=page.locator('#recovery-inventory details').first;entry.locator('summary').click();entry.get_by_role('button',name='مقایسه این رکورد با گزارش بیرونی').click()
 cmp=page.locator('#recovery-compare');expect(cmp.locator('[name=compare_kind]')).to_have_value('sms');expect(cmp.locator('[name=compare_account]')).to_have_value(row['provider']+':'+row['account_revision']);expect(cmp.locator('[name=compare_reference]')).to_have_value(row['message_id']);expect(cmp.locator('[name=compare_state]')).to_have_value('');expect(cmp.locator('[name=compare_state]')).to_be_focused();expect(cmp.locator('[name=compare_amount]')).to_have_value('');expect(cmp.locator('[name=compare_receipt]')).to_have_value('')
 check('installed recovery prepares exact local identity without asserting external state or changing ledger',api(target,'providers/recovery-review',{'review':{'action':'status'},'username':None,'password':None},csrf)==review)
 # Restore the initial manual comparison form for the independent missing-row regression below.
 cmp.evaluate('(f)=>f.reset()');cmp.locator('[name=compare_kind]').select_option('payment');cmp.locator('..').locator('summary').click();entry.locator('summary').click()
 # Capture the actual compatible recovery panel with a populated SMS page before any credential entry.
 check("delivery recovery panel open and read control available",page.locator("#recovery-panel").evaluate("(e)=>e.open") and page.locator("#recovery-list").is_enabled())
 visual_dir=temp/"delivery-recovery-visual";visual_dir.mkdir(exist_ok=True)
 viewports=[]
 for width,height in ((390,844),(1440,1000)):
  page.set_viewport_size({"width":width,"height":height})
  page.evaluate("()=>document.fonts.ready")
  expect(page.locator("#recovery-inventory details")).to_have_count(1)
  expect(page.locator("#recovery-panel")).to_be_visible()
  geo=page.evaluate("({viewport:innerWidth,client:document.documentElement.clientWidth,scroll:document.documentElement.scrollWidth,dir:document.documentElement.dir})")
  check("delivery restored reconciliation RTL and no horizontal overflow "+str(width),geo["dir"]=="rtl" and geo["scroll"]<=geo["viewport"]+1)
  name=f"delivery-recovery-{width}.png";page.screenshot(path=str(visual_dir/name),full_page=True,animations="disabled")
  viewports.append({"width":width,"height":height,"geometry":geo,"file":name,"sha256":hashlib.sha256((visual_dir/name).read_bytes()).hexdigest()})
 (visual_dir/"recovery-visual-receipt.json").write_text(json.dumps({"format":1,"run_id":os.environ["GITHUB_RUN_ID"],"run_attempt":os.environ["GITHUB_RUN_ATTEMPT"],"commit":os.environ["GITHUB_SHA"],"destination":target,"schema_profile":"delivery-v3","actual_restored_installation":True,"provider_settings_available":True,"archive_sha256":hashlib.sha256(archive.read_bytes()).hexdigest(),"inventory_kind":"sms","inventory_total":31,"inventory_page_rows":1,"synthetic_data":True,"viewports":viewports,"production_authorized":False},ensure_ascii=False,indent=2)+"\n")
 check("delivery restored reconciliation visual screenshots and receipt saved",len(viewports)==2)
 ids=[row["id"] for row in first["rows"]+second["rows"]];assert len(set(ids))==31 and ids==sorted(ids)
 page.route("**/api/providers/recovery-review",lambda route:route.abort() if route.request.post_data_json.get("review",{}).get("action")=="inventory" else route.continue_())
 page.locator("#recovery-prev").click();expect(page.locator("#recovery-inventory-note")).to_contain_text("همچنان نمایش داده می‌شود");expect(page.locator("#recovery-inventory details")).to_have_count(1)
 with page.expect_download() as downloaded:page.locator("#recovery-copy").click()
 assert json.loads(Path(downloaded.value.path()).read_text())==second
 page.unroute("**/api/providers/recovery-review");assert inventory_click("#recovery-prev")==first
 expect(page.locator("#recovery-inventory details")).to_have_count(30);expect(page.locator("#recovery-prev")).to_be_hidden()
 page.locator("#recovery-kind").select_option("refund");expect(page.locator("#recovery-copy")).to_be_hidden();assert inventory_click("#recovery-list")=={"kind":"refund","rows":[],"next":None}
 after_review=api(target,"providers/recovery-review",{"review":{"action":"status"},"username":None,"password":None},csrf)
 check("real populated recovery paging, read failure, exact export and unchanged ledger",after_review==review)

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
 dis.locator("[name=dismiss_confirmed]").check();dis.locator("[name=dismiss_username]").fill(b["admin_user"]);dis.locator("[name=dismiss_password]").fill(b["admin_password"])
 # Observe the actual mutation, not a timer or the UI text alone. Never log the body,
 # session, credentials, references or full error strings.
 import time
 finding_before=api(target,"providers/recovery-review",{"review":{"action":"status"},"username":None,"password":None},csrf)
 finding_id=finding_before["open_findings"][0]["id"]
 assert dis.locator("[name=finding]").input_value()==finding_id
 traffic=[];client_errors=[]
 def is_dismiss_request(req):
  return req.method=="POST" and req.url.split("?")[0].endswith("/api/providers/recovery-review") and req.post_data_json.get("review",{}).get("action")=="dismiss"
 def observe_request(req):
  if is_dismiss_request(req):traffic.append({"event":"request","elapsed_ms":round((time.monotonic()-started)*1000)})
 def observe_failure(req):
  if is_dismiss_request(req):traffic.append({"event":"requestfailed","elapsed_ms":round((time.monotonic()-started)*1000)})
 def observe_response(resp):
  if is_dismiss_request(resp.request):traffic.append({"event":"response","status":resp.status,"elapsed_ms":round((time.monotonic()-started)*1000)})
 def observe_console(msg):
  if msg.type=="error":client_errors.append("console-error")
 def observe_pageerror(err):client_errors.append("page-error")
 page.on("request",observe_request);page.on("requestfailed",observe_failure);page.on("response",observe_response);page.on("console",observe_console);page.on("pageerror",observe_pageerror)
 started=time.monotonic();receipt=None
 try:
  with page.expect_response(lambda r:is_dismiss_request(r.request),timeout=30000) as response:
   dis.locator("button").click()
  actual=response.value
  assert actual.ok,("dismiss HTTP",actual.status)
  receipt=actual.json();assert receipt=={"dismissed":True,"finding":finding_id},"dismiss receipt contract"
  expect(page.locator("#recovery-result")).to_contain_text("اصلاح ورودی ثبت شد")
  expect(page.locator("#recovery-confirm button")).to_be_enabled(timeout=15000)
 finally:
  page.remove_listener("request",observe_request);page.remove_listener("requestfailed",observe_failure);page.remove_listener("response",observe_response);page.remove_listener("console",observe_console);page.remove_listener("pageerror",observe_pageerror)
  observation={"traffic":traffic,"client_error_count":len(client_errors),"receipt_verified":receipt=={"dismissed":True,"finding":finding_id},"elapsed_ms":round((time.monotonic()-started)*1000),"dismiss_button_disabled":dis.locator("button").is_disabled(),"ui_receipt_present":"اصلاح ورودی ثبت شد" in page.locator("#recovery-result").inner_text()}
  try:
   state_response=ctx.request.post(origin+target+"/api/providers/recovery-review",data={"review":{"action":"status"},"username":None,"password":None},headers={"Origin":origin,"X-CSRF-Token":csrf,"Content-Type":"application/json"},timeout=15000)
   observation["server_status_http"]=state_response.status
   if state_response.ok:
    after=state_response.json()
    observation.update({"open_findings":len(after["open_findings"]),"dismissed_findings":after["dismissed_findings"],"dismissal_completed":after["dismissal_completed"],"ledger_unchanged":after["ledger_sha256"]==finding_before["ledger_sha256"],"completed":after["completed"],"same_finding_open":any(x["id"]==finding_id for x in after["open_findings"])})
  except Exception:observation["server_status_unavailable"]=True
  print("RECOVERY_DISMISS_OBSERVATION "+json.dumps(observation,sort_keys=True),flush=True)
  (visual_dir/"recovery-dismiss-observation.json").write_text(json.dumps(observation,sort_keys=True,indent=2)+"\n")
 check("exact dismiss request receipt and persisted unrelated finding without ledger mutation",observation["receipt_verified"] and observation.get("open_findings")==0 and observation.get("dismissed_findings")==finding_before["dismissed_findings"]+1 and observation.get("ledger_unchanged") is True and observation.get("dismissal_completed") is True and observation.get("completed") is False and sum(x["event"]=="request" for x in traffic)==1)
 # A second unrelated fixture is committed by the server, but its response is lost.
 cmp.locator('[name=compare_reference]').fill('UNRELATED-QA-ROW-LOST');cmp.locator('button').click()
 expect(page.locator('#recovery-findings')).to_contain_text('مغایرت ثبت‌شده باز: 1');expect(cmp.locator('button')).to_be_enabled(timeout=15000)
 if not dis.is_visible():page.locator('#recovery-dismiss-panel summary').click()
 dis.locator('[name=dismiss_reason]').fill('Second unrelated synthetic reference');dis.locator('[name=dismiss_confirmed]').check();dis.locator('[name=dismiss_username]').fill(b['admin_user']);dis.locator('[name=dismiss_password]').fill(b['admin_password'])
 lost_id=dis.locator('[name=finding]').input_value();lost_receipts=[]
 def lose_dismiss(route):
  action=route.request.post_data_json.get('review',{}).get('action')
  if is_dismiss_request(route.request):
   response=route.fetch();assert response.ok and response.json()=={'dismissed':True,'finding':lost_id};lost_receipts.append(True);route.abort()
  elif action=='status':route.abort('failed')
  else:route.continue_()
 page.route('**/api/providers/recovery-review',lose_dismiss)
 try:
  dis.locator('button').click();expect(page.locator('#recovery-read-note')).to_contain_text('بازخوانی ناموفق بود',timeout=20000)
  expect(page.locator('#recovery-confirm button')).to_be_disabled();assert len(lost_receipts)==1
 finally:page.unroute('**/api/providers/recovery-review',lose_dismiss)
 page.reload();expect(page.locator('#recovery-result')).to_contain_text('رسید از وضعیت ذخیره‌شده بازیابی شد',timeout=20000)
 expect(page.locator('#recovery-confirm button')).to_be_enabled(timeout=15000)
 after_lost=api(target,'providers/recovery-review',{'review':{'action':'status'},'username':None,'password':None},csrf)
 check('lost committed dismiss receipt recovered after reload from exact persisted finding without resubmit',len(lost_receipts)==1 and lost_id in after_lost['dismissed_finding_ids'] and after_lost['dismissed_findings']==2 and not after_lost['open_findings'] and after_lost['ledger_sha256']==finding_before['ledger_sha256'] and after_lost['dismissal_completed'] is True and after_lost['completed'] is False)
 form=page.locator("#recovery-confirm")
 form.locator("[name=payment_report]").set_input_files({"name":"qa-payment.json","mimeType":"application/json","buffer":b'{"synthetic":true,"external_payments":[],"refunds":[]}'})
 form.locator("[name=sms_report]").set_input_files({"name":"qa-sms.json","mimeType":"application/json","buffer":json.dumps({'synthetic':True,'sms':[{'message_id':row['message_id'],'state':row['state']} for row in first['rows']+second['rows']]}).encode()})
 from datetime import timezone
 form.locator("[name=covered_through]").fill(datetime.now(timezone.utc).isoformat(timespec="seconds"))
 form.locator("[name=external_unmatched]").fill("0")
 # A wider coverage start and evidence files must survive an unchanged authoritative read.
 from datetime import timedelta
 earlier=(datetime.fromisoformat(review['source']['snapshot_started_at'])-timedelta(days=1)).isoformat(timespec="seconds")
 form.locator("[name=covered_from]").fill(earlier);through=form.locator("[name=covered_through]").input_value()
 for n in ["source_stopped","all_accounts","confirmed"]:form.locator("[name="+n+"]").check()
 page.locator("#recovery-refresh").click();expect(page.locator("#recovery-refresh")).to_be_enabled(timeout=15000)
 expect(form.locator("[name=covered_from]")).to_have_value(earlier);expect(form.locator("[name=covered_through]")).to_have_value(through)
 expect(page.locator("#recovery-local-time")).to_contain_text("تهران")
 assert form.locator("[name=payment_report]").evaluate("e=>e.files[0]?.name")=="qa-payment.json" and form.locator("[name=sms_report]").evaluate("e=>e.files[0]?.name")=="qa-sms.json"
 assert all(form.locator("[name="+n+"]").is_checked() for n in ["source_stopped","all_accounts","confirmed"])
 check("unchanged recovery status preserves wider coverage and selected report files without attestation",True)
 form.locator("[name=review_username]").fill(b["admin_user"]);form.locator("[name=review_password]").fill(b["admin_password"]);form.locator("button").click()
 expect(page.locator("#recovery-result")).to_contain_text("اظهار تطبیق ثبت شد",timeout=15000)
 expect(page.locator("#recovery-summary")).to_contain_text("اظهار تطبیق ثبت شده",timeout=15000)
 expect(page.locator("#recovery-refresh")).to_be_enabled(timeout=15000)
 done=api(target,"providers/recovery-review",{"review":{"action":"status"},"username":None,"password":None},csrf)
 check("installed manager records hashed synthetic statements without activation",done["completed"] and done["receipt"]["covered_from"]==earlier and done["receipt"]["covered_through"]==through and done["receipt"]["dismissed_findings"]==2 and ctx.request.get(origin+target+"/api/customer/session").status==404)
 archive.unlink();browser.close()
