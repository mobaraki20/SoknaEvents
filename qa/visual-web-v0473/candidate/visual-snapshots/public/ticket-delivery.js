'use strict';
// No storage, URL query, third-party fetch, or automatic sending. The card is transient.
window.SoknaDelivery=(()=>{
 let record=null,epoch=0,timer=null,fullImage=null,ownerAccess=null;
 const by=id=>document.getElementById(id),hex=/^[a-f0-9]{64}$/;
 function clear(){epoch++;clearTimeout(timer);record=null;fullImage=null;ownerAccess=null;by('ticket-card').hidden=true;by('ticket-details').replaceChildren();const c=by('ticket-qr');c.width=1;c.height=1;by('ticket-message').textContent='';}
 function validate(d,event,res){if(!d||d.event!==event||d.reservation!==res||typeof d.token!=='string'||!hex.test(d.token)||!['display,event,reservation,token','display,event,reservation,token,visual'].includes(Object.keys(d).sort().join(',')))throw Error('ticket');const m=d.display;if(!m||Object.keys(m).sort().join(',')!=='brand,event_title,first,last,quantity,starts_at,venue'||!Number.isSafeInteger(m.quantity)||m.quantity<1||m.quantity>100000)throw Error('ticket');for(const k of ['brand','event_title','first','last','starts_at','venue'])if(typeof m[k]!=='string'||m[k].length>1024||/[\x00-\x1f\x7f]/.test(m[k]))throw Error('ticket');if(d.visual!==undefined&&!SoknaVisualSnapshot.validate(d.visual,m.brand))throw Error('visual');return d;}
 function draw(token){const rows=window.SoknaQrCode.matrix(token,'M'),c=by('ticket-qr'),scale=8;c.width=c.height=(rows.length+8)*scale;const g=c.getContext('2d');g.fillStyle='#fff';g.fillRect(0,0,c.width,c.height);g.fillStyle='#000';rows.forEach((r,y)=>r.forEach((v,x)=>{if(v)g.fillRect((x+4)*scale,(y+4)*scale,scale,scale);}));}
 function active(){if(ownerAccess!==null){try{if(ownerAccess()===true)return true;}catch{}clear();return false;}return !busy&&!!auth;}
 function fmtLocal(n){return n.toLocaleString('fa-IR');}
 function lines(m){let time=m.starts_at;const dt=new Date(time);if(!Number.isNaN(dt.getTime()))time=new Intl.DateTimeFormat('fa-IR-u-ca-persian',{dateStyle:'medium',timeStyle:'short',timeZone:'Asia/Tehran'}).format(dt);return [m.brand,m.event_title,`${m.first} ${m.last} · ${fmtLocal(m.quantity)} نفر`,m.venue,time].filter(Boolean);}
 function present(d,stamp,message){draw(d.token);record=d;for(const line of lines(d.display)){const p=document.createElement('p');p.textContent=line;by('ticket-details').append(p);}by('ticket-card').hidden=false;by('ticket-message').textContent=message;timer=setTimeout(clear,60000);prepareImage(d,stamp);by('ticket-card').scrollIntoView({block:'nearest'});}
 async function open(row){if(busy||!auth||uncertain||confirmDraft)return;clear();const e=$('event').value,res=row.id,stamp=epoch;await run(async()=>{try{const d=validate(await api('/api/ticket/retrieve',{event:e,reservation:res}),e,res);if(epoch!==stamp||!auth||$('event').value!==e||document.hidden)return;present(d,stamp,'بلیت آماده نمایش است؛ ارسال یا دریافت توسط مخاطب تأیید نشده است.');}catch{clear();note('بلیت در دسترس نیست یا مجوز دریافت آن وجود ندارد. هیچ بلیت جدیدی صادر نشد.');}});}
 async function openOwner({event,reservation,fetchMaterial,isCurrent,onError}){
  clear();const stamp=epoch;ownerAccess=isCurrent;
  try{if(!isCurrent()||document.hidden)return;const d=validate(await fetchMaterial(event,reservation),event,reservation);if(epoch!==stamp||!isCurrent()||document.hidden)return;present(d,stamp,'بلیت آماده است؛ تصویر را برای پذیرش نگه دارید.');}
  catch{if(epoch!==stamp)return;if(!active()||document.hidden){clear();return;}clear();onError();}
 }
 function text(){return record?lines(record.display).join('\n')+'\nکد پذیرش (محرمانه): '+record.token+'\nاین کد را فقط به مسئول پذیرش نشان دهید.':null;}
 async function copy(){if(!record||!active())return;const stamp=epoch;try{const value=text();await navigator.clipboard.writeText(value);if(epoch===stamp)by('ticket-message').textContent='متن در حافظه موقت دستگاه کپی شد؛ ارسال تأیید نشده است.';}catch{if(epoch===stamp)by('ticket-message').textContent='کپی در این مرورگر ممکن نیست؛ تصویر QR را دریافت کنید.';}}
 async function download(){if(!record||!active())return;const stamp=epoch;const blob=await new Promise(resolve=>by('ticket-qr').toBlob(resolve,'image/png'));if(epoch!==stamp||!record||!active()||document.hidden||!blob)return;const url=URL.createObjectURL(blob);try{const a=document.createElement('a');a.href=url;a.download='sokna-ticket-qr.png';a.click();by('ticket-message').textContent='درخواست دریافت تصویر ثبت شد؛ ارسال تأیید نشده است.';}finally{setTimeout(()=>URL.revokeObjectURL(url),1000);}}
 // Export only the authorized display snapshot. No new server call or delivery status.
 function makeImage(d,logo=null){
  const c=document.createElement('canvas'),w=840,pad=60,max=w-2*pad;
  c.width=w;const g=c.getContext('2d');if(!g)throw Error('canvas');
  const family='"Vazirmatn", "Noto Sans Arabic", Tahoma, Arial, sans-serif';
  const font=(size,bold=false)=>`${bold?'bold ':''}${size}px ${family}`;
  // Refuse invisible directional overrides in exported metadata; do not silently alter names.
  const safe=v=>{if(/[\u061c\u200e\u200f\u202a-\u202e\u2066-\u2069]/u.test(v))throw Error('bidi');return v;};
  function wrap(value,size,bold){g.font=font(size,bold);const result=[];let line='';const segments=typeof Intl.Segmenter==='function'?Array.from(new Intl.Segmenter('fa',{granularity:'grapheme'}).segment(safe(value)),s=>s.segment):Array.from(safe(value));let lastSpace=-1;
   for(const ch of segments){if(g.measureText(line+ch).width>max){if(lastSpace>0){result.push(line.slice(0,lastSpace).trimEnd());line=line.slice(lastSpace).trimStart()+ch;}else{if(!line)throw Error('wide');result.push(line);line=ch;}lastSpace=line.lastIndexOf(' ');}else{line+=ch;if(ch===' ')lastSpace=line.length-1;}}if(line)result.push(line);return result.length?result:[''];}
  const m=d.display,dt=new Date(m.starts_at),date=Number.isNaN(dt.getTime())?m.starts_at:new Intl.DateTimeFormat('fa-IR-u-ca-persian',{dateStyle:'long',timeStyle:'short',timeZone:'Asia/Tehran'}).format(dt);
  const color=d.visual?SoknaVisualSnapshot.colors[d.visual.palette]:'#0f6b66';
  const blocks=[{v:m.brand||'بلیت رویداد',size:32,bold:true,color:'#ffffff',header:true},{v:m.event_title,size:42,bold:true,color:'#17312e'},{v:'نام مخاطب: '+m.first+' '+m.last,size:30,color:'#17312e'},{v:'تعداد نفرات: '+fmtLocal(m.quantity),size:30,bold:true,color},{v:m.venue?'محل: '+m.venue:'',size:28,color:'#17312e'},{v:date?'زمان: '+date:'',size:28,color:'#17312e'}].filter(b=>b.v);
  for(const b of blocks){b.lines=wrap(b.v,b.size,b.bold);b.step=Math.ceil(b.size*1.72);b.height=b.lines.length*b.step+16;}
  const logoH=logo?104:0,headerH=blocks[0].height+44+logoH,qr=by('ticket-qr'),qrSize=qr.width; // integer-scale source, no interpolation
  const total=headerH+38+blocks.slice(1).reduce((a,b)=>a+b.height,0)+32+qrSize+126;
  if(total>6400||qrSize<100||qrSize>max)throw Error('layout');c.height=total;
  g.fillStyle='#f5f7f6';g.fillRect(0,0,w,total);g.fillStyle=color;g.fillRect(0,0,w,headerH);g.fillStyle='#e7b95f';g.fillRect(0,headerH-6,w,6);g.textAlign='right';g.direction='rtl';g.textBaseline='top';
  function paint(b,y){g.font=font(b.size,b.bold);g.fillStyle=b.color;for(const line of b.lines){g.fillText(line,w-pad,y);y+=b.step;}return y+16;}
  if(logo){const scale=Math.min(180/logo.naturalWidth,76/logo.naturalHeight);const lw=Math.max(1,Math.round(logo.naturalWidth*scale)),lh=Math.max(1,Math.round(logo.naturalHeight*scale));g.fillStyle='#fff';g.fillRect(w-pad-196,14,196,92);g.drawImage(logo,w-pad-188+(180-lw)/2,22+(76-lh)/2,lw,lh);}paint(blocks[0],22+logoH);let y=headerH+34;for(const b of blocks.slice(1))y=paint(b,y);y+=24;g.imageSmoothingEnabled=false;g.drawImage(qr,Math.floor((w-qrSize)/2),y);y+=qrSize+28;
  g.direction='rtl';g.textAlign='center';g.fillStyle='#17312e';g.font=font(26,true);g.fillText('این بلیت را فقط به مسئول پذیرش نشان دهید',w/2,y);g.font=font(21);g.fillStyle='#61736f';g.fillText('QR محرمانه است · اعتبار نهایی هنگام پذیرش بررسی می‌شود',w/2,y+46);return c;
 }
 async function prepareImage(d,stamp){try{const logo=d.visual?await SoknaVisualSnapshot.logo(d.visual):null;if(epoch!==stamp||record!==d||document.hidden||(ownerAccess!==null&&!active()))return;const c=makeImage(d,logo);c.toBlob(blob=>{c.width=1;c.height=1;if(epoch===stamp&&record===d&&blob&&(ownerAccess===null||active()))fullImage=blob;},'image/png');}catch{if(epoch===stamp&&record===d)fullImage=null;}}
 function readyImage(){if(!record||!active())return null;if(!fullImage){by('ticket-message').textContent='تصویر کامل آماده نیست؛ تصویر QR یا متن بلیت را دریافت کنید.';return null;}return fullImage;}
 function downloadFull(){const blob=readyImage();if(!blob)return;const url=URL.createObjectURL(blob);try{const a=document.createElement('a');a.href=url;a.download='sokna-ticket.png';a.click();by('ticket-message').textContent='درخواست دریافت تصویر کامل ثبت شد؛ ارسال تأیید نشده است.';}finally{setTimeout(()=>URL.revokeObjectURL(url),1000);}}
 async function shareFull(){const blob=readyImage();if(!blob)return;const stamp=epoch;try{const file=new File([blob],'sokna-ticket.png',{type:'image/png'}),data={files:[file]};if(typeof navigator.share!=='function'||typeof navigator.canShare!=='function'||!navigator.canShare(data)){by('ticket-message').textContent='اشتراک مستقیم در این دستگاه در دسترس نیست؛ تصویر کامل را دریافت و دستی ارسال کنید.';return;}await navigator.share(data);if(epoch===stamp)by('ticket-message').textContent='پنجره اشتراک‌گذاری پایان یافت؛ ارسال یا دریافت توسط مخاطب تأیید نشده است.';}catch{if(epoch===stamp)by('ticket-message').textContent='اشتراک‌گذاری انجام نشد یا نتیجه آن مشخص نیست؛ ارسال تأیید نشده است.';}}
 function init(){by('ticket-copy').onclick=copy;by('ticket-download').onclick=download;by('ticket-close').onclick=clear;by('ticket-full').onclick=downloadFull;by('ticket-share').onclick=shareFull;document.addEventListener('visibilitychange',()=>{if(document.hidden)clear();});window.addEventListener('pagehide',clear);}
 return {clear,open,openOwner,init};
})();
