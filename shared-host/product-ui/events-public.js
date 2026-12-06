'use strict';
const root=document.getElementById('public-events'),notice=document.getElementById('public-status'),all=document.getElementById('all');
document.querySelector('.skip-link')?.addEventListener('click',e=>{e.preventDefault();document.getElementById('main-content').focus();});
const date=new Intl.DateTimeFormat('fa-IR-u-ca-persian',{dateStyle:'long',timeStyle:'short',timeZone:'Asia/Tehran'});
function add(parent,tag,value,cls=''){const el=document.createElement(tag);el.className=cls;el.textContent=value;parent.append(el);return el;}
// Candidate only: detail reads the qualified catalog contract, never a quote or hold.
const slugPattern=/^[a-z0-9][a-z0-9-]{0,79}$/;
const uuidPattern=/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/;
const pricePattern=/^(0|[1-9][0-9]{0,17})$/;
const states={open:'بازه ثبت‌نام باز است',closed:'ثبت‌نام بسته است',paused:'ثبت‌نام موقتاً متوقف است',not_open:'ثبت‌نام هنوز آغاز نشده است',unavailable:'تعرفه فعالی در دسترس نیست'};
const keys=(value,expected)=>value&&typeof value==='object'&&!Array.isArray(value)&&Object.keys(value).sort().join('|')===expected;
const safeText=(v,max)=>typeof v==='string'&&v.length<=max;
function detailData(d,slug){
 if(!(['ends_at|gift_free|gift_paid|group_min|group_percent|id|registration_state|slug|starts_at|summary|title|types|venue','ends_at|gift_free|gift_paid|group_min|group_percent|id|registration_state|seating|slug|starts_at|summary|title|types|venue'].some(k=>keys(d,k)))||d.slug!==slug||!uuidPattern.test(d.id)||!Object.hasOwn(states,d.registration_state)||!safeText(d.title,1024)||!safeText(d.venue,1024)||!(d.summary===null||safeText(d.summary,20000))||!safeText(d.starts_at,80)||!safeText(d.ends_at,80)||!Number.isFinite(Date.parse(d.starts_at))||!Number.isFinite(Date.parse(d.ends_at))||Date.parse(d.ends_at)<=Date.parse(d.starts_at)||!Array.isArray(d.types)||d.types.length>100)throw Error('invalid detail');
 const ids=new Set();for(const t of d.types){if(!keys(t,'id|name|price_irr')||typeof t.id!=='string'||!uuidPattern.test(t.id)||ids.has(t.id)||!safeText(t.name,1024)||typeof t.price_irr!=='string'||!pricePattern.test(t.price_irr))throw Error('invalid tariff');ids.add(t.id);}
 if(d.registration_state==='open'&&!d.types.length)throw Error('invalid availability');
 return d;
}
function priceLabel(raw){const p=BigInt(raw);return p===0n?'رایگان':(p/10n).toLocaleString('fa-IR')+' تومان'+(p%10n?' و '+(p%10n).toLocaleString('fa-IR')+' ریال':'');}
function renderTariffs(c,e){
 const section=document.createElement('section');section.className='stack';section.setAttribute('aria-label','تعرفه‌های بلیت');
 add(section,'h3','تعرفه‌های بلیت');add(section,'p',states[e.registration_state],'event-amount');
 if(e.types.length){const rows=document.createElement('div');rows.className='stack';for(const t of e.types){const row=document.createElement('div');row.className='catalog-tariff';add(row,'span',t.name);add(row,'b',priceLabel(t.price_irr));rows.append(row);}section.append(rows);}
 else add(section,'p','در حال حاضر تعرفه‌ای برای این رویداد نمایش داده نمی‌شود.');
 add(section,'p','موجودی و مبلغ نهایی در زمان ثبت‌نام توسط سامانه بررسی می‌شود. ثبت رزرو به دسترسی سامانه ثبت‌نام بستگی دارد.','muted');c.append(section);
}
let generation=0;const retry=document.getElementById('catalog-retry');
async function load(){window.SoknaCheckout?.select(null);const current=++generation;retry.hidden=true;root.replaceChildren();root.classList.toggle('catalog-detail-mode',Boolean(location.hash.slice(1)));notice.textContent='در حال دریافت رویدادها…';let slug='';try{slug=decodeURIComponent(location.hash.slice(1));all.hidden=!slug;let data;if(slug){if(!slugPattern.test(slug))throw Error('invalid slug');const res=await fetch('api/public/catalog/'+slug,{cache:'no-store',credentials:'same-origin'});if(current!==generation)return;if(res.status===404){notice.textContent='رویداد در دسترس نیست.';return;}if(!res.ok)throw Error();const detail=detailData(await res.json(),slug);data={events:[detail]};}else{const res=await fetch('api/public/events',{cache:'no-store',credentials:'same-origin'});if(!res.ok)throw Error();data=await res.json();}let images=[],mediaFailed=false;try{const m=await fetch('api/public/media',{cache:'no-store',credentials:'same-origin'});if(!m.ok)throw Error();const v=await m.json();images=Array.isArray(v.images)?v.images:[];}catch{mediaFailed=true;}if(current!==generation)return;for(const e of data.events.filter(e=>!slug||e.slug===slug)){const c=document.createElement('article');c.className='panel';const media=images.filter(m=>m.slug===e.slug),cover=media.find(m=>m.role==='cover');const image=m=>{const img=document.createElement('img');img.className='event-image';img.src=window.SoknaRoute?.url('api/media/image?id='+encodeURIComponent(m.id))||'api/media/image?id='+encodeURIComponent(m.id);img.alt=m.role==='cover'?e.title:'تصویر رویداد';img.loading='lazy';return img;};if(cover)c.append(image(cover));add(c,'h2',e.title);add(c,'p',date.format(new Date(e.starts_at))+' · '+e.venue,'event-meta');add(c,'p','پایان: '+date.format(new Date(e.ends_at)),'event-meta');if(!slug&&e.price_irr!==null){const p=BigInt(e.price_irr);add(c,'p',p===0n?'رایگان':'از '+(p/10n).toLocaleString('fa-IR')+' تومان'+(p%10n?' و '+(p%10n).toLocaleString('fa-IR')+' ریال':''),'event-amount');}if(slug?e.types.some(t=>BigInt(t.price_irr)>0n):e.price_irr!==null&&BigInt(e.price_irr)>0n){const f=n=>n.toLocaleString('fa-IR');if(Number.isInteger(e.group_min)&&e.group_min>=2&&Number.isInteger(e.group_percent)&&e.group_percent>0&&e.group_percent<100)add(c,'p',f(e.group_min)+' نفر به بالا: '+f(e.group_percent)+'٪ تخفیف');if(Number.isInteger(e.gift_paid)&&e.gift_paid>0&&Number.isInteger(e.gift_free)&&e.gift_free>0)add(c,'p',f(e.gift_paid)+' بلیت پولی + '+f(e.gift_free)+' بلیت هدیه');}if(e.summary)add(c,'p',e.summary,'event-summary');if(slug){renderTariffs(c,e);window.SoknaCheckout?.select(e);if(e.registration_state==='open'&&e.types.length){const action=add(c,'button','انتخاب بلیت و ثبت‌نام','btn primary catalog-cta');action.type='button';action.onclick=()=>window.SoknaCheckout?.begin();}const gallery=media.filter(m=>m.role==='gallery');if(gallery.length){add(c,'h3','آلبوم تصاویر');const grid=document.createElement('div');grid.className='event-media-grid';grid.append(...gallery.map(image));c.append(grid);}}if(!slug){const a=add(c,'a','مشاهده جزئیات','btn primary catalog-cta');a.href='#'+encodeURIComponent(e.slug);}root.append(c);}notice.textContent=root.children.length?(mediaFailed?'تصاویر در دسترس نیستند.':''):slug?'رویداد در دسترس نیست.':'فعلاً رویدادی منتشر نشده است.';}catch{if(current!==generation)return;root.replaceChildren();notice.textContent='دریافت اطلاعات ممکن نیست. دوباره تلاش کنید.';retry.hidden=false;}}
window.addEventListener('hashchange',()=>{window.SoknaCheckout?.readLink();load();});document.getElementById('catalog-retry').addEventListener('click',load);

// Appended by the existing UI assembler. No OTP, payment provider or credential in browser.
window.SoknaCheckout=(()=>{
 const by=id=>document.getElementById(id),hex=/^[a-f0-9]{32}$/,uuid=/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/,money=/^(0|[1-9][0-9]{0,16}|100000000000000000)$/;
 const panel=by('customer-panel');if(!panel)return {select:()=>{}};
 let seatPicker=null,session=null,event=null,draft=null,booking=null,pending=false,working=false,epoch=0,linkKey=null,returnHint=false;
 const digits=s=>s.replace(/[۰-۹٠-٩]/g,c=>String('۰۱۲۳۴۵۶۷۸۹٠١٢٣٤٥٦٧٨٩'.indexOf(c)%10));
 const say=s=>{by('customer-note').textContent=s;};
 const label=v=>{const n=BigInt(v);return (n/10n).toLocaleString('fa-IR')+' تومان'+(n%10n?' و '+(n%10n).toLocaleString('fa-IR')+' ریال':'');};
 function validSession(s){return s&&typeof s.authenticated==='boolean'&&typeof s.pending==='boolean'&&typeof s.csrf==='string'&&/^[a-f0-9]{64}$/.test(s.csrf);}
 async function request(op,body){
  const options={cache:'no-store',credentials:'same-origin'};
  if(body!==undefined){options.method='POST';options.headers={'Content-Type':'application/json','X-CSRF-Token':session.csrf};options.body=JSON.stringify(body);}
  const r=await fetch('api/customer/'+op,options);let data;try{data=await r.json();}catch{throw Error('response');}
  if(!r.ok){const e=Error('request');e.status=r.status;throw e;}return data;
 }
 function readLink(){const h=location.hash;if(h.startsWith('#ticket=')){const k=h.slice(8);linkKey=hex.test(k)?k:null;history.replaceState(null,'',location.pathname+location.search);}const q=new URLSearchParams(location.search);if(q.has('Authority')||q.has('Status')||q.has('trackId')||q.has('success')||q.has('token')||q.has('payment_status')){returnHint=true;const direct=location.pathname.endsWith('/asset.php')&&q.getAll('name').length===1&&q.get('name')==='events-public.html';history.replaceState(null,'',location.pathname+(direct?'?name=events-public.html':'')+location.hash);}}
 readLink();
 function controls(){for(const el of panel.querySelectorAll('button,input,select'))if(el.id!=='customer-key')el.disabled=working;by('customer-quote').hidden=!session?.authenticated||!event||pending;by('customer-consent').hidden=!session?.authenticated||!draft;by('customer-confirm').textContent=pending?'تلاش مجدد با همان درخواست':'تأیید مبلغ و ثبت رزرو';}
 function render(){panel.hidden=!session;by('customer-login').hidden=!!session?.authenticated;by('customer-verify').hidden=!session?.pending||!!session?.authenticated;by('customer-private').hidden=!session?.authenticated;by('customer-mobile-mask').textContent=session?.mobile_mask||'';by('customer-return').hidden=!(session?.authenticated&&session?.payment_ready&&session?.payment_return);controls();}
 function clearBooking(){booking=null;by('customer-result').hidden=true;by('customer-ticket').hidden=true;by('customer-pay').hidden=true;by('customer-payment-refresh').hidden=true;by('customer-payment-note').textContent='';by('customer-sms-note').textContent='';by('customer-sms-send').hidden=true;by('customer-sms-refresh').hidden=true;window.SoknaDelivery.clear();}
 function clearPrivate(){seatPicker?.clear();linkKey=null;returnHint=false;epoch++;draft=null;pending=false;clearBooking();for(const id of ['customer-mobile','customer-code','customer-first','customer-last','customer-discount','customer-key','customer-lookup-key'])by(id).value='';by('customer-price').textContent='';}
 function select(e){seatPicker=null;const root=by('customer-seat-selection');root.replaceChildren();root.hidden=true;for(const id of ['customer-type','customer-quantity']){by(id).hidden=false;by(id).required=true;document.querySelector(`label[for="${id}"]`).hidden=false;}event=e?.registration_state==='open'&&Array.isArray(e.types)&&e.types.length?e:null;if(!pending){draft=null;by('customer-key').value='';}const t=by('customer-type');t.replaceChildren();if(event){by('customer-event').textContent='ثبت‌نام: '+event.title;for(const row of event.types){const o=document.createElement('option');o.value=row.id;o.textContent=row.name+' — '+label(row.price_irr);t.append(o);}if(event.seating){for(const id of ['customer-type','customer-quantity']){by(id).hidden=true;by(id).required=false;document.querySelector(`label[for="${id}"]`).hidden=true;}seatPicker=SoknaSeats.mount(root,event.seating,{max:10,onChange:()=>{if(!pending){draft=null;by('customer-key').value='';by('customer-price').textContent='';controls();}}});}}controls();}
 function setSession(s){if(!validSession(s))throw Error('session');session=s;render();}
 function begin(){if(!event)return;if(!session){notice.textContent='در حال حاضر ثبت‌نام در دسترس نیست؛ بعداً دوباره تلاش کنید.';notice.scrollIntoView({block:'nearest'});notice.focus({preventScroll:true});return;}panel.scrollIntoView({block:'start'});const target=pending?by('customer-confirm'):session.authenticated?by('customer-event'):session.pending?by('customer-code'):by('customer-mobile');target.focus({preventScroll:true});}
 async function run(fn){if(working)return;working=true;controls();say('در حال بررسی…');try{await fn();}catch(e){if(e.status===401){clearPrivate();try{setSession(await request('session'));}catch{session=null;render();}say('لطفاً دوباره وارد شوید.');}else if(e.status===404)say('رزرو یا بلیت با این اطلاعات در دسترس نیست.');else if(e.status===409)say('شرایط رزرو تغییر کرده است. مبلغ و ظرفیت را دوباره بررسی کنید.');else say(pending?'نتیجه ثبت نامشخص است. کد پیگیری را نگه دارید و همان درخواست را دوباره بررسی کنید.':'درخواست انجام نشد. دوباره تلاش کنید.');}finally{working=false;controls();}}
 function form(id,fn){by(id).addEventListener('submit',e=>{e.preventDefault();run(fn);});}
 form('customer-login',async()=>{const r=await request('request',{mobile:digits(by('customer-mobile').value.trim())});if(r.pending!==true)throw Error('otp');setSession(await request('session'));say('کد ورود را وارد کنید.');});
 form('customer-verify',async()=>{setSession(await request('verify',{code:digits(by('customer-code').value)}));by('customer-code').value='';say('ورود انجام شد.');await followLink();});
 by('customer-logout').onclick=()=>run(async()=>{setSession(await request('logout',{}));clearPrivate();render();say('خارج شدید.');});
 by('customer-quote').addEventListener('input',()=>{if(!pending&&draft){draft=null;by('customer-key').value='';by('customer-price').textContent='';controls();}});
 form('customer-quote',async()=>{if(!event||pending)return;const chosen=event;const selection={event:chosen.id,...(seatPicker?{places:seatPicker.selection(),quantity:seatPicker.qty()}:{type:by('customer-type').value,quantity:Number(by('customer-quantity').value)}),code:by('customer-discount').value.trim()||null};if(selection.quantity<1){say('حداقل یک جایگاه انتخاب کنید.');return;}const first=by('customer-first').value.trim(),last=by('customer-last').value.trim();const q=await request('quote',selection);if(event!==chosen||!money.test(q.amount_irr)||!money.test(q.gross_irr)||!money.test(q.discount_irr)||!Number.isSafeInteger(q.event_version)||q.event_version<1||q.quantity!==selection.quantity||BigInt(q.gross_irr)-BigInt(q.discount_irr)!==BigInt(q.amount_irr))throw Error('quote');const key=Array.from(crypto.getRandomValues(new Uint8Array(16)),b=>b.toString(16).padStart(2,'0')).join('');draft={...selection,first,last,key,event_version:q.event_version,expected_amount_irr:q.amount_irr};by('customer-key').value=key;by('customer-price').textContent='مبلغ نهایی: '+label(q.amount_irr)+' · قیمت پایه: '+label(q.gross_irr)+' · تخفیف: '+label(q.discount_irr)+(q.gift_count?' · بلیت هدیه از ارزان‌ترین تعرفه مشمول':'')+(seatPicker?' · '+seatPicker.labels():'');say('مبلغ را بررسی کنید؛ ظرفیت تا ثبت رزرو تضمین نشده است.');});
 function showBooking(r,key){if(!r||!uuid.test(r.reservation_id)||!uuid.test(r.event_id)||!money.test(r.amount_irr)||!['held','confirmed','expired','cancelled'].includes(r.status))throw Error('booking');clearBooking();booking={reservation:r.reservation_id,event:r.event_id,key,status:r.status};const states={held:session?.payment_ready===true?'رزرو ثبت شده؛ مبلغ را از درگاه پرداخت کنید.':'رزرو ثبت شده و در انتظار تأیید است؛ پرداخت آنلاین فعال نیست.',confirmed:'رزرو تأیید شده است.',expired:'مهلت رزرو پایان یافته است.',cancelled:'رزرو لغو شده است.'};by('customer-booking').textContent=states[r.status]+' مبلغ: '+label(r.amount_irr)+(r.seats?' · '+SoknaSeats.labels(r.seats):'');by('customer-result').hidden=false;by('customer-ticket').hidden=r.status!=='confirmed';by('customer-pay').hidden=session?.payment_ready!==true||r.status!=='held'||r.amount_irr==='0';by('customer-payment-refresh').hidden=session?.payment_ready!==true||r.amount_irr==='0';by('customer-lookup-key').value=key;by('customer-sms-send').hidden=session?.sms_ready!==true||r.status!=='confirmed';by('customer-sms-refresh').hidden=session?.sms_ready!==true||r.status!=='confirmed';}
 by('customer-confirm').onclick=()=>run(async()=>{if(!draft)return;pending=true;controls();let r;try{r=await request('hold',draft);}catch(e){if(e.status===400||e.status===409){pending=false;draft=null;}throw e;}if(!uuid.test(r.reservation_id))throw Error('hold');const key=draft.key;const status=await request('lookup',{key});showBooking(status,key);pending=false;draft=null;say('وضعیت رزرو به‌روزرسانی شد. کد پیگیری را نگه دارید.');});
 async function followLink(){if(!session?.authenticated||!linkKey)return;const key=linkKey;linkKey=null;const r=await request('lookup',{key});showBooking(r,key);say('وضعیت رزرو دریافت شد.');}
 form('customer-lookup',async()=>{const key=by('customer-lookup-key').value.trim();if(!hex.test(key)){say('کد پیگیری معتبر نیست.');return;}const r=await request('lookup',{key});showBooking(r,key);if(draft?.key===key){draft=null;pending=false;}say('وضعیت رزرو دریافت شد.');});
 by('customer-ticket').onclick=()=>run(async()=>{if(!booking||booking.status!=='confirmed')return;const b=booking,stamp=epoch;await SoknaDelivery.openOwner({event:b.event,reservation:b.reservation,fetchMaterial:()=>request('ticket',{reservation:b.reservation,key:b.key}),isCurrent:()=>!!session?.authenticated&&booking===b&&epoch===stamp,onError:()=>say('بلیت در دسترس نیست. وضعیت رزرو را بررسی کنید.')});});
 async function payment(op){
  if(!booking||session?.payment_ready!==true)return;
  const b=booking,r=await request(op,{reservation:b.reservation,key:b.key});
  if(booking!==b||r.reservation!==b.reservation||!['prepared','dispatching','pending','unknown','credited','review','failed'].includes(r.state)||typeof r.review!=='boolean')throw Error('payment response');
  if(r.redirect!==null){
   const u=new URL(r.redirect);if(!((u.origin==='https://www.zarinpal.com'&&/^\/pg\/StartPay\/[A-Za-z0-9]{36}$/.test(u.pathname))||(u.origin==='https://gateway.zibal.ir'&&/^\/start\/[1-9][0-9]{0,18}$/.test(u.pathname))||(u.origin==='https://ipg.vandar.io'&&/^\/v3\/[A-Za-z0-9]{1,128}$/.test(u.pathname)))||u.search||u.hash||u.username||u.password||r.state!=='pending'||r.review)throw Error('payment redirect');
   // The private recovery key is deliberately never put in the callback URL.
   // Customer retains the displayed key and reopens the booking after return.
   location.assign(u.href);return;
  }
  const status=await request('lookup',{key:b.key});showBooking(status,b.key);paymentNote(r);
 }
 function paymentNote(r){
  const labels={prepared:'درخواست آماده است.',dispatching:'ارسال درخواست نامشخص است؛ دوباره پرداخت نکنید.',pending:'در انتظار تأیید درگاه.',unknown:'نتیجه پرداخت نامشخص است؛ وضعیت را بررسی کنید.',credited:'پرداخت ثبت شد.',review:'پرداخت نیازمند بررسی مسئول رویداد است.',failed:'پرداخت ناموفق است.'};
  by('customer-payment-note').textContent=r.review?labels.review:labels[r.state];
  if(r.state!=='prepared')by('customer-pay').hidden=true;
 }
 by('customer-pay').onclick=()=>run(()=>payment('payment-start'));
 by('customer-payment-refresh').onclick=()=>run(()=>payment('payment-refresh'));
 async function paymentReturn(){
  if(!session?.authenticated||!session?.payment_return)return;
  const r=await request('payment-return',{});if(!hex.test(r.key)||!r.payment||r.payment.reservation!==r.booking?.reservation_id||r.payment.redirect!==null)throw Error('payment return');
  showBooking(r.booking,r.key);paymentNote(r.payment);returnHint=false;
 }
 by('customer-return').onclick=()=>run(paymentReturn);
 async function sms(op){
  if(!booking||booking.status!=='confirmed'||session?.sms_ready!==true)return;
  const b=booking,r=await request(op,{reservation:b.reservation,key:b.key});
  const labels={not_requested:'هنوز ارسال نشده است.',requesting:'نتیجه ارسال هنوز مشخص نیست؛ ارسال دوباره انجام نمی‌شود.',accepted:'درخواست پیامک پذیرفته شده است؛ تحویل تأیید نشده.',sent:'پیامک به مخابرات ارسال شده؛ تحویل تأیید نشده.',delivered:'تحویل پیامک تأیید شده است.',failed:'ارسال ناموفق بوده است.',unknown:'نتیجه ارسال نامشخص است.'};
  if(booking!==b||!Object.hasOwn(labels,r.state)||typeof r.review!=='boolean')throw Error('sms');
  by('customer-sms-note').textContent=labels[r.state]+(r.review?' نیازمند بررسی مسئول.':'');
  if(r.state!=='not_requested')by('customer-sms-send').hidden=true;
 }
 by('customer-sms-send').onclick=()=>run(()=>sms('sms-send'));
 by('customer-sms-refresh').onclick=()=>run(()=>sms('sms-refresh'));
 SoknaDelivery.init();window.addEventListener('pagehide',clearPrivate);
 request('session').then(s=>{setSession(s);if(s.authenticated&&(linkKey||returnHint&&s.payment_return))run(async()=>{if(linkKey)await followLink();else await paymentReturn();});}).catch(()=>{session=null;render();});
 return {select,begin,readLink:()=>{readLink();if(session?.authenticated&&linkKey)run(followLink);}};
})();

load();
