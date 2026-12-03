'use strict';
(()=>{
 const stamp=document.querySelector('meta[name="sokna-ui-release"]')?.content;
 if(!stamp)return;
 const root=new URL('.',location.href),api=new URL('api/',root).pathname,original=window.fetch.bind(window);
 let stale=false;
 function show(){
  stale=true;
  const render=()=>{
   if(document.getElementById('sokna-reload-required'))return;
   const box=document.createElement('div');box.id='sokna-reload-required';box.setAttribute('role','alert');
   Object.assign(box.style,{position:'fixed',inset:'0 0 auto 0',zIndex:'2147483647',background:'#fff4d6',color:'#302817',padding:'12px',borderBottom:'2px solid #9a6b22',textAlign:'center',direction:'rtl'});
   box.append('نسخهٔ سامانه تغییر کرده است. عملیات این صفحه متوقف شده؛ نتیجهٔ عملیات قبلی را پس از بارگیری بررسی کنید. ');
   const button=document.createElement('button');button.type='button';button.textContent='بارگیری نسخهٔ جاری';button.addEventListener('click',()=>location.reload());box.append(button);document.body.prepend(box);
  };
  if(document.body)render();else document.addEventListener('DOMContentLoaded',render,{once:true});
 }
 window.fetch=async(input,init)=>{
  const url=new URL(input instanceof Request?input.url:input,location.href);
  if(url.origin!==root.origin||!url.pathname.startsWith(api))return original(input,init);
  if(stale)return new Response('{"error":"ui_reload_required"}',{status:409,headers:{'Content-Type':'application/json','X-Sokna-Reload':'required'}});
  const headers=new Headers(init?.headers??(input instanceof Request?input.headers:undefined));headers.set('X-Sokna-UI-Release',stamp);
  const r=await original(input,{...init,headers});
  if(r.headers.get('X-Sokna-Reload')==='required')show();
  return r;
 };
 document.addEventListener('submit',ev=>{
  const form=ev.target;if(!(form instanceof HTMLFormElement))return;
  const dest=new URL(form.action,location.href);
  if(dest.origin!==root.origin||!dest.pathname.startsWith(api))return;
  if(stale){ev.preventDefault();show();return;}
  if(dest.pathname===api+'maintenance/backup'){
   let input=form.querySelector('input[name="ui_release"]');
   if(!input){input=document.createElement('input');input.type='hidden';input.name='ui_release';form.append(input);}input.value=stamp;
  }
 },true);
 async function check(){if(stale)return;try{const r=await original(new URL('release',new URL('api/',root)),{cache:'no-store',headers:{'X-Sokna-UI-Release':stamp}});if(r.headers.get('X-Sokna-Reload')==='required')show();}catch{}}
 window.addEventListener('focus',check);document.addEventListener('visibilitychange',()=>{if(!document.hidden)check();});
 document.addEventListener('DOMContentLoaded',check,{once:true});setInterval(()=>{if(!document.hidden)check();},30000);
})();
