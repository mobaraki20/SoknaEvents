'use strict';
// Shared read-only history renderer. No send, refresh-provider or arbitrary status writes.
window.SoknaSmsReport=(()=>{
 const states={requesting:'در حال ارسال',accepted:'پذیرفته‌شده',sent:'ارسال به مخابرات',delivered:'تحویل‌شده',failed:'ناموفق',unknown:'نامشخص'};
 const providers={kavenegar:'کاوه‌نگار',faraz:'فراز اس‌ام‌اس',melipayamak:'ملی‌پیامک',smsir:'SMS.ir'};
 const ticketStates={active:'بلیت صادرشده و فعال',revoked:'بلیت ابطال‌شده',not_issued:'بلیت صادر نشده'};
 const uuid=/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/;
 const date=v=>typeof v==='string'&&v.length<=40&&Number.isFinite(Date.parse(v));
 const time=v=>new Intl.DateTimeFormat('fa-IR',{dateStyle:'short',timeStyle:'short',timeZone:'Asia/Tehran'}).format(new Date(v));
 const count=v=>Number.isSafeInteger(v)&&v>=0;
 const num=v=>v.toLocaleString('fa-IR');
 const focusVisible=el=>window.SoknaFeedback?.focusVisible?window.SoknaFeedback.focusVisible(el):el.focus();
 const node=(tag,value,cls)=>{const el=document.createElement(tag);el.textContent=value;if(cls)el.className=cls;return el;};
 function create(root,request,run,poll=null,canPoll=()=>false){
  const summary=root.querySelector('[data-sms-summary]'),rows=root.querySelector('[data-sms-rows]'),note=root.querySelector('[data-sms-note]'),next=root.querySelector('[data-sms-next]'),first=root.querySelector('[data-sms-first]'),prev=root.querySelector('[data-sms-prev]');
  const heading=root.querySelector('h2'),refresh=root.querySelector('[data-sms-refresh]');const initialHeading=heading.textContent,initialRefresh=refresh.textContent;let scope=null,cursor=null,position=[null,null,1],trail=[[null,null,1]];heading.tabIndex=-1;
  function clear(){scope=null;cursor=null;position=[null,null,1];trail=[[null,null,1]];refresh.textContent=initialRefresh;heading.textContent=initialHeading;root.hidden=true;summary.replaceChildren();rows.replaceChildren();note.textContent='';next.hidden=first.hidden=prev.hidden=true;}
  async function load(before=null,beforeId=null,page=1,focusPage=false){
   if(!scope)return;const s=scope,requested=[before,beforeId,page];position=requested;cursor=null;heading.textContent=s.heading+' · صفحه '+num(page);refresh.textContent=before===null?initialRefresh:'به‌روزرسانی همین صفحه';summary.replaceChildren();rows.replaceChildren();next.hidden=first.hidden=prev.hidden=true;root.hidden=false;note.textContent='در حال دریافت سوابق…';
   try{
    const r=await request({event:s.event,reservation:s.reservation,before,before_id:beforeId,limit:20});if(scope!==s||position!==requested)return;
    if(r.event!==s.event||r.reservation!==s.reservation||!(s.reservation===null?r.ticket_state===null:Object.hasOwn(ticketStates,r.ticket_state))||!r.counts||!Array.isArray(r.rows)||r.rows.length>20)throw Error('invalid history');
    const keys=['attempts','requesting','accepted','sent','delivered','failed','unknown','delivered_tickets','review'];
    if(keys.some(k=>!count(r.counts[k]))||Object.keys(states).reduce((n,k)=>n+r.counts[k],0)!==r.counts.attempts||r.counts.delivered_tickets>r.counts.delivered||r.counts.review>r.counts.attempts||r.rows.length>r.counts.attempts||new Set(r.rows.map(x=>x.id)).size!==r.rows.length||r.rows.some(x=>!uuid.test(x.id)||!uuid.test(x.reservation_id)||(s.reservation!==null&&x.reservation_id!==s.reservation)||!Object.hasOwn(states,x.state)||!Object.hasOwn(providers,x.provider)||!/^09[0-9]{2}\*{5}[0-9]{2}$/.test(x.recipient_mask)||!count(x.attempt_no)||x.attempt_no<1||!date(x.created_at)||(x.checked_at!==null&&!date(x.checked_at))||(x.delivered_at!==null&&!date(x.delivered_at))||(x.state==='delivered')!==(x.delivered_at!==null)||typeof x.review_required!=='boolean'))throw Error('invalid history');
    if(r.ticket_state!==null)summary.append(node('p',ticketStates[r.ticket_state],'notice'));
    const metrics=[['تعداد تلاش‌ها','attempts'],['تحویل تأییدشده (بلیت یکتا)','delivered_tickets'],['در انتظار / نامشخص',null],['ناموفق (تلاش)','failed'],['نیازمند بررسی','review']];
    const grid=document.createElement('div');grid.className='report-grid';for(const [label,k] of metrics){const m=document.createElement('div');m.className='report-metric';m.append(node('small',label),node('strong',num(k===null?r.counts.requesting+r.counts.accepted+r.counts.sent+r.counts.unknown:r.counts[k])));grid.append(m);}summary.append(grid);
    for(const x of r.rows){const row=document.createElement('div');row.className='reservation-row';const mask=node('span',x.recipient_mask);mask.dir='ltr';row.append(node('b',states[x.state]),mask,node('small',providers[x.provider]+' · تلاش '+num(x.attempt_no)+' · '+time(x.created_at)));if(x.checked_at)row.append(node('small','آخرین بررسی ثبت‌شده: '+time(x.checked_at)));if(x.delivered_at)row.append(node('small','زمان ثبت تحویل: '+time(x.delivered_at)));if(x.review_required)row.append(node('small','نیازمند بررسی مسئول','notice'));if(poll&&canPoll()&&['accepted','sent','unknown'].includes(x.state)&&!x.review_required){const b=node('button','استعلام تحویل از ارائه‌دهنده','btn');b.type='button';b.onclick=()=>run(async()=>{if(scope!==s)return;try{await poll({event:s.event,attempt:x.id});await load(before,beforeId,page);}catch{note.textContent='استعلام انجام نشد؛ وضعیت قبلی محفوظ است.';}});row.append(b);}rows.append(row);}
    note.textContent=r.counts.attempts===0?'سابقه پیامکی ثبت نشده؛ از این گزارش نمی‌توان ارسال‌های خارج سامانه را نتیجه گرفت.':r.rows.length===0?'در این صفحه سابقه دیگری وجود ندارد.':'سوابق ثبت‌شده؛ تحویل به معنی مشاهده بلیت نیست.';
    first.hidden=prev.hidden=before===null;if(r.rows.length===20){const x=r.rows.at(-1);cursor=[x.created_at,x.id,page+1];next.hidden=false;}if(focusPage)requestAnimationFrame(()=>{if(scope===s&&position===requested)focusVisible(heading);});
   }catch(e){if(scope!==s||position!==requested)return;summary.replaceChildren();rows.replaceChildren();next.hidden=true;first.hidden=prev.hidden=before===null;refresh.textContent='فقط بازخوانی همین صفحه';note.textContent=e.status===403?'مجوز مشاهده سوابق پیامک را ندارید.':'دریافت سوابق همین صفحه ناموفق بود؛ فقط همین صفحه را دوباره بخوانید.';requestAnimationFrame(()=>{if(scope===s&&position===requested&&!refresh.disabled)focusVisible(refresh);});}
  }
  next.onclick=()=>{if(!cursor||next.disabled)return;const target=cursor;run(()=>{trail=[...trail.slice(0,position[2]),target];return load(...target,true);});};prev.onclick=()=>{if(prev.disabled||position[2]<2||trail.length<2)return;const target=trail[position[2]-2];if(!target)return;run(()=>{trail=trail.slice(0,position[2]-1);return load(...target,true);});};first.onclick=()=>run(()=>{trail=[[null,null,1]];return load(null,null,1,true);});refresh.onclick=()=>run(()=>load(...position));root.querySelector('[data-sms-close]').onclick=()=>{const opener=scope?.opener;clear();if(opener?.isConnected&&!opener.disabled&&!opener.closest('[hidden],[inert]')&&opener.getClientRects().length)focusVisible(opener);};
  return {clear,open:(event,reservation,label='',opener=null)=>{clear();scope={event,reservation,heading:label?initialHeading+' · '+label:initialHeading,opener};return load(null,null,1,!!opener);}};
 }
 return {create};
})();
