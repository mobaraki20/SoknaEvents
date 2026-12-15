#!/usr/bin/env python3
"""Build a private first-use QA archive. Never upload the generated token or archive to a public artifact."""
import base64,hashlib,json,os,re,secrets,shutil,subprocess,sys,zipfile
from pathlib import Path
# Explicit disposable CI mode. Predictable credentials are NEVER for a real host.
ci_commit=os.environ.get("SOKNA_FACTORY_QA_COMMIT")
local_commit=os.environ.get("SOKNA_FACTORY_LOCAL_QA_COMMIT")
if ci_commit and local_commit:raise RuntimeError("ambiguous QA mode")
qa_commit=ci_commit or local_commit
private_commit=os.environ.get("SOKNA_FACTORY_PRIVATE_COMMIT")
control_profile=os.environ.get("SOKNA_FACTORY_CONTROL","fixed-v1")
standalone=os.environ.get("SOKNA_INSTALLER_FORMAT")=="standalone-v3"
v3=control_profile=="versioned-v3"
if local_commit and (not v3 or os.environ.get("GITHUB_ACTIONS")=="true" or os.environ.get("SOKNA_DISPOSABLE_DB")!="YES" or os.environ.get("SOKNA_FACTORY_OFFLINE")):raise RuntimeError("disposable local V3 only")
private_crm=os.environ.get("SOKNA_FACTORY_SCHEMA")=="allocation-crm-v7" and not qa_commit
qualification=None
if private_crm:
 from private_crm_qualification import qualify,verify_payload
 qualification=qualify(Path("."))
if v3 and not (standalone and os.environ.get("SOKNA_FACTORY_SCHEMA")=="allocation-crm-v7" and (qa_commit or (private_commit and qualification and qualification["manifest"]["control_profile"]=="versioned-v3"))):raise RuntimeError("V3 requires exact independent qualification")
if private_commit:
 if qa_commit or os.environ.get("GITHUB_ACTIONS")=="true" or not re.fullmatch(r"[0-9a-f]{40}",private_commit) or not os.environ.get("SOKNA_UPDATE_PUBLIC_KEY"):
  raise RuntimeError("private owner test build must stay outside public CI")
if qa_commit:
 if (ci_commit and os.environ.get("GITHUB_ACTIONS")!="true") or not re.fullmatch(r"[0-9a-f]{40}",qa_commit) or subprocess.check_output(["git","rev-parse","HEAD"],text=True).strip()!=qa_commit:
  raise RuntimeError("disposable CI source binding")
 if not os.environ.get("SOKNA_UPDATE_PUBLIC_KEY"):raise RuntimeError("disposable QA signer required")
 if local_commit:
  seed=hashlib.sha256(("sokna-zip-disposable-fixture-v1:"+local_commit).encode()).hexdigest()
  pk=subprocess.check_output(["php","-r",'$k=sodium_crypto_sign_seed_keypair(hex2bin($argv[1]));echo sodium_crypto_sign_publickey($k);',seed])
  if os.environ["SOKNA_UPDATE_PUBLIC_KEY"]!=base64.b64encode(pk).decode() or subprocess.check_output(["git","diff","--name-only","HEAD"],text=True).strip():raise RuntimeError("local disposable signer and clean source required")
def fixture_token(kind):
 if private_commit and os.environ.get("SOKNA_FACTORY_OWNER_TOKENS_DIR"):
  d=Path(os.environ["SOKNA_FACTORY_OWNER_TOKENS_DIR"]).resolve();p=d/("install-token.txt" if kind=="install" else "update-recovery-key.txt")
  if d.stat().st_mode&0o077 or p.is_symlink() or p.stat().st_mode&0o077:raise RuntimeError("private token permissions")
  token=p.read_text();
  if not re.fullmatch(r"[a-f0-9]{64}",token):raise RuntimeError("private token contract")
  return token
 return hashlib.sha256(("sokna-events-disposable-ci-v1:"+kind+":"+qa_commit).encode()).hexdigest() if qa_commit else secrets.token_hex(32)
out=Path(sys.argv[1]).resolve();out.mkdir(mode=0o700,parents=True,exist_ok=False)
root=out/"payload";web=root/"web";private=root/"private";core=private/"core"
core.mkdir(mode=0o700,parents=True);private.chmod(0o700)
src=Path("shared-host/phase1");ins=Path("shared-host/installer")
# Product assets are canonical, never assembled from historical QA directories.
product=Path("shared-host/product-ui")
# The upstream variable font is part of the signed UI component; reject missing,
# substituted or corrupted font bytes and missing OFL notice at build time.
tokens=(product/"tokens.css").read_text(encoding="utf-8")
font=re.search(r"@font-face\s*\{[^}]*src:url\(data:font/woff2;base64,([A-Za-z0-9+/=]+)\)",tokens)
if not font or "SIL OPEN FONT LICENSE" not in tokens or "font-weight:100 900" not in tokens:
 raise RuntimeError("licensed Vazirmatn UI font required")
font_bytes=base64.b64decode(font.group(1),validate=True)
if font_bytes[:4]!=b"wOF2" or hashlib.sha1(f"blob {len(font_bytes)}\0".encode()+font_bytes).hexdigest()!="a501289a85595158570b0c2badcb4608b042e748":
 raise RuntimeError("Vazirmatn upstream identity mismatch")
web.mkdir()
for asset in sorted(product.iterdir()):
 if not asset.is_file() or asset.is_symlink():raise RuntimeError("product UI catalog")
 shutil.copyfile(asset,web/asset.name)
for name in ["bootstrap.php","install.php","api.php","index.php","install.css","restore.php"]:shutil.copyfile(ins/name,web/name)
for name in ["TransactionCore.php","AutomaticOffers.php","EventCatalog.php","Appearance.php","ImageCodec.php","VisualSnapshot.php","TicketKeyring.php","TicketCrypto.php","ReadBoundary.php","PortableWeb.php","schema.sql"]:shutil.copyfile(src/name,core/name)
installer=(ins/"Installer.php").read_text();version=re.findall(r"^ public const PRODUCT_VERSION='([0-9]+\.[0-9]+\.[0-9]+)';$",installer,re.M)
if len(version)!=1 or installer.count("public const BUILD_ID='unbound';")!=1:raise RuntimeError("product version contract")
product_version=version[0];build_id=qa_commit or private_commit or "unbound"
(core/"Installer.php").write_text(installer.replace("public const BUILD_ID='unbound';",f"public const BUILD_ID='{build_id}';"))
schema_profile=os.environ.get("SOKNA_FACTORY_SCHEMA","legacy-v1")
crm_profile=schema_profile=="allocation-crm-v7"
media_profile=schema_profile in ("allocation-media-v6","allocation-crm-v7")
allocation=schema_profile in ("allocation-v5","allocation-media-v6","allocation-crm-v7")
if crm_profile and not (qa_commit or qualification):raise RuntimeError("CRM exact qualification required")
if media_profile and (not standalone or control_profile not in ("versioned-v2","versioned-v3")):raise RuntimeError("media schema requires standalone ZIP and versioned control")
if schema_profile not in ("legacy-v1","payment-v2","delivery-v3","venue-v4","allocation-v5","allocation-media-v6","allocation-crm-v7"):raise RuntimeError("schema profile")
if schema_profile in ("payment-v2","delivery-v3","venue-v4","allocation-v5","allocation-media-v6","allocation-crm-v7"):
 if not qa_commit and not (private_commit and schema_profile in ("delivery-v3","allocation-v5","allocation-media-v6")) and not qualification:raise RuntimeError("candidate schema requires explicit QA or private owner test profile")
 schema=subprocess.check_output(["php","-r",r'require $argv[1];echo \SoknaEvents\Install\Installer::canonicalPaymentSchema(file_get_contents($argv[2]),file_get_contents($argv[3]));',str(ins/"Installer.php"),str(src/"schema.sql"),"shared-host/payment/candidate.sql"])
 (core/"schema.sql").write_bytes(schema)
 for name in ["CheckoutRequest.php","CustomerIdentity.php","CustomerRuntime.php","CustomerWeb.php","FileOtpStore.php","OtpLab.php","OtpSmsSender.php","SmsContract.php"]:shutil.copyfile(Path("shared-host/public-identity")/name,core/name)
 for name in ["PaymentDecision.php","PaymentCoordinator.php","CustomerPayment.php","ZarinpalGateway.php"]:shutil.copyfile(Path("shared-host/payment")/name,core/name)
if schema_profile in ("delivery-v3","venue-v4","allocation-v5","allocation-media-v6","allocation-crm-v7"):
 (core/"schema.sql").write_bytes((core/"schema.sql").read_bytes()+b"\n"+Path("shared-host/sms/candidate.sql").read_bytes())
 for name in ["TicketSmsService.php","KavenegarTicketGateway.php","ProviderSettings.php"]:shutil.copyfile(Path("shared-host/sms")/name,core/name)
if schema_profile in ("venue-v4","allocation-v5","allocation-media-v6","allocation-crm-v7"):
 if not qa_commit and not (private_commit and allocation):raise RuntimeError("venue planning candidate is CI only until release qualified")
 (core/"schema.sql").write_bytes((core/"schema.sql").read_bytes()+b"\n"+Path("shared-host/seating/candidate.sql").read_bytes())
if allocation:
 if not qa_commit:
  if not private_commit or not os.environ.get("SOKNA_FACTORY_OWNER_TOKENS_DIR"):raise RuntimeError("qualified private allocation build required")
  if qualification:
   decision={"control_profile":qualification["manifest"]["control_profile"],"schema_profile":"allocation-crm-v7"}
  else:
   decision=json.loads(Path(os.environ["SOKNA_FACTORY_CONTROL_DECISION" if control_profile=="versioned-v2" else "SOKNA_FACTORY_SEAT_DECISION"]).read_text())
   if decision.get("classification")!=("CONTROL_V2_EXACT_QA_ACCEPTED_NOT_PRODUCTION" if control_profile=="versioned-v2" else "ALLOCATION_V5_EXACT_QA_ACCEPTED_NOT_PRODUCTION") or decision.get("source_commit")!=private_commit or decision.get("production_authorized") is not False or set(decision.get("checks",{}))!={"mysql-8.0","mariadb-10.6","php-8.4"} or set(decision["checks"].values())!={"PASS"} or not re.fullmatch(r"[a-f0-9]{64}",decision.get("zip_sha256","")):raise RuntimeError("allocation exact qualification required")
 (core/"schema.sql").write_bytes((core/"schema.sql").read_bytes()+b"\n"+Path("shared-host/seating/allocation-candidate.sql").read_bytes())
 if media_profile:
  if not qa_commit and decision.get("schema_profile")!=schema_profile:raise RuntimeError("exact media profile qualification required")
  ddl=[x.strip() for x in ';'.join(line for line in (src/"media-display-migration.sql").read_text().splitlines() if not line.startswith('--')).split(';') if x.strip()]
  if ddl!=["ALTER TABLE event_media ADD COLUMN display_text VARCHAR(999) NULL","ALTER TABLE event_media ADD COLUMN display_frame VARCHAR(40) NULL"]:raise RuntimeError("media migration contract")
  (core/"schema.sql").write_bytes((core/"schema.sql").read_bytes().rstrip()+b"\n"+(";\n".join(ddl)+";\n").encode())
 if crm_profile:
  ddl=(src/"contact-profiles-migration.sql").read_bytes()
  if re.findall(rb'^CREATE TABLE ([a-z_]+) \(',ddl,re.M)!=[b'contact_profiles',b'contact_reservations']:raise RuntimeError("CRM catalog")
  (core/"schema.sql").write_bytes((core/"schema.sql").read_bytes()+ddl)
for name in ["SecureEnvelope.php","BusinessSnapshot.php","Maintenance.php","BackupPolicy.php","BackupWorker.php","backup-worker.php"]:shutil.copyfile(Path("shared-host/recovery")/name,core/name)
(web/".htaccess").write_text("""Options -Indexes -MultiViews
DirectoryIndex index.php
RewriteEngine On
RewriteRule ^api/[a-z0-9/_-]+$ api.php [END]
<FilesMatch "^(?:\\.|bootstrap\\.php$|private-location\\.php$)">
 Require all denied
</FilesMatch>
Header always set X-Content-Type-Options nosniff
Header always set Referrer-Policy no-referrer
Header always set Cache-Control "no-store"
<FilesMatch "^(install|restore)\\.php$|^maintenance\\.html$">
 Header always set Referrer-Policy "same-origin"
</FilesMatch>
""")
# Explicitly opt into the updater QA package using the factory's public key.
# No private signing key is accepted by or copied into this package.
trust=os.environ.get("SOKNA_UPDATE_PUBLIC_KEY")
if control_profile not in ("fixed-v1","versioned-v2","versioned-v3") or (v3 and not trust) or (control_profile=="versioned-v2" and (not trust or not (qa_commit or (private_commit and allocation and decision.get("control_profile")=="versioned-v2")))):raise RuntimeError("versioned control requires exact factory qualification")
if trust:
 assert len(base64.b64decode(trust,validate=True))==32
 control=private/"control";control.mkdir(mode=0o700);(private/"releases").mkdir(mode=0o700)
 for name in ["Slots.php","worker.php","MigrationJournal.php","FixedGate.php","Dispatch.php","EmergencyExport.php"]:shutil.copyfile(Path("shared-host/update")/name,control/name)
 shutil.copyfile(ins/"update.php",web/"update.php")
 p=web/".htaccess";p.write_text(p.read_text().replace("install|restore","install|restore|update"))
 ui=private/"ui";engine=private/"engine";rescue=private/"rescue"
 for d in [ui,engine,rescue]:d.mkdir(mode=0o700)
 for name in ["brand-display.js","brand-icon.png","brand.html","brand.js","camera.js","components.css","events-public.html","events-public.js","events.css","events.html","events.js","maintenance.html","maintenance.js","qr-code.js","registration.css","registration.html","registration.js","reports.css","reports.html","reports.js","sms-report.js","staff.css","staff.html","staff.js","ticket-delivery.js","tokens.css","users.html","users.js","visual-snapshot.js"]:shutil.move(web/name,ui/name)
 for name in ["Control.php","MigrationControl.php"]:shutil.copyfile(Path("shared-host/update")/name,engine/name)
 for name in ["SecureEnvelope.php","BusinessSnapshot.php","Maintenance.php","TicketKeyring.php","TicketCrypto.php"]:shutil.copyfile(core/name,rescue/name)
 rescue_manifest={"format":"sokna-rescue-v2","files":{p.name:{"bytes":p.stat().st_size,"sha256":hashlib.sha256(p.read_bytes()).hexdigest()} for p in sorted(rescue.iterdir())}}
 (private/"rescue-manifest.json").write_text(json.dumps(rescue_manifest,sort_keys=True));(private/"rescue-manifest.json").chmod(0o600)
 shutil.copyfile(ins/"release-guard.js",web/"release-guard.js")
 shutil.copyfile(ins/"asset.php",web/"asset.php");shutil.copyfile(ins/"emergency.php",web/"emergency.php")
 p=web/".htaccess";p.write_text(p.read_text().replace("install|restore|update","install|restore|update|emergency|asset").replace("RewriteEngine On","RewriteEngine On\nRewriteRule ^(?!(?:install\\.css|release-guard\\.js)$)[a-z0-9-]+\\.(html|js|css|png)$ asset.php [END]"))
 components={kind:{p.name:{"bytes":p.stat().st_size,"sha256":hashlib.sha256(p.read_bytes()).hexdigest()} for p in sorted((private/kind).iterdir())} for kind in ["ui","engine"]}
 (private/"baseline-components.json").write_text(json.dumps(components));(private/"baseline-components.json").chmod(0o600)
 (private/"release-trust.pub").write_text(trust)
 recovery=fixture_token('recovery');(private/"update-recovery.json").write_text(json.dumps({"sha256":hashlib.sha256(recovery.encode()).hexdigest()}))
 (out/"update-recovery-key.txt").write_text(recovery);(out/"update-recovery-key.txt").chmod(0o600)
 schema=hashlib.sha256((core/"schema.sql").read_bytes()).hexdigest()
 base={"schema":schema,"files":{p.name:{"bytes":p.stat().st_size,"sha256":hashlib.sha256(p.read_bytes()).hexdigest()} for p in sorted(core.iterdir())}}
 (private/"baseline-core.json").write_text(json.dumps(base))
 (private/"release-state.json").write_text(json.dumps({"format":1,"current":"baseline","previous":None,"sequence":0,"high_water":0,"schema":schema,"phase":"ready","candidate":None,"recovery":None}))
 for name in ["release-trust.pub","update-recovery.json","baseline-core.json","release-state.json"]:(private/name).chmod(0o600)
if control_profile in ("versioned-v2","versioned-v3"):
 # The same exact signed gateway template used for legacy add-only provisioning.
 # Fresh installations do not require a writable document root during operation.
 gateway=re.findall(r"\$bytes=<<<'GATEWAY'\n([\s\S]*?)\nGATEWAY;",(src/"PortableWeb.php").read_text())
 if len(gateway)!=1 or not gateway[0].startswith("<?php\n") or not gateway[0].endswith("})();"):raise RuntimeError("routine gateway template")
 g=gateway[0]+"\n"
 if v3:
  a="require __DIR__.'/bootstrap.php';";assert g.count(a)==1;g=g.replace(a,a+"\ndefine('SOKNA_ROUTINE_SINGLE_UPLOAD',1);")
  a="if(in_array($action,['inspect','start'],true))";assert g.count(a)==1;g=g.replace(a,"if($action==='inspect'||($action==='start'&&$_FILES!==[]))")
  a="$dir=$anchor->activeDir();";assert g.count(a)==1;g=g.replace(a,"$dir=method_exists($anchor,'routineDir')?$anchor->routineDir():$anchor->activeDir();")
  # Only the exact inert tracking-only GET is canonicalized; no action/query
  # parameters are stripped from API or mutation requests. Existing transferred
  # gateways retain their signed bytes; the product recognizes both V3 pins.
  assert hashlib.sha256(g.encode()).hexdigest()=="20399d64b30e35f26d8d663332c1111994bf28e2e763c7dcb62ad9e561751096"
  a=" $method=$_SERVER['REQUEST_METHOD']??'';$archive=null;$action=null;";assert g.count(a)==1
  g=g.replace(a,a+"\n if($method==='GET'&&($_SERVER['QUERY_STRING']??'')==='utm_source=chatgpt.com'&&$_GET===['utm_source'=>'chatgpt.com']){header('Location: routine-update.php',true,303);exit;}")
  assert hashlib.sha256(g.encode()).hexdigest()=="3a76347815d0e3217ee0fd59375ba2390aea906473ddf3ba1855f2b950ba3ac6"
  # Fresh V3 only: retain exact historical gateway bytes and security fences.
  a="  $action=$_POST['action']??null;$keys=match($action)";assert g.count(a)==1;g=g.replace(a,"  if($_POST===[]&&$_FILES===[]&&(int)($_SERVER['CONTENT_LENGTH']??0)>0){$p=(string)ini_get('post_max_size');$n=function_exists('ini_parse_quantity')?@ini_parse_quantity($p):0;if($n>0&&(int)$_SERVER['CONTENT_LENGTH']>$n)throw new RuntimeException('upload post limit');if(!filter_var(ini_get('file_uploads'),FILTER_VALIDATE_BOOLEAN))throw new RuntimeException('upload disabled');throw new RuntimeException('upload request empty');}\n  $action=$_POST['action']??null;$keys=match($action)")
  a="{$f=$_FILES['archive']??null;if(count($_FILES)!==1||!is_array($f)||($f['error']??null)!==UPLOAD_ERR_OK||!is_int($f['size']??null)||$f['size']<1||$f['size']>34603008||!is_string($f['tmp_name']??null)||!is_uploaded_file($f['tmp_name']))throw new RuntimeException('archive required');$archive=$f['tmp_name'];}";assert g.count(a)==1;g=g.replace(a,"{$f=$_FILES['archive']??null;if(!filter_var(ini_get('file_uploads'),FILTER_VALIDATE_BOOLEAN))throw new RuntimeException('upload disabled');if(count($_FILES)!==1||!is_array($f))throw new RuntimeException('upload missing');$err=$f['error']??null;if($err!==UPLOAD_ERR_OK)throw new RuntimeException(match($err){UPLOAD_ERR_INI_SIZE=>'upload ini limit',UPLOAD_ERR_FORM_SIZE=>'upload form limit',UPLOAD_ERR_PARTIAL=>'upload partial',UPLOAD_ERR_NO_FILE=>'upload missing',UPLOAD_ERR_NO_TMP_DIR=>'upload tmp missing',UPLOAD_ERR_CANT_WRITE=>'upload tmp write',UPLOAD_ERR_EXTENSION=>'upload extension',default=>'archive required'});if(!is_int($f['size']??null)||$f['size']<1||$f['size']>34603008||!is_string($f['tmp_name']??null)||!is_uploaded_file($f['tmp_name']))throw new RuntimeException('archive required');$archive=$f['tmp_name'];}")
  a="'archive required'=>'فایل ZIP معتبر انتخاب کنید؛ محدودیت اندازه بارگذاری هاست را بررسی کنید.',";assert g.count(a)==1;g=g.replace(a,"'archive required'=>'فایل ZIP معتبر انتخاب کنید؛ محدودیت اندازه بارگذاری هاست را بررسی کنید.','upload post limit'=>'حجم درخواست از سقف مؤثر post_max_size هاست بیشتر است.','upload ini limit'=>'حجم فایل از سقف مؤثر upload_max_filesize هاست بیشتر است.','upload form limit'=>'حجم فایل از سقف فرم بیشتر است.','upload partial'=>'فایل ناقص دریافت شد؛ ارتباط یا مهلت بارگذاری را بررسی کنید.','upload missing'=>'فایل در درخواست به PHP نرسیده است.','upload tmp missing'=>'پوشه موقت بارگذاری PHP در دسترس نیست.','upload tmp write'=>'PHP نتوانست فایل را در پوشه موقت بنویسد.','upload extension'=>'یک افزونه PHP دریافت فایل را متوقف کرده است.','upload disabled'=>'بارگذاری فایل در PHP غیرفعال است.','upload request empty'=>'بدنه درخواست به PHP نرسیده یا قابل خواندن نبوده است.','routine requirements'=>'پیش\u200cنیازهای محیط PHP (حداقل ۸٫۳ و افزونه\u200cهای ضروری) برقرار نیست.',")
  a="'routine changed','pending update'=>409,default=>400";assert g.count(a)==1;g=g.replace(a,"'routine changed','pending update'=>409,'upload post limit','upload ini limit','upload form limit'=>413,default=>400")
  assert hashlib.sha256(g.encode()).hexdigest()=="ca5fdeebdac2ae1e5b237379557ec5c7f261fe43f1e5159b180f9d26bf2f7609"
 (web/"routine-update.php").write_text(g)
 subprocess.run(["php","-l",str(web/"routine-update.php")],check=True,stdout=subprocess.DEVNULL)
 p=web/".htaccess";p.write_text(p.read_text().replace("install|restore|update|emergency|asset","install|restore|update|emergency|asset|routine-update"))
 shutil.copyfile(Path("shared-host/update/ControlAnchorV3.php" if v3 else "shared-host/update/ControlAnchor.php"),control/"ControlAnchor.php")
 if v3:
  shutil.copyfile(Path("shared-host/update/EmergencyExportV3.php"),control/"EmergencyExport.php")
  p=web/"update.php";g=p.read_text();a="2 / <?=ue((string)$result['control_sequence'])?>";assert g.count(a)==1;g=g.replace(a,"<?=ue((string)($result['control_protocol']??2))?> / <?=ue((string)$result['control_sequence'])?>");p.write_text(g)
  p=web/"emergency.php";g=p.read_text();a="['pinned','automatic','control','post-migration']";assert g.count(a)==1;g=g.replace(a,"['pinned','automatic','control','post-migration','chain']");a='<option value="post-migration"';assert g.count(a)==1;g=g.replace(a,"""<option value="chain" <?=$selected==='chain'?'selected':''?>>نقطهٔ اصلی پیش از کل زنجیره</option>"""+a);p.write_text(g)
 (private/"control-releases").mkdir(mode=0o700)
 names=["Dispatch.php","FixedGate.php","MigrationJournal.php","Slots.php"]
 raw=json.dumps({"format":3 if v3 else 2,"files":{n:{"bytes":(control/n).stat().st_size,"sha256":hashlib.sha256((control/n).read_bytes()).hexdigest()} for n in names}},sort_keys=True,separators=(",",":"))
 (private/"control-baseline.json").write_text(raw)
 (private/"control-state.json").write_text(json.dumps({"format":3 if v3 else 2,"active":hashlib.sha256(raw.encode()).hexdigest(),"previous":None,"sequence":0,"high_water":0,"phase":"ready","candidate":None,"guard":None,"recovery":None}))
 for n in ["control-baseline.json","control-state.json"]:(private/n).chmod(0o600)
 p=web/"bootstrap.php";p.write_text(p.read_text().replace("declare(strict_types=1);","declare(strict_types=1);\ndefine('SOKNA_CONTROL_V2',true);"+("\ndefine('SOKNA_CONTROL_V3',true);" if v3 else ""),1))
if not standalone:
 token=fixture_token('install')
 (private/"install-token.json").write_text(json.dumps({"sha256":hashlib.sha256(token.encode()).hexdigest()}))
 (private/"install-token.json").chmod(0o600)
manifest={"product_version":product_version,"build_id":build_id,"release":"shared-host-first-use-qa1","status":"PRIVATE_FIRST_USE_QA_NOT_PRODUCTION","files":{},"directories":["private/releases"] if trust else []}
if control_profile in ("versioned-v2","versioned-v3"):manifest["directories"].append("private/control-releases");manifest["control_profile"]=control_profile
if qa_commit:manifest.update({"source_commit":qa_commit,"factory_profile":"disposable-local-v3-v1" if local_commit else "disposable-ci-v1","schema_profile":schema_profile})
if private_commit:manifest.update({"source_commit":private_commit,"factory_profile":"owner-private-test-v1","schema_profile":schema_profile,"status":"PRIVATE_INTEGRATED_TEST_INSTALL_NOT_PRODUCTION"})
for f in sorted(root.rglob("*")):
 if f.is_file():manifest["files"][f.relative_to(root).as_posix()]={"bytes":f.stat().st_size,"sha256":hashlib.sha256(f.read_bytes()).hexdigest()}
if qualification:
 verify_payload(qualification,manifest,lambda n:(root/n).read_bytes())
elif private_commit and allocation:
 private_differences={"private/release-trust.pub","private/install-token.json","private/update-recovery.json"}
 if decision.get("payload")!={n:v for n,v in manifest["files"].items() if n not in private_differences} or decision.get("schema_sha256")!=manifest["files"]["private/core/schema.sql"]["sha256"] or decision.get("wrapper_template_sha256")!=hashlib.sha256((ins/"universal.php").read_bytes()).hexdigest():raise RuntimeError("private payload does not match exact accepted QA composition")
(root/"MANIFEST.json").write_text(json.dumps(manifest,indent=2))
zip_path=out/("SOKNA-EVENTS-PRIVATE-INTEGRATED-TEST.zip" if private_commit else "SOKNA-EVENTS-SHARED-HOST-FIRST-USE-QA.zip")
with zipfile.ZipFile(zip_path,"w",compression=zipfile.ZIP_DEFLATED) as z:
 for f in sorted(root.rglob("*")):
  if f.is_file():
   name=f.relative_to(root).as_posix()
   if qa_commit:
    i=zipfile.ZipInfo(name,(1980,1,1,0,0,0));i.create_system=3;i.external_attr=0o100600<<16
    z.writestr(i,f.read_bytes(),compress_type=zipfile.ZIP_STORED)
   else:z.write(f,name)
 for name in manifest["directories"]:
  if qa_commit:
   i=zipfile.ZipInfo(name+"/",(1980,1,1,0,0,0));i.create_system=3;i.external_attr=(0o40700<<16)|0x10;z.writestr(i,b"")
  else:z.write(root/name,name+"/")
zip_path.chmod(0o600)
if not standalone:
 (out/"install-token.txt").write_text(token);(out/"install-token.txt").chmod(0o600)
with zipfile.ZipFile(zip_path) as z:
 assert z.testzip() is None
 assert set(z.namelist())==set(manifest["files"])|{"MANIFEST.json"}|{n+"/" for n in manifest["directories"]}
 for name,m in manifest["files"].items():
  data=z.read(name);assert len(data)==m["bytes"] and hashlib.sha256(data).hexdigest()==m["sha256"]
print("PASS exact QA ZIP manifest",len(manifest["files"]),"payload files")
print("SHA256",hashlib.sha256(zip_path.read_bytes()).hexdigest())
