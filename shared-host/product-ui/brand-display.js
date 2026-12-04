'use strict';
(()=>{
 const colors={teal:['#0f6b66','#0a5954','#063f3c','#eaf6f4'],navy:['#24527a','#1a4165','#142f4d','#eaf1f8'],plum:['#80456e','#683557','#502840','#f6ebf3'],charcoal:['#45505e','#36404c','#232d38','#eef1f4']};
 const uuid=/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/;
 function name(v){return typeof v==='string'&&v.length>0&&[...v].length<=120&&!/[\x00-\x1f\x7f]/.test(v);}
 function validate(v){return v&&Number.isSafeInteger(v.revision)&&v.revision>0&&name(v.display_name)&&name(v.product_name)&&Object.hasOwn(colors,v.palette)&&typeof v.phone==='string'&&(v.phone===''||/^\+?[0-9]{7,15}$/.test(v.phone))&&typeof v.email==='string'&&(v.email===''||v.email.length<=120&&/^[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}$/.test(v.email))&&(v.logo_id===null||typeof v.logo_id==='string'&&uuid.test(v.logo_id));}
 function apply(v){if(!validate(v))return false;
  const root=document.documentElement;const page=document.querySelector('main h1')?.textContent?.trim();if(page)document.title=page+' | '+v.product_name;const [main,hover,strong,soft]=colors[v.palette];
  for(const [k,val] of Object.entries({'--sc-brand':main,'--sc-brand-hover':hover,'--sc-brand-strong':strong,'--sc-brand-soft':soft}))root.style.setProperty(k,val);
  for(const el of document.querySelectorAll('.topbar .context b')){el.textContent=v.display_name;el.style.overflowWrap='anywhere';}
  for(const el of document.querySelectorAll('.topbar .context .product')){el.textContent=v.product_name;el.style.overflowWrap='anywhere';}
  for(const img of document.querySelectorAll('.topbar .context img')){img.style.objectFit='contain';img.onerror=()=>{img.onerror=null;img.src='brand-icon.png';};img.src=v.logo_id?'api/brand/logo?id='+v.logo_id:'brand-icon.png';}
  if(document.getElementById('public-events')){let footer=document.getElementById('brand-contacts');if(!footer){footer=document.createElement('footer');footer.id='brand-contacts';footer.className='panel stack';document.querySelector('main').append(footer);}footer.replaceChildren();if(v.phone||v.email){const heading=document.createElement('b');heading.textContent='ارتباط با برگزارکننده';footer.append(heading);for(const [kind,value] of [['تلفن',v.phone],['ایمیل',v.email]])if(value){const line=document.createElement('p');line.style.overflowWrap='anywhere';line.textContent=kind+': '+value;footer.append(line);}}footer.hidden=!(v.phone||v.email);}
  return true;
 }
 async function refresh(){try{const r=await fetch('api/public/brand',{credentials:'same-origin',cache:'no-store'});if(r.ok)apply(await r.json());}catch{/* Preserve the static shell if appearance is not available. */}}
 window.SoknaBrand=Object.freeze({validate,apply,refresh});refresh();
})();

/* Shared product shell; all links are real installed routes. Session capability flags
   control presentation only; authorization remains in the existing server endpoints. */
(()=>{
 const doc=document,body=doc.body;if(!body.classList.contains('product-admin'))return;
 const header=doc.querySelector('.topbar'),main=doc.querySelector('main');if(!header||!main)return;
 const routes=[['events.html','رویدادها','calendar','nav_events'],['registration.html','ثبت‌نام‌ها','ticket','nav_registration'],['staff.html','پذیرش','scan','nav_admission'],['reports.html','گزارش‌ها','chart','nav_reports'],['users.html','کاربران و دسترسی','users','staff_admin'],['brand.html','هویت سامانه','palette','brand_settings'],['maintenance.html','نگهداری','settings','maintenance'],['events-public.html','سایت رویدادها','globe',null]];
 const paths={calendar:'M4 7h16v13H4z M4 10h16 M8 4v5 M16 4v5',ticket:'M4 5h16v5a2 2 0 0 0 0 4v5H4v-5a2 2 0 0 0 0-4z M14 6v3 M14 11v2 M14 15v3',scan:'M4 9V4h5 M15 4h5v5 M20 15v5h-5 M9 20H4v-5 M3 12h18 M9 8v1 M15 16v1',chart:'M4 4v16h16 M8 16v-4 M12 16V8 M16 16V5',users:'M8 11a3 3 0 1 0 0-6 3 3 0 0 0 0 6 M3 20v-3a5 5 0 0 1 10 0v3 M16 5a3 3 0 0 1 0 6 M17 14a4 4 0 0 1 4 4v2',palette:'M12 3a9 9 0 1 0 0 18h1a2 2 0 0 0 1-3.7 1.5 1.5 0 0 1 1-2.8h3a3 3 0 0 0 3-3c0-5-4-8.5-9-8.5z M7 11h.1 M9 7h.1 M14 7h.1 M17 11h.1',settings:'M4 5h16 M4 12h16 M4 19h16 M9 3v4 M15 10v4 M8 17v4',globe:'M12 3a9 9 0 1 0 0 18 9 9 0 0 0 0-18 M3 12h18 M12 3c5 5 5 13 0 18 M12 3c-5 5-5 13 0 18',menu:'M4 6h16 M4 12h16 M4 18h16',close:'M5 5l14 14 M19 5L5 19',arrow:'M15 5l-7 7 7 7',sun:'M12 8a4 4 0 1 0 0 8 4 4 0 0 0 0-8 M12 2v3 M12 19v3 M2 12h3 M19 12h3 M5 5l2 2 M17 17l2 2 M19 5l-2 2 M7 17l-2 2'};
 function icon(key){const svg=doc.createElementNS('http://www.w3.org/2000/svg','svg');svg.setAttribute('viewBox','0 0 24 24');svg.setAttribute('fill','none');svg.setAttribute('stroke','currentColor');svg.setAttribute('stroke-width','1.65');svg.setAttribute('stroke-linecap','round');svg.setAttribute('stroke-linejoin','round');svg.setAttribute('aria-hidden','true');svg.classList.add('shell-icon');const path=doc.createElementNS(svg.namespaceURI,'path');path.setAttribute('d',paths[key]);svg.append(path);return svg;}
 const make=(tag,cls,label)=>{const el=doc.createElement(tag);el.className=cls;if(label)el.textContent=label;return el;};
 const active=location.pathname.split('/').pop()||'events.html',side=make('aside','product-sidebar');side.id='product-navigation';side.hidden=true;side.setAttribute('aria-label','منوی سامانه');
 const logo=make('div','product-side-brand');const img=make('img','side-logo');img.src='brand-icon.png';img.alt='';const brand=make('div','side-brand-text');const bn=make('b','','رویدادها'),bp=make('small','','مدیریت رویداد');brand.append(bn,bp);logo.append(img,brand);side.append(logo);
 const nav=make('nav','product-nav');nav.setAttribute('aria-label','ناوبری اصلی');const navItems=[];
 for(const [i,[url,label,key,cap]] of routes.entries()){
  if(i===0||i===4||i===7){const h=make('small','nav-group',i===0?'عملیات':i===4?'مدیریت':'مخاطبان');h.dataset.group=String(i);nav.append(h);}
  const a=header.querySelector('a[href="'+url+'"]')||make('a','product-nav-link');a.className='product-nav-link';a.replaceChildren();a.href=url;a.hidden=true;a.append(icon(key),make('span','nav-label',label));if(url===active)a.setAttribute('aria-current','page');nav.append(a);navItems.push({a,cap,url});
 }
 side.append(nav);const footer=make('div','side-bottom');footer.append(make('small','','سامانه یکپارچه رویدادها'));side.append(footer);body.prepend(side);
 const toggle=make('button','btn shell-toggle');toggle.type='button';toggle.hidden=true;toggle.setAttribute('aria-controls',side.id);toggle.setAttribute('aria-expanded','false');toggle.setAttribute('aria-label','باز کردن منو');toggle.append(icon('menu'));header.prepend(toggle);
 const scrim=make('button','shell-scrim');scrim.type='button';scrim.hidden=true;scrim.setAttribute('aria-label','بستن منو');body.prepend(scrim);
 const title=make('div','shell-page-label',main.querySelector('h1')?.textContent||'سامانه');header.append(title);
 const time=make('span','shell-clock');header.append(time);
 const actions=header.querySelector('.actions')||header.appendChild(make('div','actions'));
 const theme=doc.getElementById('theme')||make('button','btn shell-theme');theme.className='btn shell-theme';theme.type='button';theme.replaceChildren(icon('sun'));theme.setAttribute('aria-label','تغییر پوسته');theme.title='تغییر پوسته';actions.prepend(theme);
 const storageKey='sokna-ui-theme:'+location.pathname.replace(/[^/]+$/,'');let preference='system';try{preference=localStorage.getItem(storageKey)||'system';}catch{}
 if(!['system','light','dark'].includes(preference))preference='system';const media=matchMedia('(prefers-color-scheme: dark)');
 function applyTheme(){const effective=preference==='system'?(media.matches?'dark':'light'):preference;doc.documentElement.dataset.theme=effective;const msg={system:'پوسته: تنظیم دستگاه',light:'پوسته: روشن',dark:'پوسته: تاریک'}[preference];theme.setAttribute('aria-label',msg+'؛ تغییر');theme.title=msg;}
 theme.onclick=()=>{preference={system:'light',light:'dark',dark:'system'}[preference];try{localStorage.setItem(storageKey,preference);}catch{}applyTheme();};media.addEventListener?.('change',applyTheme);applyTheme();
 const narrow=matchMedia('(max-width: 1023px)');let open=false;
 function close(focus=false){open=false;body.classList.remove('product-menu-open');scrim.hidden=true;toggle.setAttribute('aria-expanded','false');toggle.setAttribute('aria-label','باز کردن منو');side.inert=narrow.matches;if(focus)toggle.focus();}
 function menu(){if(!narrow.matches){body.classList.toggle('product-compact');toggle.setAttribute('aria-expanded',String(!body.classList.contains('product-compact')));return;}if(open){close(true);return;}open=true;side.inert=false;body.classList.add('product-menu-open');scrim.hidden=false;toggle.setAttribute('aria-expanded','true');toggle.setAttribute('aria-label','بستن منو');side.querySelector('a:not([hidden])')?.focus();}
 toggle.onclick=menu;scrim.onclick=()=>close(true);narrow.addEventListener?.('change',()=>{close();side.inert=narrow.matches;});
 doc.addEventListener('keydown',e=>{if(e.key==='Escape'&&open){e.preventDefault();close(true);}if(e.key==='Tab'&&open){const links=[...side.querySelectorAll('a:not([hidden])')];if(!links.length)return;if(!side.contains(doc.activeElement)){e.preventDefault();links[0].focus();}else if(e.shiftKey&&doc.activeElement===links[0]){e.preventDefault();links.at(-1).focus();}else if(!e.shiftKey&&doc.activeElement===links.at(-1)){e.preventDefault();links[0].focus();}}});
 const syncBrand=()=>{const src=header.querySelector('.context img'),n=header.querySelector('.context b'),pr=header.querySelector('.context .product');if(src&&img.src!==src.src)img.src=src.src;if(n)bn.textContent=n.textContent;if(pr)bp.textContent=pr.textContent;};new MutationObserver(syncBrand).observe(header.querySelector('.context')||header,{attributes:true,childList:true,subtree:true,characterData:true});syncBrand();
 const dt=new Intl.DateTimeFormat('fa-IR-u-ca-persian',{dateStyle:'medium',timeStyle:'short',timeZone:'Asia/Tehran'});const tick=()=>time.textContent=dt.format(new Date());tick();setInterval(tick,60000);
 function session(s){const auth=s?.authenticated===true;body.classList.toggle('product-auth',auth);side.hidden=!auth;toggle.hidden=!auth;for(const {a,cap,url} of navItems)a.hidden=!auth||!!cap&&!(s[cap]===true||(s[cap]===undefined&&url===active));for(const g of nav.querySelectorAll('.nav-group')){let el=g.nextElementSibling,visible=false;while(el&&!el.classList.contains('nav-group')){if(!el.hidden)visible=true;el=el.nextElementSibling;}g.hidden=!visible;}if(!auth)close();side.inert=narrow.matches&&!open;}
 window.SoknaShell=Object.freeze({session});
 // The existing role-aware login/logout controllers remain authoritative. Hide navigation if a page explicitly loses its session.
 const login=doc.getElementById('login');if(login)new MutationObserver(()=>{if(!login.hidden)session({authenticated:false});}).observe(login,{attributes:true,attributeFilter:['hidden']});
})();
