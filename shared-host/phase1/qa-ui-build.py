#!/usr/bin/env python3
"""Build a synthetic CI public tree from the accepted 0.4.75 UI sources, not a ZIP."""
from pathlib import Path
import re, shutil, sys
root=Path(sys.argv[1])
root.mkdir(parents=True,exist_ok=True)
baseline=Path("qa/staff-browser-v0450/public")
names="brand-icon.png camera.js components.css events-public.html events-public.js events.css qr-code.js sms-report.js staff.css staff.html staff.js tokens.css".split()
sources={n:baseline/n for n in names}
for folder,names in [
 ("qa/brand-web-v0471/public","events.html events.js"),
 ("qa/private-stage-v0465/public","registration.html registration.js registration.css"),
 ("qa/visual-web-v0473/candidate/visual-snapshots/public","reports.html reports.js reports.css ticket-delivery.js visual-snapshot.js"),
 ("qa/lifecycle-web-v0475/candidate/staff-lifecycle/public","users.html users.js"),
 ("qa/brand-web-v0471/candidate/brand/public","brand.html brand.js brand-display.js")
]:
 for n in names.split(): sources[n]=Path(folder)/n
for name,source in sources.items():
 if source.suffix not in (".html",".js",".css"): shutil.copyfile(source,root/name);continue
 data=source.read_text()
 if source.suffix==".js":
  data=data.replace("'/api/","'api/").replace('"/api/','"api/').replace("'/brand-icon.png'","'brand-icon.png'").replace('"/brand-icon.png"','"brand-icon.png"')
  data=re.sub(r"(['\"])(registration-pending-v1|confirmation-pending-v1|events-staff-unresolved|[A-Za-z0-9_-]*admission[A-Za-z0-9_-]*pending[A-Za-z0-9_-]*|[A-Za-z0-9_-]*pending[A-Za-z0-9_-]*qr[A-Za-z0-9_-]*)(\1)",r"(location.pathname.replace(/[^/]+$/, '')+\1\2\3)",data)
 if name.endswith(".html"):
  data=data.replace("</head>",'<script defer src="brand-display.js"></script></head>')
  if name=="registration.html": data=data.replace('<script defer src="ticket-delivery.js">','<script defer src="visual-snapshot.js"></script><script defer src="ticket-delivery.js">')
  data=data.replace('<script defer src="sms-report.js"></script>','')
 if name=="ticket-delivery.js":
  # Reuse the qualified card renderer: owners receive JPG, staff keep PNG.
  changes=[
   ("fullImage=null;ownerAccess=null;","fullImage=null;ownerAccess=null;by('ticket-full').dataset.ready='false';"),
   ("fullImage=blob;},'image/png');","{fullImage=blob;by('ticket-full').dataset.ready='true';}},ownerAccess!==null?'image/jpeg':'image/png',0.96);"),
   ("a.download='sokna-ticket.png';","a.download=blob.type==='image/jpeg'?'sokna-ticket.jpg':'sokna-ticket.png';"),
   ("new File([blob],'sokna-ticket.png',{type:'image/png'})","new File([blob],blob.type==='image/jpeg'?'sokna-ticket.jpg':'sokna-ticket.png',{type:blob.type})")
  ]
  for old,new in changes:
   if data.count(old)!=1:raise RuntimeError("ticket renderer contract changed")
   data=data.replace(old,new)
 if name=="events-public.html":
  data=data.replace('<script defer src="events-public.js">','<script defer src="qr-code.js"></script><script defer src="visual-snapshot.js"></script><script defer src="ticket-delivery.js"></script><script defer src="events-public.js">')
  data=data.replace("نمای آزمایشگاهی کاتالوگ · ثبت‌نام عمومی و پرداخت آنلاین در این مرحله فعال نیست.","ثبت‌نام در صورت آماده بودن سرویس فعال می‌شود؛ پرداخت آنلاین در این نسخه فعال نیست.")
  registration=sources["registration.html"].read_text()
  ticket=re.search(r'<section id="ticket-card".*?</section>',registration,re.S)
  if not ticket:raise RuntimeError("owner ticket card missing")
  panel=Path(__file__).with_name("customer-panel.html").read_text()
  data=data.replace('</main>',panel+ticket.group(0)+'</main>')
 if name=="events-public.js":
  data=data.replace("renderTariffs(c,e);","renderTariffs(c,e);window.SoknaCheckout?.select(e);")
  data=data.replace("const current=++generation;","window.SoknaCheckout?.select(null);const current=++generation;")
  data=data.replace("در این نسخه آزمایشی، خرید و رزرو فعال نیست.","ثبت رزرو به دسترسی سامانه ثبت‌نام بستگی دارد.")
  data+="\n"+Path(__file__).with_name("customer-checkout.js").read_text()
 (root/name).write_text(data)
shutil.copyfile(Path(__file__).with_name("qa-front.php"),root/"_qa.php")
(root/".htaccess").write_text("""Options -Indexes -MultiViews
DirectoryIndex events.html
RewriteEngine On
RewriteRule ^api/[a-z0-9/_-]+$ _qa.php [END]
RewriteCond %{THE_REQUEST} "\\\\s/+[^? ]*_qa\\\\.php" [NC]
RewriteRule ^_qa\\.php$ - [R=404,L]
<FilesMatch "^\\.">
 Require all denied
</FilesMatch>
Header always set X-Content-Type-Options nosniff
Header always set Referrer-Policy no-referrer
Header always set Cache-Control "no-store"
""")
print("Existing UI assembled:",len(sources),"assets")
