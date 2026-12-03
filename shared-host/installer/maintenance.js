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
(async()=>{try{const r=await fetch('api/session',{cache:'no-store'});const s=await r.json();if(!r.ok||!s.authenticated||!s.maintenance)throw Error();csrf=s.csrf;form.elements.csrf.value=csrf;form.hidden=false;status.textContent='آمادهٔ پشتیبان‌گیری دستی';await refresh();}catch{status.textContent='ورود مدیر اصلی سامانه یا بررسی دوبارهٔ وضعیت لازم است.';}})();
form.addEventListener('submit',()=>{status.textContent='درخواست ارسال شد؛ دریافت فایل را بررسی کنید. برای ثبت نگهداری خارج از هاست، پس از دریافت فایل وضعیت را به‌روز کنید.';});
document.querySelector('#refresh-health').addEventListener('click',async()=>{try{await refresh();result.textContent='وضعیت به‌روز شد.';}catch{result.textContent='وضعیت قابل دریافت نیست.';}});
off.addEventListener('submit',async ev=>{
 ev.preventDefault();if(!portable||!off.elements.confirmed.checked)return;
 const button=off.querySelector('button');button.disabled=true;
 try{const r=await post('api/maintenance/offsite',{username:off.elements.offsite_username.value,password:off.elements.offsite_password.value,sha256:portable.sha256,confirmed:true});if(!r.ok)throw Error();await refresh();result.textContent='اظهار نگهداری این نسخه ثبت شد؛ این تأیید جایگزین آزمون بازیابی نیست.';}
 catch{result.textContent='تأیید ثبت نشد. رمز مدیر یا وضعیت آخرین فایل را بررسی کنید.';}
 finally{off.elements.offsite_password.value='';button.disabled=false;}
});
