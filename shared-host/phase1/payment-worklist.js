// Uses the existing report session and request boundary.
window.SoknaPaymentWorklist=(()=>{
 const root=$('payment-worklist');if(!root)return {clear(){},ready(){}};
 const form=$('external-refund-form'),rows=$('payment-rows'),msg=$('payment-work-note');
 let event=null,next=null,selected=null,stamp=0,draft=null,detail=null,noteDraft=null;
 const reviewForm=$('payment-review-note'),reconcileForm=$('payment-reconcile-form');
 let pollAllowed=false;
 const states={prepared:'آماده ارسال',dispatching:'ارسال نامشخص',pending:'در انتظار',unknown:'نامشخص',credited:'دریافتی قطعی',review:'نیازمند بررسی',failed:'ناموفق'};
 function clearDetail(){detail=null;noteDraft=null;reconcileForm.reset();reconcileForm.hidden=true;reviewForm.reset();reviewForm.hidden=true;$('payment-evidence').replaceChildren();$('payment-detail').hidden=true;}
 function resetForm(){selected=null;draft=null;form.reset();form.hidden=true;}
 function clear(){stamp++;event=null;next=null;rows.replaceChildren();resetForm();clearDetail();root.hidden=true;msg.textContent='';$('payment-next').hidden=true;}
 function ready(id){event=id;root.hidden=false;}
 function capability(s){pollAllowed=s?.payment_poll===true;}
 function line(text){const p=document.createElement('p');p.textContent=text;return p;}
 async function load(after=null){
  if(!event)return;const id=event,generation=++stamp,filter=$('payment-filter').value;
  resetForm();clearDetail();rows.replaceChildren();next=null;$('payment-next').hidden=true;
  const r=await request('payment/worklist',{event:id,filter,after,limit:30});
  if(event!==id||stamp!==generation)return;
  if(r.event!==id||!Array.isArray(r.rows))throw Error('پاسخ تراکنش نامعتبر است.');
  for(const x of r.rows){
   const el=document.createElement('div');el.className='report-metric';
   el.append(line(states[x.state]||'—'),line('رزرو: '+x.reservation_id),line('درخواست: '+money(x.amount_irr)+' تومان · دریافتی: '+money(x.received_irr)+' تومان · برگشت: '+money(x.refunded_irr)+' تومان'),line('مشاهدات درگاه: '+fa(x.observations)+(x.review_required?' · نیازمند بررسی مسئول':'')+(!x.has_authority?' · شناسه درگاه ثبت نشده':'')));
   const inspect=document.createElement('button');inspect.type='button';inspect.className='btn';inspect.textContent='جزئیات و یادداشت بررسی';inspect.onclick=()=>run(async()=>{try{await showDetail(x.id);}catch(e){msg.textContent=e.message;}});el.append(inspect);
   if(x.can_record_external_refund===true){const b=document.createElement('button');b.type='button';b.className='btn';b.textContent='ثبت برگشت انجام‌شده';b.onclick=()=>{resetForm();selected=x;form.hidden=false;$('refund-description').textContent='مانده قابل ثبت: '+money(x.remaining_irr)+' تومان';};el.append(b);}
   rows.append(el);
  }
  next=r.next;$('payment-next').hidden=!next;msg.textContent=r.rows.length?'تراکنش‌های این صفحه: '+fa(r.rows.length):'تراکنشی در این فهرست نیست.';
 }
 async function showDetail(id){
  clearDetail();const ev=event,g=stamp,r=await request('payment/detail',{event:ev,intent:id});
  if(event!==ev||stamp!==g||r.intent!==id)return;
  detail=r;const target=$('payment-evidence');
  target.append(line('وضعیت: '+(states[r.state]||'—')+(r.review?' · نیازمند بررسی':'')),line('درگاه: '+r.provider+' · مرجع: '+(r.authority||'ثبت نشده')+' · رسید: '+(r.receipt||'ثبت نشده')));
  for(const o of r.observations)target.append(line(new Date(o.observed_at).toLocaleString('fa-IR')+' · '+({verified:'پاسخ تأییدشده',unknown:'نامشخص',definite_failure:'ناموفق'}[o.outcome]||o.outcome)+' · '+({eligible_to_commit:'ثبت قطعی',review:'بررسی لازم',credited_unchanged:'حفظ رسید',failed_unchanged:'حفظ وضعیت',unknown:'نامشخص',failed:'ناموفق'}[o.decision]||o.decision)+(o.coordinates_match?'':' · اطلاعات مرجع ناسازگار')+(o.amount_irr?' · '+money(o.amount_irr)+' تومان':'')));
  for(const n of r.notes)target.append(line(new Date(n.created_at).toLocaleString('fa-IR')+' · یادداشت: '+n.reason));
  $('payment-detail').hidden=false;reviewForm.hidden=r.can_note!==true;
  reconcileForm.hidden=!(pollAllowed&&r.can_note&&r.authority);reconcileForm.elements.reconcile_operation.options[1].disabled=!(r.state==='credited'&&r.review);
 }
 reconcileForm.onsubmit=e=>{e.preventDefault();run(async()=>{
  if(!detail||!event||!pollAllowed)return;const r=detail,resolve=reconcileForm.elements.reconcile_operation.value==='resolve';
  const reason=resolve?reconcileForm.elements.reconcile_reason.value.trim():'';
  if(resolve&&!reason){msg.textContent='علت رفع تناقض را وارد کنید.';return;}
  const key=Array.from(crypto.getRandomValues(new Uint8Array(16)),b=>b.toString(16).padStart(2,'0')).join('');
  try{const s=await request('payment/reconcile',{event,intent:r.intent,resolve,reason,key,username:reconcileForm.elements.reconcile_username.value,password:reconcileForm.elements.reconcile_password.value});if(s.intent!==r.intent)throw Error();await showDetail(r.intent);msg.textContent='وضعیت دریافت شد؛ فقط شواهد قطعی درگاه معتبر است.';}
  catch{msg.textContent='نتیجه قطعی دریافت نشد؛ پرونده را بررسی کنید.';}
  finally{reconcileForm.elements.reconcile_password.value='';}
 });};
 reviewForm.onsubmit=e=>{e.preventDefault();run(async()=>{
  if(!detail||!event)return;
  const reason=reviewForm.elements.review_reason.value.trim(),r=detail;
  if(noteDraft&&noteDraft.reason!==reason){msg.textContent='ابتدا نتیجه ثبت قبلی را بررسی کنید.';return;}
  if(!noteDraft)noteDraft={reason,key:Array.from(crypto.getRandomValues(new Uint8Array(16)),b=>b.toString(16).padStart(2,'0')).join('')};
  try{const n=await request('payment/review-note',{event,intent:r.intent,state:r.state,review:r.review,reason,key:noteDraft.key});if(n.noted!==true)throw Error();await showDetail(r.intent);msg.textContent='یادداشت ثبت شد؛ وضعیت و مبالغ مالی تغییر نکرد.';}catch{msg.textContent='ثبت یادداشت تأیید نشد؛ وضعیت را بررسی کنید یا همان درخواست را تکرار کنید.';}
 });};
 function safeLoad(after){return run(async()=>{try{await load(after);}catch(e){msg.textContent=e.message;}});}
 $('payment-load').onclick=()=>safeLoad(null);$('payment-next').onclick=()=>safeLoad(next);$('payment-filter').onchange=()=>safeLoad(null);$('refund-dismiss').onclick=resetForm;
 form.onsubmit=e=>{e.preventDefault();run(async()=>{
  if(!selected||!event)return;
  const v={event,intent:selected.id,version:selected.reservation_version,amount_irr:form.elements.amount.value.trim(),method:form.elements.method.value,reference:form.elements.reference.value.trim(),reason:form.elements.reason.value.trim(),confirmed:form.elements.confirmed.checked,username:form.elements.refund_username.value};
  const fingerprint=JSON.stringify(v);
  if(draft&&draft.fingerprint!==fingerprint){msg.textContent='نتیجه درخواست قبلی را بررسی کنید؛ برای جلوگیری از ثبت تکراری، همان درخواست را پیگیری کنید.';return;}
  if(!draft)draft={fingerprint,key:Array.from(crypto.getRandomValues(new Uint8Array(16)),b=>b.toString(16).padStart(2,'0')).join('')};
  try{const r=await request('payment/external-refund',{...v,key:draft.key,password:form.elements.refund_password.value});if(r.mode!=='manager_attested_external')throw Error('نتیجه نامشخص');await loadReport();await load();msg.textContent='برگشت انجام‌شده در دفتر مالی ثبت شد. هیچ انتقال وجهی انجام نشد.';}
  catch{msg.textContent='ثبت تأیید نشد. وضعیت دفتر مالی را بررسی کنید یا همان درخواست را دوباره ارسال کنید.';}
  finally{form.elements.refund_password.value='';}
 });};
 window.addEventListener('pagehide',clear);
 return {clear,ready,capability};
})();
