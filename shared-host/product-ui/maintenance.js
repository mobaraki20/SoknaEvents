'use strict';
(()=>{
const lifecycle=window.SoknaPage.current();
const form=document.querySelector('#backup'),status=document.querySelector('#status'),off=document.querySelector('#offsite-form'),result=document.querySelector('#offsite-result');
for(const id of ['status','offsite-result','support-result','health-result','routine-note','provider-result','provider-read-note','recovery-read-note'])window.SoknaFeedback?.context(document.getElementById(id));
let csrf='',portable=null,offsiteBusy=false,initializing=true,healthBusy=false,inventoryBusy=false,routineReadFailed=false,versionReadFailed=false,healthReadFailed=false,backupRequested=false;
let backupCommand=null,backupBusy=false,backupSending=false,backupProtocol=false;
const backupPanel=document.querySelector('#backup-progress'),backupNote=document.querySelector('#backup-request-note'),backupFile=document.querySelector('#backup-request-file'),backupReceived=document.querySelector('#backup-received'),backupRetry=document.querySelector('#backup-retry');
function validBackupCommand(v){return v===null||!!v&&/^[a-f0-9]{32}$/.test(v.id)&&['fresh','automatic','post-migration'].includes(v.mode)&&['armed','started','generated','rejected','unknown','closed'].includes(v.state)&&(v.receipt===null||!!v.receipt&&typeof v.receipt.name==='string'&&/^[a-f0-9]{64}$/.test(v.receipt.sha256)&&Number.isSafeInteger(v.receipt.bytes)&&v.receipt.bytes>0&&Number.isSafeInteger(v.receipt.created_at))&&(v.state!=='generated'||v.receipt!==null)&&(v.state!=='closed'||['received','retry'].includes(v.outcome));}
function sameBackupReceipt(a,b){return !!a&&!!b&&['name','sha256','bytes','created_at'].every(k=>a[k]===b[k]);}
function renderBackup(){
 const c=backupCommand,active=!!c&&c.state!=='closed';backupPanel.hidden=!backupRequested&&!c;backupFile.textContent=c?.receipt?c.receipt.name+' · '+c.receipt.bytes.toLocaleString('fa-IR')+' بایت':'';
 backupNote.textContent=!c?'نتیجه درخواست هنوز مشخص نیست؛ فقط وضعیت را بررسی کنید.':c.state==='generated'?'آرشیو این درخواست آماده شده است. پایان دانلود را در مرورگر بررسی کنید.':c.state==='rejected'?'درخواست پذیرفته نشد؛ رمز مدیر و مجوز را بررسی کنید.':c.state==='closed'?(c.outcome==='received'?'دریافت فایل به اظهار شما ثبت شد؛ نگهداری خارج هاست جداگانه است.':'درخواست قبلی تعیین تکلیف شد؛ دریافت فایل تأیید نشده است.'):'نتیجه این درخواست هنوز قطعی نیست؛ دانلود را بررسی کنید.';
 const blocked=backupBusy||healthBusy||healthReadFailed||initializing||!backupProtocol;
 if(active&&c.state==='generated'&&!sameBackupReceipt(c.receipt,portable))backupNote.textContent='آخرین خروجی سرور مربوط به این درخواست نیست. دریافت این فایل را نمی‌توان در این گردش تأیید کرد؛ پس از تعیین تکلیف دانلود، درخواست تازه آغاز کنید.';
 backupReceived.hidden=!(active&&c.state==='generated'&&sameBackupReceipt(c.receipt,portable));backupRetry.hidden=!active;backupReceived.disabled=backupRetry.disabled=blocked;
 off.hidden=!portable||healthReadFailed||backupBusy||backupRequested||!!(c?.state==='closed'&&c.outcome==='retry'&&sameBackupReceipt(c.receipt,portable));
}
function applyBackupStatus(h){
 if(!Object.prototype.hasOwnProperty.call(h,'backup_request')||!validBackupCommand(h.backup_request))throw Error('backup protocol');
 const c=h.backup_request;
 // A stale or unrelated status cannot release a known in-flight command.
 if(backupRequested&&backupCommand&&(!c||c.id!==backupCommand.id||backupCommand.state==='generated'&&c.state!=='generated'&&c.state!=='closed'))throw Error('backup status mismatch');
 backupProtocol=true;backupCommand=c;backupRequested=!!c&&c.state!=='closed';renderBackup();
}
async function finishBackup(action){if(!backupCommand||!backupRequested||backupBusy||healthBusy||healthReadFailed||!backupProtocol)return;
 if(action==='retry'&&!window.confirm('دانلود قبلی پایان یافته یا آن را متوقف کرده‌اید؟ دریافت فایل تأیید نمی‌شود.'))return;
 const id=backupCommand.id;backupBusy=true;healthAction();try{const rr=await post('api/maintenance/backup-request',{action,id});const c=await rr.json();if(!rr.ok||!validBackupCommand(c)||c.id!==id||c.state!=='closed'||c.outcome!==action)throw Error('backup closure');backupCommand=c;backupRequested=false;await refresh();}catch{healthReadFailed=true;backupNote.textContent='نتیجه تعیین تکلیف نامشخص است؛ وضعیت را دوباره بررسی کنید.';}finally{backupBusy=false;healthAction();}
}
backupReceived.onclick=()=>finishBackup('received');backupRetry.onclick=()=>finishBackup('retry');
let supportBusy=false;const supportButton=document.querySelector('#support-download'),supportResult=document.querySelector('#support-result');
const date=t=>new Date(t*1000).toLocaleString('fa-IR');
// Quick access is navigation only, never submission or service activation.
const taskJump=document.getElementById('maintenance-task-jump');
for(const button of taskJump.querySelectorAll('[data-maintenance-target]'))button.onclick=()=>{
 if(!csrf||initializing||taskJump.hidden||document.querySelector('main').classList.contains('provider-task-mode'))return;
 const id=button.dataset.maintenanceTarget;if(!['maintenance-backup-title','maintenance-updates-title','support-title','maintenance-independent-summary'].includes(id))return;
 const target=document.getElementById(id);if(!target||target.closest('[hidden]'))return;
 if(id==='maintenance-independent-summary')document.getElementById('maintenance-independent').open=true;
 if(window.SoknaFeedback?.focusVisible)window.SoknaFeedback.focusVisible(target);else target.focus();
};
const refreshButton=document.querySelector('#refresh-health'),healthResult=document.querySelector('#health-result');
function healthAction(){form.querySelector('button[type=submit]').disabled=backupRequested||backupBusy||!backupProtocol||healthReadFailed||initializing||healthBusy||offsiteBusy||inventoryBusy;supportButton.disabled=!csrf||initializing||supportBusy||backupBusy||healthBusy||offsiteBusy||inventoryBusy;refreshButton.hidden=!(routineReadFailed||versionReadFailed||healthReadFailed||backupRequested);refreshButton.disabled=!csrf||initializing||healthBusy||offsiteBusy||inventoryBusy||backupBusy;inventoryControls();renderBackup();}
function healthNotice(){if(routineReadFailed||versionReadFailed||healthReadFailed){const current=healthResult.textContent;if(!current||current==='در حال بررسی…'||current==='وضعیت به‌روز شد.')healthResult.textContent='بخشی از وضعیت قابل دریافت نیست. فقط بررسی دوباره را انتخاب کنید.';}}
function healthUnavailable(){
 healthReadFailed=true;healthAction();
 document.querySelector('#worker-info').textContent='وضعیت قابل دریافت نیست';document.querySelector('#health').textContent='بررسی دوباره لازم است.';document.querySelector('#offsite-health').textContent='نامشخص';
 portable=null;off.hidden=true;document.querySelector('#auto-option').disabled=true;document.querySelector('#post-migration-option').disabled=true;document.querySelector('#post-migration-info').hidden=true;document.querySelector('#portable-info').textContent='وضعیت آخرین خروجی قابل دریافت نیست.';document.querySelector('#offsite-info').textContent='وضعیت تأیید خارج از هاست نامشخص است.';
}

async function post(path,body){const controller=new AbortController(),timer=setTimeout(()=>controller.abort(),15000);try{return await fetch(path,{method:'POST',cache:'no-store',headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},body:JSON.stringify(body),signal:controller.signal});}finally{clearTimeout(timer);}}
supportButton.onclick=async()=>{
 if(!csrf||supportBusy||backupBusy||initializing||healthBusy||offsiteBusy||inventoryBusy)return;supportBusy=true;healthAction();supportResult.hidden=false;supportResult.textContent='در حال دریافت گزارش همین نصب…';const c=new AbortController(),timer=setTimeout(()=>c.abort(),20000);let url=null;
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
 off.elements.confirmed.checked=false;healthReadFailed=false;applyBackupStatus(h);healthAction();
}
(async()=>{try{const r=await fetch('api/session',{cache:'no-store'});const s=await r.json();if(!r.ok||typeof s.authenticated!=='boolean'||typeof s.csrf!=='string'||!/^[a-f0-9]{64}$/.test(s.csrf))throw Error();window.SoknaShell?.session(s);if(!s.authenticated||s.maintenance!==true){status.hidden=false;status.textContent=s.authenticated?'مجوز نگهداری ندارید. از منوی سامانه، بخش مجاز خود را انتخاب کنید.':'ورود مدیر اصلی سامانه لازم است.';return;}csrf=s.csrf;form.elements.csrf.value=csrf;document.querySelectorAll('[data-maintenance-protected]').forEach(e=>e.hidden=false);form.hidden=false;status.textContent='';status.hidden=true;await routineReady();if(s.provider_settings===true){document.querySelector('#provider-panel').hidden=false;document.querySelector('#provider-task-links').hidden=false;try{await providerRefresh();}catch{document.querySelector('#provider-result').textContent='تنظیمات قابل دریافت نیست.';}}try{await refresh();}catch{healthUnavailable();healthResult.textContent='دریافت وضعیت ناموفق بود. دوباره بررسی کنید.';}}catch{window.SoknaShell?.session({authenticated:false});status.hidden=false;status.textContent='ورود مدیر اصلی سامانه یا بررسی دوبارهٔ وضعیت لازم است.';}finally{initializing=false;healthAction();healthNotice();providerControls();}})();
form.addEventListener('submit',async event=>{
 if(backupSending){backupSending=false;return;}
 event.preventDefault();if(inventoryBusy||backupRequested||backupBusy||!backupProtocol||healthReadFailed||healthBusy||offsiteBusy||initializing)return;
 if(form.elements.mode.selectedOptions[0]?.disabled!==false){status.hidden=false;status.textContent='نوع پشتیبان انتخاب‌شده قابل تأیید نیست؛ وضعیت را دوباره بررسی کنید یا نوع دیگری را صریحاً انتخاب کنید.';return;}
 const mode=form.elements.mode.value,username=form.elements.username.value,password=form.elements.password.value,archivePassword=form.elements.backup_password.value;backupBusy=true;backupRequested=true;backupCommand=null;healthAction();
 try{const rr=await post('api/maintenance/backup-request',{action:'prepare',mode});const c=await rr.json();if(!rr.ok||!validBackupCommand(c)||!c||c.state!=='armed'||c.mode!==mode)throw Error('prepare');backupCommand=c;form.elements.backup_request.value=c.id;
 if(lifecycle.disposing||form.elements.mode.value!==mode||form.elements.username.value!==username||form.elements.password.value!==password||form.elements.backup_password.value!==archivePassword||!form.checkValidity())throw Error('draft changed');
 if(!off.elements.offsite_username.value){off.elements.offsite_username.value=form.elements.username.value;off.elements.offsite_username.defaultValue=form.elements.username.value;}
 backupSending=true;form.requestSubmit();backupSending=false;setTimeout(()=>{form.elements.password.value='';form.elements.backup_password.value='';},0);
 }catch{form.elements.password.value='';form.elements.backup_password.value='';healthReadFailed=true;}
 finally{backupBusy=false;healthAction();window.SoknaFeedback?.focusVisible(backupPanel.querySelector('h2'));}
});
// Native form submission already captured its entry list; clear only the local secrets.
form.addEventListener('formdata',()=>{if(backupRequested)setTimeout(()=>{form.elements.password.value='';form.elements.backup_password.value='';},0);});
refreshButton.addEventListener('click',async()=>{if(healthBusy||offsiteBusy||!csrf)return;healthBusy=true;healthAction();healthResult.textContent='در حال بررسی…';try{if(routineReadFailed)await routineReady();await refresh();healthResult.textContent='وضعیت به‌روز شد.';status.hidden=true;status.textContent='';}catch{healthUnavailable();healthResult.textContent='دریافت وضعیت ناموفق بود. دوباره بررسی کنید.';}finally{healthBusy=false;healthAction();healthNotice();if(refreshButton.hidden&&!lifecycle.disposing)healthResult.focus({preventScroll:true});}});
off.addEventListener('submit',async ev=>{
 ev.preventDefault();if(offsiteBusy||backupRequested||backupBusy||healthReadFailed||off.hidden||refreshButton.disabled||!portable||!off.elements.confirmed.checked)return;offsiteBusy=true;healthAction();
 const button=off.querySelector('button');button.disabled=true;
 const sha=portable.sha256;try{const r=await post('api/maintenance/offsite',{username:off.elements.offsite_username.value,password:off.elements.offsite_password.value,sha256:sha,confirmed:true});if(!r.ok)throw Error();const v=await r.json();if(v.confirmed!==true||v.sha256!==sha||!Number.isSafeInteger(v.confirmed_at))throw Error();result.textContent='اظهار نگهداری این نسخه ثبت شد؛ این تأیید جایگزین آزمون بازیابی نیست.';}
 catch{result.textContent='رسید قطعی این درخواست دریافت نشد؛ قبل از تکرار، وضعیت نگهداری را بررسی کنید.';}
 finally{off.elements.offsite_password.value='';try{await refresh();healthResult.textContent='وضعیت به‌روز شد.';}catch{healthUnavailable();healthResult.textContent='بازخوانی وضعیت ناموفق بود؛ فقط بررسی دوباره را انتخاب کنید.';}offsiteBusy=false;button.disabled=false;healthAction();healthNotice();}
});

const providerForms={sms:document.querySelector('#sms-form'),payment:document.querySelector('#payment-form')},pn=document.querySelector('#provider-result');
let providerState=null,providerBusy=false,providerTask=null;
// The editable form is based on a specific server revision; a read is not consent to rebase it.
let providerBaseline=null;const providerConflict={sms:false,payment:false},providerChosen={};
const providerNames={kavenegar:'کاوه‌نگار',smsir:'SMS.ir',melipayamak:'ملی‌پیامک',faraz:'فراز',zarinpal:'زرین‌پال',zibal:'زیبال',vandar:'وندار'};
const providerDiscard=document.getElementById('provider-discard'),providerDraftNote=document.getElementById('provider-draft-note');
const providerReadNote=document.querySelector('#provider-read-note'),providerReadButton=document.querySelector('#provider-refresh');
const taskView=document.querySelector('#provider-task');
const providerDraftFields={sms:['api_key','otp_template','sender','provider_password','sms_username','sms_parameter'],payment:['merchant_id','payment_api_key','provider_password']};
function providerLocked(){return providerBusy||backupBusy||recoveryBusy||inventoryBusy||initializing;}
async function providerPost(path,body){const controller=new AbortController(),timer=setTimeout(()=>controller.abort(),15000);try{const r=await fetch(path,{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},body:JSON.stringify(body),signal:controller.signal});return {ok:r.ok,status:r.status,data:await r.json()};}finally{clearTimeout(timer);}}
function providerControls(){const locked=providerLocked();for(const [kind,f] of Object.entries(providerForms)){const policy=kind==='sms'?f.querySelector('option[value="ticket-policy"]'):null;if(policy)policy.disabled=!providerState?.sms?.configured;const actionOption=f.elements.action.selectedOptions[0];f.querySelector('button').disabled=locked||!providerState||providerConflict[kind]||!actionOption||actionOption.disabled;for(const e of f.querySelectorAll('select,input'))e.disabled=locked||providerConflict[kind];}
 providerReadButton.disabled=locked;for(const id of ['sms-settings-open','payment-settings-open','provider-back'])document.getElementById(id).disabled=locked;
 const conflict=providerTask&&providerConflict[providerTask];providerDiscard.hidden=!conflict;providerDiscard.disabled=locked||!providerState;providerDraftNote.hidden=!conflict;providerDraftNote.textContent=conflict?'وضعیت ثبت‌شده با مبنای این فرم یکسان نیست یا رسید ثبت دریافت نشده است. انتخاب‌ها حفظ شده‌اند، رمزها پاک شده‌اند. وضعیت ثبت‌شده را بررسی کنید و سپس پیش‌نویس را صریحاً کنار بگذارید.':'';}
function providerFields(kind){const f=providerForms[kind],op=f.elements.action.value,config=op==='configure';
 if(kind==='sms'){document.getElementById('ticket-policy-fields').hidden=op!=='ticket-policy';const provider=f.elements.sms_provider.value;document.querySelector('#provider-sms-fields').hidden=!config;document.querySelector('#provider-sms-user').hidden=!(config&&provider==='melipayamak');f.elements.sms_username.required=config&&provider==='melipayamak';document.querySelector('#provider-sms-param').hidden=!(config&&['faraz','smsir'].includes(provider));f.elements.sms_parameter.required=config&&['faraz','smsir'].includes(provider);for(const key of ['api_key','otp_template','sender'])f.elements[key].required=config;}
 else{const z=f.elements.payment_provider.value==='zarinpal';document.querySelector('#provider-payment-fields').hidden=!config;document.querySelector('#provider-merchant').hidden=!(config&&z);f.elements.merchant_id.required=config&&z;document.querySelector('#provider-payment-key').hidden=!(config&&!z);f.elements.payment_api_key.required=config&&!z;}
 const guide=document.getElementById(kind+'-provider-guide');if(guide){const v=f.elements[kind+'_provider'].value;guide.textContent=({kavenegar:'کلید API پنل، نام الگوی VerifyLookup و شماره خط ارسال پیام متنی لازم است. متن الگوی ورود در پنل کاوه‌نگار ثبت می‌شود.',smsir:'کلید API، شناسه عددی الگوی تأییدشده، نام دقیق پارامتر رمز و خط عددی ارسال متنی لازم است.',melipayamak:'نام کاربری و رمز وب‌سرویس پنل، شناسه عددی متن پایه و شماره خط ارسال لازم است.',faraz:'کلید API، کد الگو، نام پارامتر و خط ارسال لازم است. قرارداد تحویل هنوز احراز نشده و فعال‌سازی ممکن نیست.',zarinpal:'شناسه پذیرنده درگاه (Merchant ID) را از پنل همان حساب وارد کنید؛ رمز ورود پنل لازم نیست.',zibal:'شناسه Merchant درگاه زیبال را وارد کنید؛ بازگشت مشتری به‌تنهایی پرداخت را تأیید نمی‌کند.',vandar:'کلید API درگاه مستقیم همان حساب پذیرنده را وارد کنید؛ حساب تسویه و درگاه یکی نیستند.'})[v]||'';}
 const enable=f.querySelector('option[value="enable"]');enable.disabled=!(providerState?.[kind]?.qualified&&providerState?.[kind]?.configured&&providerState?.curl&&!providerState?.recovery_review_required&&(kind!=='payment'||providerState?.sms?.active));// An unavailable operation stays visible as the user's selection; it cannot be submitted.
}
function providerDirty(kind){const f=providerForms[kind];return f.elements.action.value!=='configure'||f.elements[kind+'_provider'].value!==(providerBaseline?.[kind]?.provider??providerChosen[kind])||providerDraftFields[kind].some(k=>f.elements[k].value!==f.elements[k].defaultValue)||(kind==='sms'&&f.elements.ticket_allowed.checked!==f.elements.ticket_allowed.defaultChecked);}
function clearProviderSecrets(kind){const f=providerForms[kind];for(const k of providerDraftFields[kind])if(f.elements[k].type==='password')f.elements[k].value='';}
function clearProviderDraft(kind){const f=providerForms[kind];for(const k of providerDraftFields[kind])f.elements[k].value=f.elements[k].defaultValue;if(kind==='sms')f.elements.ticket_allowed.checked=f.elements.ticket_allowed.defaultChecked;}
function resetProviderForm(kind,s){const f=providerForms[kind];clearProviderDraft(kind);f.elements.action.value='configure';if(s){const selection=f.elements[kind+'_provider'];for(const option of selection.options)option.defaultSelected=option.value===s[kind].provider;selection.value=s[kind].provider;providerChosen[kind]=selection.value;if(kind==='sms'){f.elements.ticket_allowed.defaultChecked=s.sms.ticket_enabled;f.elements.ticket_allowed.checked=s.sms.ticket_enabled;}}providerConflict[kind]=false;providerFields(kind);}
function validProviderStatus(s){return !!s&&Number.isSafeInteger(s.version)&&s.version>=0&&typeof s.curl==='boolean'&&typeof s.recovery_review_required==='boolean'&&['sms','payment'].every(k=>s[k]&&['configured','qualified','active'].every(n=>typeof s[k][n]==='boolean'))&&['kavenegar','smsir','melipayamak','faraz'].includes(s.sms.provider)&&['zarinpal','zibal','vandar'].includes(s.payment.provider)&&typeof s.sms.ticket_enabled==='boolean'&&typeof s.sms.ticket_active==='boolean';}
function acceptProviderRead(s,committed=null){const old=providerBaseline,changed=old&&(old.version!==s.version||old.sms.provider!==s.sms.provider||old.payment.provider!==s.payment.provider||old.sms.ticket_enabled!==s.sms.ticket_enabled||old.sms.configured!==s.sms.configured||old.payment.configured!==s.payment.configured);const dirty=Object.fromEntries(Object.keys(providerForms).map(k=>[k,providerDirty(k)]));providerState=s;
 for(const k of Object.keys(providerForms)){if(k===committed){resetProviderForm(k,s);}else if(providerConflict[k]||changed&&dirty[k]){providerConflict[k]=true;clearProviderSecrets(k);}else if(!old||!dirty[k])resetProviderForm(k,s);}
 providerBaseline=s;}
providerDiscard.onclick=()=>{if(providerLocked()||!providerState||!providerTask||!providerConflict[providerTask])return;if(!window.confirm('انتخاب‌های ثبت‌نشده کنار گذاشته شوند و فرم با وضعیت فعلی همگام شود؟'))return;resetProviderForm(providerTask,providerState);providerReadNote.textContent='فرم با وضعیت فعلی همگام شد؛ هیچ تغییری ثبت نشده است.';providerControls();};
function openProviderTask(kind){if(providerLocked()||document.getElementById('provider-task-links').hidden)return;if(providerTask===kind)return;if(providerTask&&(providerDirty(providerTask)||providerConflict[providerTask])&&!window.confirm('اطلاعات هنوز ثبت نشده‌اند. از این فرم خارج شوید؟'))return;const previousTask=providerTask;if(providerTask)resetProviderForm(providerTask,providerState??providerBaseline);providerTask=kind;document.querySelector('main').classList.toggle('provider-task-mode',!!kind);taskView.hidden=!kind;for(const k of Object.keys(providerForms))document.getElementById(k+'-task').hidden=k!==kind;pn.textContent='';providerReadNote.textContent='';if(kind){providerFields(kind);providerControls();const target=document.getElementById(kind+'-task-title');if(window.SoknaFeedback?.focusVisible)window.SoknaFeedback.focusVisible(target);else target.focus();}else{providerControls();const target=document.getElementById((previousTask||'sms')+'-settings-open');if(window.SoknaFeedback?.focusVisible)window.SoknaFeedback.focusVisible(target);else target.focus();}}
async function providerRefresh(){
 providerState=null;providerControls();const r=await providerPost('api/providers/status',{});if(!r.ok){if([401,403].includes(r.status))for(const k of Object.keys(providerForms)){clearProviderSecrets(k);providerConflict[k]=true;}throw Error('provider');}const s=r.data;if(!validProviderStatus(s))throw Error('provider');acceptProviderRead(s);
 const describe=k=>s[k].active?'فعال':s[k].configured?'تنظیم شده، غیرفعال':'تنظیم نشده';const names=providerNames;
 document.querySelector('#provider-status').textContent=(names[s.sms.provider]||'پیامک')+': '+describe('sms')+' · '+(names[s.payment.provider]||'پرداخت')+': '+describe('payment')+(!s.curl?' · افزونه cURL نصب نیست.':'')+(s.recovery_review_required?' · تطبیق پس از بازیابی الزامی است.':'');
 document.querySelector('#ticket-sms-policy').textContent=s.sms.ticket_policy_attention===true?'تنظیم ارسال بلیت با نسخه فعلی تنظیمات سازگار نیست؛ ارسال خاموش است. انتخاب خود را دوباره ثبت کنید.':s.sms.ticket_active?'ارسال خودکار پس از پرداخت قطعی و درخواست کنترل‌شده بلیت آماده است.':s.sms.ticket_enabled?'ارسال خودکار بلیت انتخاب شده، اما سرویس هنوز آماده نیست.':'ارسال لینک بلیت خاموش است؛ ورود و دریافت مستقیم بلیت مستقل‌اند.';for(const k of Object.keys(providerForms))providerFields(k);providerControls();
 if(s.recovery_review_available===true){const panel=document.querySelector('#recovery-panel');if(panel.hidden&&s.recovery_review_required)panel.open=true;panel.hidden=false;try{await recoveryRefresh();}catch{document.querySelector('#recovery-summary').textContent='وضعیت تطبیق قابل دریافت نیست.';}}
}
async function readProvider(){try{await providerRefresh();providerReadNote.textContent='وضعیت بازخوانی شد؛ هیچ تغییر دیگری ارسال نشد.';}catch{providerState=null;for(const k of Object.keys(providerForms))providerFields(k);providerControls();providerReadNote.textContent='بازخوانی ناموفق بود؛ ثبت تغییر تا دریافت وضعیت غیرفعال است.';}}
providerReadButton.onclick=async()=>{if(providerLocked())return;providerBusy=true;providerControls();recoveryControls();try{await readProvider();}finally{providerBusy=false;providerControls();recoveryControls();}};
for(const [kind,f] of Object.entries(providerForms)){
 const selection=f.elements[kind+'_provider'];providerChosen[kind]=selection.value;
 selection.onchange=()=>{const chosen=providerChosen[kind];if(selection.value===chosen){providerFields(kind);return;}const next=selection.value;selection.value=chosen;if(providerLocked()||providerConflict[kind]||(providerDirty(kind)&&!window.confirm('اطلاعات ثبت‌نشده برای ارائه‌دهنده قبلی پاک شود؟'))){providerFields(kind);return;}clearProviderDraft(kind);selection.value=next;providerChosen[kind]=next;f.elements.action.value='configure';pn.textContent='';providerFields(kind);providerControls();};f.elements.action.onchange=()=>{providerFields(kind);providerControls();};
 f.addEventListener('submit',async e=>{e.preventDefault();if(providerLocked()||!providerState||providerConflict[kind]||providerTask!==kind||f.elements.action.selectedOptions[0]?.disabled!==false)return;const action=f.elements.action.value==='ticket-policy'?(f.elements.ticket_allowed.checked?'ticket-enable':'ticket-disable'):f.elements.action.value;if(['clear','enable'].includes(action)&&!window.confirm(action==='clear'?'اطلاعات ذخیره‌شده حذف شود؟':'فعال‌سازی سرویس می‌تواند درخواست واقعی ایجاد کند. تأیید می‌کنید؟'))return;
 let credentials=action==='configure'?(kind==='sms'?{api_key:f.elements.api_key.value,otp_template:f.elements.otp_template.value,sender:f.elements.sender.value}:{merchant_id:f.elements.merchant_id.value}):{};
 if(kind==='sms'&&action==='configure'&&selection.value!=='kavenegar'){credentials.provider=selection.value;if(credentials.provider==='melipayamak')credentials.username=f.elements.sms_username.value;else credentials.parameter=f.elements.sms_parameter.value;}
 if(kind==='payment'&&action==='configure'&&selection.value!=='zarinpal')credentials={provider:selection.value,api_key:f.elements.payment_api_key.value};
 const version=providerState.version,username=f.elements.provider_username.value,password=f.elements.provider_password.value;providerBusy=true;providerControls();recoveryControls();providerReadNote.textContent='';try{const r=await providerPost('api/providers/change',{username,password,change:{kind,action,version,credentials}});if(!r.ok)throw Error('provider');const receipt=r.data;if(!validProviderStatus(receipt)||receipt.version!==version+1||(action==='configure'&&(!receipt[kind].configured||receipt[kind].provider!==selection.value||receipt[kind].active))||(action==='clear'&&receipt[kind].configured)||(action==='disable'&&receipt[kind].active)||(action==='enable'&&!receipt[kind].active)||(['ticket-enable','ticket-disable'].includes(action)&&receipt.sms.ticket_enabled!==(action==='ticket-enable')))throw Error('receipt');acceptProviderRead(receipt,kind);pn.textContent='تنظیمات ثبت شد. هیچ درخواست خارجی ارسال نشد.';}catch{providerConflict[kind]=true;pn.textContent='نتیجه ثبت قطعی نیست. ابتدا وضعیت را بازخوانی کنید؛ تنظیم را دوباره ثبت نکنید.';}finally{clearProviderSecrets(kind);await readProvider();providerBusy=false;providerControls();recoveryControls();}
 });
}
document.getElementById('sms-settings-open').onclick=()=>openProviderTask('sms');document.getElementById('payment-settings-open').onclick=()=>openProviderTask('payment');document.getElementById('provider-back').onclick=()=>openProviderTask(null);
lifecycle.on(window,'pagehide',()=>{for(const kind of Object.keys(providerForms))clearProviderDraft(kind);});

const recoveryForm=document.querySelector('#recovery-confirm'),compareForm=document.querySelector('#recovery-compare'),dismissForm=document.querySelector('#recovery-dismiss');
const pendingDismissStorageKey='sokna:recovery-dismiss:v1';
let pendingDismiss=null,pendingDismissSource=null;
try{const saved=JSON.parse(sessionStorage.getItem(pendingDismissStorageKey)||'null');if(saved&&/^[a-f0-9]{64}$/.test(saved.finding)&&/^[a-f0-9]{64}$/.test(saved.source)){pendingDismiss=saved.finding;pendingDismissSource=saved.source;}}catch{}
function clearPendingDismiss(){pendingDismiss=null;pendingDismissSource=null;try{sessionStorage.removeItem(pendingDismissStorageKey);}catch{}}
let recoveryState=null,recoveryPage=null,recoveryNext=null,recoveryBusy=false,recoveryCursors=[null];
let recoveryDraftContext=null;
// An attestation belongs to a specific restored source and local ledger/findings.
// A status read must not silently overwrite an earlier coverage start or reuse assent for changed evidence.
function recoveryDraftUpdate(s){
 const f=recoveryForm.elements,notice=document.querySelector("#recovery-draft-note"),old=recoveryDraftContext;
 const next={source:s.source_id,ledger:s.ledger_sha256,findings:JSON.stringify([s.dismissed_findings,s.open_findings.map(x=>[x.id,x.result]).sort((a,b)=>a[0].localeCompare(b[0]))]),full:s.full_history_required};
 const first=old===null,sourceChanged=!first&&(old.source!==next.source||old.full!==next.full),evidenceChanged=!first&&!sourceChanged&&(old.ledger!==next.ledger||old.findings!==next.findings);
 if(sourceChanged){recoveryForm.reset();notice.textContent="مبدأ بازیابی تغییر کرده است؛ پیش‌نویس و فایل‌های قبلی کنار گذاشته شدند. گزارش‌های همین مبدأ را انتخاب کنید.";}
 else if(evidenceChanged){for(const k of ["source_stopped","all_accounts","confirmed","retain_unknown_sms"])f[k].checked=false;f.review_password.value="";notice.textContent="وضعیت دفتر یا مغایرت‌ها تغییر کرده است؛ فایل‌ها و زمان‌های واردشده حفظ شدند. پیش از ثبت، شواهد را دوباره بررسی و تأیید کنید.";}
 if(first||sourceChanged){f.covered_from.value=next.full?"":s.source.snapshot_started_at;f.covered_from.defaultValue=f.covered_from.value;}
 recoveryDraftContext=next;
}
function recoveryLocalDate(v){if(typeof v!=="string"||!/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+00:00$/.test(v)||!Number.isFinite(Date.parse(v))||new Date(v).toISOString().replace(".000Z","+00:00")!==v)return "";return new Intl.DateTimeFormat("fa-IR-u-ca-persian",{dateStyle:"medium",timeStyle:"medium",timeZone:"Asia/Tehran"}).format(new Date(v))+" (تهران)";}
function recoveryCoveragePreview(){const f=recoveryForm.elements;const start=recoveryLocalDate(f.covered_from.value.trim()),end=recoveryLocalDate(f.covered_through.value.trim());document.querySelector("#recovery-local-time").textContent=(recoveryDraftContext?.full?"پوشش: کل تاریخچه":start?"شروع محلی: "+start:"شروع: زمان معتبر وارد کنید")+" · "+(end?"پایان محلی: "+end:"پایان: زمان گزارش را وارد کنید");}
for(const k of ["covered_from","covered_through"])recoveryForm.elements[k].addEventListener("input",recoveryCoveragePreview);
const recoveryReadNote=document.querySelector('#recovery-read-note'),recoveryReadButton=document.querySelector('#recovery-refresh');
function inventoryControls(){form.querySelector('button[type=submit],button:not([type])').disabled=backupRequested||backupBusy||!backupProtocol||healthReadFailed||initializing||healthBusy||offsiteBusy||inventoryBusy;const blocked=initializing||healthBusy||offsiteBusy||inventoryBusy||providerBusy||recoveryBusy||!recoveryState;for(const id of ['recovery-kind','recovery-list','recovery-prev','recovery-next'])document.querySelector('#'+id).disabled=blocked;document.querySelector('#recovery-inventory').setAttribute('aria-busy',String(inventoryBusy));}
function recoveryControls(){const blocked=providerBusy||recoveryBusy||inventoryBusy||!recoveryState||recoveryState.completed;compareForm.querySelector('button').disabled=blocked||pendingDismiss!==null;dismissForm.querySelector('button').disabled=blocked||recoveryState.open_findings.length===0||pendingDismiss!==null;for(const e of dismissForm.querySelectorAll('input,select'))e.disabled=recoveryBusy||pendingDismiss!==null;recoveryForm.querySelector('button').disabled=blocked||pendingDismiss!==null||recoveryState.unresolved_payments!==0||recoveryState.open_findings.length!==0;recoveryReadButton.disabled=providerBusy||recoveryBusy||inventoryBusy;inventoryControls();}
async function recoveryApi(review,username=null,password=null){
 const r=await post('api/providers/recovery-review',{review,username,password});if(!r.ok)throw Error('recovery');return r.json();
}
async function recoveryRefresh(){
 recoveryState=null;recoveryControls();const s=await recoveryApi({action:'status'});if(typeof s.completed!=='boolean'||typeof s.dismissal_completed!=='boolean'||typeof s.full_history_required!=='boolean'||!Array.isArray(s.open_findings)||!s.open_findings.every(x=>x&&typeof x.id==='string')||!s.source||!Number.isSafeInteger(s.unresolved_payments)||!Number.isSafeInteger(s.dismissed_findings)||!(/^[a-f0-9]{64}$/).test(s.source_id)||!(/^[a-f0-9]{64}$/).test(s.ledger_sha256)||(!s.full_history_required&&!recoveryLocalDate(s.source.snapshot_started_at)))throw Error('status');recoveryDraftUpdate(s);recoveryState=s;
 const src=s.source,from=s.full_history_required?'کل تاریخچه (زمان آغاز بکاپ قدیمی مشخص نیست)':src.snapshot_started_at;
 document.querySelector('#recovery-summary').textContent='آغاز بررسی: '+from+' · بازیابی: '+(src.restored_at||'قدیمی؛ تاریخ دقیق نامشخص')+' · پرداخت نیازمند تعیین تکلیف: '+s.unresolved_payments+' · پیامک نیازمند بررسی: '+s.unresolved_sms+(s.dismissal_completed?' · تمام مغایرت‌های ثبت‌شده بسته شده‌اند.':'')+(s.completed?' · اظهار تطبیق ثبت شده؛ تطبیق نهایی بازیابی تکمیل شده (فعال‌سازی جداگانه است).':' · تطبیق نهایی مالی و پیامکی هنوز ثبت نشده؛ فعال‌سازی خدمات خارجی هنوز مسدود است.');
 document.querySelector('#recovery-work').hidden=s.completed;
 document.querySelector('#recovery-from').hidden=s.full_history_required;recoveryForm.elements.covered_from.required=!s.full_history_required;
 recoveryCoveragePreview();
 const findings=s.open_findings||[];document.querySelector('#recovery-findings').textContent='مغایرت ثبت‌شده باز: '+findings.length+' · ورودی نامرتبط/اصلاح‌شده: '+s.dismissed_findings;
 document.querySelector('#recovery-dismiss-panel').hidden=findings.length===0;const chosen=dismissForm.elements.finding.value;dismissForm.elements.finding.replaceChildren(...findings.map(f=>new Option(f.kind+' · …'+f.reference_hint+' · '+(f.result==='missing'?'مفقود':'مغایر'),f.id)));if(findings.some(f=>f.id===chosen))dismissForm.elements.finding.value=chosen;
 // Only an exact persisted dismissal receipt can resolve a lost mutation response.
 if(pendingDismiss!==null){
  if(pendingDismissSource!==s.source_id){clearPendingDismiss();document.querySelector('#recovery-result').textContent='مبدأ بازیابی تغییر کرده است؛ درخواست قبلی به این مبدأ مربوط نیست و دوباره ارسال نشده است.';}
  else if(Array.isArray(s.dismissed_finding_ids)&&s.dismissed_finding_ids.every(id=>typeof id==='string'&&/^[a-f0-9]{64}$/.test(id))){
   if(s.dismissed_finding_ids.includes(pendingDismiss)){dismissForm.reset();document.querySelector('#recovery-result').textContent='اصلاح ورودی ثبت شد؛ رسید از وضعیت ذخیره‌شده بازیابی شد. هیچ تراکنش یا پیامکی تأیید نشد.';clearPendingDismiss();}
   else if(findings.some(f=>f.id===pendingDismiss)){document.querySelector('#recovery-result').textContent='اصلاح این مورد در وضعیت فعلی ثبت نشده است؛ در صورت نیاز همین مورد را پس از بررسی دوباره ثبت کنید.';clearPendingDismiss();}
  }
 }
 recoveryControls();
}
async function readRecovery(){try{await recoveryRefresh();recoveryReadNote.textContent='وضعیت بازخوانی شد؛ هیچ تغییر دیگری ارسال نشد.';}catch{recoveryState=null;recoveryControls();recoveryReadNote.textContent='بازخوانی ناموفق بود؛ ثبت تغییر تا دریافت وضعیت غیرفعال است.';}}
recoveryReadButton.onclick=async()=>{if(providerBusy||recoveryBusy||inventoryBusy)return;recoveryBusy=true;recoveryControls();providerControls();try{await readRecovery();}finally{recoveryBusy=false;recoveryControls();providerControls();}};
// Show the exact, bounded local report as readable records; the original JSON remains downloadable.
const inventoryLabels={id:'شناسه رکورد',event_id:'شناسه رویداد',reservation_id:'شناسه رزرو',provider:'حساب ارائه‌دهنده',authority:'مرجع درگاه',receipt:'رسید',amount_irr:'مبلغ (ریال)',state:'وضعیت',review_required:'نیاز به بررسی',updated_at:'آخرین تغییر',original_receipt:'رسید پرداخت اصلی',method:'روش برگشت',reference_digest:'شناسه هش مرجع',occurred_at:'زمان ثبت',account_revision:'شناسه نسخه حساب',message_id:'شناسه پیام',recipient_mask:'گیرنده (پوشیده)',created_at:'زمان ایجاد',checked_at:'آخرین بررسی',delivered_at:'زمان تحویل'};
const inventoryFields={payment:['id','event_id','reservation_id','provider','authority','receipt','amount_irr','state','review_required','updated_at'],refund:['id','event_id','reservation_id','provider','original_receipt','method','amount_irr','reference_digest','occurred_at'],sms:['id','event_id','reservation_id','provider','account_revision','message_id','state','recipient_mask','review_required','created_at','checked_at','delivered_at']};
function validateInventory(r,kind,after=null){const keys=inventoryFields[kind];if(!keys||!r||r.kind!==kind||!Array.isArray(r.rows)||r.rows.length>30||!r.rows.every(row=>row&&Object.keys(row).length===keys.length&&keys.every(k=>Object.hasOwn(row,k)&&(row[k]===null||typeof row[k]==='string'))&&typeof row.id==='string'&&(kind==='payment'?/^[a-f0-9]{32}$/:/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/).test(row.id))||r.rows.some((row,i)=>i===0?(after!==null&&row.id<=after):row.id<=r.rows[i-1].id)||(r.next!==null&&(r.rows.length!==30||r.next!==r.rows.at(-1)?.id)))throw Error('inventory');return r;}
function prepareRecoveryComparison(kind,row){
 if(initializing||providerBusy||recoveryBusy||inventoryBusy||!recoveryState||recoveryState.completed)return;
 const f=compareForm.elements,account=kind==='sms'?row.provider+':'+row.account_revision:row.provider;
 if(!(/^(?:zarinpal|zibal|vandar|kavenegar|smsir|melipayamak|faraz):[a-f0-9]{64}$/).test(account))return;
 const reference=kind==='sms'?row.message_id:kind==='payment'?row.authority:'';
 if(kind!=='refund'&&(!reference||!(/^[A-Za-z0-9._:-]{1,128}$/).test(reference)))return;
 const hasDraft=['compare_account','compare_reference','compare_amount','compare_receipt'].some(k=>f[k].value.trim());
 if(hasDraft&&!window.confirm('ورودی‌های مقایسه قبلی کنار گذاشته شوند؟'))return;
 compareForm.reset();f.compare_kind.value=kind;compareFields();f.compare_account.value=account;f.compare_reference.value=reference||'';
 // Only local identity is carried; amount, receipt, method and state must come from the external report.
 f.compare_state.selectedIndex=-1;if(kind==='refund')f.compare_method.selectedIndex=-1;compareReceipt();
 document.querySelector('#recovery-compare-result').textContent='شناسه رکورد محلی آماده شد. وضعیت و سایر اطلاعات را فقط از گزارش بیرونی وارد کنید؛ هیچ مقایسه یا تغییری ثبت نشده است.';
 compareForm.closest('details').open=true;const target=kind==='refund'?f.compare_reference:f.compare_state;if(window.SoknaFeedback?.focusVisible)window.SoknaFeedback.focusVisible(target);else target.focus();
}
function showInventory(r,pageNumber){const box=document.querySelector('#recovery-inventory'),frag=document.createDocumentFragment(),title={payment:'پرداخت',refund:'برگشت وجه',sms:'پیامک بلیت'}[r.kind];
 const stateNames={prepared:'آماده‌سازی',dispatching:'ارسال درخواست',pending:'در انتظار',unknown:'نامشخص',review:'نیازمند بررسی',credited:'پرداخت قطعی',failed:'ناموفق',requesting:'درخواست ارسال',accepted:'پذیرفته‌شده',sent:'ارسال‌شده',delivered:'تحویل‌شده',completed:'ثبت‌شده'};
 if(!r.rows.length){const empty=document.createElement('p');empty.className='muted';empty.textContent='رکوردی در این فهرست وجود ندارد.';frag.append(empty);}
 for(const row of r.rows){const item=document.createElement('details'),summary=document.createElement('summary'),label=document.createElement('span'),ref=document.createElement('bdi'),fields=document.createElement('dl');item.className='task-disclosure recovery-record';label.textContent=title+(row.state?' · '+(stateNames[row.state]||row.state):'')+(row.review_required==='1'?' · نیازمند بررسی':'');ref.textContent=row.authority||row.original_receipt||row.message_id||row.id;summary.append(label,ref);fields.className='recovery-record-fields';for(const key of inventoryFields[r.kind]){const dt=document.createElement('dt'),dd=document.createElement('dd');dt.textContent=inventoryLabels[key];dd.dir='auto';dd.textContent=row[key]===null?'ثبت نشده':row[key];fields.append(dt,dd);}item.append(summary,fields);if(r.kind==='refund'||r.kind==='payment'&&row.authority||r.kind==='sms'&&row.message_id){const button=document.createElement('button');button.type='button';button.className='btn';button.textContent='مقایسه این رکورد با گزارش بیرونی';button.onclick=()=>prepareRecoveryComparison(r.kind,row);item.append(button);}frag.append(item);}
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
 document.querySelector('#compare-method').hidden=k!=='refund';compareForm.elements.compare_method.required=k==='refund';compareReceipt();
}
function compareReceipt(){const k=compareForm.elements.compare_kind.value,need=k==='refund'||k==='payment'&&compareForm.elements.compare_state.value==='credited';document.querySelector('#compare-receipt').hidden=!need;compareForm.elements.compare_receipt.required=need;}
compareForm.elements.compare_kind.onchange=compareFields;compareForm.elements.compare_state.onchange=compareReceipt;compareFields();
compareForm.onsubmit=async e=>{
 e.preventDefault();if(providerBusy||recoveryBusy||inventoryBusy||!recoveryState||recoveryState.completed||pendingDismiss!==null)return;recoveryBusy=true;recoveryControls();providerControls();const f=compareForm.elements,k=f.compare_kind.value,st=f.compare_state.value;
 try{const r=await recoveryApi({action:'compare',kind:k,account:f.compare_account.value.trim(),reference:f.compare_reference.value.trim(),amount_irr:k==='sms'?null:f.compare_amount.value.trim(),state:st,receipt:k==='refund'||k==='payment'&&st==='credited'?f.compare_receipt.value.trim():null,method:k==='refund'?f.compare_method.value:null});
 document.querySelector('#recovery-compare-result').textContent=({matched:'رکورد محلی منطبق است.',missing:'رکورد در نسخه بازیابی‌شده نیست. تطبیق نهایی را ثبت نکنید.',mismatch:'وضعیت یا مبلغ/رسید ناسازگار است؛ مغایرت ثبت شد.',needs_review:'رکورد محلی وجود دارد ولی علامت بررسی آن حفظ می‌شود.'})[r.result]||'نتیجه نامشخص';}
 catch{document.querySelector('#recovery-compare-result').textContent='رسید مقایسه دریافت نشد؛ وضعیت را پیش از تکرار بررسی کنید.';}finally{await readRecovery();recoveryBusy=false;recoveryControls();providerControls();}
};
dismissForm.onsubmit=async e=>{
 e.preventDefault();if(providerBusy||recoveryBusy||inventoryBusy||!recoveryState||recoveryState.completed||pendingDismiss!==null)return;const f=dismissForm.elements,finding=f.finding.value;
 if(!recoveryState.open_findings.some(row=>row.id===finding))return;
 const review={action:'dismiss',finding,reason:f.dismiss_reason.value.trim(),confirmed:f.dismiss_confirmed.checked},username=f.dismiss_username.value,password=f.dismiss_password.value;
 pendingDismiss=finding;pendingDismissSource=recoveryState.source_id;try{sessionStorage.setItem(pendingDismissStorageKey,JSON.stringify({source:pendingDismissSource,finding}));}catch{}recoveryBusy=true;recoveryControls();providerControls();document.querySelector('#recovery-result').textContent='در حال ثبت اصلاح این ورودی؛ درخواست را تکرار نکنید…';
 try{const r=await recoveryApi(review,username,password);if(r.dismissed!==true||r.finding!==finding)throw Error('receipt');clearPendingDismiss();dismissForm.reset();document.querySelector('#recovery-result').textContent='اصلاح ورودی ثبت شد؛ هیچ تراکنش یا پیامکی تأیید نشد.';}
 catch{recoveryError();}finally{f.dismiss_password.value='';await readRecovery();recoveryBusy=false;recoveryControls();providerControls();}
};
async function fileDigest(file){
 if(!file||file.size<1||file.size>32*1024*1024)throw Error('report file');
 const hash=await crypto.subtle.digest('SHA-256',await file.arrayBuffer());return Array.from(new Uint8Array(hash),v=>v.toString(16).padStart(2,'0')).join('');
}
recoveryForm.onsubmit=async e=>{
 e.preventDefault();if(providerBusy||recoveryBusy||inventoryBusy||!recoveryState||recoveryState.completed||pendingDismiss!==null)return;const s=recoveryState,f=recoveryForm.elements;recoveryBusy=true;recoveryControls();providerControls();
 try{
  if(f.external_unmatched.value!=='0'||s.unresolved_payments!==0||s.open_findings.length!==0)throw Error('unresolved');
  const paymentHash=await fileDigest(f.payment_report.files[0]),smsHash=await fileDigest(f.sms_report.files[0]);const r=await recoveryApi({action:'confirm',source_id:s.source_id,ledger_sha256:s.ledger_sha256,payment_statement_sha256:paymentHash,sms_statement_sha256:smsHash,covered_from:s.full_history_required?null:f.covered_from.value.trim(),covered_through:f.covered_through.value.trim(),source_stopped:f.source_stopped.checked,all_accounts:f.all_accounts.checked,external_unmatched:Number(f.external_unmatched.value),retain_unknown_sms:f.retain_unknown_sms.checked,confirmed:f.confirmed.checked},f.review_username.value,f.review_password.value);
  if(r.mode!=='manager_attested_statement_comparison'||r.source_id!==s.source_id||r.ledger_sha256!==s.ledger_sha256||r.payment_statement_sha256!==paymentHash||r.sms_statement_sha256!==smsHash)throw Error('receipt');
  recoveryForm.reset();recoveryDraftContext=null;document.querySelector('#recovery-draft-note').textContent='';document.querySelector('#recovery-result').textContent='اظهار تطبیق ثبت شد. هیچ پرداخت یا پیامکی فعال یا ارسال نشد.';
 }catch{recoveryError();}
 finally{f.review_password.value='';await readProvider();await readRecovery();recoveryBusy=false;recoveryControls();providerControls();}
};
lifecycle.on(window,'pagehide',()=>{recoveryForm.reset();compareForm.reset();dismissForm.reset();recoveryPage=null;recoveryState=null;recoveryDraftContext=null;document.querySelector('#recovery-inventory').textContent='';});

lifecycle.guard(()=>supportBusy||backupBusy||initializing||healthBusy||offsiteBusy||providerBusy||recoveryBusy||inventoryBusy?'busy':providerTask&&(providerConflict[providerTask]||providerDirty(providerTask))?'draft':Array.from(document.querySelectorAll('main input,main select,main textarea')).some(e=>!e.closest('[hidden]')&&e.type!=='hidden'&&e.name!=='csrf'&&(e.type==='checkbox'?e.checked!==e.defaultChecked:e.type==='file'?e.files.length>0:e.tagName==='SELECT'?Array.from(e.options).some(o=>o.selected!==o.defaultSelected)&&e.selectedIndex>0:e.value!==e.defaultValue))?'draft':'ready');

})();
