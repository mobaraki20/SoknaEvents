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
  for(const img of document.querySelectorAll('.topbar .context img')){img.style.objectFit='contain';img.onerror=()=>{img.onerror=null;img.src='/brand-icon.png';};img.src=v.logo_id?'/api/brand/logo?id='+v.logo_id:'/brand-icon.png';}
  if(document.getElementById('public-events')){let footer=document.getElementById('brand-contacts');if(!footer){footer=document.createElement('footer');footer.id='brand-contacts';footer.className='panel stack';document.querySelector('main').append(footer);}footer.replaceChildren();if(v.phone||v.email){const heading=document.createElement('b');heading.textContent='ارتباط با برگزارکننده';footer.append(heading);for(const [kind,value] of [['تلفن',v.phone],['ایمیل',v.email]])if(value){const line=document.createElement('p');line.style.overflowWrap='anywhere';line.textContent=kind+': '+value;footer.append(line);}}footer.hidden=!(v.phone||v.email);}
  return true;
 }
 async function refresh(){try{const r=await fetch('/api/public/brand',{credentials:'same-origin',cache:'no-store'});if(r.ok)apply(await r.json());}catch{/* Preserve the static shell if appearance is not available. */}}
 window.SoknaBrand=Object.freeze({validate,apply,refresh});refresh();
})();
