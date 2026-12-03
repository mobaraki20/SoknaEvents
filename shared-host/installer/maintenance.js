'use strict';
const form=document.querySelector('#backup'),status=document.querySelector('#status');
(async()=>{try{const r=await fetch('api/session',{cache:'no-store'});const s=await r.json();if(!r.ok||!s.authenticated||!s.maintenance)throw Error();form.elements.csrf.value=s.csrf;form.hidden=false;status.textContent='آمادهٔ پشتیبان‌گیری دستی';}catch{status.textContent='ورود مدیر اصلی سامانه لازم است.';}})();
form.addEventListener('submit',()=>{status.textContent='درخواست ارسال شد؛ دریافت فایل را بررسی کنید. انتقال خارج از هاست هنوز تأیید نشده است.';});
