'use strict';
(()=>{
const lifecycle=window.SoknaPage.current();
const form=document.querySelector('#backup'),status=document.querySelector('#status'),off=document.querySelector('#offsite-form'),result=document.querySelector('#offsite-result');
for(const id of ['status','offsite-result','support-result','health-result','routine-note','provider-result','provider-read-note','recovery-read-note'])window.SoknaFeedback?.context(document.getElementById(id));
let csrf='',portable=null,offsiteBusy=false,initializing=true,healthBusy=false,inventoryBusy=false,routineReadFailed=false,versionReadFailed=false,healthReadFailed=false,backupRequested=false;
let supportBusy=false;const supportButton=document.querySelector('#support-download'),supportResult=document.querySelector('#support-result');
const date=t=>new Date(t*1000).toLocaleString('fa-IR');
const refreshButton=document.querySelector('#refresh-health'),healthResult=document.querySelector('#health-result');
function healthAction(){supportButton.disabled=!csrf||initializing||supportBusy||healthBusy||offsiteBusy||inventoryBusy;refreshButton.hidden=!(routineReadFailed||versionReadFailed||healthReadFailed||backupRequested);refreshButton.disabled=!csrf||initializing||healthBusy||offsiteBusy||inventoryBusy;inventoryControls();}
function healthNotice(){if(routineReadFailed||versionReadFailed||healthReadFailed)healthResult.textContent='بخشی از وضعیت قابل دریافت نیست. فقط بررسی دوباره را انتخاب کنید.';}
function healthUnavailable(){
 healthReadFailed=true;healthAction();
 document.querySelector('#worker-info').textContent='وضعیت قابل دریافت نیست';document.querySelector('#health').textContent='بررسی دوباره لازم است.';document.querySelector('#offsite-health').textContent='نامشخص';
 portable=null;off.hidden=true;document.querySelector('#auto-option').disabled=true;document.querySelector('#post-migration-option').disabled=true;document.querySelector('#post-migration-info').hidden=true;document.querySelector('#portable-info').textContent='وضعیت آخرین خروجی قابل دریافت نیست.';document.querySelector('#offsite-info').textContent='وضعیت تأیید خارج از هاست نامشخص است.';
}

async function post(path,body){return fetch(path,{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},body:JSON.stringify(body)});}
supportButton.onclick=async()=>{
 if(!csrf||supportBusy||initializing||healthBusy||offsiteBusy||inventoryBusy)return;supportBusy=true;healthAction();supportResult.hidden=false;supportResult.textContent='در حال دریافت گزارش همین نصب…';const c=new AbortController(),timer=setTimeout(()=>c.abort(),20000);let url=null;
 try{const response=await fetch('api/maintenance/support',{method:'POST',credentials:'same-origin',cache:'no-store',headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},body:'{}',signal:c.signal});if(!response.ok)throw Error('report');const raw=await response.text();if(raw.length>32768)throw Error('report size');const report=JSON.parse(raw);if(report?.format!=='sokna-events-manager-support-v1')throw Error('report format');if(lifecycle.disposing)return;url=URL.createObjectURL(new Blob([JSON.stringify(report,null,2)],{type:'application/json'}));const a=document.createElement('a');a.href=url;a.download='sokna-events-support.json';a.click();supportResult.textContent='گزارش آماده دریافت شد. در صورت نیاز همین فایل را برای مسئول پشتیبانی ارسال کنید.';}
 catch{if(!lifecycle.disposing)supportResult.textContent='گزارش قابل دریافت نیست. دوباره دریافت کنید؛ هیچ تغییری ثبت نشده است. اگر برنامه در دسترس نیست، از نگهداری مستقل استفاده کنید.';}
 finally{clearTimeout(timer);if(url!==null)setTimeout(()=>URL.revokeObjectURL(url),1000);supportBusy=false;if(!lifecycle.disposing)healthAction();}
};
async function routineReady(){
 const n=document.querySelector('#routine-note'),a=document.querySelector('#routine-link');routineReadFailed=true;a.hidden=true;n.textContent='در حال بررسی آمادگی مسیر عادی…';
 try{const r=await post('api/maintenance/routine-bootstrap',{});if(!r.ok)throw Error();const v=await r.json();if(typeof v.available!=='boolean')throw Error();routineReadFailed=false;if(v.available===true){a.hidden=false;n.textContent='بسته معتبر را انتخاب کنید؛ مراحل فنی به صورت خودکار انجام می‌شوند.';}else n.textContent=v.reason==='control_required'?'این نصب به آماده‌سازی یک‌باره کنترل امضاشده نیاز دارد.':v.reason==='gateway_collision'?'فایلی با نام مسیر به‌روزرسانی وجود دارد که معتبر نیست. هیچ فایلی جایگزین نشده است؛ از نگهداری مستقل استفاده کنید.':'مسیر عادی آماده نیست. دسترسی فایل و وضعیت نگهداری را بررسی کنید.';}catch{n.textContent='مسیر عادی هنوز تأیید نشده است.';}finally{healthAction();}
}
async function refresh(){
 const info=document.querySelector('#product-info');versionReadFailed=true;
 try{const rr=await fetch('api/release',{cache:'no-store'});if(!rr.ok)throw Error();const v=await rr.json();info.textContent=v.product_version??'نسخه تاریخی، بدون شماره محصول';document.querySelector('#build-info').textContent=v.release+(v.build_id?' · '+v.build_id:'');document.querySelector('#build-details').hidden=false;versionReadFailed=false;}catch{info.textContent='اطلاعات نسخه قابل دریافت نیست.';document.querySelector('#build-details').hidden=true;}
 const r=await post('api/maintenance/status',{});if(!r.ok)throw Error();
 const h=await r.json();if(!h||['worker_active','offsite_due','automatic_export_available'].some(k=>typeof h[k]!=='boolean')||(h.last_verified_at!==null&&(!Number.isSafeInteger(h.last_verified_at)||h.last_verified_at<1))||h.last_portable!==null&&(!h.last_portable||typeof h.last_portable.name!=='string'||!Number.isSafeInteger(h.last_portable.created_at)||!(/^[a-f0-9]{64}$/).test(h.last_portable.sha256))||h.offsite_confirmation!==null&&(!h.offsite_confirmation||!Number.isSafeInteger(h.offsite_confirmation.confirmed_at)||!Number.isSafeInteger(h.offsite_confirmation.created_at)))throw Error('maintenance status');document.querySelector('#worker-info').textContent=(h.request_trigger_available?'پشتیبان خودکار هنگام مراجعه مدیر در موعد مقرر بررسی می‌شود؛ بدون مراجعه یا زمان‌بندی میزبان اجرا نمی‌شود. ':'')+(h.worker_active?'اجرای اخیر پشتیبان‌گیری تأیید شده است.':({running:'اجرای پشتیبان‌گیری در جریان یا هنوز تعیین تکلیف نشده است.',interrupted:'اجرای پشتیبان‌گیری قطع شده است؛ آخرین نقطه معتبر را بررسی کنید.',failed:'آخرین اجرای پشتیبان‌گیری ناموفق بوده است.'}[h.worker_status]||'اجرای دوره‌ای تأیید نشده یا متوقف است.'));document.querySelector('#health').textContent=h.last_verified_at?'آخرین اعتبارسنجی اولیه: '+date(h.last_verified_at):'هنوز پشتیبان معتبر ثبت نشده است.';document.querySelector('#offsite-health').textContent=h.offsite_due?'نگهداری نسخه خارج از هاست را بررسی کنید.':'نگهداری خارج از هاست به اظهار مدیر ثبت شده است.';
 document.querySelector('#auto-option').disabled=!h.automatic_export_available;
 const postOption=document.querySelector('#post-migration-option'),postInfo=document.querySelector('#post-migration-info');postOption.disabled=h.post_migration_export_available!==true||!Number.isSafeInteger(h.post_migration_created_at)||h.post_migration_created_at<1;postInfo.hidden=postOption.disabled;postInfo.textContent=postOption.disabled?'':'نقطه پس از مهاجرت: '+date(h.post_migration_created_at)+'؛ اطلاعات بعد از این زمان در این فایل نیست. برای داده‌های فعلی پشتیبان تازه را انتخاب کنید.';
 portable=h.last_portable??null;document.querySelector('#offsite-panel').hidden=false;
 const portableInfo=document.querySelector('#portable-info');portableInfo.textContent=portable?'آخرین خروجی: '+portable.name+' · '+date(portable.created_at):'هنوز خروجی قابل انتقال ثبت نشده است.';if(portable){const details=document.createElement('details'),summary=document.createElement('summary'),p=document.createElement('p');details.className='task-disclosure';summary.textContent='شناسه بررسی صحت فایل';p.textContent='SHA-256: '+portable.sha256;p.style.overflowWrap='anywhere';details.append(summary,p);portableInfo.append(details);}
 document.querySelector('#offsite-info').textContent=h.offsite_confirmation?'آخرین تأیید مدیر: '+date(h.offsite_confirmation.confirmed_at)+'؛ زمان داده‌ها: '+date(h.offsite_confirmation.created_at):'هنوز تأیید نگهداری خارج از هاست ثبت نشده است.';
 off.hidden=!portable;off.elements.confirmed.checked=false;healthReadFailed=false;backupRequested=false;healthAction();
}
(async()=>{try{const r=await fetch('api/session',{cache:'no-store'});const s=await r.json();if(!r.ok||typeof s.authenticated!=='boolean'||typeof s.csrf!=='string'||!/^[a-f0-9]{64}$/.test(s.csrf))throw Error();window.SoknaShell?.session(s);if(!s.authenticated||s.maintenance!==true){status.hidden=false;status.textContent=s.authenticated?'مجوز نگهداری ندارید. از منوی سامانه، بخش مجاز خود را انتخاب کنید.':'ورود مدیر اصلی سامانه لازم است.';return;}csrf=s.csrf;form.elements.csrf.value=csrf;document.querySelectorAll('[data-maintenance-protected]').forEach(e=>e.hidden=false);form.hidden=false;status.textContent='';status.hidden=true;await routineReady();if(s.provider_settings===true){document.querySelector('#provider-panel').hidden=false;document.querySelector('#provider-task-links').hidden=false;try{await providerRefresh();}catch{document.querySelector('#provider-result').textContent='تنظیمات قابل دریافت نیست.';}}try{await refresh();}catch{healthUnavailable();healthResult.textContent='دریافت وضعیت ناموفق بود. دوباره بررسی کنید.';}}catch{window.SoknaShell?.session({authenticated:false});status.hidden=false;status.textContent='ورود مدیر اصلی سامانه یا بررسی دوبارهٔ وضعیت لازم است.';}finally{initializing=false;healthAction();healthNotice();}})();
form.addEventListener('submit',event=>{if(inventoryBusy){event.preventDefault();return;}if(form.elements.mode.selectedOptions[0]?.disabled!==false){event.preventDefault();status.hidden=false;status.textContent='نوع پشتیبان انتخاب‌شده قابل تأیید نیست؛ وضعیت را دوباره بررسی کنید یا نوع دیگری را صریحاً انتخاب کنید.';return;}backupRequested=true;healthAction();status.hidden=false;status.textContent='درخواست دریافت فایل ارسال شد. پس از پایان دانلود، وضعیت پشتیبان را بررسی کنید و فایل را خارج از هاست نگه دارید.';});
// Native form submission already captured its entry list; clear only the local secrets.
form.addEventListener('formdata',()=>{if(backupRequested)setTimeout(()=>{form.elements.password.value='';form.elements.backup_password.value='';},0);});
refreshButton.addEventListener('click',async()=>{if(healthBusy||offsiteBusy||!csrf)return;healthBusy=true;healthAction();healthResult.textContent='در حال بررسی…';try{if(routineReadFailed)await routineReady();await refresh();healthResult.textContent='وضعیت به‌روز شد.';status.hidden=true;status.textContent='';}catch{healthUnavailable();}finally{healthBusy=false;healthAction();healthNotice();if(refreshButton.hidden&&!lifecycle.disposing)healthResult.focus({preventScroll:true});}});
off.addEventListener('submit',async ev=>{
 ev.preventDefault();if(offsiteBusy||refreshButton.disabled||!portable||!off.elements.confirmed.checked)return;offsiteBusy=true;healthAction();
 const button=off.querySelector('button');button.disabled=true;
 const sha=portable.sha256;try{const r=await post('api/maintenance/offsite',{username:off.elements.offsite_username.value,password:off.elements.offsite_password.value,sha256:sha,confirmed:true});if(!r.ok)throw Error();const v=await r.json();if(v.confirmed!==true||v.sha256!==sha||!Number.isSafeInteger(v.confirmed_at))throw Error();result.textContent='اظهار نگهداری این نسخه ثبت شد؛ این تأیید جایگزین آزمون بازیابی نیست.';}
 catch{result.textContent='رسید قطعی این درخواست دریافت نشد؛ قبل از تکرار، وضعیت نگهداری را بررسی کنید.';}
 finally{off.elements.offsite_password.value='';try{await refresh();healthResult.textContent='وضعیت به‌روز شد.';}catch{healthUnavailable();healthResult.textContent='بازخوانی وضعیت ناموفق بود؛ فقط بررسی دوباره را انتخاب کنید.';}offsiteBusy=false;button.disabled=false;healthAction();healthNotice();}
});

const pf=document.querySelector('#provider-form'),pn=document.querySelector('#provider-result');
let providerState=null,providerBusy=false;
const providerReadNote=document.querySelector('#provider-read-note'),providerReadButton=document.querySelector('#provider-refresh');
function providerControls(){const locked=providerBusy||recoveryBusy||inventoryBusy;pf.querySelector('button').disabled=locked||!providerState;providerReadButton.disabled=locked;for(const k of ['kind','sms_provider','payment_provider','action'])pf.elements[k].disabled=locked;for(const id of ['sms-settings-open','payment-settings-open'])document.getElementById(id).disabled=locked;}
function providerFields(){
 const kind=pf.elements.kind.value,op=pf.elements.action.value,config=op==='configure',sms=config&&kind==='sms',provider=pf.elements.sms_provider.value;
 document.getElementById('provider-task-title').textContent=kind==='sms'?'پیامک و اطلاع‌رسانی':'تنظیم درگاه پرداخت';
 document.querySelector('#provider-sms-fields').hidden=!(config&&kind==='sms');
 document.querySelector('#provider-payment-fields').hidden=!(config&&kind==='payment');
 document.querySelector('#provider-sms-user').hidden=!(sms&&provider==='melipayamak');pf.elements.sms_username.required=sms&&provider==='melipayamak';
 document.querySelector('#provider-sms-param').hidden=!(sms&&['faraz','smsir'].includes(provider));pf.elements.sms_parameter.required=sms&&['faraz','smsir'].includes(provider);
 for(const key of ['api_key','otp_template','sender'])pf.elements[key].required=sms;
 const pay=config&&kind==='payment',z=pf.elements.payment_provider.value==='zarinpal';
 document.querySelector('#provider-merchant').hidden=!(pay&&z);pf.elements.merchant_id.required=pay&&z;
 document.querySelector('#provider-payment-key').hidden=!(pay&&!z);pf.elements.payment_api_key.required=pay&&!z;
 document.querySelector('#provider-enable').disabled=!(providerState?.[kind]?.qualified&&providerState?.[kind]?.configured&&providerState?.curl&&!providerState?.recovery_review_required&&(kind!=='payment'||providerState?.sms?.active));
 if(document.querySelector('#provider-enable').disabled&&op==='enable'){pf.elements.action.value='configure';providerFields();}
}
async function providerRefresh(){
 providerState=null;providerControls();
 const r=await post('api/providers/status',{});if(!r.ok)throw Error('provider');
 const s=await r.json();if(!Number.isSafeInteger(s.version)||s.version<0||typeof s.curl!=='boolean'||typeof s.recovery_review_required!=='boolean'||['sms','payment'].some(k=>!s[k]||['configured','qualified','active'].some(n=>typeof s[k][n]!=='boolean')))throw Error('provider');
 providerState=s;
 const describe=k=>s[k].active?'فعال':s[k].configured?'تنظیم شده، غیرفعال':'تنظیم نشده';
 const names={kavenegar:'کاوه‌نگار',smsir:'SMS.ir',melipayamak:'ملی‌پیامک',faraz:'فراز',zarinpal:'زرین‌پال',zibal:'زیبال',vandar:'وندار'};
 document.querySelector('#provider-status').textContent=(names[s.sms.provider]||'پیامک')+': '+describe('sms')+' · '+(names[s.payment.provider]||'پرداخت')+': '+describe('payment')+(!s.curl?' · افزونه cURL نصب نیست.':'')+(s.recovery_review_required?' · تطبیق پس از بازیابی الزامی است.':'');
 providerFields();providerControls();
 if(s.recovery_review_available===true){const panel=document.querySelector('#recovery-panel');if(panel.hidden&&s.recovery_review_required)panel.open=true;panel.hidden=false;try{await recoveryRefresh();}catch{document.querySelector('#recovery-summary').textContent='وضعیت تطبیق قابل دریافت نیست.';}}
}
async function readProvider(){try{await providerRefresh();providerReadNote.textContent='وضعیت بازخوانی شد؛ هیچ تغییر دیگری ارسال نشد.';}catch{providerState=null;providerFields();providerControls();providerReadNote.textContent='بازخوانی ناموفق بود؛ ثبت تغییر تا دریافت وضعیت غیرفعال است.';}}
providerReadButton.onclick=async()=>{if(providerBusy||recoveryBusy||inventoryBusy)return;providerBusy=true;providerControls();recoveryControls();try{await readProvider();}finally{providerBusy=false;providerControls();recoveryControls();}};
// Credentials belong to exactly one chosen service/provider. Never silently carry them across a switch.
const providerChoices=['kind','sms_provider','payment_provider'];
const providerDraftFields=['api_key','otp_template','sender','merchant_id','provider_password','sms_username','payment_api_key','sms_parameter'];
let providerChoice=providerChoices.map(k=>pf.elements[k].value);
function providerSelection(){
 const next=providerChoices.map(k=>pf.elements[k].value),changed=next.some((v,i)=>v!==providerChoice[i]);
 if(!changed){providerFields();return true;}
 const restore=()=>{providerChoices.forEach((k,i)=>pf.elements[k].value=providerChoice[i]);providerFields();};
 if(providerBusy||recoveryBusy||inventoryBusy){restore();return false;}
 if(providerDraftFields.some(k=>pf.elements[k].value!==pf.elements[k].defaultValue)&&!window.confirm('اطلاعات واردشده هنوز ثبت نشده‌اند. برای انتخاب سرویس یا ارائه‌دهنده دیگر، اطلاعات قبلی پاک شود؟')){restore();return false;}
 for(const k of providerDraftFields)pf.elements[k].value=pf.elements[k].defaultValue;
 providerChoice=next;pf.elements.action.value='configure';pn.textContent='';providerFields();return true;
}
for(const k of providerChoices)pf.elements[k].onchange=providerSelection;
pf.elements.action.onchange=providerFields;
function openProviderTask(kind){if(providerBusy||recoveryBusy||inventoryBusy||document.getElementById('provider-task-links').hidden)return;pf.elements.kind.value=kind;if(!providerSelection())return;document.getElementById('provider-panel').open=true;document.getElementById('provider-task-title').focus();}
document.getElementById('sms-settings-open').onclick=()=>openProviderTask('sms');
document.getElementById('payment-settings-open').onclick=()=>openProviderTask('payment');
pf.addEventListener('submit',async e=>{
 e.preventDefault();if(providerBusy||recoveryBusy||inventoryBusy||!providerState)return;
 const kind=pf.elements.kind.value,action=pf.elements.action.value;
 if(['clear','enable'].includes(action)&&!window.confirm(action==='clear'?'اطلاعات ذخیره‌شده حذف شود؟':'فعال‌سازی سرویس می‌تواند درخواست واقعی ایجاد کند. تأیید می‌کنید؟'))return;
 let credentials=action==='configure'?(kind==='sms'?{api_key:pf.elements.api_key.value,otp_template:pf.elements.otp_template.value,sender:pf.elements.sender.value}:{merchant_id:pf.elements.merchant_id.value}):{};
 if(kind==='sms'&&action==='configure'&&pf.elements.sms_provider.value!=='kavenegar'){
  credentials.provider=pf.elements.sms_provider.value;
  if(credentials.provider==='melipayamak')credentials.username=pf.elements.sms_username.value;else credentials.parameter=pf.elements.sms_parameter.value;
 }
 if(kind==='payment'&&action==='configure'&&pf.elements.payment_provider.value!=='zarinpal')credentials={provider:pf.elements.payment_provider.value,api_key:pf.elements.payment_api_key.value};
 const version=providerState.version;providerBusy=true;providerControls();recoveryControls();providerReadNote.textContent='';
 try{
  const r=await post('api/providers/change',{username:pf.elements.provider_username.value,password:pf.elements.provider_password.value,change:{kind,action,version,credentials}});
  if(!r.ok)throw Error('provider');const receipt=await r.json();if(receipt.version!==version+1)throw Error('receipt');pn.textContent='تنظیمات ثبت شد. هیچ درخواست خارجی ارسال نشد.';
 }catch{pn.textContent='رسید قطعی این درخواست دریافت نشد؛ بازخوانی وضعیت به‌تنهایی نتیجه همین درخواست را اثبات نمی‌کند.';}
 finally{for(const k of ['api_key','otp_template','sender','merchant_id','provider_password','sms_username','payment_api_key'])pf.elements[k].value='';await readProvider();providerBusy=false;providerControls();recoveryControls();}
});
lifecycle.on(window,'pagehide',()=>{for(const k of ['api_key','otp_template','sender','merchant_id','provider_password','sms_username','payment_api_key'])pf.elements[k].value='';});

const recoveryForm=document.querySelector('#recovery-confirm'),compareForm=document.querySelector('#recovery-compare'),dismissForm=document.querySelector('#recovery-dismiss');
let recoveryState=null,recoveryPage=null,recoveryNext=null,recoveryBusy=false,recoveryCursors=[null];
const recoveryReadNote=document.querySelector('#recovery-read-note'),recoveryReadButton=document.querySelector('#recovery-refresh');
function inventoryControls(){form.querySelector('button[type=submit],button:not([type])').disabled=inventoryBusy;const blocked=initializing||healthBusy||offsiteBusy||inventoryBusy||providerBusy||recoveryBusy||!recoveryState;for(const id of ['recovery-kind','recovery-list','recovery-prev','recovery-next'])document.querySelector('#'+id).disabled=blocked;document.querySelector('#recovery-inventory').setAttribute('aria-busy',String(inventoryBusy));}
function recoveryControls(){const blocked=providerBusy||recoveryBusy||inventoryBusy||!recoveryState||recoveryState.completed;compareForm.querySelector('button').disabled=blocked;dismissForm.querySelector('button').disabled=blocked;recoveryForm.querySelector('button').disabled=blocked||recoveryState.unresolved_payments!==0||recoveryState.open_findings.length!==0;recoveryReadButton.disabled=providerBusy||recoveryBusy||inventoryBusy;inventoryControls();}
async function recoveryApi(review,username=null,password=null){
 const r=await post('api/providers/recovery-review',{review,username,password});if(!r.ok)throw Error('recovery');return r.json();
}
async function recoveryRefresh(){
 recoveryState=null;recoveryControls();const s=await recoveryApi({action:'status'});if(typeof s.completed!=='boolean'||!Array.isArray(s.open_findings)||!s.source||!Number.isSafeInteger(s.unresolved_payments))throw Error('status');recoveryState=s;
 const src=s.source,from=s.full_history_required?'کل تاریخچه (زمان آغاز بکاپ قدیمی مشخص نیست)':src.snapshot_started_at;
 document.querySelector('#recovery-summary').textContent='آغاز بررسی: '+from+' · بازیابی: '+(src.restored_at||'قدیمی؛ تاریخ دقیق نامشخص')+' · پرداخت نیازمند تعیین تکلیف: '+s.unresolved_payments+' · پیامک نیازمند بررسی: '+s.unresolved_sms+(s.completed?' · اظهار تطبیق ثبت شده (فعال‌سازی جداگانه است).':' · فعال‌سازی خدمات خارجی هنوز مسدود است.');
 document.querySelector('#recovery-work').hidden=s.completed;
 document.querySelector('#recovery-from').hidden=s.full_history_required;recoveryForm.elements.covered_from.required=!s.full_history_required;
 if(!s.full_history_required)recoveryForm.elements.covered_from.value=src.snapshot_started_at;
 const findings=s.open_findings||[];document.querySelector('#recovery-findings').textContent='مغایرت ثبت‌شده باز: '+findings.length+' · ورودی نامرتبط/اصلاح‌شده: '+s.dismissed_findings;
 document.querySelector('#recovery-dismiss-panel').hidden=findings.length===0;dismissForm.elements.finding.replaceChildren(...findings.map(f=>new Option(f.kind+' · …'+f.reference_hint+' · '+(f.result==='missing'?'مفقود':'مغایر'),f.id)));
 recoveryControls();
}
async function readRecovery(){try{await recoveryRefresh();recoveryReadNote.textContent='وضعیت بازخوانی شد؛ هیچ تغییر دیگری ارسال نشد.';}catch{recoveryState=null;recoveryControls();recoveryReadNote.textContent='بازخوانی ناموفق بود؛ ثبت تغییر تا دریافت وضعیت غیرفعال است.';}}
recoveryReadButton.onclick=async()=>{if(providerBusy||recoveryBusy||inventoryBusy)return;recoveryBusy=true;recoveryControls();providerControls();try{await readRecovery();}finally{recoveryBusy=false;recoveryControls();providerControls();}};
// Show the exact, bounded local report as readable records; the original JSON remains downloadable.
const inventoryLabels={id:'شناسه رکورد',event_id:'شناسه رویداد',reservation_id:'شناسه رزرو',provider:'حساب ارائه‌دهنده',authority:'مرجع درگاه',receipt:'رسید',amount_irr:'مبلغ (ریال)',state:'وضعیت',review_required:'نیاز به بررسی',updated_at:'آخرین تغییر',original_receipt:'رسید پرداخت اصلی',method:'روش برگشت',reference_digest:'شناسه هش مرجع',occurred_at:'زمان ثبت',account_revision:'شناسه نسخه حساب',message_id:'شناسه پیام',recipient_mask:'گیرنده (پوشیده)',created_at:'زمان ایجاد',checked_at:'آخرین بررسی',delivered_at:'زمان تحویل'};
const inventoryFields={payment:['id','event_id','reservation_id','provider','authority','receipt','amount_irr','state','review_required','updated_at'],refund:['id','event_id','reservation_id','provider','original_receipt','method','amount_irr','reference_digest','occurred_at'],sms:['id','event_id','reservation_id','provider','account_revision','message_id','state','recipient_mask','review_required','created_at','checked_at','delivered_at']};
function validateInventory(r,kind,after=null){const keys=inventoryFields[kind];if(!keys||!r||r.kind!==kind||!Array.isArray(r.rows)||r.rows.length>30||!r.rows.every(row=>row&&Object.keys(row).length===keys.length&&keys.every(k=>Object.hasOwn(row,k)&&(row[k]===null||typeof row[k]==='string'))&&typeof row.id==='string'&&(kind==='payment'?/^[a-f0-9]{32}$/:/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/).test(row.id))||r.rows.some((row,i)=>i===0?(after!==null&&row.id<=after):row.id<=r.rows[i-1].id)||(r.next!==null&&(r.rows.length!==30||r.next!==r.rows.at(-1)?.id)))throw Error('inventory');return r;}
function showInventory(r,pageNumber){const box=document.querySelector('#recovery-inventory'),frag=document.createDocumentFragment(),title={payment:'پرداخت',refund:'برگشت وجه',sms:'پیامک بلیت'}[r.kind];
 const stateNames={prepared:'آماده‌سازی',dispatching:'ارسال درخواست',pending:'در انتظار',unknown:'نامشخص',review:'نیازمند بررسی',credited:'پرداخت قطعی',failed:'ناموفق',requesting:'درخواست ارسال',accepted:'پذیرفته‌شده',sent:'ارسال‌شده',delivered:'تحویل‌شده',completed:'ثبت‌شده'};
 if(!r.rows.length){const empty=document.createElement('p');empty.className='muted';empty.textContent='رکوردی در این فهرست وجود ندارد.';frag.append(empty);}
 for(const row of r.rows){const item=document.createElement('details'),summary=document.createElement('summary'),label=document.createElement('span'),ref=document.createElement('bdi'),fields=document.createElement('dl');item.className='task-disclosure recovery-record';label.textContent=title+(row.state?' · '+(stateNames[row.state]||row.state):'')+(row.review_required==='1'?' · نیازمند بررسی':'');ref.textContent=row.authority||row.original_receipt||row.message_id||row.id;summary.append(label,ref);fields.className='recovery-record-fields';for(const key of inventoryFields[r.kind]){const dt=document.createElement('dt'),dd=document.createElement('dd');dt.textContent=inventoryLabels[key];dd.dir='auto';dd.textContent=row[key]===null?'ثبت نشده':row[key];fields.append(dt,dd);}item.append(summary,fields);frag.append(item);}
 box.replaceChildren(frag);box.hidden=false;document.querySelector('#recovery-inventory-note').textContent='صفحه '+Number(pageNumber).toLocaleString('fa-IR')+' · '+Number(r.rows.length).toLocaleString('fa-IR')+' رکورد در این صفحه'+(r.next?'؛ ادامه دارد.':'.');
}
async function recoveryInventory(direction='first'){
 if(initializing||healthBusy||offsiteBusy||inventoryBusy||providerBusy||recoveryBusy||!recoveryState)return;
 if((direction==='next'&&!recoveryNext)||(direction==='prev'&&recoveryCursors.length<2))return;
 const trail=direction==='next'?[...recoveryCursors,recoveryNext]:direction==='prev'?recoveryCursors.slice(0,-1):[null],after=trail.at(-1);
 inventoryBusy=true;const kindEl=document.querySelector('#recovery-kind'),next=document.querySelector('#recovery-next'),prev=document.querySelector('#recovery-prev'),note=document.querySelector('#recovery-inventory-note');healthAction();providerControls();recoveryControls();note.textContent='در حال دریافت فهرست…';let loaded=false;try{
 const kind=kindEl.value,r=validateInventory(await recoveryApi({action:'inventory',kind,after,limit:30}),kind,after);showInventory(r,trail.length);recoveryPage=r;recoveryNext=r.next;recoveryCursors=trail;next.hidden=!r.next;prev.hidden=trail.length<2;document.querySelector('#recovery-copy').hidden=false;loaded=true;
 }catch{note.textContent='فهرست قابل دریافت نیست. دوباره دریافت کنید؛ هیچ تغییری ثبت نشده است.'+(recoveryPage?' صفحه '+Number(recoveryCursors.length).toLocaleString('fa-IR')+' همچنان نمایش داده می‌شود.':'');}finally{inventoryBusy=false;healthAction();providerControls();recoveryControls();if(loaded&&direction!=='first'){note.tabIndex=-1;note.focus();}}
}
const recoveryError=()=>{document.querySelector('#recovery-result').textContent='رسید قطعی دریافت نشد؛ قبل از تکرار، پوشش گزارش، موارد باز و وضعیت تطبیق را بررسی کنید.';};
document.querySelector('#recovery-list').onclick=()=>recoveryInventory().catch(recoveryError);
document.querySelector('#recovery-next').onclick=()=>recoveryInventory('next').catch(recoveryError);
document.querySelector('#recovery-prev').onclick=()=>recoveryInventory('prev').catch(recoveryError);
document.querySelector('#recovery-kind').onchange=()=>{if(inventoryBusy)return;recoveryPage=null;recoveryNext=null;recoveryCursors=[null];document.querySelector('#recovery-inventory').replaceChildren();document.querySelector('#recovery-inventory-note').textContent='';for(const id of ['recovery-prev','recovery-next','recovery-copy','recovery-inventory'])document.querySelector('#'+id).hidden=true;};
document.querySelector('#recovery-copy').onclick=()=>{if(!recoveryPage)return;const u=URL.createObjectURL(new Blob([JSON.stringify(recoveryPage,null,2)],{type:'application/json'}));const a=document.createElement('a');a.href=u;a.download='sokna-local-recovery-'+recoveryPage.kind+'.json';a.click();URL.revokeObjectURL(u);};
const compareStates={payment:[['credited','رسید قطعی'],['failed','ناموفق قطعی'],['pending','در انتظار'],['unknown','نامشخص']],refund:[['completed','برگشت قطعی']],sms:[['accepted','پذیرفته شده'],['sent','ارسال شده'],['delivered','تحویل قطعی'],['failed','ناموفق قطعی'],['unknown','نامشخص']]};
function compareFields(){
 const k=compareForm.elements.compare_kind.value,st=compareForm.elements.compare_state;
 st.replaceChildren(...compareStates[k].map(([value,label])=>new Option(label,value)));
 document.querySelector('#compare-amount').hidden=k==='sms';compareForm.elements.compare_amount.required=k!=='sms';
 document.querySelector('#compare-method').hidden=k!=='refund';compareReceipt();
}
function compareReceipt(){const k=compareForm.elements.compare_kind.value,need=k==='refund'||k==='payment'&&compareForm.elements.compare_state.value==='credited';document.querySelector('#compare-receipt').hidden=!need;compareForm.elements.compare_receipt.required=need;}
compareForm.elements.compare_kind.onchange=compareFields;compareForm.elements.compare_state.onchange=compareReceipt;compareFields();
compareForm.onsubmit=async e=>{
 e.preventDefault();if(providerBusy||recoveryBusy||inventoryBusy||!recoveryState||recoveryState.completed)return;recoveryBusy=true;recoveryControls();providerControls();const f=compareForm.elements,k=f.compare_kind.value,st=f.compare_state.value;
 try{const r=await recoveryApi({action:'compare',kind:k,account:f.compare_account.value.trim(),reference:f.compare_reference.value.trim(),amount_irr:k==='sms'?null:f.compare_amount.value.trim(),state:st,receipt:k==='refund'||k==='payment'&&st==='credited'?f.compare_receipt.value.trim():null,method:k==='refund'?f.compare_method.value:null});
 document.querySelector('#recovery-compare-result').textContent=({matched:'رکورد محلی منطبق است.',missing:'رکورد در نسخه بازیابی‌شده نیست. تطبیق نهایی را ثبت نکنید.',mismatch:'وضعیت یا مبلغ/رسید ناسازگار است؛ مغایرت ثبت شد.',needs_review:'رکورد محلی وجود دارد ولی علامت بررسی آن حفظ می‌شود.'})[r.result]||'نتیجه نامشخص';}
 catch{document.querySelector('#recovery-compare-result').textContent='رسید مقایسه دریافت نشد؛ وضعیت را پیش از تکرار بررسی کنید.';}finally{await readRecovery();recoveryBusy=false;recoveryControls();providerControls();}
};
dismissForm.onsubmit=async e=>{
 e.preventDefault();if(providerBusy||recoveryBusy||inventoryBusy||!recoveryState||recoveryState.completed)return;recoveryBusy=true;recoveryControls();providerControls();const f=dismissForm.elements;
 try{const r=await recoveryApi({action:'dismiss',finding:f.finding.value,reason:f.dismiss_reason.value.trim(),confirmed:f.dismiss_confirmed.checked},f.dismiss_username.value,f.dismiss_password.value);if(!r.dismissed)throw Error();dismissForm.reset();document.querySelector('#recovery-result').textContent='اصلاح ورودی ثبت شد؛ هیچ تراکنش یا پیامکی تأیید نشد.';}
 catch{recoveryError();}finally{f.dismiss_password.value='';await readRecovery();recoveryBusy=false;recoveryControls();providerControls();}
};
async function fileDigest(file){
 if(!file||file.size<1||file.size>32*1024*1024)throw Error('report file');
 const hash=await crypto.subtle.digest('SHA-256',await file.arrayBuffer());return Array.from(new Uint8Array(hash),v=>v.toString(16).padStart(2,'0')).join('');
}
recoveryForm.onsubmit=async e=>{
 e.preventDefault();if(providerBusy||recoveryBusy||inventoryBusy||!recoveryState||recoveryState.completed)return;const s=recoveryState,f=recoveryForm.elements;recoveryBusy=true;recoveryControls();providerControls();
 try{
  if(f.external_unmatched.value!=='0'||s.unresolved_payments!==0||s.open_findings.length!==0)throw Error('unresolved');
  const paymentHash=await fileDigest(f.payment_report.files[0]),smsHash=await fileDigest(f.sms_report.files[0]);const r=await recoveryApi({action:'confirm',source_id:s.source_id,ledger_sha256:s.ledger_sha256,payment_statement_sha256:paymentHash,sms_statement_sha256:smsHash,covered_from:s.full_history_required?null:f.covered_from.value.trim(),covered_through:f.covered_through.value.trim(),source_stopped:f.source_stopped.checked,all_accounts:f.all_accounts.checked,external_unmatched:Number(f.external_unmatched.value),retain_unknown_sms:f.retain_unknown_sms.checked,confirmed:f.confirmed.checked},f.review_username.value,f.review_password.value);
  if(r.mode!=='manager_attested_statement_comparison'||r.source_id!==s.source_id||r.ledger_sha256!==s.ledger_sha256||r.payment_statement_sha256!==paymentHash||r.sms_statement_sha256!==smsHash)throw Error('receipt');
  recoveryForm.reset();document.querySelector('#recovery-result').textContent='اظهار تطبیق ثبت شد. هیچ پرداخت یا پیامکی فعال یا ارسال نشد.';
 }catch{recoveryError();}
 finally{f.review_password.value='';await readProvider();await readRecovery();recoveryBusy=false;recoveryControls();providerControls();}
};
lifecycle.on(window,'pagehide',()=>{recoveryForm.reset();compareForm.reset();dismissForm.reset();recoveryPage=null;recoveryState=null;document.querySelector('#recovery-inventory').textContent='';});

lifecycle.guard(()=>supportBusy||initializing||healthBusy||offsiteBusy||providerBusy||recoveryBusy||inventoryBusy?'busy':Array.from(document.querySelectorAll('main input,main select,main textarea')).some(e=>!e.closest('[hidden]')&&e.type!=='hidden'&&e.name!=='csrf'&&(e.type==='checkbox'?e.checked!==e.defaultChecked:e.type==='file'?e.files.length>0:e.tagName==='SELECT'?Array.from(e.options).some(o=>o.selected!==o.defaultSelected)&&e.selectedIndex>0:e.value!==e.defaultValue))?'draft':'ready');

})();
