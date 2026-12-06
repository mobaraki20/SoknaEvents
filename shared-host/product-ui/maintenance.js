'use strict';
const form=document.querySelector('#backup'),status=document.querySelector('#status'),off=document.querySelector('#offsite-form'),result=document.querySelector('#offsite-result');
let csrf='',portable=null;
const date=t=>new Date(t*1000).toLocaleString('fa-IR');
const refreshButton=document.querySelector('#refresh-health'),healthResult=document.querySelector('#health-result');
function healthUnavailable(){
 document.querySelector('#worker-info').textContent='وضعیت قابل دریافت نیست';document.querySelector('#health').textContent='بررسی دوباره لازم است.';document.querySelector('#offsite-health').textContent='نامشخص';
 portable=null;off.hidden=true;document.querySelector('#auto-option').disabled=true;document.querySelector('#portable-info').textContent='وضعیت آخرین خروجی قابل دریافت نیست.';document.querySelector('#offsite-info').textContent='وضعیت تأیید خارج از هاست نامشخص است.';
}

async function post(path,body){return fetch(path,{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},body:JSON.stringify(body)});}
async function routineReady(){
 const n=document.querySelector('#routine-note'),a=document.querySelector('#routine-link');a.hidden=true;n.textContent='در حال بررسی آمادگی مسیر عادی…';
 try{const r=await post('api/maintenance/routine-bootstrap',{});if(!r.ok)throw Error();const v=await r.json();if(v.available===true){a.hidden=false;n.textContent='بسته معتبر را انتخاب کنید؛ مراحل فنی به صورت خودکار انجام می‌شوند.';}else n.textContent=v.reason==='control_required'?'این نصب به آماده‌سازی یک‌باره کنترل امضاشده نیاز دارد.':v.reason==='gateway_collision'?'فایلی با نام مسیر به‌روزرسانی وجود دارد که معتبر نیست. هیچ فایلی جایگزین نشده است؛ از نگهداری مستقل استفاده کنید.':'مسیر عادی آماده نیست. دسترسی فایل و وضعیت نگهداری را بررسی کنید.';}catch{n.textContent='مسیر عادی هنوز تأیید نشده است.';}
}
async function refresh(){
 const info=document.querySelector('#product-info');
 try{const rr=await fetch('api/release',{cache:'no-store'});if(!rr.ok)throw Error();const v=await rr.json();info.textContent=v.product_version??'نسخه تاریخی، بدون شماره محصول';document.querySelector('#build-info').textContent=v.release+(v.build_id?' · '+v.build_id:'');document.querySelector('#build-details').hidden=false;}catch{info.textContent='اطلاعات نسخه قابل دریافت نیست.';document.querySelector('#build-details').hidden=true;}
 const r=await post('api/maintenance/status',{});if(!r.ok)throw Error();
 const h=await r.json();document.querySelector('#worker-info').textContent=h.worker_active?'اجرای دوره‌ای اخیراً موفق بوده است.':'اجرای دوره‌ای تأیید نشده یا متوقف است.';document.querySelector('#health').textContent=h.last_verified_at?'آخرین اعتبارسنجی اولیه: '+date(h.last_verified_at):'هنوز پشتیبان معتبر ثبت نشده است.';document.querySelector('#offsite-health').textContent=h.offsite_due?'نگهداری نسخه خارج از هاست را بررسی کنید.':'نگهداری خارج از هاست به اظهار مدیر ثبت شده است.';
 document.querySelector('#auto-option').disabled=!h.automatic_export_available;
 portable=h.last_portable??null;document.querySelector('#offsite-panel').hidden=false;
 const portableInfo=document.querySelector('#portable-info');portableInfo.textContent=portable?'آخرین خروجی: '+portable.name+' · '+date(portable.created_at):'هنوز خروجی قابل انتقال ثبت نشده است.';if(portable){const details=document.createElement('details'),summary=document.createElement('summary'),p=document.createElement('p');details.className='task-disclosure';summary.textContent='شناسه بررسی صحت فایل';p.textContent='SHA-256: '+portable.sha256;p.style.overflowWrap='anywhere';details.append(summary,p);portableInfo.append(details);}
 document.querySelector('#offsite-info').textContent=h.offsite_confirmation?'آخرین تأیید مدیر: '+date(h.offsite_confirmation.confirmed_at)+'؛ زمان داده‌ها: '+date(h.offsite_confirmation.created_at):'هنوز تأیید نگهداری خارج از هاست ثبت نشده است.';
 off.hidden=!portable;off.elements.confirmed.checked=false;
}
(async()=>{try{const r=await fetch('api/session',{cache:'no-store'});const s=await r.json();if(r.ok)window.SoknaShell?.session(s);if(!r.ok||!s.authenticated||!s.maintenance)throw Error();csrf=s.csrf;form.elements.csrf.value=csrf;form.hidden=false;refreshButton.disabled=false;status.textContent='نشست مدیر تأیید شد.';await routineReady();if(s.provider_settings===true){document.querySelector('#provider-panel').hidden=false;try{await providerRefresh();}catch{document.querySelector('#provider-result').textContent='تنظیمات قابل دریافت نیست.';}}try{await refresh();}catch{healthUnavailable();healthResult.textContent='دریافت وضعیت ناموفق بود. دوباره بررسی کنید.';}}catch{status.textContent='ورود مدیر اصلی سامانه یا بررسی دوبارهٔ وضعیت لازم است.';}})();
form.addEventListener('submit',()=>{status.textContent='درخواست ارسال شد؛ دریافت فایل را بررسی کنید. برای ثبت نگهداری خارج از هاست، پس از دریافت فایل وضعیت را به‌روز کنید.';});
refreshButton.addEventListener('click',async()=>{refreshButton.disabled=true;healthResult.textContent='در حال بررسی…';try{await routineReady();await refresh();healthResult.textContent='وضعیت به‌روز شد.';}catch{healthUnavailable();healthResult.textContent='وضعیت قابل دریافت نیست.';}finally{refreshButton.disabled=false;}});
off.addEventListener('submit',async ev=>{
 ev.preventDefault();if(!portable||!off.elements.confirmed.checked)return;
 const button=off.querySelector('button');button.disabled=true;
 try{const r=await post('api/maintenance/offsite',{username:off.elements.offsite_username.value,password:off.elements.offsite_password.value,sha256:portable.sha256,confirmed:true});if(!r.ok)throw Error();await refresh();result.textContent='اظهار نگهداری این نسخه ثبت شد؛ این تأیید جایگزین آزمون بازیابی نیست.';}
 catch{result.textContent='تأیید ثبت نشد. رمز مدیر یا وضعیت آخرین فایل را بررسی کنید.';}
 finally{off.elements.offsite_password.value='';button.disabled=false;}
});

const pf=document.querySelector('#provider-form'),pn=document.querySelector('#provider-result');
let providerState=null;
function providerFields(){
 const kind=pf.elements.kind.value,op=pf.elements.action.value,config=op==='configure',sms=config&&kind==='sms',provider=pf.elements.sms_provider.value;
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
 const r=await post('api/providers/status',{});if(!r.ok)throw Error('provider');
 const s=await r.json();if(!Number.isSafeInteger(s.version)||s.version<0||typeof s.curl!=='boolean'||typeof s.recovery_review_required!=='boolean'||['sms','payment'].some(k=>!s[k]||['configured','qualified','active'].some(n=>typeof s[k][n]!=='boolean')))throw Error('provider');
 providerState=s;
 const describe=k=>s[k].active?'فعال':s[k].configured?'تنظیم شده، غیرفعال':'تنظیم نشده';
 const names={kavenegar:'کاوه‌نگار',smsir:'SMS.ir',melipayamak:'ملی‌پیامک',faraz:'فراز',zarinpal:'زرین‌پال',zibal:'زیبال',vandar:'وندار'};
 document.querySelector('#provider-status').textContent=(names[s.sms.provider]||'پیامک')+': '+describe('sms')+' · '+(names[s.payment.provider]||'پرداخت')+': '+describe('payment')+(!s.curl?' · افزونه cURL نصب نیست.':'')+(s.recovery_review_required?' · تطبیق پس از بازیابی الزامی است.':'');
 providerFields();
 if(s.recovery_review_available===true){const panel=document.querySelector('#recovery-panel');if(panel.hidden&&s.recovery_review_required)panel.open=true;panel.hidden=false;try{await recoveryRefresh();}catch{document.querySelector('#recovery-summary').textContent='وضعیت تطبیق قابل دریافت نیست.';}}
}
pf.elements.kind.onchange=providerFields;pf.elements.action.onchange=providerFields;pf.elements.sms_provider.onchange=providerFields;pf.elements.payment_provider.onchange=providerFields;
pf.addEventListener('submit',async e=>{
 e.preventDefault();if(!providerState)return;
 const kind=pf.elements.kind.value,action=pf.elements.action.value;
 if(['clear','enable'].includes(action)&&!window.confirm(action==='clear'?'اطلاعات ذخیره‌شده حذف شود؟':'فعال‌سازی سرویس می‌تواند درخواست واقعی ایجاد کند. تأیید می‌کنید؟'))return;
 let credentials=action==='configure'?(kind==='sms'?{api_key:pf.elements.api_key.value,otp_template:pf.elements.otp_template.value,sender:pf.elements.sender.value}:{merchant_id:pf.elements.merchant_id.value}):{};
 if(kind==='sms'&&action==='configure'&&pf.elements.sms_provider.value!=='kavenegar'){
  credentials.provider=pf.elements.sms_provider.value;
  if(credentials.provider==='melipayamak')credentials.username=pf.elements.sms_username.value;else credentials.parameter=pf.elements.sms_parameter.value;
 }
 if(kind==='payment'&&action==='configure'&&pf.elements.payment_provider.value!=='zarinpal')credentials={provider:pf.elements.payment_provider.value,api_key:pf.elements.payment_api_key.value};
 const button=pf.querySelector('button');button.disabled=true;
 try{
  const r=await post('api/providers/change',{username:pf.elements.provider_username.value,password:pf.elements.provider_password.value,change:{kind,action,version:providerState.version,credentials}});
  if(!r.ok)throw Error('provider');await providerRefresh();pn.textContent='تنظیمات ثبت شد. هیچ درخواست خارجی ارسال نشد.';
 }catch{pn.textContent='ثبت انجام نشد یا نتیجه نامشخص است. وضعیت و مجوز مدیر را بررسی کنید.';try{await providerRefresh();}catch{}}
 finally{for(const k of ['api_key','otp_template','sender','merchant_id','provider_password','sms_username','payment_api_key'])pf.elements[k].value='';button.disabled=false;}
});
window.addEventListener('pagehide',()=>{for(const k of ['api_key','otp_template','sender','merchant_id','provider_password','sms_username','payment_api_key'])pf.elements[k].value='';});

const recoveryForm=document.querySelector('#recovery-confirm'),compareForm=document.querySelector('#recovery-compare'),dismissForm=document.querySelector('#recovery-dismiss');
let recoveryState=null,recoveryPage=null,recoveryNext=null;
async function recoveryApi(review,username=null,password=null){
 const r=await post('api/providers/recovery-review',{review,username,password});if(!r.ok)throw Error('recovery');return r.json();
}
async function recoveryRefresh(){
 const s=await recoveryApi({action:'status'});recoveryState=s;
 const src=s.source,from=s.full_history_required?'کل تاریخچه (زمان آغاز بکاپ قدیمی مشخص نیست)':src.snapshot_started_at;
 document.querySelector('#recovery-summary').textContent='آغاز بررسی: '+from+' · بازیابی: '+(src.restored_at||'قدیمی؛ تاریخ دقیق نامشخص')+' · پرداخت نیازمند تعیین تکلیف: '+s.unresolved_payments+' · پیامک نیازمند بررسی: '+s.unresolved_sms+(s.completed?' · اظهار تطبیق ثبت شده (فعال‌سازی جداگانه است).':' · فعال‌سازی خدمات خارجی هنوز مسدود است.');
 document.querySelector('#recovery-work').hidden=s.completed;
 document.querySelector('#recovery-from').hidden=s.full_history_required;recoveryForm.elements.covered_from.required=!s.full_history_required;
 if(!s.full_history_required)recoveryForm.elements.covered_from.value=src.snapshot_started_at;
 const findings=s.open_findings||[];document.querySelector('#recovery-findings').textContent='مغایرت ثبت‌شده باز: '+findings.length+' · ورودی نامرتبط/اصلاح‌شده: '+s.dismissed_findings;
 document.querySelector('#recovery-dismiss-panel').hidden=findings.length===0;dismissForm.elements.finding.replaceChildren(...findings.map(f=>new Option(f.kind+' · …'+f.reference_hint+' · '+(f.result==='missing'?'مفقود':'مغایر'),f.id)));
 recoveryForm.querySelector('button').disabled=s.unresolved_payments!==0||findings.length!==0;
}
async function recoveryInventory(after=null){
 const kind=document.querySelector('#recovery-kind').value;
 const r=await recoveryApi({action:'inventory',kind,after,limit:30});
 recoveryPage=r;recoveryNext=r.next;document.querySelector('#recovery-next').hidden=!r.next;
 const pre=document.querySelector('#recovery-inventory');pre.hidden=false;pre.textContent=JSON.stringify(r.rows,null,2);document.querySelector('#recovery-copy').hidden=false;
}
const recoveryError=()=>{document.querySelector('#recovery-result').textContent='درخواست تأیید نشد. پوشش گزارش، وضعیت موارد باز، رمز مدیر و آخرین فهرست را بررسی کنید.';};
document.querySelector('#recovery-list').onclick=()=>recoveryInventory().catch(recoveryError);
document.querySelector('#recovery-next').onclick=()=>recoveryInventory(recoveryNext).catch(recoveryError);
document.querySelector('#recovery-kind').onchange=()=>{recoveryPage=null;recoveryNext=null;for(const id of ['recovery-next','recovery-copy','recovery-inventory'])document.querySelector('#'+id).hidden=true;};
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
 e.preventDefault();const f=compareForm.elements,k=f.compare_kind.value,st=f.compare_state.value;
 try{const r=await recoveryApi({action:'compare',kind:k,account:f.compare_account.value.trim(),reference:f.compare_reference.value.trim(),amount_irr:k==='sms'?null:f.compare_amount.value.trim(),state:st,receipt:k==='refund'||k==='payment'&&st==='credited'?f.compare_receipt.value.trim():null,method:k==='refund'?f.compare_method.value:null});
 document.querySelector('#recovery-compare-result').textContent=({matched:'رکورد محلی منطبق است.',missing:'رکورد در نسخه بازیابی‌شده نیست. تطبیق نهایی را ثبت نکنید.',mismatch:'وضعیت یا مبلغ/رسید ناسازگار است؛ مغایرت ثبت شد.',needs_review:'رکورد محلی وجود دارد ولی علامت بررسی آن حفظ می‌شود.'})[r.result]||'نتیجه نامشخص';await recoveryRefresh();}
 catch{document.querySelector('#recovery-compare-result').textContent='مقایسه انجام نشد.';}
};
dismissForm.onsubmit=async e=>{
 e.preventDefault();const f=dismissForm.elements;
 try{const r=await recoveryApi({action:'dismiss',finding:f.finding.value,reason:f.dismiss_reason.value.trim(),confirmed:f.dismiss_confirmed.checked},f.dismiss_username.value,f.dismiss_password.value);if(!r.dismissed)throw Error();dismissForm.reset();await recoveryRefresh();document.querySelector('#recovery-result').textContent='اصلاح ورودی ثبت شد؛ هیچ تراکنش یا پیامکی تأیید نشد.';}
 catch{recoveryError();}finally{f.dismiss_password.value='';}
};
async function fileDigest(file){
 if(!file||file.size<1||file.size>32*1024*1024)throw Error('report file');
 const hash=await crypto.subtle.digest('SHA-256',await file.arrayBuffer());return Array.from(new Uint8Array(hash),v=>v.toString(16).padStart(2,'0')).join('');
}
recoveryForm.onsubmit=async e=>{
 e.preventDefault();if(!recoveryState||recoveryState.completed)return;const s=recoveryState,f=recoveryForm.elements,btn=recoveryForm.querySelector('button');btn.disabled=true;
 try{
  if(f.external_unmatched.value!=='0'||s.unresolved_payments!==0||s.open_findings.length!==0)throw Error('unresolved');
  const r=await recoveryApi({action:'confirm',source_id:s.source_id,ledger_sha256:s.ledger_sha256,payment_statement_sha256:await fileDigest(f.payment_report.files[0]),sms_statement_sha256:await fileDigest(f.sms_report.files[0]),covered_from:s.full_history_required?null:f.covered_from.value.trim(),covered_through:f.covered_through.value.trim(),source_stopped:f.source_stopped.checked,all_accounts:f.all_accounts.checked,external_unmatched:Number(f.external_unmatched.value),retain_unknown_sms:f.retain_unknown_sms.checked,confirmed:f.confirmed.checked},f.review_username.value,f.review_password.value);
  if(r.mode!=='manager_attested_statement_comparison')throw Error('receipt');
  recoveryForm.reset();await providerRefresh();document.querySelector('#recovery-result').textContent='اظهار تطبیق ثبت شد. هیچ پرداخت یا پیامکی فعال یا ارسال نشد.';
 }catch{recoveryError();try{await recoveryRefresh();}catch{}}
 finally{f.review_password.value='';btn.disabled=!!recoveryState?.unresolved_payments||!!recoveryState?.open_findings?.length;}
};
window.addEventListener('pagehide',()=>{recoveryForm.reset();compareForm.reset();dismissForm.reset();recoveryPage=null;recoveryState=null;document.querySelector('#recovery-inventory').textContent='';});
