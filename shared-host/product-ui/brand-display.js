'use strict';
(()=>{
 const colors={teal:['#0f6b66','#0a5954','#063f3c','#eaf6f4'],navy:['#24527a','#1a4165','#142f4d','#eaf1f8'],plum:['#80456e','#683557','#502840','#f6ebf3'],charcoal:['#45505e','#36404c','#232d38','#eef1f4']};
 const uuid=/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/;
 function name(v){return typeof v==='string'&&v.length>0&&[...v].length<=120&&!/[\x00-\x1f\x7f]/.test(v);}
 function validate(v){return v&&Number.isSafeInteger(v.revision)&&v.revision>0&&name(v.display_name)&&name(v.product_name)&&Object.hasOwn(colors,v.palette)&&typeof v.phone==='string'&&(v.phone===''||/^\+?[0-9]{7,15}$/.test(v.phone))&&typeof v.email==='string'&&(v.email===''||v.email.length<=120&&/^[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}$/.test(v.email))&&(v.logo_id===null||typeof v.logo_id==='string'&&uuid.test(v.logo_id));}
 function apply(v){if(!validate(v))return false;
  const root=document.documentElement;const page=document.querySelector('main h1')?.textContent?.trim();if(page)document.title=page+' | '+v.product_name;root.dataset.brandPalette=v.palette;
  for(const el of document.querySelectorAll('.topbar .context b')){el.textContent=v.display_name;el.style.overflowWrap='anywhere';}
  for(const el of document.querySelectorAll('.topbar .context .product')){el.textContent=v.product_name;el.style.overflowWrap='anywhere';}
  for(const img of document.querySelectorAll('.topbar .context img')){img.style.objectFit='contain';img.onerror=()=>{img.onerror=null;img.src=window.SoknaRoute?.url('brand-icon.png')||'brand-icon.png';};const url=v.logo_id?'api/brand/logo?id='+v.logo_id:'brand-icon.png';img.src=window.SoknaRoute?.url(url)||url;}
  if(document.getElementById('public-events')){let footer=document.getElementById('brand-contacts');if(!footer){footer=document.createElement('footer');footer.id='brand-contacts';footer.className='panel stack';document.querySelector('main').append(footer);}footer.replaceChildren();if(v.phone||v.email){const heading=document.createElement('b');heading.textContent='ارتباط با برگزارکننده';footer.append(heading);for(const [kind,value] of [['تلفن',v.phone],['ایمیل',v.email]])if(value){const line=document.createElement('p');line.style.overflowWrap='anywhere';const isolated=document.createElement('bdi');isolated.dir='ltr';isolated.textContent=value;line.append(document.createTextNode(kind+': '),isolated);footer.append(line);}}footer.hidden=!(v.phone||v.email);}
  return true;
 }
 async function refresh(){try{const r=await fetch('api/public/brand',{credentials:'same-origin',cache:'no-store'});if(r.ok)apply(await r.json());}catch{/* Preserve the static shell if appearance is not available. */}}
 window.SoknaBrand=Object.freeze({validate,apply,refresh});refresh();
})();

/* Shared feedback semantics; controllers still own the transaction outcome and visibility. */
window.SoknaFeedback=Object.freeze({
 context(el,tone='info'){
  if(!el)return;const role=el.getAttribute('role');if(!role)el.setAttribute('role','status');
  if(!el.hasAttribute('aria-live'))el.setAttribute('aria-live',role==='alert'?'assertive':'polite');
  el.setAttribute('aria-atomic','true');el.dataset.feedbackTone=['info','error','success','warning'].includes(tone)?tone:'info';
 },
 // Focus a short heading/action without hiding it beneath the live sticky shell.
 // Already-visible targets keep their scroll position. This does not change application state.
 focusVisible(el){
  if(!el?.isConnected||el.disabled||el.closest('[hidden],[inert]')||!el.getClientRects().length)return false;
  el.focus({preventScroll:true});const rect=el.getBoundingClientRect();const bar=document.querySelector('.product-admin .topbar');
  const top=bar&&getComputedStyle(bar).position==='sticky'?Math.max(0,bar.getBoundingClientRect().bottom):0;
  if(rect.top<top+8||rect.bottom>innerHeight-8||rect.left<0||rect.right>innerWidth)el.scrollIntoView({block:'center',inline:'nearest',behavior:'instant'});
  return document.activeElement===el;
 }
});

/* Shared product shell; all links are real installed routes. Session capability flags
   control presentation only; authorization remains in the existing server endpoints. */
(()=>{
 const doc=document,body=doc.body;
 const management=window.SoknaRoute?.url('events.html?manage=1')||'events.html?manage=1';
 // The explicit public-to-manager entry is a real document boundary, not a soft route.
 if(!body.classList.contains('product-admin')){const entry=doc.getElementById('manage-entry');if(entry)entry.href=management;return;}
 // Admin link normalization is performed below after the complete route allowlist is known.
 const header=doc.querySelector('.topbar');let main=doc.querySelector('main');if(!header||!main)return;
 const routes=[['events.html','رویدادها','calendar','nav_events'],['registration.html','ثبت‌نام‌ها','ticket','nav_registration'],['staff.html','پذیرش','scan','nav_admission'],['reports.html','گزارش‌ها','chart','nav_reports'],['users.html','کاربران و دسترسی','users','staff_admin'],['brand.html','هویت سامانه','palette','brand_settings'],['maintenance.html','نگهداری','settings','maintenance'],['events-public.html','سایت رویدادها','globe',null]];
 const paths={calendar:'M4 7h16v13H4z M4 10h16 M8 4v5 M16 4v5',ticket:'M4 5h16v5a2 2 0 0 0 0 4v5H4v-5a2 2 0 0 0 0-4z M14 6v3 M14 11v2 M14 15v3',scan:'M4 9V4h5 M15 4h5v5 M20 15v5h-5 M9 20H4v-5 M3 12h18 M9 8v1 M15 16v1',chart:'M4 4v16h16 M8 16v-4 M12 16V8 M16 16V5',users:'M8 11a3 3 0 1 0 0-6 3 3 0 0 0 0 6 M3 20v-3a5 5 0 0 1 10 0v3 M16 5a3 3 0 0 1 0 6 M17 14a4 4 0 0 1 4 4v2',palette:'M12 3a9 9 0 1 0 0 18h1a2 2 0 0 0 1-3.7 1.5 1.5 0 0 1 1-2.8h3a3 3 0 0 0 3-3c0-5-4-8.5-9-8.5z M7 11h.1 M9 7h.1 M14 7h.1 M17 11h.1',settings:'M4 5h16 M4 12h16 M4 19h16 M9 3v4 M15 10v4 M8 17v4',globe:'M12 3a9 9 0 1 0 0 18 9 9 0 0 0 0-18 M3 12h18 M12 3c5 5 5 13 0 18 M12 3c-5 5-5 13 0 18',menu:'M4 6h16 M4 12h16 M4 18h16',close:'M5 5l14 14 M19 5L5 19',arrow:'M15 5l-7 7 7 7',sun:'M12 8a4 4 0 1 0 0 8 4 4 0 0 0 0-8 M12 2v3 M12 19v3 M2 12h3 M19 12h3 M5 5l2 2 M17 17l2 2 M19 5l-2 2 M7 17l-2 2'};
 function icon(key){const svg=doc.createElementNS('http://www.w3.org/2000/svg','svg');svg.setAttribute('viewBox','0 0 24 24');svg.setAttribute('fill','none');svg.setAttribute('stroke','currentColor');svg.setAttribute('stroke-width','1.65');svg.setAttribute('stroke-linecap','round');svg.setAttribute('stroke-linejoin','round');svg.setAttribute('aria-hidden','true');svg.classList.add('shell-icon');const path=doc.createElementNS(svg.namespaceURI,'path');path.setAttribute('d',paths[key]);svg.append(path);return svg;}
 const make=(tag,cls,label)=>{const el=doc.createElement(tag);el.className=cls;if(label)el.textContent=label;return el;};
 let active=window.SoknaRoute?.page||location.pathname.split('/').pop()||'events.html';const side=make('aside','product-sidebar');side.id='product-navigation';side.hidden=true;side.setAttribute('aria-label','منوی سامانه');
 const logo=make('div','product-side-brand');const img=make('img','side-logo');img.src=window.SoknaRoute?.url('brand-icon.png')||'brand-icon.png';img.alt='';const brand=make('div','side-brand-text');const bn=make('b','','رویدادها'),bp=make('small','','مدیریت رویداد');brand.append(bn,bp);logo.append(img,brand);const menuClose=make('button','btn shell-menu-close');menuClose.type='button';menuClose.setAttribute('aria-label','بستن منوی سامانه');menuClose.append(icon('close'));logo.append(menuClose);side.append(logo);
 const nav=make('nav','product-nav');nav.setAttribute('aria-label','ناوبری اصلی');const navItems=[];
 for(const [i,[url,label,key,cap]] of routes.entries()){
  if(i===0||i===4||i===7){const h=make('small','nav-group',i===0?'عملیات':i===4?'مدیریت':'مخاطبان');h.dataset.group=String(i);nav.append(h);}
  const target=url==='events.html'?management:window.SoknaRoute?.url(url)||url;const a=make('a','product-nav-link');a.className='product-nav-link';a.replaceChildren();a.href=target;a.title=label;a.setAttribute('aria-label',label);a.hidden=true;a.append(icon(key),make('span','nav-label',label));if(url===active)a.setAttribute('aria-current','page');nav.append(a);navItems.push({a,cap,url});
 }
 side.append(nav);const footer=make('div','side-bottom');const version=doc.querySelector('meta[name="sokna-product-version"]');if(version){const label=make('small','','نسخه محصول: '),v=doc.createElement('bdi');v.textContent=version.content||'بدون شماره ثبت‌شده';label.append(v);footer.append(label);}side.append(footer);body.prepend(side);
 const toggle=make('button','btn shell-toggle');toggle.type='button';toggle.hidden=true;toggle.setAttribute('aria-controls',side.id);toggle.setAttribute('aria-expanded','false');toggle.setAttribute('aria-label','باز کردن منو');toggle.append(icon('menu'));header.prepend(toggle);
 const scrim=make('button','shell-scrim');scrim.type='button';scrim.tabIndex=-1;scrim.hidden=true;scrim.setAttribute('aria-label','بستن منو');body.prepend(scrim);
 const title=make('div','shell-page-label',main.querySelector('h1')?.textContent||'سامانه');header.append(title);
 // The page title is useful context; a live clock duplicated the device clock.
 const actions=header.querySelector('.actions')||header.appendChild(make('div','actions'));
 const theme=doc.getElementById('theme')||make('button','btn shell-theme');theme.className='btn shell-theme';theme.type='button';theme.replaceChildren(icon('sun'));theme.setAttribute('aria-label','تغییر پوسته');theme.title='تغییر پوسته';actions.prepend(theme);
 const extraLogout=make('button','btn shell-extra-logout','خروج');extraLogout.type='button';extraLogout.hidden=true;extraLogout.id='shell-extra-logout';actions.append(extraLogout);let shellCsrf='';
 extraLogout.onclick=async()=>{if(!shellCsrf||switching||sessionBlocked||!mayLeave())return;const token=shellCsrf;setSwitching(true);lifecycle.dispose();main.hidden=true;session({authenticated:false});try{const r=await fetch('api/logout',{method:'POST',credentials:'same-origin',cache:'no-store',headers:{'Content-Type':'application/json','X-CSRF-Token':token},body:'{}'});const d=await r.json();if(!r.ok||d.authenticated!==false||typeof d.csrf!=='string'||!/^[a-f0-9]{64}$/.test(d.csrf))throw Error();location.replace(management);}catch{setSwitching(false);message('خروج تأیید نشد. برای بررسی نشست به صفحه ورود بروید. ');const a=make('a','btn','بررسی نشست');a.href=management;navMessage.append(a);}};
 const storageKey='sokna-ui-theme:'+location.pathname.replace(/[^/]+$/,'');let preference='system';try{preference=localStorage.getItem(storageKey)||'system';}catch{}
 if(!['system','light','dark'].includes(preference))preference='system';const media=matchMedia('(prefers-color-scheme: dark)');
 function applyTheme(){const effective=preference==='system'?(media.matches?'dark':'light'):preference;doc.documentElement.dataset.theme=effective;const msg={system:'پوسته: تنظیم دستگاه',light:'پوسته: روشن',dark:'پوسته: تاریک'}[preference];theme.setAttribute('aria-label',msg+'؛ تغییر');theme.title=msg;}
 theme.onclick=()=>{preference={system:'light',light:'dark',dark:'system'}[preference];try{localStorage.setItem(storageKey,preference);}catch{}applyTheme();};media.addEventListener?.('change',applyTheme);applyTheme();
 const narrow=matchMedia('(max-width: 1023px)');let open=false,switching=false,sessionBlocked=false,sessionChecking=false;const compactKey=storageKey.replace('theme:','navigation:');try{body.classList.toggle('product-compact',localStorage.getItem(compactKey)==='compact');}catch{}
 function drawerAccess(){header.inert=open;main.inert=open||switching||sessionBlocked;doc.querySelector('.skip-link').inert=open;const msg=doc.querySelector('.shell-navigation-message');if(msg)msg.inert=open;side.inert=sessionBlocked||narrow.matches&&!open;if(open){side.setAttribute('role','dialog');side.setAttribute('aria-modal','true');}else{side.removeAttribute('role');side.removeAttribute('aria-modal');}}
 function close(focus=false){open=false;body.classList.remove('product-menu-open');scrim.hidden=true;toggle.setAttribute('aria-expanded','false');toggle.setAttribute('aria-label',narrow.matches?'باز کردن منو':body.classList.contains('product-compact')?'گسترش منو':'جمع کردن منو');if(!narrow.matches)toggle.setAttribute('aria-expanded',String(!body.classList.contains('product-compact')));drawerAccess();if(focus)toggle.focus();}
 function menu(){if(!narrow.matches){body.classList.toggle('product-compact');try{localStorage.setItem(compactKey,body.classList.contains('product-compact')?'compact':'full');}catch{}toggle.setAttribute('aria-expanded',String(!body.classList.contains('product-compact')));toggle.setAttribute('aria-label',body.classList.contains('product-compact')?'گسترش منو':'جمع کردن منو');return;}if(open){close(true);return;}if(sessionBlocked||switching)return;open=true;body.classList.add('product-menu-open');drawerAccess();scrim.hidden=false;toggle.setAttribute('aria-expanded','true');toggle.setAttribute('aria-label','بستن منو');requestAnimationFrame(()=>{if(open)(side.querySelector('a[aria-current=page]:not([hidden])')||side.querySelector('a:not([hidden])')||menuClose).focus({preventScroll:true});});}
 close();toggle.onclick=menu;menuClose.onclick=scrim.onclick=()=>close(true);narrow.addEventListener?.('change',()=>{const inMenu=side.contains(doc.activeElement);close();if(narrow.matches&&inMenu)restoreNavFocus(toggle);});
 doc.addEventListener('keydown',e=>{if(e.key==='Escape'&&open){e.preventDefault();close(true);}if(e.key==='Tab'&&open){const links=[menuClose,...side.querySelectorAll('a:not([hidden])')].filter(e=>!e.disabled);if(!links.length)return;if(!side.contains(doc.activeElement)){e.preventDefault();links[0].focus();}else if(e.shiftKey&&doc.activeElement===links[0]){e.preventDefault();links.at(-1).focus();}else if(!e.shiftKey&&doc.activeElement===links.at(-1)){e.preventDefault();links[0].focus();}}});
 const syncBrand=()=>{const src=header.querySelector('.context img'),n=header.querySelector('.context b'),pr=header.querySelector('.context .product');if(src&&img.src!==src.src)img.src=src.src;if(n)bn.textContent=n.textContent;if(pr)bp.textContent=pr.textContent;};new MutationObserver(syncBrand).observe(header.querySelector('.context')||header,{attributes:true,childList:true,subtree:true,characterData:true});syncBrand();
 const sessionCaps=[...new Set(routes.map(r=>r[3]).filter(Boolean).concat(['staff_lifecycle','ticket_management','sms_report','sms_poll','payment_poll','provider_settings']))];
 const signature=s=>sessionCaps.map(k=>s[k]===true?'1':s[k]===false?'0':'-').join('');let shellCaps='',shellEventAuthorized=false;const viewStates=new Map();let viewRestore=false;
 function session(s){const auth=s?.authenticated===true,previousOwner=shellCsrf,previousCaps=shellCaps;shellCaps=auth?signature(s):'';shellEventAuthorized=auth&&s.nav_events===true;shellCsrf=auth&&typeof s.csrf==='string'&&/^[a-f0-9]{64}$/.test(s.csrf)?s.csrf:'';extraLogout.hidden=!(shellCsrf&&['brand.html','maintenance.html'].includes(active));body.classList.toggle('product-auth',auth);side.hidden=!auth;toggle.hidden=!auth;for(const {a,cap,url} of navItems)a.hidden=!auth||!!cap&&s[cap]!==true;for(const g of nav.querySelectorAll('.nav-group')){let el=g.nextElementSibling,visible=false;while(el&&!el.classList.contains('nav-group')){if(!el.hidden)visible=true;el=el.nextElementSibling;}g.hidden=!visible;}if(!auth||previousOwner!==shellCsrf||previousCaps!==shellCaps)viewStates.clear();if(viewRestore){viewRestore=false;const saved=viewStates.get(active),cap=routes.find(r=>r[0]===active)?.[3];if(saved&&auth&&shellCsrf&&saved.owner===shellCsrf&&saved.caps===shellCaps&&s[cap]===true)lifecycle.restoreView(saved.value);}if(!auth)close();drawerAccess();}
 // A single, release-bound document for the administrative pages. Only page controllers
 // are remounted; the public site and the independent maintenance gateways remain real links.
 function createLifecycle(){
  const aborter=new AbortController(),cleanups=[],hides=[];let guard=()=> 'busy',disposed=false,mounted=false,readView=()=>null,applyView=()=>{};
  return Object.freeze({get disposing(){return disposed;},
   on(target,type,fn,options={}){target.addEventListener(type,fn,{...options,signal:aborter.signal});if(target===window&&type==='pagehide')hides.push(fn);},
   cleanup(fn){cleanups.push(fn);},view(read,apply){readView=read;applyView=apply;},captureView(){return disposed?null:readView();},restoreView(value){if(!disposed)applyView(value);},guard(fn){guard=fn;mounted=true;},get mounted(){return mounted;},state(){return disposed?'busy':guard();},
   dispose(){disposed=true;aborter.abort();for(const fn of hides)fn();for(const fn of cleanups)fn();hides.length=cleanups.length=0;}
  });
 }
 let lifecycle=createLifecycle();window.SoknaPage=Object.freeze({current:()=>lifecycle});
 function observeLogin(){const login=doc.getElementById('login');if(login){const observer=new MutationObserver(()=>{if(!login.hidden)session({authenticated:false});});observer.observe(login,{attributes:true,attributeFilter:['hidden']});lifecycle.cleanup(()=>observer.disconnect());}}
 observeLogin();
 const stamp=doc.querySelector('meta[name="sokna-ui-release"]')?.content;
 const base=new URL('.',location.href),direct=doc.querySelector('meta[name="sokna-route-mode"]')?.content==='direct';
 const internal=new Set(routes.filter(x=>x[3]).map(x=>x[0]));
 const helpers=new Set(['camera.js','qr-code.js','visual-snapshot.js','ticket-delivery.js','sms-report.js']);
 const styles=new Set(['tokens.css','components.css','staff.css','registration.css','events.css','reports.css']);
 function sameRoot(u){return u.origin===base.origin&&u.pathname.startsWith(base.pathname)&&!u.username&&!u.password;}
 function resource(u){if(!sameRoot(u))return '';const p=u.pathname.slice(base.pathname.length);return direct?(p==='asset.php'&&u.searchParams.getAll('name').length===1?u.searchParams.get('name'):''):p;}
 function destination(url,link=false){
  const raw=new URL(url,location.href);if(!sameRoot(raw))return null;
  const path=raw.pathname.slice(base.pathname.length),literal=internal.has(path),name=literal?path:resource(raw);
  if(!internal.has(name))return null;
  const allowed=direct&&!literal?['name']:[];
  if(name==='events.html'){
   allowed.push('manage');const m=raw.searchParams.getAll('manage');if(m.length>1||m.length===1&&m[0]!=='1'||!m.length&&!link)return null;
  }
  if([...raw.searchParams.keys()].some(k=>!allowed.includes(k)))return null;
  if(raw.hash&&(!['registration.html','reports.html','staff.html'].includes(name)||!/^#event=[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/.test(raw.hash)))return null;
  const canonical=name+(name==='events.html'?'?manage=1':'')+raw.hash;
  const u=new URL(window.SoknaRoute?.url(canonical)||canonical,base);return {u,name};
 }
 function normalizeManagement(root){for(const a of root.querySelectorAll('a[href]')){const raw=a.getAttribute('href');if(!raw||raw.startsWith('#')||a.hasAttribute('download'))continue;const d=destination(a.href,true);if(d)a.href=d.u.href;}}
 normalizeManagement(doc);
 const commonStyles=new Set(['tokens.css','components.css']);
 const loadedHelpers=new Set([...doc.querySelectorAll('script[src]')].map(e=>resource(new URL(e.src,location.href))).filter(n=>helpers.has(n)));
 let committedUrl=location.href,index=0,restoring=false;
 const scrolls=new Map();const key='soknaAdminNav',documentId=crypto.randomUUID?.()||String(Date.now())+Math.random();
 const navMessage=make('p','shell-navigation-message');navMessage.hidden=true;navMessage.setAttribute('role','status');navMessage.setAttribute('aria-live','polite');header.after(navMessage);
 function message(s){navMessage.textContent=s;navMessage.hidden=!s;}
 function guardState(){try{return lifecycle.state();}catch{return 'busy';}}
 function mayLeave(ask=true){const state=guardState();if(state==='ready')return true;if(state==='draft'){if(ask)return window.confirm('تغییرات ذخیره نشده‌اند. از این صفحه خارج می‌شوید؟');return true;}close(true);message(state==='pending'?'ابتدا نتیجه درخواست قبلی را در همین صفحه تعیین تکلیف کنید.':'عملیات جاری هنوز تمام نشده است.');return false;}
 function setSwitching(v){switching=v;body.classList.toggle('product-switching',v);actions.inert=v||sessionBlocked;header.setAttribute('aria-busy',String(v||sessionBlocked));if(v)close();else drawerAccess();}
 function setActive(name){active=name;for(const {a,url} of navItems){if(url===name)a.setAttribute('aria-current','page');else a.removeAttribute('aria-current');}title.textContent=main.querySelector('h1')?.textContent||'سامانه';}
 function checkedAsset(raw,from,allowed){const u=new URL(raw,from),name=resource(u),keys=direct?['name','sokna_release']:['sokna_release'];if(!allowed.has(name)||u.hash||u.searchParams.getAll('sokna_release').length!==1||u.searchParams.get('sokna_release')!==stamp||[...u.searchParams.keys()].some(k=>!keys.includes(k)))throw Error('asset identity');return {name,url:u.href};}
 function loadScript(asset){return new Promise((ok,no)=>{const s=doc.createElement('script');s.src=asset.url;s.async=false;const timer=setTimeout(()=>{s.remove();no(Error('script timeout'));},15000);s.onload=()=>{clearTimeout(timer);ok();};s.onerror=()=>{clearTimeout(timer);s.remove();no(Error('script load'));};doc.head.append(s);});}
 function loadStyle(asset,staged){return new Promise((ok,no)=>{const link=doc.createElement('link');link.rel='stylesheet';link.href=asset.url;link.media='not all';staged.push(link);const timer=setTimeout(()=>{link.remove();no(Error('style timeout'));},12000);link.onload=()=>{clearTimeout(timer);ok();};link.onerror=()=>{clearTimeout(timer);link.remove();no(Error('style load'));};doc.head.append(link);});}
 function historyMark(){return {documentId,index};}
 function restoreHistory(target){if(Number.isSafeInteger(target)&&target!==index){restoring=true;history.go(index-target);}else history.replaceState({...history.state,[key]:historyMark()},'',committedUrl);}
 function restoreNavFocus(origin){const candidate=origin&&side.contains(origin)&&narrow.matches?toggle:origin;if(candidate?.isConnected&&!candidate.closest('[hidden],[inert]')&&candidate.getClientRects().length)candidate.focus({preventScroll:true});else main.focus({preventScroll:true});}
 async function navigate(dest,{pop=false,targetIndex=null,origin=null}={}){
  if(switching||restoring||sessionBlocked){if(pop)restoreHistory(targetIndex);return;}
  if(dest.u.href===committedUrl&&!pop){close();message('');restoreNavFocus(origin);return;}
  if(!mayLeave()){if(pop)restoreHistory(targetIndex);return;}
  scrolls.set(index,window.scrollY);const view=lifecycle.captureView();if(view!==null&&shellCsrf)viewStates.set(active,{owner:shellCsrf,caps:shellCaps,value:view});message('در حال دریافت صفحه…');setSwitching(true);let committed=false;const staged=[];const aborter=new AbortController();const timeout=setTimeout(()=>aborter.abort(),15000);
  try{
   const response=await fetch(dest.u.href,{credentials:'same-origin',cache:'no-store',redirect:'error',signal:aborter.signal});
   if(!response.ok||response.headers.get('X-Sokna-UI-Release')!==stamp||!response.headers.get('Content-Type')?.startsWith('text/html'))throw Error('page identity');
   const parsed=new DOMParser().parseFromString(await response.text(),'text/html');
   const nextMain=parsed.querySelector('main#main-content'),nextActions=parsed.querySelector('.topbar .actions'),referrer=parsed.querySelector('meta[name="referrer"]')?.content;
   if(referrer!==(dest.name==='maintenance.html'?'same-origin':'no-referrer'))throw Error('referrer contract');
   if(parsed.querySelector('meta[name="sokna-ui-release"]')?.content!==stamp||!parsed.body.classList.contains('product-admin')||!nextMain||!nextActions||parsed.querySelectorAll('main').length!==1)throw Error('page structure');
   const css=[...parsed.querySelectorAll('link[rel="stylesheet"]')].map(e=>checkedAsset(e.getAttribute('href'),dest.u,styles));
   if(css[0]?.name!=='tokens.css'||css[1]?.name!=='components.css'||new Set(css.map(a=>a.name)).size!==css.length)throw Error('stylesheet contract');
   const controller=dest.name.replace(/\.html$/,'.js'),allowed=new Set([...helpers,'brand-display.js',controller]);
   const scripts=[...parsed.querySelectorAll('script')].filter(e=>e.getAttribute('src')!=='release-guard.js').map(e=>checkedAsset(e.getAttribute('src'),dest.u,allowed));
   if(scripts[0]?.name!=='brand-display.js'||scripts.at(-1)?.name!==controller||new Set(scripts.map(a=>a.name)).size!==scripts.length)throw Error('controller contract');
   await Promise.all(css.filter(a=>!commonStyles.has(a.name)).map(a=>loadStyle(a,staged)));
   for(const a of scripts)if(helpers.has(a.name)&&!loadedHelpers.has(a.name)){await loadScript(a);loadedHelpers.add(a.name);}
   if(location.href!==(pop?dest.u.href:committedUrl)||restoring||!mayLeave(false))throw Error('page busy');
   const oldMain=main;
   // Dispose while old nodes still exist. Nothing from the old controller is retained.
   committed=true;lifecycle.dispose();
   for(const el of doc.querySelectorAll('link[rel="stylesheet"]'))if(!staged.includes(el)&&!commonStyles.has(resource(new URL(el.href,location.href))))el.remove();
   for(const link of staged)link.media='all';
   const previousScripts=[...doc.querySelectorAll('script[src]')].filter(e=>internal.has(resource(new URL(e.src,location.href)).replace(/\.js$/,'.html')));for(const s of previousScripts)s.remove();
   const newMain=doc.importNode(nextMain,true);newMain.inert=true;oldMain.replaceWith(newMain);main=newMain;
   for(const el of [...actions.children])if(el!==theme&&el!==extraLogout)el.remove();
   extraLogout.hidden=true;for(const el of [...nextActions.children])if(el.id!=='theme')actions.append(doc.importNode(el,true));
   // Native POST downloads require the destination's original same-origin policy.
   // Preserve the more restrictive no-referrer policy on all other admin pages.
   doc.querySelector('meta[name="referrer"]').content=referrer;
   // Keep literal fallback links for direct access; normalize the public/management boundary.
   normalizeManagement(actions);normalizeManagement(main);
   if(pop)index=targetIndex;else{index++;history.pushState({[key]:historyMark()},'',dest.u.href);for(const n of scrolls.keys())if(n>=index)scrolls.delete(n);}
   committedUrl=location.href;doc.title=parsed.title;setActive(dest.name);
   lifecycle=createLifecycle();viewRestore=true;observeLogin();window.SoknaInput?.mount(lifecycle);
   await loadScript(scripts.at(-1));if(!lifecycle.mounted)throw Error('controller mount');
   // Controller boot obtains and validates a new server session, then reads its own data.
   // Keep the frame stable; the new controller's existing busy lock protects its actions.
   setSwitching(false);message('');committedUrl=location.href;window.scrollTo(0,pop?(scrolls.get(index)||0):0);main.focus({preventScroll:true});
   void window.SoknaBrand?.refresh();
  }catch(err){
   if(committed){location.replace(dest.u.href);return;}
   for(const link of staged)link.remove();setSwitching(false);if(pop)restoreHistory(targetIndex);message('دریافت صفحه کامل نشد. دوباره انتخاب کنید؛ اطلاعات فعلی محفوظ است.');restoreNavFocus(origin);
  }finally{clearTimeout(timeout);}
 }
 function rememberRoute(){if(!switching)committedUrl=location.href;}
 // The events controller already verifies its own session on foreground return, including
 // its durable pending-write ledger. Other pages need the same identity boundary.
 // Never treat a failed read as logout or retry a mutation; retain the current draft behind
 // the read-only verification state. A changed identity must not inherit the previous DOM.
 const sessionDialog=make('dialog','shell-session-dialog');sessionDialog.id='shell-session-check';sessionDialog.setAttribute('aria-labelledby','shell-session-title');
 const sessionTitle=make('h2','','بررسی نشست');sessionTitle.id='shell-session-title';sessionTitle.tabIndex=-1;const sessionNote=make('p','muted');sessionNote.setAttribute('role','status');const sessionRetry=make('button','btn primary','بررسی دوباره نشست');sessionRetry.type='button';sessionRetry.id='shell-session-retry';sessionRetry.hidden=true;sessionRetry.onclick=()=>void verifyForeground();sessionDialog.append(sessionTitle,sessionNote,sessionRetry);sessionDialog.addEventListener('cancel',e=>e.preventDefault());body.append(sessionDialog);let returnFocus=null;
 function sessionShield(on){if(on&&!sessionBlocked)returnFocus=doc.activeElement;sessionBlocked=on;body.classList.toggle('product-session-check',on);if(on)close();actions.inert=on||switching;toggle.disabled=on;header.setAttribute('aria-busy',String(on||switching));drawerAccess();if(on){if(!sessionDialog.open)sessionDialog.showModal();sessionTitle.focus();}else{if(sessionDialog.open)sessionDialog.close();restoreNavFocus(returnFocus);returnFocus=null;}}
 async function verifyForeground(){
  if(doc.hidden||switching||sessionChecking||!shellCsrf||(active==='events.html'&&shellEventAuthorized))return;
  const owner=shellCsrf,caps=shellCaps,page=lifecycle;sessionChecking=true;sessionRetry.hidden=true;sessionNote.textContent='در حال بررسی نشست…';sessionShield(true);
  const aborter=new AbortController(),timeout=setTimeout(()=>aborter.abort(),10000);
  try{
   const r=await fetch('api/session',{credentials:'same-origin',cache:'no-store',signal:aborter.signal});if(!r.ok)throw Error('session');const v=await r.json();
   if(typeof v.authenticated!=='boolean'||typeof v.csrf!=='string'||!/^[a-f0-9]{64}$/.test(v.csrf))throw Error('session');
   if(page!==lifecycle||owner!==shellCsrf){sessionShield(false);return;}
   if(!v.authenticated||v.csrf!==owner||signature(v)!==caps){
    // Do not infer the result of an in-flight write. Existing server receipt/fence and
    // sessionStorage records remain authoritative; discard only the old account's DOM.
    main.hidden=true;try{lifecycle.dispose();session({authenticated:false});}finally{location.replace(management);}return;
   }
   sessionShield(false);
  }catch{if(page!==lifecycle||owner!==shellCsrf){sessionShield(false);return;}sessionNote.textContent='نشست قابل تأیید نیست. برای ادامه، ارتباط را دوباره بررسی کنید.';sessionRetry.hidden=false;sessionRetry.focus();}
  finally{clearTimeout(timeout);sessionChecking=false;}
 }
 doc.addEventListener('visibilitychange',()=>{if(!doc.hidden)void verifyForeground();});
 // Only signed installed pages activate soft navigation. Non-installed/legacy static
 // pages and independent control gateways retain their ordinary browser semantics.
 if(stamp&&destination(location.href)){
  history.replaceState({...history.state,[key]:historyMark()},'',destination(location.href).u.href);committedUrl=location.href;history.scrollRestoration='manual';
  doc.addEventListener('click',e=>{if(e.defaultPrevented||e.button!==0||e.ctrlKey||e.metaKey||e.shiftKey||e.altKey)return;const a=e.target.closest?.('a[href]');if(!a||a.hasAttribute('download')||a.target&&a.target!=='_self')return;if(a.getAttribute('href')==='#main-content'){e.preventDefault();main.focus();return;}const dest=destination(a.href,true);if(!dest||!body.classList.contains('product-auth'))return;e.preventDefault();void navigate(dest,{origin:a});});
  window.addEventListener('popstate',e=>{if(restoring){restoring=false;return;}const dest=destination(location.href),mark=e.state?.[key];if(!dest||mark?.documentId!==documentId||!Number.isSafeInteger(mark.index)){location.reload();return;}void navigate(dest,{pop:true,targetIndex:mark.index});});
 }
 window.addEventListener('pagehide',e=>{if(e.persisted){main.inert=true;main.hidden=true;}});
 window.addEventListener('pageshow',e=>{if(e.persisted)location.reload();});
 window.SoknaShell=Object.freeze({session,rememberRoute});
})();

// Shared seating projection for both registration channels. The map is a view of
// server inventory, never an allocator; every write is rechecked under event lock.
window.SoknaSeats=(()=>{
 const fmt=n=>n.toLocaleString('fa-IR'), money=v=>{const n=BigInt(v);return fmt(n/10n)+' تومان'+(n%10n?' و '+fmt(n%10n)+' ریال':'');};
 function labels(rows){return Array.isArray(rows)?rows.map(r=>typeof r.label==='string'&&Number.isSafeInteger(r.quantity)&&r.quantity>0?r.label+(r.quantity>1?' × '+fmt(r.quantity):''):'').filter(Boolean).join('، '):'';}
 function el(tag,cls='',txt=''){const e=document.createElement(tag);e.className=cls;e.textContent=txt;return e;}
 function mount(root,data,{max=10,onChange=()=>{},readonly=false,initial=[]}={}){
  if(!data||!data.layout||!Array.isArray(data.layout.sections)||!Array.isArray(data.layout.markers)||!data.places)throw Error('seat map');
  const selected=new Map(initial.map(r=>[r.place,r.quantity])),places=data.places,levels=[...new Set(data.layout.sections.map(s=>s.level))],title=el('h3','','انتخاب جایگاه · '+data.name),bar=el('div','seat-toolbar'),viewport=el('div','seat-viewport'),board=el('div','seat-board'),summary=el('div','seat-summary stack'),status=el('p','muted');
  const floor=el('select');floor.setAttribute('aria-label','طبقه');for(const l of levels)floor.append(new Option(l,l));const zoom=el('select');zoom.setAttribute('aria-label','بزرگ‌نمایی نقشه');for(const [v,t] of [[36,'کوچک'],[48,'معمولی'],[64,'بزرگ']])zoom.append(new Option(t,v));zoom.value='48';
  const group=el('select');group.setAttribute('aria-label','تعداد صندلی کنار هم');for(let i=1;i<=Math.min(max,10);i++)group.append(new Option(fmt(i)+(i===1?' صندلی':' کنار هم'),i));group.value=String(Math.min(max,2));const suggest=el('button','btn','پیشنهاد بهترین / کنار هم'),clear=el('button','btn','پاک کردن انتخاب');suggest.type=clear.type='button';bar.append(floor,zoom);if(!readonly)bar.append(group,suggest,clear);
  const legend=el('div','seat-legend');for(const [c,t] of [['free','آزاد'],['chosen','انتخاب شما'],['held','رزرو/در بررسی'],['sold','فروخته‌شده'],['blocked','غیرقابل فروش']])legend.append(el('span','seat-key '+c,t));viewport.tabIndex=0;viewport.setAttribute('aria-label','نقشه سالن؛ برای حرکت در نقشه اسکرول کنید');viewport.append(board);root.replaceChildren(title,bar,legend,viewport,summary,status);root.hidden=false;
  const qty=()=>[...selected.values()].reduce((a,b)=>a+b,0),gross=()=>[...selected].reduce((a,[k,n])=>a+BigInt(places[k].price_irr)*BigInt(n),0n),selection=()=>[...selected].map(([place,quantity])=>({place,quantity}));
  function update(notify=true){summary.replaceChildren();if(!readonly){summary.append(el('strong','',fmt(qty())+' نفر · '+money(gross())));for(const [k,n] of selected)summary.append(el('span','',places[k].label+' × '+fmt(n)+' · '+money(BigInt(places[k].price_irr)*BigInt(n))));if(!qty())summary.append(el('small','muted','صندلی آزاد یا جایگاه بدون شماره را انتخاب کنید.'));}if(notify)onChange();}
  function pick(k,n){const p=places[k];if(readonly||!p||!Number.isInteger(n)||n<0||n>p.remaining||qty()-(selected.get(k)||0)+n>max)return;const used=[...selected].reduce((a,[id,q])=>a+(id!==k&&places[id].type===p.type?q:0),0);if(p.quota_remaining!==null&&p.quota_remaining!==undefined&&used+n>p.quota_remaining)return; const focused=document.activeElement?.dataset?.place===k;n?selected.set(k,n):selected.delete(k);render();update();if(focused)board.querySelector('[data-place="'+CSS.escape(k)+'"]')?.focus({preventScroll:true});}
  function render(){board.replaceChildren();let right=1,bottom=1;const cell=Number(zoom.value);board.style.setProperty('--seat-cell',cell+'px');const pos=(e,x,y,w=1,h=1)=>{e.style.gridColumn=(x+1)+' / span '+w;e.style.gridRow=(y+1)+' / span '+h;right=Math.max(right,x+w);bottom=Math.max(bottom,y+h);board.append(e);};
   for(const m of data.layout.markers.filter(m=>m.level===floor.value))pos(el('div','seat-marker',m.label),m.x,m.y,m.width,m.height);
   for(const s of data.layout.sections.filter(s=>s.level===floor.value)){
    if(s.kind==='general'){const k='section:'+s.id,p=places[k],n=selected.get(k)||0,z=el('div','seat-zone stack');z.append(el('b','',s.name),el('small','',fmt(p.remaining)+' آزاد · '+money(p.price_irr)));if(readonly)z.append(el('small','',fmt(p.sold)+' قطعی · '+fmt(p.occupied-p.sold)+' موقت/در بررسی'));if(!readonly){const a=el('div','seat-toolbar'),minus=el('button','btn','−'),plus=el('button','btn','+');minus.type=plus.type='button';minus.setAttribute('aria-label','کاهش '+s.name);plus.setAttribute('aria-label','افزایش '+s.name);minus.onclick=()=>pick(k,n-1);plus.onclick=()=>pick(k,n+1);a.append(minus,el('b','',fmt(n)),plus);z.append(a);}pos(z,s.x,s.y,4,2);continue;}
    for(const r of s.rows)for(const t of r.seats){const k='seat:'+t.id,p=places[k],chosen=selected.has(k),state=chosen?'chosen':p.state!=='available'?'blocked':p.remaining?'free':p.sold?'sold':p.occupied?'held':'blocked';const b=el(readonly?'span':'button','seat-place '+state);b.append(el('small','seat-row-label',r.label),el('span','seat-number',t.number));b.title=p.label+' · '+money(p.price_irr);b.setAttribute('aria-label',b.title+' · '+({chosen:'انتخاب شده',free:'آزاد',sold:'فروخته‌شده',held:'رزرو یا در بررسی',blocked:'غیرقابل فروش'}[state]));if(!readonly){b.type='button';b.dataset.place=k;b.setAttribute('aria-pressed',String(chosen));b.setAttribute('aria-disabled',String(!p.remaining&&!chosen));b.onclick=()=>pick(k,chosen?0:1);}pos(b,r.x+t.offset,r.y);}
   }board.style.gridTemplateColumns=`repeat(${right},var(--seat-cell))`;board.style.gridTemplateRows=`repeat(${bottom},var(--seat-cell))`;}
  floor.onchange=()=>{render();viewport.scrollTo(0,0);};zoom.onchange=()=>{const old=Number(board.style.getPropertyValue('--seat-cell').replace('px',''))||48,next=Number(zoom.value),cx=(viewport.scrollLeft+viewport.clientWidth/2)/(old+4),cy=(viewport.scrollTop+viewport.clientHeight/2)/(old+4);render();viewport.scrollTo({left:Math.max(0,cx*(next+4)-viewport.clientWidth/2),top:Math.max(0,cy*(next+4)-viewport.clientHeight/2)});};clear.onclick=()=>{selected.clear();render();update();};suggest.onclick=()=>{const n=Number(group.value),stage=data.layout.markers.find(m=>m.level===floor.value&&m.kind==='stage'),candidates=[];for(const s of data.layout.sections.filter(s=>s.level===floor.value&&s.kind==='seated'))for(const r of s.rows){const sorted=[...r.seats].sort((a,b)=>a.offset-b.offset);for(let i=0;i+n<=sorted.length;i++){const c=sorted.slice(i,i+n);const used=new Map();for(const t of c){const p=places['seat:'+t.id];used.set(p.type,(used.get(p.type)||0)+1);}if(c.every((t,j)=>{const p=places['seat:'+t.id];return p.remaining>0&&(p.quota_remaining==null||used.get(p.type)<=p.quota_remaining)&&(!j||t.offset===c[j-1].offset+1);})){const x=r.x+(c[0].offset+c.at(-1).offset)/2;const score=stage?Math.abs(r.y-stage.y)*2+Math.abs(x-(stage.x+(stage.width-1)/2)):r.y*2+Math.abs(x-(r.x+(sorted[0].offset+sorted.at(-1).offset)/2));candidates.push({c,score});}}}candidates.sort((a,b)=>a.score-b.score);if(!candidates.length){status.textContent='در این طبقه صندلی کنار هم کافی پیدا نشد.';return;}selected.clear();for(const t of candidates[0].c)selected.set('seat:'+t.id,1);render();update();board.querySelector('[data-place="'+CSS.escape('seat:'+candidates[0].c[0].id)+'"]')?.scrollIntoView({block:'nearest',inline:'nearest'});status.textContent=stage?'پیشنهاد کنار هم با اولویت نزدیکی به مرکز صحنه؛ دید واقعی تضمین نمی‌شود. قیمت نهایی با سرور بررسی می‌شود.':'پیشنهاد کنار هم با اولویت ردیف جلو و مرکز؛ قیمت نهایی با سرور بررسی می‌شود.';};render();update(false);
  return {selection,qty,gross,labels:()=>labels(selection().map(x=>({label:places[x.place].label,quantity:x.quantity}))),lines:()=>selection().map(x=>({price:BigInt(places[x.place].price_irr),quantity:x.quantity})),clear:()=>{selected.clear();render();update();}};
 }
 return {mount,labels};
})();

/* Shared, bounded controls; the original field and existing validators stay authoritative. */
(()=>{
 const doc=document,fa=n=>n.toLocaleString('fa-IR',{useGrouping:false}),digits=s=>String(s).replace(/[۰-۹٠-٩]/g,c=>String('۰۱۲۳۴۵۶۷۸۹٠١٢٣٤٥٦٧٨٩'.indexOf(c)%10));
 const times=new WeakMap();
 function mount(lifecycle){
 const counts={capacity:[1,100000],quantity:[1,100000],qty:[1,100000],'customer-quantity':[1,10],'tariff-quota':[1,100000],'group-min':[0,100000],'gift-paid':[0,100000],'gift-free':[0,100000],'code-limit':[1,100000],'venue-section-cap':[1,100000],'venue-row-count':[1,40],'venue-seat-count':[1,100]};
 for(const [id,range] of Object.entries(counts)){
  const input=doc.getElementById(id);if(!(input instanceof HTMLInputElement)||input.type==='hidden')continue;const label=doc.querySelector(`label[for="${id}"]`)?.textContent||'تعداد';const box=doc.createElement('div'),minus=doc.createElement('button'),plus=doc.createElement('button');box.className='quantity-control';
  for(const [b,mark,word] of [[minus,'−','کاهش'],[plus,'+','افزایش']]){b.type='button';b.className='btn';b.textContent=mark;b.setAttribute('aria-label',word+' '+label);}
  input.before(box);box.append(minus,input,plus);
  function sync(){box.hidden=input.hidden;for(const b of [minus,plus])b.disabled=input.disabled||input.readOnly||input.hidden;}
  function step(delta){if(input.disabled||input.readOnly||input.hidden)return;const max=Number(input.dataset.countMax||range[1]),min=range[0];if(!Number.isSafeInteger(max)||max<min)return;const raw=digits(input.value.trim()),n=/^\d+$/.test(raw)?Number(raw):min;if(!Number.isSafeInteger(n))return;const next=Math.min(max,Math.max(min,n+delta));if(String(next)===raw)return;input.value=String(next);input.dispatchEvent(new Event('input',{bubbles:true}));input.dispatchEvent(new Event('change',{bubbles:true}));}
  minus.onclick=()=>step(-1);plus.onclick=()=>step(1);const observer=new MutationObserver(sync);observer.observe(input,{attributes:true,attributeFilter:['disabled','readonly','hidden','data-count-max']});lifecycle?.cleanup(()=>observer.disconnect());sync();
 }
 function addTime(input){const box=doc.createElement('div'),hour=doc.createElement('select'),minute=doc.createElement('select');box.className='time-control';const label=doc.querySelector(`label[for="${input.id}"]`);for(const [el,name,limit] of [[hour,'ساعت',24],[minute,'دقیقه',60]]){el.id=input.id+'-'+(el===hour?'hour':'minute');el.setAttribute('aria-label',(label?.textContent||'زمان')+'، '+name);for(let n=0;n<limit;n++){const opt=new Option(fa(n).padStart(2,'۰'),String(n).padStart(2,'0'));el.add(opt);}const field=doc.createElement('div'),l=doc.createElement('label');l.htmlFor=el.id;l.textContent=name;field.append(l,el);box.append(field);}input.after(box);if(label){label.htmlFor=hour.id;label.textContent=label.textContent.replace('ساعت','زمان');}input.hidden=true;input.required=false;
  function update(){input.value=hour.value+':'+minute.value;input.dispatchEvent(new Event('input',{bubbles:true}));input.dispatchEvent(new Event('change',{bubbles:true}));}hour.onchange=minute.onchange=update;
  function sync(){hour.disabled=minute.disabled=input.disabled;}const observer=new MutationObserver(sync);observer.observe(input,{attributes:true,attributeFilter:['disabled']});lifecycle?.cleanup(()=>observer.disconnect());sync();times.set(input,{hour,minute});if(input.value)setTime(input,input.value);
 }
 for(const input of doc.querySelectorAll('input[type="time"]'))addTime(input);
 }
 function setTime(input,value){const x=times.get(input);if(x&&/^([01]\d|2[0-3]):[0-5]\d$/.test(value)){x.hour.value=value.slice(0,2);x.minute.value=value.slice(3,5);}}
 window.SoknaInput=Object.freeze({setTime,mount});mount(window.SoknaPage?.current());
})();

/* Shared money entry: exact toman input -> canonical integer rial, never floating point. */
window.SoknaMoney=Object.freeze({tomanToRial(value){if(typeof value!=='string')return null;const s=value.trim().replace(/[۰-۹٠-٩]/g,c=>String('۰۱۲۳۴۵۶۷۸۹٠١٢٣٤٥٦٧٨٩'.indexOf(c)%10)).replace('٫','.');if(!/^(0|[1-9][0-9]{0,16})(?:\.[0-9])?$/.test(s))return null;const [a,b='0']=s.split('.'),n=BigInt(a)*10n+BigInt(b);return n<=100000000000000000n?String(n):null;}});

// An event shortcut carries selection only, never authorization or customer/ticket data.
window.SoknaEventContext=Object.freeze({
 requested(){return /^#event=([a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12})$/.exec(location.hash)?.[1]||'';},
 url(page,id){if(!['registration.html','reports.html','staff.html'].includes(page)||!(/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/.test(id)))throw Error('event shortcut');return (window.SoknaRoute?.url(page)||page)+'#event='+id;},
 remember(id){if(id&&!/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/.test(id))return;history.replaceState(history.state,'',location.pathname+location.search+(id?'#event='+id:''));window.SoknaShell?.rememberRoute?.();}
});
