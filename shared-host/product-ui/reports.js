'use strict';
(()=>{
const lifecycle=window.SoknaPage.current();
const $=id=>document.getElementById(id),show=(id,v)=>$(id).hidden=!v,fa=n=>n.toLocaleString('fa-IR');
const paymentTimeFormat=new Intl.DateTimeFormat('fa-IR-u-ca-persian',{dateStyle:'short',timeStyle:'medium',timeZone:'Asia/Tehran'});
function paymentTime(value){const d=new Date(value);return typeof value==='string'&&Number.isFinite(d.getTime())?paymentTimeFormat.format(d)+' (تهران)':'زمان نامعتبر';}
let smsPollReady=false;let csrf='',auth=false,busy=false,receiptEvent=null;
const statusLabels={draft:'پیش‌نویس',scheduled:'برنامه‌ریزی‌شده',active:'فعال',completed:'پایان‌یافته',cancelled:'لغوشده'};
function note(msg,error=false){const login=!$('login').hidden;$('login-note').textContent=login?msg:'';show('login-note',login&&!!msg);$('login-note').classList.toggle('error',error);show('note',!login&&!!msg);$('note').textContent=login?'':msg;$('note').classList.toggle('error',error);}
function sessionFailure(){resetExportOptions();show('refresh',false);auth=false;csrf='';clearReceiptNotice();clear();window.SoknaShell?.session({authenticated:false});$('event').replaceChildren();show('work',false);show('logout',false);show('login',false);show('reports-pagehead',false);show('session-retry',true);}
let receiptFocus=null;
function clearReceiptNotice(){receiptFocus=null;receiptEvent=null;show('finance-receipt-dismiss',false);$('finance-receipt').classList.remove('receipt-read-complete');show('finance-receipt',false);show('finance-read-error',false);show('finance-read-retry',false);$('finance-receipt-success').textContent='';}
function confirmedRefund(event,receipt){clearReceiptNotice();receiptEvent=event;show('finance-receipt',true);$('finance-receipt-success').textContent='برگشت انجام‌شده در دفتر مالی ثبت شد. سامانه هیچ وجهی منتقل نکرد.'+(receipt?' مبلغ ثبت‌شده: '+money(receipt.recorded_irr)+' تومان؛ مانده: '+money(receipt.remaining_irr)+' تومان؛ نسخه رزرو: '+fa(receipt.version)+'.':'');show('finance-read-error',false);show('finance-read-retry',false);note('');receiptFocus='finance-receipt-title';}
async function reloadReceiptReport(){const id=receiptEvent;if(!auth||!id||$('event').value!==id)return;show('finance-read-error',false);show('finance-read-retry',false);try{await loadReport();if(!auth||receiptEvent!==id)return;await window.SoknaPaymentWorklist.reload();if(auth&&receiptEvent===id){$('finance-receipt').classList.add('receipt-read-complete');show('finance-receipt-dismiss',true);receiptFocus='finance-receipt-dismiss';}}catch(e){if(e.status===401||e.status===403){clearReceiptNotice();clear();note(e.message,true);}else if(auth&&receiptEvent===id){show('finance-read-error',true);show('finance-read-retry',true);note('');receiptFocus='finance-read-retry';}}}
function clearPrintSnapshot(){document.getElementById('report-print-snapshot')?.remove();document.body.classList.remove('report-print-active');}
let exportGeneration=0;
const exportGroups=['capacity','bookings','attendance','finance','seating'];
function resetExportOptions(){for(const k of exportGroups)$('export-'+k).checked=true;$('export-title').value=$('export-comment').value='';$('report-export-options').open=false;show('export-finance-field',false);show('export-seating-field',false);}
function readExportOptions(){const groups=exportGroups.filter(k=>$('export-'+k).checked&&(k!=='finance'||!$('export-finance-field').hidden)&&(k!=='seating'||!$('export-seating-field').hidden));if(!groups.length){note('حداقل یک بخش گزارش را برای خروجی انتخاب کنید.',true);$('report-export-options').open=true;$('export-capacity').focus();return null;}return {groups,title:$('export-title').value.trim(),comment:$('export-comment').value.trim()};}
const includeExport=(options,group)=>!options||options.groups.includes(group);
function cancelExport(){++exportGeneration;clearPrintSnapshot();}
lifecycle.on(window,'afterprint',clearPrintSnapshot);
lifecycle.on(window,'pagehide',()=>{cancelExport();clearReceiptNotice();});
lifecycle.on(document,'visibilitychange',()=>{if(document.hidden)cancelExport();});
function clear(){clearPrintSnapshot();show('seat-report',false);$('seat-report-map').replaceChildren();$('seat-report-groups').replaceChildren();window.SoknaPaymentWorklist?.clear();const brand=$('report-brand');if(brand)brand.replaceChildren();smsHistory?.clear();show('online-payments',false);$('online-attention').textContent='';$('online-payment-metrics').replaceChildren();show('finance-panel',true);$('finance-panel').classList.remove('restricted-finance');$('finance-panel').querySelector('h2').hidden=false;show('finance',true);show('report',false);for(const id of ['capacity','categories','bookings','attendance','finance'])$(id).replaceChildren();$('event-title').textContent=$('as-of').textContent=$('finance-note').textContent='';}
function lock(v){busy=v;$('report').setAttribute('aria-busy',String(v));for(const el of document.querySelectorAll('button,select,input,textarea'))el.disabled=v||el.id==='event'&&!el.options.length;window.SoknaPaymentWorklist?.sync();}
async function request(path,b){const r=await fetch('api/'+path,{method:b===undefined?'GET':'POST',credentials:'same-origin',cache:'no-store',...(b===undefined?{}:{headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},body:JSON.stringify(b)})});if(!r.ok){if(path!=='login'&&(r.status===401||r.status===403&&path==='report/events'))sessionFailure();const error=Error(r.status===403?'مجوز مشاهده این گزارش را ندارید.':r.status===401?(path==='login'?'نام کاربری یا رمز عبور درست نیست.':'نشست پایان یافته؛ دوباره بررسی کنید.'):'دریافت گزارش ممکن نیست؛ دوباره تلاش کنید.');error.status=r.status;throw error;}return r.json();}
async function run(fn){if(busy)return;lock(true);try{await fn();}catch(e){clear();show('refresh',auth&&!$('reports-pagehead').hidden&&receiptEvent===null);note(e.message||'خطا در دریافت گزارش',true);}finally{lock(false);const target=receiptFocus;receiptFocus=null;if(target&&auth&&receiptEvent===$('event').value&&!$('finance-receipt').hidden){const el=$(target);if(!el.hidden&&!el.disabled)el.focus({preventScroll:true});}}}
function money(s){if(typeof s!=='string'||! /^-?\d+$/.test(s))throw Error('مبلغ گزارش نامعتبر است.');const n=BigInt(s),a=n<0n?-n:n;return(n<0n?'−':'')+fa(a/10n)+(a%10n?'٫'+fa(a%10n):'');}
function onlineRows(r){if(r.finance===null||r.online_payments===undefined)return [];const o=r.online_payments;const rows=[];for(const [k,l] of Object.entries({total:'کل درخواست‌ها',prepared:'آماده ارسال',dispatching:'ارسال نامشخص',pending:'در انتظار',unknown:'نتیجه نامشخص',credited:'ثبت قطعی',review:'متوقف برای بررسی',failed:'ناموفق',review_required:'نیازمند بررسی'})){if(!Number.isSafeInteger(o[k])||o[k]<0)throw Error('آمار پرداخت نامعتبر است.');rows.push([l,String(o[k]),'درخواست']);}for(const [k,l] of [['receipts_irr','دریافتی آنلاین قطعی'],['refunds_irr','برگشت آنلاین قطعی']]){if(typeof o[k]!=='string'||! /^\d+$/.test(o[k]))throw Error('مبلغ پرداخت نامعتبر است.');rows.push([l,o[k],'ریال']);}return rows;}
function metric(root,label,value){const d=document.createElement('div'),l=document.createElement('small'),v=document.createElement('strong');d.className='report-metric'+(root==='finance'&&label==='دریافتی خالص'?' report-net':'');l.textContent=label;v.textContent=value;d.append(l,v);$(root).append(d);}
 function seatGroups(r){if(!r.seating)return [];const g=r.seating.groups;if(!g||typeof g!=='object')throw Error('گروه‌های گزارش صندلی نامعتبر است.');return [['section','جایگاه'],['row','ردیف'],['tariff','تعرفه']].map(([dim,title])=>{if(!Array.isArray(g[dim]))throw Error('گروه‌های گزارش صندلی نامعتبر است.');return {dim,title,rows:g[dim].map(row=>{if(!row||typeof row.label!=='string')throw Error('عنوان گزارش صندلی نامعتبر است.');const counts=[['ظرفیت','capacity'],['قطعی','confirmed'],['اشغال','occupied'],['آزاد فیزیکی','physical_free'],['غیرقابل فروش','blocked']].map(([label,key])=>{if(!Number.isSafeInteger(row[key])||row[key]<0)throw Error('آمار صندلی نامعتبر است.');return [label,row[key]];});const sales=r.finance!==null&&row.sales_irr!==undefined?row.sales_irr:null;if(sales!==null&&(typeof sales!=='string'||! /^\d+$/.test(sales)))throw Error('مبلغ فروش صندلی نامعتبر است.');return {label:row.label,counts,sales};})};});}
 async function render(r){clear();if(r.visual!==undefined){const v=r.visual;if(!SoknaVisualSnapshot.validate(v))throw Error('هویت گزارش نامعتبر است.');const logo=await SoknaVisualSnapshot.logo(v);const head=$('report-brand');if(!auth||document.hidden)throw Error('گزارش در دسترس نیست.');if(logo){logo.alt='';logo.width=64;logo.height=64;logo.style.objectFit='contain';head.append(logo);}const label=document.createElement('b'),revision=document.createElement('small');label.textContent=v.display_name+' · '+v.product_name;revision.textContent='نسخه هویت '+fa(v.revision);label.style.color=SoknaVisualSnapshot.colors[v.palette];head.append(label,revision);head.style.borderBottom='3px solid '+SoknaVisualSnapshot.colors[v.palette];}if(typeof r.title!=='string'||typeof r.as_of!=='string'||!Number.isFinite(Date.parse(r.as_of)))throw Error('پاسخ گزارش نامعتبر است.');$('event-title').textContent=r.title+' · '+(statusLabels[r.status]||'—');$('as-of').textContent='زمان محاسبه: '+new Intl.DateTimeFormat('fa-IR',{dateStyle:'medium',timeStyle:'short',timeZone:'Asia/Tehran'}).format(new Date(r.as_of));
 const counts=[['capacity','ظرفیت کل','capacity'],['capacity','نفرات قطعی','confirmed_people'],['capacity','موقت معتبر','held_people'],['capacity',r.status==='cancelled'?'ظرفیت آزاد (غیرقابل رزرو)':'ظرفیت آزاد','available'],['categories','پولی','paid_people'],['categories','رایگان','free_people'],['categories','دعوتی','invited_people'],['bookings','قطعی','confirmed_bookings'],['bookings','موقت معتبر','held_bookings'],['bookings','منقضی','expired_bookings'],['bookings','لغوشده','cancelled_bookings'],['attendance','حاضر','admitted_people'],['attendance','مانده پذیرش','remaining_people'],['attendance','غایب پس از پایان','absent_people']];for(const [root,label,key] of counts){const v=r[key];if(v!==null&&(!Number.isSafeInteger(v)||v<0))throw Error('آمار نامعتبر است.');metric(root,label,v===null?'—':fa(v));}metric('attendance','نرخ حضور',r.confirmed_people?new Intl.NumberFormat('fa-IR',{style:'percent',maximumFractionDigits:1}).format(r.admitted_people/r.confirmed_people):'—');if(r.seating){const groups=seatGroups(r);SoknaSeats.mount($('seat-report-map'),r.seating.map,{readonly:true});const root=$('seat-report-groups');for(const {dim,title,rows} of groups){const group=document.createElement('details'),head=document.createElement('summary');group.className='stack';group.open=dim==='section'&&rows.length<=8;head.textContent=title+' · '+fa(rows.length)+' گروه';group.append(head);for(const row of rows){const card=document.createElement('div');card.className='report-metric';const b=document.createElement('b'),d=document.createElement('small');b.textContent=row.label;d.textContent=row.counts.map(([label,value])=>label+' '+fa(value)).join(' · ');if(row.sales!==null){const sale=document.createElement('span');sale.className='report-seat-sales';sale.textContent=' · فروش '+money(row.sales)+' تومان';d.append(sale);}card.append(b,d);group.append(card);}root.append(group);}show('seat-report',true);}
 if(r.finance!==null){for(const [label,key] of [['دریافتی خالص','net_irr'],['فروش قطعی پولی','sales_irr'],['دریافتی ناخالص','receipts_irr'],['مبالغ برگشتی','refunds_irr']])metric('finance',label,money(r.finance[key]));if(r.finance.discount_irr!==undefined)metric('finance','تخفیف رزروهای پولی قطعی',money(r.finance.discount_irr));if(r.finance.complimentary_value_irr!==undefined)metric('finance','ارزش اسمی رایگان و دعوتی قطعی',money(r.finance.complimentary_value_irr));$('finance-note').textContent='دریافتی و برگشت رزروهای لغوشده نیز در گزارش مالی لحاظ می‌شود. دریافتی خالص، سود نیست.';}else $('finance-note').textContent='مشاهده مبالغ نیازمند مجوز مالی گزارش است.';const restricted=r.finance===null;$('finance-panel').classList.toggle('restricted-finance',restricted);$('finance-panel').querySelector('h2').hidden=restricted;show('finance',!restricted);const online=onlineRows(r);if(online.length){for(const [label,value,unit] of online)metric('online-payment-metrics',label,unit==='ریال'?money(value)+' تومان':fa(Number(value)));$('online-attention').textContent=r.online_payments.review_required?' · '+fa(r.online_payments.review_required)+' نیازمند بررسی':'';show('online-payments',true);window.SoknaPaymentWorklist?.ready(r.event);}show('export-finance-field',r.finance!==null);show('export-seating-field',!!r.seating);show('report',true);}
// Validate the aggregate against the installed eventReport contract before rendering or exporting.
function validateReportSummary(r){
 const bad=()=>{throw Error('آمار گزارش ناسازگار است؛ گزارش تازه را از سرور دریافت کنید.');};
 if(!r||!Object.hasOwn(statusLabels,r.status))bad();
 const keys=['capacity','confirmed_people','held_people','available','paid_people','free_people','invited_people','confirmed_bookings','held_bookings','expired_bookings','cancelled_bookings','admitted_people','remaining_people'];
 if(keys.some(k=>!Number.isSafeInteger(r[k])||r[k]<0))bad();
 const {capacity,confirmed_people:c,held_people:h,available,paid_people:p,free_people:f,invited_people:i,admitted_people:a,remaining_people:m,absent_people:b}=r;
 if(p>c||f>c-p||i!==c-p-f||a>c||m!==c-a||r.confirmed_bookings>c||r.held_bookings>h||(!r.seating&&available!==Math.max(0,capacity-c-h))||!(b===null||b===m)||r.status==='completed'&&b!==m)bad();
 if(r.finance!==null){
  const v=r.finance;if(!v||['sales_irr','receipts_irr','refunds_irr'].some(k=>typeof v[k]!=='string'||!/^\d+$/.test(v[k]))||typeof v.net_irr!=='string'||! /^-?\d+$/.test(v.net_irr))bad();
  for(const k of ['discount_irr','complimentary_value_irr'])if(v[k]!==undefined&&(typeof v[k]!=='string'||!/^\d+$/.test(v[k])))bad();
  if(BigInt(v.receipts_irr)-BigInt(v.refunds_irr)!==BigInt(v.net_irr))bad();
 }
}
async function loadReport(silent=false){show('refresh',false);clear();const id=$('event').value;if(!id){await window.SoknaPaymentWorklist?.refreshReconcile();note('رویداد مجازی برای گزارش وجود ندارد.');return;}const r=await request('report/summary',{event:id});if(r?.event!==id)throw Error('پاسخ گزارش نامعتبر است.');validateReportSummary(r);if(receiptEvent!==null&&(r.finance===null||r.online_payments===undefined))clearReceiptNotice();await render(r);await window.SoknaPaymentWorklist?.refreshReconcile();if(auth)note(silent?'':'گزارش به‌روز است.');return r;}
async function load(){clear();const old=SoknaEventContext.requested()||$('event').value;$('event').replaceChildren();const r=await request('report/events',{});for(const e of r.events)$('event').append(new Option(e.title,e.id));if(r.events.some(e=>e.id===old))$('event').value=old;else if(old){$('event').selectedIndex=-1;await window.SoknaPaymentWorklist?.refreshReconcile();note('رویداد درخواستی در فهرست مجاز شما نیست؛ رویداد را انتخاب کنید.');return;}await loadReport(true);}
async function session(){resetExportOptions();show('refresh',false);clearReceiptNotice();clear();auth=false;csrf='';show('work',false);show('login',false);show('logout',false);show('reports-pagehead',false);show('session-retry',false);note('در حال بررسی نشست…');let s;try{s=await request('session');if(typeof s.authenticated!=='boolean'||typeof s.csrf!=='string'||!/^[a-f0-9]{64}$/.test(s.csrf))throw Error('پاسخ نشست معتبر نیست.');}catch(e){sessionFailure();throw e;}window.SoknaShell?.session(s);csrf=s.csrf;auth=s.authenticated;window.SoknaPaymentWorklist?.capability(s);smsPollReady=s.sms_poll===true;const allowed=auth&&s.nav_reports===true;show('sms-open',allowed&&s.sms_report===true);show('work',allowed);show('logout',auth);show('login',!auth);show('reports-pagehead',allowed);show('session-retry',auth&&!allowed);if(allowed)await load();else{$('event').replaceChildren();note(auth?'مجوز مشاهده گزارش ندارید.':'',auth);}}
const smsHistory=window.SoknaSmsReport?.create($('sms-history'),b=>request('sms/report',b),run,b=>request('sms/refresh',b),()=>smsPollReady);if(smsHistory){show('sms-open',false);$('sms-open').onclick=()=>run(()=>smsHistory.open($('event').value,null,$('event').selectedOptions[0]?.textContent||'',$('sms-open')));}
// Export a freshly authorized summary only. No raw payload, personal data or SMS rows.
function csvText(v){let s=String(v);if(/^[\s\uFEFF\u200B-\u200F\u202A-\u202E\u2060-\u206F]*[=+@-]/u.test(s)||/^[\t\r\n]/.test(s))s="'"+s;return '"'+s.replaceAll('"','""')+'"';}
function reportCsv(r,options=null){
 const rows=[['رویداد',r.title,''],['وضعیت',statusLabels[r.status]||'—',''],['زمان محاسبه (UTC)',new Date(r.as_of).toISOString(),'']];
 if(r.visual!==undefined){const v=r.visual;if(!SoknaVisualSnapshot.validate(v))throw Error('هویت گزارش نامعتبر است.');rows.push(['مجموعه',v.display_name,''],['محصول',v.product_name,''],['نسخه هویت',String(v.revision),'']);}
 if(options?.title)rows.push(['عنوان تکمیلی',options.title,'']);if(options?.comment)rows.push(['توضیح خروجی',options.comment,'']);
 const fields=[['ظرفیت کل','capacity','نفر'],['نفرات قطعی','confirmed_people','نفر'],['موقت معتبر','held_people','نفر'],['ظرفیت آزاد','available','نفر'],['پولی قطعی','paid_people','نفر'],['رایگان قطعی','free_people','نفر'],['دعوتی قطعی','invited_people','نفر'],['رزرو قطعی','confirmed_bookings','پرونده'],['رزرو موقت','held_bookings','پرونده'],['رزرو منقضی','expired_bookings','پرونده'],['رزرو لغوشده','cancelled_bookings','پرونده'],['حاضر','admitted_people','نفر'],['مانده پذیرش','remaining_people','نفر'],['غایب پس از پایان','absent_people','نفر']];
 for(const [label,key,unit] of fields){const group=['capacity','confirmed_people','held_people','available'].includes(key)?'capacity':['admitted_people','remaining_people','absent_people'].includes(key)?'attendance':'bookings';if(!includeExport(options,group))continue;const v=r[key];if(v!==null&&(!Number.isSafeInteger(v)||v<0))throw Error('آمار نامعتبر است.');rows.push([label,v===null?'نامشخص':String(v),unit]);}
 if(r.finance!==null&&includeExport(options,'finance')){for(const [label,key] of [['فروش قطعی پولی','sales_irr'],['دریافتی ناخالص','receipts_irr'],['مبالغ برگشتی','refunds_irr'],['دریافتی خالص','net_irr'],['تخفیف رزروهای پولی قطعی','discount_irr'],['ارزش اسمی رایگان و دعوتی قطعی','complimentary_value_irr']]){const v=r.finance[key];if(v===undefined&&['discount_irr','complimentary_value_irr'].includes(key))continue;if(typeof v!=='string'||! /^-?\d+$/.test(v))throw Error('مبلغ گزارش نامعتبر است.');rows.push([label,v,'ریال']);}}
  if(includeExport(options,'finance'))rows.push(...onlineRows(r));
  if(includeExport(options,'seating'))for(const {title,rows:groups} of seatGroups(r))for(const group of groups){const label=title+' / '+group.label+' / ';for(const [metric,value] of group.counts)rows.push([label+metric,String(value),'نفر']);if(group.sales!==null&&includeExport(options,'finance'))rows.push([label+'فروش قطعی',group.sales,'ریال']);}
 return '\uFEFF'+[['شاخص','مقدار','واحد'],...rows].map(row=>row.map((v,i)=>i===1&&row[2]==='ریال'?'"'+v+'"':csvText(v)).join(',')).join('\r\n')+'\r\n';
}
function downloadSummary(r,options){const blob=new Blob([reportCsv(r,options)],{type:'text/csv;charset=utf-8'});const url=URL.createObjectURL(blob);const a=document.createElement('a');a.href=url;a.download='event-summary.csv';try{document.body.append(a);a.click();}finally{a.remove();setTimeout(()=>URL.revokeObjectURL(url),1000);}}
function exportScope(options){return {event:$('event').value,generation:exportGeneration,options};}
function exportCurrent(scope,r){return auth&&!document.hidden&&!$('report').hidden&&scope.generation===exportGeneration&&!!scope.event&&$('event').value===scope.event&&r?.event===scope.event;}
$('report-csv').onclick=()=>{if(!auth||busy||document.hidden||$('report').hidden||window.SoknaPaymentWorklist?.mayLeave?.()===false)return;const options=readExportOptions();if(!options)return;return run(async()=>{const scope=exportScope(options),r=await loadReport();if(exportCurrent(scope,r))downloadSummary(r,scope.options);});};
// Print only the freshly authorized, visible summary. Keep its rendering out of
// the application shell/grid; never clone hidden panels or interactive records.
function densePrintGroups(copy,r,options){
 const container=copy.querySelector('#seat-report-groups');if(!container)return;
 const groups=seatGroups(r),nodes=[...container.children];
 if(nodes.length!==groups.length)throw Error('گروه‌های چاپ نامعتبر است.');
 for(const [index,group] of groups.entries()){
  if(group.rows.length<=12)continue;
  container.classList.add('report-print-dense-groups');
  const financial=r.finance!==null&&includeExport(options,'finance'),table=document.createElement('table');
  table.className='report-dense-table';
  const head=document.createElement('thead'),title=document.createElement('tr'),heading=document.createElement('th');
  heading.colSpan=financial?3:2;heading.scope='colgroup';heading.textContent=group.title+' · '+fa(group.rows.length)+' گروه';title.append(heading);head.append(title);
  const columns=document.createElement('tr');
  for(const label of ['عنوان گروه','ظرفیت و وضعیت',...(financial?['فروش قطعی (تومان)']:[])]){const th=document.createElement('th');th.scope='col';th.textContent=label;columns.append(th);}head.append(columns);table.append(head);
  const body=document.createElement('tbody');
  for(const row of group.rows){const tr=document.createElement('tr'),label=document.createElement('th'),counts=document.createElement('td');label.scope='row';label.textContent=row.label;counts.textContent=row.counts.map(([k,v])=>k+' '+fa(v)).join(' · ');tr.append(label,counts);if(financial){const td=document.createElement('td');td.className='report-seat-sales';td.textContent=row.sales===null?'—':money(row.sales);tr.append(td);}body.append(tr);}table.append(body);nodes[index].replaceWith(table);
 }
}
async function printSummary(r,scope){
 clearPrintSnapshot();
 if(!exportCurrent(scope,r))return;
 const snapshot=document.createElement('section');snapshot.id='report-print-snapshot';snapshot.className='report-print-snapshot';snapshot.setAttribute('aria-hidden','true');
 for(const panel of $('report').querySelectorAll(':scope > .panel:not([hidden]):not(#sms-history), :scope > .report-print-foot')){
  if(panel.id==='finance-panel'&&(r.finance===null||!includeExport(scope.options,'finance'))||panel.id==='attendance-panel'&&!includeExport(scope.options,'attendance')||panel.id==='seat-report'&&!includeExport(scope.options,'seating'))continue;
  const copy=panel.cloneNode(true);for(const d of copy.querySelectorAll('details'))d.open=true;
  if(panel.id==='seat-report')densePrintGroups(copy,r,scope.options);
  if(!includeExport(scope.options,'capacity'))for(const node of copy.querySelectorAll('#capacity,#capacity-heading'))node.remove();
  if(!includeExport(scope.options,'bookings'))copy.querySelector('#booking-breakdown')?.remove();
  if(!includeExport(scope.options,'finance'))for(const node of copy.querySelectorAll('.report-seat-sales'))node.remove();
  if(copy.querySelector('#event-title')){const header=copy.querySelector('#as-of');for(const [label,value] of [['عنوان تکمیلی',scope.options?.title],['توضیح خروجی',scope.options?.comment]])if(value){const p=document.createElement('p');p.className='report-custom-note';p.textContent=label+': '+value;header.after(p);}}
  for(const node of copy.querySelectorAll('[hidden],#payment-worklist,#payment-detail,#external-refund-form,#seat-report-map,button,input,select,textarea,form'))node.remove();
  copy.removeAttribute('id');for(const node of copy.querySelectorAll('[id]'))node.removeAttribute('id');
  snapshot.append(copy);
 }
 if(!snapshot.querySelector('.report-metric'))throw Error('محتوای گزارش برای چاپ آماده نیست.');
 document.body.append(snapshot);document.body.classList.add('report-print-active');
 try{
  await document.fonts.ready;
  if(!exportCurrent(scope,r)||!snapshot.isConnected){clearPrintSnapshot();return;}
  window.print();
 }catch(e){clearPrintSnapshot();throw e;}
}
$('report-print').onclick=()=>{if(!auth||busy||document.hidden||$('report').hidden||window.SoknaPaymentWorklist?.mayLeave?.()===false)return;const options=readExportOptions();if(!options)return;return run(async()=>{const scope=exportScope(options),r=await loadReport();if(exportCurrent(scope,r))await printSummary(r,scope);});};
$('login').onsubmit=e=>{e.preventDefault();run(async()=>{note('');try{try{await request('login',{username:$('username').value,password:$('password').value});}catch(e){if(e.status===401||e.status===403){await session();if(!auth)note(e.message,true);return;}if(e.status===429)throw e;sessionFailure();throw e;}await session();}finally{$('password').value='';}});};$('logout').onclick=()=>run(async()=>{resetExportOptions();clearReceiptNotice();clear();auth=false;window.SoknaShell?.session({authenticated:false});$('event').replaceChildren();show('work',false);show('logout',false);show('login',false);try{await request('logout',{});await session();}catch(e){sessionFailure();note('خروج تأیید نشد. ابتدا ارتباط و وضعیت نشست را دوباره بررسی کنید.',true);}});$('refresh').onclick=$('session-retry').onclick=()=>run(session);$('event').onchange=()=>{if(window.SoknaPaymentWorklist?.mayLeave?.()===false){$('event').value=window.SoknaPaymentWorklist.event();return;}clearReceiptNotice();resetExportOptions();SoknaEventContext.remember($('event').value);run(loadReport);};$('finance-read-retry').onclick=()=>run(reloadReceiptReport);$('finance-receipt-dismiss').onclick=()=>{if(busy||!auth||$('finance-receipt-dismiss').hidden)return;clearReceiptNotice();$('payment-load').focus();};run(session);

// Uses the existing report session and request boundary.
window.SoknaPaymentWorklist=(()=>{
 const root=$('payment-worklist');if(!root)return {clear(){},ready(){}};
 const form=$('external-refund-form'),rows=$('payment-rows'),msg=$('payment-work-note');
 let event=null,next=null,selected=null,stamp=0,draft=null,detail=null,noteDraft=null,readRetry=null,detailRetry=null,currentFilter='attention',trail=[null],reconcilePending=null,reconcileReady=false,reconcileRestricted=false;
 const reviewForm=$('payment-review-note'),reconcileForm=$('payment-reconcile-form');
 let pollAllowed=false,receiptAllowed=false;
 const states={prepared:'آماده ارسال',dispatching:'ارسال نامشخص',pending:'در انتظار',unknown:'نامشخص',credited:'دریافتی قطعی',review:'نیازمند بررسی',failed:'ناموفق'};
 function clearDetail(){detail=null;noteDraft=null;detailRetry=null;show('payment-reconcile-blocked',false);$('payment-detail-retry').hidden=true;reconcileForm.reset();reconcileForm.hidden=true;reviewForm.reset();reviewForm.hidden=true;$('payment-evidence').replaceChildren();$('payment-detail').hidden=true;}
 function resetForm(){selected=null;draft=null;form.reset();form.hidden=true;$('external-refund-feedback').textContent='';for(const name of ['amount','method','reference','reason'])form.elements[name].removeAttribute('aria-invalid');sync();}
 function navigationState(){return draft||noteDraft?'pending':!form.hidden||!reviewForm.hidden&&reviewForm.elements.review_reason.value.trim()||!reconcileForm.hidden&&[reconcileForm.elements.reconcile_reason,reconcileForm.elements.reconcile_username,reconcileForm.elements.reconcile_password].some(e=>e.value.trim())?'draft':'ready';}
 function mayLeave(){const state=navigationState();if(state==='pending'){msg.textContent='نتیجه درخواست قبلی هنوز قطعی نیست؛ پیش از تغییر فهرست، همین درخواست را تعیین تکلیف کنید.';return false;}return state!=='draft'||window.confirm('فرم مالی ثبت‌نشده بسته شود؟');}
 function sync(){$('external-refund-submit').disabled=busy||!selected||!form.elements.confirmed.checked||!form.elements.method.value;$('payment-read-retry').disabled=busy||!readRetry||!!draft||!!noteDraft;$('payment-detail-retry').disabled=busy||!detailRetry||!!draft||!!noteDraft;reconcileForm.querySelector('[type=submit]').disabled=busy||!reconcileReady||!!reconcilePending||reconcileRestricted;$('payment-prev').disabled=busy||trail.length<2;$('payment-reconcile-read').disabled=busy||!receiptAllowed;$('payment-reconcile-ack').disabled=busy||reconcilePending?.outcome.state!=='completed';$('payment-reconcile-fence').disabled=busy||reconcilePending?.outcome.state!=='armed';show('payment-reconcile-blocked',!!detail&&pollAllowed&&detail.can_note===true&&(!reconcileReady||!!reconcilePending||reconcileRestricted));}
 function refundError(name,message){$('external-refund-feedback').textContent=message;form.elements[name].setAttribute('aria-invalid','true');requestAnimationFrame(()=>form.elements[name].focus());}
 for(const name of ['amount','method','reference','reason'])form.elements[name].addEventListener('input',()=>{form.elements.confirmed.checked=false;form.elements[name].removeAttribute('aria-invalid');$('external-refund-feedback').textContent='';sync();});form.elements.confirmed.addEventListener('change',sync);
 function clear(){resetReconcile();stamp++;event=null;next=null;readRetry=null;$('payment-read-retry').hidden=true;rows.replaceChildren();resetForm();clearDetail();root.hidden=true;msg.textContent='';trail=[null];show('payment-next',false);show('payment-prev',false);show('payment-page',false);$('payment-page').textContent='';}
 function ready(id){event=id;currentFilter=$('payment-filter').value;root.hidden=false;msg.textContent='برای مشاهده پرونده‌های نیازمند پیگیری، نمایش تراکنش‌ها را انتخاب کنید.';}
 function capability(s){pollAllowed=s?.payment_poll===true;receiptAllowed=s?.payment_reconcile_receipt===true;resetReconcile();}
 function line(text){const p=document.createElement('p');p.textContent=text;return p;}
 const intentId=x=>typeof x==='string'&&/^[a-f0-9]{32}$/.test(x);
 function validatePage(r,id,filter,after){const amount=x=>typeof x==='string'&&/^\d+$/.test(x);const count=x=>Number.isSafeInteger(x)&&x>=0;const uuid=x=>typeof x==='string'&&/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/.test(x);if(!r||r.event!==id||r.filter!==filter||!Array.isArray(r.rows)||r.rows.length>30)throw Error('پاسخ تراکنش نامعتبر است.');let previous=after;for(const x of r.rows){if(!x||!intentId(x.id)||(previous!==null&&x.id<=previous)||!uuid(x.reservation_id)||!Object.hasOwn(states,x.state)||!['held','confirmed','expired','cancelled'].includes(x.reservation_status)||!count(x.reservation_version)||!count(x.observations)||!count(x.admitted_count)||!['review_required','has_authority','can_record_external_refund'].every(k=>typeof x[k]==='boolean')||!['amount_irr','received_irr','refunded_irr','remaining_irr'].every(k=>amount(x[k]))||BigInt(x.received_irr)-BigInt(x.refunded_irr)!==BigInt(x.remaining_irr))throw Error('پاسخ تراکنش نامعتبر است.');previous=x.id;}if(r.next!==null&&(r.rows.length!==30||r.next!==previous))throw Error('صفحه‌بندی تراکنش نامعتبر است.');return r;}
 async function load(after=null,history=[null]){
  if(!event)return;const id=event,generation=++stamp,filter=$('payment-filter').value;currentFilter=filter;readRetry=null;$('payment-read-retry').hidden=true;
  resetForm();clearDetail();rows.replaceChildren();next=null;show('payment-next',false);show('payment-prev',false);show('payment-page',false);msg.textContent='در حال دریافت تراکنش‌های همین رویداد…';
  const r=await request('payment/worklist',{event:id,filter,after,limit:30});
  if(event!==id||stamp!==generation)return;
  validatePage(r,id,filter,after);
  for(const x of r.rows){
   const el=document.createElement('div');el.className='report-metric payment-case';
   const head=document.createElement('div');head.className='payment-case-head';const title=document.createElement('strong');title.textContent=states[x.state];head.append(title);if(x.review_required){const flag=document.createElement('span');flag.className='chip';flag.textContent='نیازمند بررسی';head.append(flag);}const ref=line('رزرو: '+x.reservation_id);ref.className='payment-case-reference';const amounts=document.createElement('dl');amounts.className='payment-case-amounts';for(const [label,value] of [['درخواست',x.amount_irr],['دریافتی قطعی',x.received_irr],['برگشت',x.refunded_irr]]){const pair=document.createElement('div'),term=document.createElement('dt'),val=document.createElement('dd');term.textContent=label+': ';val.textContent=money(value)+' تومان';pair.append(term,val);amounts.append(pair);}el.append(head,ref,amounts,line('مشاهدات درگاه: '+fa(x.observations)+(x.review_required?' · نیازمند بررسی مسئول':'')+(!x.has_authority?' · شناسه درگاه ثبت نشده':'')));
   const inspect=document.createElement('button');inspect.type='button';inspect.className='btn';inspect.textContent='جزئیات و یادداشت بررسی';inspect.onclick=()=>{if(!mayLeave())return;resetForm();run(()=>readDetail(x.id));};el.append(inspect);
   if(x.can_record_external_refund===true){const b=document.createElement('button');b.type='button';b.className='btn';b.textContent='ثبت برگشت انجام‌شده';b.onclick=()=>{if(!mayLeave())return;clearDetail();resetForm();selected=x;form.hidden=false;$('refund-description').textContent='مانده قابل ثبت: '+money(x.remaining_irr)+' تومان';sync();$('external-refund-title').focus();form.scrollIntoView({block:'nearest'});};el.append(b);}
   rows.append(el);
  }
  trail=history.slice();next=r.next;show('payment-next',!!next);show('payment-prev',trail.length>1);show('payment-page',true);$('payment-page').textContent=(filter==='attention'?'نیازمند پیگیری':'همه تراکنش‌ها')+' · صفحه '+fa(trail.length);msg.textContent=r.rows.length?'تراکنش‌های این صفحه: '+fa(r.rows.length):'تراکنشی در این فهرست نیست.';
 }
 async function showDetail(id,preserve=false){
  if(!preserve)clearDetail();const ev=event,g=stamp,r=await request('payment/detail',{event:ev,intent:id});
  if(event!==ev||stamp!==g||r.intent!==id||r.event!==ev||!Object.hasOwn(states,r.state)||typeof r.review!=='boolean'||!Array.isArray(r.observations)||!Array.isArray(r.notes))throw Error('پاسخ جزئیات نامعتبر است.');
  if(preserve&&(!detail||r.reservation!==detail.reservation||r.amount_irr!==detail.amount_irr))throw Error('هویت پرونده تغییر کرده است.');if(preserve&&r.can_note!==true){const e=Error('مجوز تطبیق تغییر کرده است.');e.status=403;throw e;}detail=r;const target=$('payment-evidence');target.replaceChildren();
  target.append(line('وضعیت: '+(states[r.state]||'—')+(r.review?' · نیازمند بررسی':'')),line('درگاه: '+r.provider+' · مرجع: '+(r.authority||'ثبت نشده')+' · رسید: '+(r.receipt||'ثبت نشده')));
  for(const o of r.observations)target.append(line(paymentTime(o.observed_at)+' · '+({verified:'پاسخ تأییدشده',unknown:'نامشخص',definite_failure:'ناموفق'}[o.outcome]||o.outcome)+' · '+({eligible_to_commit:'ثبت قطعی',review:'بررسی لازم',credited_unchanged:'حفظ رسید',failed_unchanged:'حفظ وضعیت',unknown:'نامشخص',failed:'ناموفق'}[o.decision]||o.decision)+(o.coordinates_match?'':' · اطلاعات مرجع ناسازگار')+(o.amount_irr?' · '+money(o.amount_irr)+' تومان':'')));
  for(const n of r.notes)target.append(line(paymentTime(n.created_at)+' · یادداشت: '+n.reason));
  $('payment-detail').hidden=false;$('payment-detail-title').focus();reviewForm.hidden=r.can_note!==true;
  reconcileForm.hidden=!(pollAllowed&&receiptAllowed&&r.can_note&&r.authority);sync();reconcileForm.elements.reconcile_operation.options[1].disabled=!(r.state==='credited'&&r.review);
 }
 async function readDetail(id,confirmed=''){
  const ev=event,g=stamp;try{await showDetail(id);if(auth&&event===ev&&stamp===g)msg.textContent=confirmed?confirmed+'؛ جزئیات بازخوانی شد.':'جزئیات همین پرونده دریافت شد.';}
  catch(e){if(!auth||event!==ev||stamp!==g)return;if(e.status===401||e.status===403){sessionFailure();note('نشست یا مجوز گزارش تغییر کرده است. وضعیت را دوباره بررسی کنید.',true);return;}detailRetry={event:ev,id,confirmed};$('payment-detail-retry').hidden=false;msg.textContent=(confirmed?confirmed+'؛ ':'')+'بازخوانی جزئیات همین پرونده ناموفق بود. فقط جزئیات را دوباره دریافت کنید.';requestAnimationFrame(()=>{if(detailRetry?.id===id&&!$('payment-detail-retry').disabled)$('payment-detail-retry').focus();});}
 }
 $('payment-detail-retry').onclick=()=>{const d=detailRetry;if(!busy&&d&&event===d.event)run(()=>readDetail(d.id,d.confirmed));};
 // The server marker is the source of truth, never localStorage or a guessed ledger state.
 function resetReconcile(){reconcilePending=null;reconcileRestricted=false;reconcileReady=false;show('payment-reconcile-panel',false);for(const id of ['payment-reconcile-status','payment-reconcile-context','payment-reconcile-result'])$(id).textContent='';show('payment-reconcile-context',false);show('payment-reconcile-result',false);show('payment-reconcile-ack',false);show('payment-reconcile-fence',false);}
 function validateReconcile(d){
  if(!d||typeof d.restricted!=='boolean')throw Error('پاسخ پیگیری معتبر نیست.');
  if(d.pending===null){if(d.outcome!==null)throw Error('پاسخ پیگیری معتبر نیست.');return d;}
  const p=d.pending,o=d.outcome;if(d.restricted||!p||!intentId(p.key)||!intentId(p.intent)||typeof p.event!=='string'||!/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/.test(p.event)||typeof p.resolve!=='boolean'||!o||!['armed','unknown','completed','fenced'].includes(o.state))throw Error('پاسخ پیگیری معتبر نیست.');
  if(o.state==='completed'){const r=o.receipt;if(!r||r.intent!==p.intent||typeof r.reservation!=='string'||!/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/.test(r.reservation)||typeof r.amount_irr!=='string'||!/^\d+$/.test(r.amount_irr)||!Object.hasOwn(states,r.state)||typeof r.review!=='boolean'||(Object.hasOwn(r,'operation_rejected')&&!['review_unresolved','stale'].includes(r.operation_rejected)))throw Error('رسید پیگیری معتبر نیست.');}
  return d;
 }
 function showReconcile(d){
  validateReconcile(d);resetReconcile();reconcileReady=true;reconcileRestricted=d.restricted;reconcilePending=d.pending?d:null;
  show('payment-reconcile-panel',d.restricted||!!d.pending);
  if(d.restricted)$('payment-reconcile-status').textContent='مجوز بررسی درخواست قبلی در دسترس نیست. از مدیر مجاز بخواهید دسترسی لازم را بازگرداند. هیچ درخواست تازه‌ای ارسال نکنید.';
  if(d.pending){const p=d.pending,o=d.outcome;const title=[...$('event').options].find(x=>x.value===p.event)?.textContent;
   $('payment-reconcile-context').textContent=(title?'رویداد: '+title+' · ':'')+(p.resolve?'رفع تناقض':'استعلام و تطبیق')+' · شناسه پیگیری: '+p.key;show('payment-reconcile-context',true);
   $('payment-reconcile-status').textContent=o.state==='armed'?'درخواست آماده است اما شروع تماس تأیید نشده است. می‌توانید آن را به‌طور قطعی مسدود کنید.':o.state==='unknown'?'درخواست آغاز شده، اما رسید دقیق هنوز موجود نیست. این وضعیت نه عدم ثبت است و نه ثبت موفق. تا تعیین تکلیف، استعلام تازه ارسال نکنید.':o.state==='completed'?'رسید دقیق همین درخواست از دفتر سرور دریافت شد. نتیجه استعلام با دریافت وجه یکسان نیست.':'درخواست آغازنشده به‌طور قطعی مسدود شده است.';
   if(o.state==='completed'){const r=o.receipt;$('payment-reconcile-result').textContent=(r.operation_rejected?(r.operation_rejected==='stale'?'رفع تناقض رد شد؛ نسخه پرونده تغییر کرده است. ':'رفع تناقض رد شد؛ شاهد تازه مطابق رسید نبود. '):'نتیجه ثبت‌شده استعلام: ')+states[r.state]+(r.review?' · نیازمند بررسی':'')+' · مبلغ درخواست: '+money(r.amount_irr)+' تومان';show('payment-reconcile-result',true);show('payment-reconcile-ack',true);}
   show('payment-reconcile-fence',o.state==='armed');
  }
  sync();
 }
 async function refreshReconcile(){if(!auth||!receiptAllowed){resetReconcile();return;}try{showReconcile(await request('payment/reconcile-pending',{}));}catch(e){resetReconcile();if(e.status===401||e.status===403){sessionFailure();note('نشست یا مجوز گزارش تغییر کرده است. وضعیت را دوباره بررسی کنید.',true);return;}show('payment-reconcile-panel',true);$('payment-reconcile-status').textContent='رسید قبلی قابل بررسی نیست. تا دریافت وضعیت معتبر، استعلام جدید غیرفعال است.';sync();}}
 function focusReconcile(){if(!$('payment-reconcile-panel').hidden)$('payment-reconcile-heading').focus();}
 reconcileForm.onsubmit=e=>{e.preventDefault();run(async()=>{
  if(!detail||!event||!pollAllowed||!receiptAllowed||draft||noteDraft||!reconcileReady||reconcilePending||reconcileRestricted)return;const r=detail,resolve=reconcileForm.elements.reconcile_operation.value==='resolve';
  const reason=resolve?reconcileForm.elements.reconcile_reason.value.trim():'';
  if(resolve&&!reason){msg.textContent='علت رفع تناقض را وارد کنید.';return;}
  const key=Array.from(crypto.getRandomValues(new Uint8Array(16)),b=>b.toString(16).padStart(2,'0')).join('');const command={event,intent:r.intent,resolve,reason,key};
  const username=reconcileForm.elements.reconcile_username.value,password=reconcileForm.elements.reconcile_password.value;
  reconcileForm.elements.reconcile_password.value='';reconcileReady=false;sync();
  try{const d=validateReconcile(await request('payment/reconcile-begin',command));if(d.restricted||d.pending?.key!==key||d.pending?.intent!==r.intent||d.pending?.event!==event||d.pending?.resolve!==resolve||d.outcome?.state!=='armed')throw Error('ثبت قصد تأیید نشد');
   showReconcile(d);const result=await request('payment/reconcile',{...command,username,password});if(result.intent!==r.intent||result.reservation!==r.reservation||result.amount_irr!==r.amount_irr||!Object.hasOwn(states,result.state)||typeof result.review!=='boolean')throw Error('رسید تأیید نشد');
   await refreshReconcile();if(reconcilePending?.pending.key===key&&reconcilePending.outcome.state==='completed'&&JSON.stringify(Object.entries(reconcilePending.outcome.receipt).sort())===JSON.stringify(Object.entries(result).sort()))await readDetail(r.intent,'رسید همین استعلام از دفتر ثبت دریافت شد');
  }catch(e){if(e.status===401){sessionFailure();return;}await refreshReconcile();msg.textContent='درخواست دوباره ارسال نشد؛ وضعیت ثبت‌شده را در بخش پیگیری بررسی کنید.';}
  finally{reconcileForm.elements.reconcile_password.value='';focusReconcile();}
 });};
 $('payment-reconcile-read').onclick=()=>run(async()=>{await refreshReconcile();focusReconcile();});
 async function finishReconcile(fence){const p=reconcilePending?.pending;if(!p)return;if(fence&&!confirm('درخواست آغازنشده به‌طور قطعی مسدود شود؟'))return;await run(async()=>{try{const result=await request('payment/reconcile-finish',{key:p.key,fence});await refreshReconcile();if(['completed','fenced'].includes(result.state)&&!reconcilePending&&reconcileReady&&!reconcileRestricted){msg.textContent=result.state==='fenced'?'درخواست آغازنشده مسدود شد.':'مشاهده رسید ثبت شد.';$('payment-load').focus();}else focusReconcile();}catch(e){await refreshReconcile();focusReconcile();}});}
 $('payment-reconcile-ack').onclick=()=>finishReconcile(false);$('payment-reconcile-fence').onclick=()=>finishReconcile(true);
 reviewForm.onsubmit=e=>{e.preventDefault();run(async()=>{
  if(!detail||!event||draft)return;
  const reason=reviewForm.elements.review_reason.value.trim(),r=detail;
  if(noteDraft&&noteDraft.reason!==reason){msg.textContent='ابتدا نتیجه ثبت قبلی را بررسی کنید.';return;}
  if(!noteDraft)noteDraft={reason,key:Array.from(crypto.getRandomValues(new Uint8Array(16)),b=>b.toString(16).padStart(2,'0')).join('')};
  try{const n=await request('payment/review-note',{event,intent:r.intent,state:r.state,review:r.review,reason,key:noteDraft.key});if(n.noted!==true||n.intent!==r.intent||n.state!==r.state||n.review!==r.review)throw Error();}catch{msg.textContent='ثبت یادداشت تأیید نشد؛ وضعیت را بررسی کنید یا همان درخواست را تکرار کنید.';return;}noteDraft=null;reviewForm.reset();reviewForm.hidden=true;await readDetail(r.intent,'یادداشت ثبت شد؛ وضعیت و مبالغ مالی تغییر نکرد.');
 });};
 function safeLoad(after,history=[null]){if(busy||!event||!mayLeave()){$('payment-filter').value=currentFilter;return;}const id=event,filter=$('payment-filter').value;return run(async()=>{try{await load(after,history);}catch(e){if(e.status===401||e.status===403){sessionFailure();note('نشست یا مجوز گزارش تغییر کرده است. وضعیت را دوباره بررسی کنید.',true);return;}if(auth&&event===id){rows.replaceChildren();next=null;show('payment-next',false);show('payment-prev',false);show('payment-page',false);readRetry={event:id,filter,after,history};$('payment-read-retry').hidden=false;msg.textContent='دریافت تراکنش‌ها ناموفق بود. فقط همین صفحه را دوباره بخوانید.';}}});}
 $('payment-load').onclick=()=>safeLoad(null);$('payment-next').onclick=()=>{if(next)safeLoad(next,[...trail,next]);};$('payment-prev').onclick=()=>{if(trail.length>1){const history=trail.slice(0,-1);safeLoad(history.at(-1),history);}};$('payment-filter').onchange=()=>safeLoad(null);$('payment-read-retry').onclick=()=>{if(readRetry&&readRetry.event===event&&readRetry.filter===$('payment-filter').value)safeLoad(readRetry.after,readRetry.history);};$('refund-dismiss').onclick=()=>{if(draft){mayLeave();return;}resetForm();};
 form.onsubmit=e=>{e.preventDefault();run(async()=>{
  if(!selected||!event)return;
  const rial=SoknaMoney.tomanToRial(form.elements.amount.value);if(rial===null||BigInt(rial)<1n||BigInt(rial)>BigInt(selected.remaining_irr)){refundError('amount','مبلغ تومان معتبر نیست یا از مانده قابل ثبت بیشتر است.');return;}if(!['card_to_card','cash','pos','online'].includes(form.elements.method.value)){refundError('method','روش واقعی برگشت را انتخاب کنید.');return;}if(!/^[A-Za-z0-9_-]{6,80}$/.test(form.elements.reference.value.trim())){refundError('reference','مرجع یکتای سند باید ۶ تا ۸۰ حرف انگلیسی، رقم، خط تیره یا زیرخط باشد.');return;}if(!form.elements.reason.value.trim()){refundError('reason','علت و توضیح تطبیق را وارد کنید.');return;}if(!form.elements.confirmed.checked)return;
  const v={event,intent:selected.id,version:selected.reservation_version,amount_irr:rial,method:form.elements.method.value,reference:form.elements.reference.value.trim(),reason:form.elements.reason.value.trim(),confirmed:form.elements.confirmed.checked,username:form.elements.refund_username.value};
  const fingerprint=JSON.stringify(v);
  if(draft&&draft.fingerprint!==fingerprint){msg.textContent='نتیجه درخواست قبلی را بررسی کنید؛ برای جلوگیری از ثبت تکراری، همان درخواست را پیگیری کنید.';return;}
  if(!draft)draft={fingerprint,key:Array.from(crypto.getRandomValues(new Uint8Array(16)),b=>b.toString(16).padStart(2,'0')).join('')};
  let receipt;try{receipt=await request('payment/external-refund',{...v,key:draft.key,password:form.elements.refund_password.value});if(receipt.mode!=='manager_attested_external'||receipt.intent!==v.intent||receipt.reservation!==selected.reservation_id||receipt.version!==v.version+1||receipt.recorded_irr!==rial||receipt.remaining_irr!==String(BigInt(selected.remaining_irr)-BigInt(rial)))throw Error('نتیجه نامشخص');}
  catch{$('external-refund-feedback').textContent='ثبت تأیید نشد. وضعیت دفتر مالی را بررسی کنید یا همان درخواست را دوباره ارسال کنید.';return;}
  finally{form.elements.refund_password.value='';}
  // The committed receipt is authoritative even when a subsequent report read fails.
  resetForm();confirmedRefund(v.event,receipt);await reloadReceiptReport();
 });};
 lifecycle.on(window,'pagehide',clear);
 return {clear,ready,capability,sync,navigationState,mayLeave,event:()=>event,reload:()=>load(),refreshReconcile};
})();

lifecycle.guard(()=>busy?'busy':window.SoknaPaymentWorklist?.navigationState?.()||'ready');
lifecycle.cleanup(()=>{delete window.SoknaPaymentWorklist;});

})();
