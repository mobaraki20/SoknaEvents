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
  # SMS report renderer remains hidden until the installed capability is confirmed.
 if name=="registration.html":
  panel=Path(__file__).with_name("ticket-management.html").read_text()
  data=data.replace('<section id="ticket-card"',panel+'<section id="ticket-card"')
 if name=="registration.js":
  data=data.replace("let csrf='',auth=false,","let smsReady=false,smsPollReady=false,ticketManage=false,reissueDraft=null;\nlet csrf='',auth=false,")
  data=data.replace("function clear(){","function clear(){clearReissue();").replace("async function page(after=null){","async function page(after=null){clearReissue();")
  data=data.replace("csrf=d.csrf;view(d.authenticated);","csrf=d.csrf;ticketManage=d.ticket_management===true;smsReady=d.sms_report===true;smsPollReady=d.sms_poll===true;view(d.authenticated);")
  data=data.replace("if(smsHistory&&","if(smsReady&&smsHistory&&")
  data=data.replace("b=>api(\'api/sms/report\',b,true),run);","b=>api(\'api/sms/report\',b,true),run,b=>api(\'api/sms/refresh\',b,true),()=>smsPollReady);")
  data=data.replace("return el;});if(!nodes.length)","if(ticketManage&&x.status==='confirmed'){const b=document.createElement('button');b.type='button';b.className='btn reissue-open';b.textContent='مدیریت بلیت';b.onclick=()=>openReissue(x);el.append(b);}return el;});if(!nodes.length)")
  data=data.replace("||!!adjustDraft","||!!adjustDraft||!!reissueDraft").replace("||adjustDraft","||adjustDraft||reissueDraft")
  data=data.replace("function dirty(){return !!confirmDraft","function dirty(){return !!reissueDraft||!!confirmDraft")
  data=data.replace("function lock(v){","function lock(v){").replace("function clear(){","function clear(){")
  data=data.replace("window.SoknaDelivery?.init();",""+Path(__file__).with_name("ticket-management.js").read_text()+"\nwindow.SoknaDelivery?.init();")
 if name=="reports.html":
  data=data.replace('<p id="finance-note" class="muted"></p>','<p id="finance-note" class="muted"></p><section id="online-payments" class="stack" hidden><h3>وضعیت پرداخت آنلاین</h3><div id="online-payment-metrics" class="report-grid"></div><p class="muted">موارد نیازمند بررسی ممکن است هم‌زمان در یکی از وضعیت‌ها شمرده شوند. مبلغ درخواست، دریافتی قطعی نیست.</p></section>')
  data=data.replace('<div id="online-payment-metrics" class="report-grid"></div>','<div id="online-payment-metrics" class="report-grid"></div>'+Path(__file__).with_name("payment-worklist.html").read_text())
 if name=="reports.js":
  data=data.replace("show('sms-open',true);","show('sms-open',false);")
  data=data.replace("let csrf=", "let smsPollReady=false;let csrf=")
  data=data.replace("auth=s.authenticated;show('work',auth);","auth=s.authenticated;smsPollReady=s.sms_poll===true;show('sms-open',auth&&s.sms_report===true);show('work',auth);")
  data=data.replace("b=>request('sms/report',b),run);","b=>request('sms/report',b),run,b=>request('sms/refresh',b),()=>smsPollReady);")
  data=data.replace("smsHistory?.clear();","smsHistory?.clear();show('online-payments',false);$('online-payment-metrics').replaceChildren();")
  data=data.replace("function metric(root,label,value)", "function onlineRows(r){if(r.finance===null||r.online_payments===undefined)return [];const o=r.online_payments;const rows=[];for(const [k,l] of Object.entries({total:'کل درخواست‌ها',prepared:'آماده ارسال',dispatching:'ارسال نامشخص',pending:'در انتظار',unknown:'نتیجه نامشخص',credited:'ثبت قطعی',review:'متوقف برای بررسی',failed:'ناموفق',review_required:'نیازمند بررسی'})){if(!Number.isSafeInteger(o[k])||o[k]<0)throw Error('آمار پرداخت نامعتبر است.');rows.push([l,String(o[k]),'درخواست']);}for(const [k,l] of [['receipts_irr','دریافتی آنلاین قطعی'],['refunds_irr','برگشت آنلاین قطعی']]){if(typeof o[k]!=='string'||! /^\\d+$/.test(o[k]))throw Error('مبلغ پرداخت نامعتبر است.');rows.push([l,o[k],'ریال']);}return rows;}\nfunction metric(root,label,value)")
  data=data.replace("show('report',true);}","const online=onlineRows(r);if(online.length){for(const [label,value,unit] of online)metric('online-payment-metrics',label,unit==='ریال'?money(value)+' تومان':fa(Number(value)));show('online-payments',true);}show('report',true);}")
  data=data.replace(" return '\\uFEFF'+"," rows.push(...onlineRows(r));\n return '\\uFEFF'+")
  data=data.replace("function clear(){","function clear(){window.SoknaPaymentWorklist?.clear();")
  data=data.replace("csrf=s.csrf;auth=s.authenticated;","csrf=s.csrf;auth=s.authenticated;window.SoknaPaymentWorklist?.capability(s);")
  data=data.replace("show('online-payments',true);","show('online-payments',true);window.SoknaPaymentWorklist?.ready(r.event);")
  data+="\n"+Path(__file__).with_name("payment-worklist.js").read_text()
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
  data=data.replace("window.addEventListener(\'hashchange\',load);","window.addEventListener(\'hashchange\',()=>{window.SoknaCheckout?.readLink();load();});").replace("document.getElementById(\'catalog-retry\').addEventListener(\'click\',load);load();","document.getElementById(\'catalog-retry\').addEventListener(\'click\',load);")
  data+="\n"+Path(__file__).with_name("customer-checkout.js").read_text()+"\nload();\n"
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
