#!/usr/bin/env python3
"""Build a private first-use QA archive. Never upload the generated token or archive to a public artifact."""
import hashlib,json,os,secrets,shutil,subprocess,sys,zipfile
from pathlib import Path
out=Path(sys.argv[1]).resolve();out.mkdir(mode=0o700,parents=True,exist_ok=False)
root=out/"payload";web=root/"web";private=root/"private";core=private/"core"
core.mkdir(mode=0o700,parents=True);private.chmod(0o700)
src=Path("shared-host/phase1");ins=Path("shared-host/installer")
subprocess.run([sys.executable,str(src/"qa-ui-build.py"),str(web)],check=True)
(web/"_qa.php").unlink()
for name in ["bootstrap.php","install.php","api.php","index.php","install.css","maintenance.html","maintenance.js","restore.php"]:shutil.copyfile(ins/name,web/name)
for name in ["TransactionCore.php","AutomaticOffers.php","EventCatalog.php","Appearance.php","ImageCodec.php","VisualSnapshot.php","TicketKeyring.php","TicketCrypto.php","ReadBoundary.php","PortableWeb.php","schema.sql"]:shutil.copyfile(src/name,core/name)
shutil.copyfile(ins/"Installer.php",core/"Installer.php")
for name in ["SecureEnvelope.php","BusinessSnapshot.php","Maintenance.php","BackupPolicy.php","BackupWorker.php","backup-worker.php"]:shutil.copyfile(Path("shared-host/recovery")/name,core/name)
p=web/"events.html";p.write_text(p.read_text().replace('<button class="btn" id="logout"','<a class="btn" id="maintenance-link" href="maintenance.html" hidden>پشتیبان‌گیری</a><button class="btn" id="logout"'))
p=web/"events.js";p.write_text(p.read_text().replace("show('iam-link',false);","show('maintenance-link',false);show('iam-link',false);").replace("show('brand-link',authenticated&&s.brand_settings===true);","show('brand-link',authenticated&&s.brand_settings===true);show('maintenance-link',authenticated&&s.maintenance===true);"))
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
token=secrets.token_hex(32)
(private/"install-token.json").write_text(json.dumps({"sha256":hashlib.sha256(token.encode()).hexdigest()}))
(private/"install-token.json").chmod(0o600)
manifest={"release":"shared-host-first-use-qa1","status":"PRIVATE_FIRST_USE_QA_NOT_PRODUCTION","files":{}}
for f in sorted(root.rglob("*")):
 if f.is_file():manifest["files"][f.relative_to(root).as_posix()]={"bytes":f.stat().st_size,"sha256":hashlib.sha256(f.read_bytes()).hexdigest()}
(root/"MANIFEST.json").write_text(json.dumps(manifest,indent=2))
zip_path=out/"SOKNA-EVENTS-SHARED-HOST-FIRST-USE-QA.zip"
with zipfile.ZipFile(zip_path,"w",compression=zipfile.ZIP_DEFLATED) as z:
 for f in sorted(root.rglob("*")):
  if f.is_file():z.write(f,f.relative_to(root).as_posix())
zip_path.chmod(0o600)
(out/"install-token.txt").write_text(token);(out/"install-token.txt").chmod(0o600)
with zipfile.ZipFile(zip_path) as z:
 assert z.testzip() is None
 assert set(z.namelist())==set(manifest["files"])|{"MANIFEST.json"}
 for name,m in manifest["files"].items():
  data=z.read(name);assert len(data)==m["bytes"] and hashlib.sha256(data).hexdigest()==m["sha256"]
print("PASS exact QA ZIP manifest",len(manifest["files"]),"payload files")
print("SHA256",hashlib.sha256(zip_path.read_bytes()).hexdigest())
