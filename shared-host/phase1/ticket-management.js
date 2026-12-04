function clearReissue(){reissueDraft=null;show('ticket-management',false);show('reissue-fields',false);for(const n of ['reissue-person','reissue-state'])$(n).textContent='';for(const n of ['reissue-reason','reissue-user','reissue-password'])$(n).value='';$('reissue-ack').checked=false;}
function openReissue(row){
 if(busy||!auth||!ticketManage||uncertain||confirmDraft||adjustDraft||reissueDraft)return;
 clearRoster();window.SoknaDelivery?.clear();
 run(async()=>{
  clearReissue();const event=$('event').value;
  const d=await api('api/ticket/manage',{event,reservation:row.id},true);
  if(d.reservation!==row.id||typeof d.can_reissue!=='boolean'||!(d.ticket_version===null||Number.isSafeInteger(d.ticket_version)&&d.ticket_version>=1))throw Error('ticket management');
  $('reissue-person').textContent=row.first+' '+row.last;
  $('reissue-state').textContent=d.can_reissue?'نسخه فعال بلیت: '+fmt(d.ticket_version):'صدور مجدد این بلیت مجاز نیست.';
  show('ticket-management',true);show('reissue-fields',d.can_reissue);
  if(d.can_reissue)reissueDraft={event,reservation:row.id,ticket_version:d.ticket_version,key:Array.from(crypto.getRandomValues(new Uint8Array(16)),b=>b.toString(16).padStart(2,'0')).join(''),reason:null};
  $('ticket-management').scrollIntoView({block:'nearest'});
 });
}
$('reissue-close').onclick=()=>{clearReissue();lock(false);};
$('ticket-management').onsubmit=e=>{
 e.preventDefault();if(busy||!auth||!reissueDraft||!$('reissue-ack').checked)return;
 const d=reissueDraft,reason=$('reissue-reason').value.trim(),username=$('reissue-user').value.trim(),password=$('reissue-password').value;
 $('reissue-password').value='';if(!reason||!username||!password||d.event!==$('event').value)return;
 // An ambiguous result can only repeat the exact original reason and key.
 if(d.reason!==null&&d.reason!==reason){note('نتیجه قبلی نامشخص است؛ علت همان درخواست را تغییر ندهید.');return;}
 d.reason=reason;
 run(async()=>{
  try{
   const r=await api('api/ticket/reissue-authorized',{...d,username,password},true);
   if(r.reservation_id!==d.reservation||r.ticket_version!==d.ticket_version+1||r.status!=='reissued')throw Error('replacement response');
   clearReissue();await page();note('بلیت جدید صادر و QR قبلی باطل شد. برای دریافت، نمایش بلیت را انتخاب کنید.');
  }catch(e){note(e.status===403?'مجوز یا اطلاعات ورود مدیر معتبر نیست.':e.status===409?'نسخه یا وضعیت بلیت تغییر کرده است؛ فهرست را دوباره بررسی کنید.':'نتیجه نامشخص است؛ همان درخواست را دوباره بررسی کنید.');}
 });
};
window.addEventListener('pagehide',clearReissue);
