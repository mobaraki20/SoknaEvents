'use strict';
const form=document.querySelector('#backup'),status=document.querySelector('#status'),off=document.querySelector('#offsite-form'),result=document.querySelector('#offsite-result');
let csrf='',portable=null;
const date=t=>new Date(t*1000).toLocaleString('fa-IR');
async function post(path,body){return fetch(path,{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},body:JSON.stringify(body)});}
async function refresh(){
 const r=await post('api/maintenance/status',{});if(!r.ok)throw Error();
 const h=await r.json();document.querySelector('#health').textContent=(h.worker_active?'اجرای دوره‌ای اخیراً موفق بوده است.':'اجرای دوره‌ای تأیید نشده یا متوقف است.')+' '+(h.last_verified_at?'آخرین زمان اعتبارسنجی اولیه: '+date(h.last_verified_at):'هنوز پشتیبان معتبر ثبت نشده است.')+' '+(h.offsite_due?'نگهداری نسخه خارج از هاست را بررسی کنید.':'نگهداری خارج از هاست به اظهار مدیر ثبت شده است.');
 document.querySelector('#auto-option').disabled=!h.automatic_export_available;
 portable=h.last_portable??null;document.querySelector('#offsite-panel').hidden=false;
 document.querySelector('#portable-info').textContent=portable?'آخرین خروجی ساخته‌شده: '+portable.name+'؛ زمان داده‌ها: '+date(portable.created_at)+'؛ SHA-256: '+portable.sha256:'هنوز خروجی قابل انتقال ثبت نشده است.';
 document.querySelector('#offsite-info').textContent=h.offsite_confirmation?'آخرین تأیید مدیر: '+date(h.offsite_confirmation.confirmed_at)+'؛ زمان داده‌ها: '+date(h.offsite_confirmation.created_at):'هنوز تأیید نگهداری خارج از هاست ثبت نشده است.';
 off.hidden=!portable;off.elements.confirmed.checked=false;
}
(async()=>{try{const r=await fetch('api/session',{cache:'no-store'});const s=await r.json();if(!r.ok||!s.authenticated||!s.maintenance)throw Error();csrf=s.csrf;form.elements.csrf.value=csrf;form.hidden=false;status.textContent='آمادهٔ پشتیبان‌گیری دستی';if(s.provider_settings===true){document.querySelector('#provider-panel').hidden=false;try{await providerRefresh();}catch{document.querySelector('#provider-result').textContent='تنظیمات قابل دریافت نیست.';}}await refresh();}catch{status.textContent='ورود مدیر اصلی سامانه یا بررسی دوبارهٔ وضعیت لازم است.';}})();
form.addEventListener('submit',()=>{status.textContent='درخواست ارسال شد؛ دریافت فایل را بررسی کنید. برای ثبت نگهداری خارج از هاست، پس از دریافت فایل وضعیت را به‌روز کنید.';});
document.querySelector('#refresh-health').addEventListener('click',async()=>{try{await refresh();result.textContent='وضعیت به‌روز شد.';}catch{result.textContent='وضعیت قابل دریافت نیست.';}});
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
