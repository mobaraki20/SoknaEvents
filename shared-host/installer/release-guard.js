'use strict';
(()=>{
 const stamp=document.querySelector('meta[name="sokna-ui-release"]')?.content;
 if(!stamp)return;
 const root=new URL('.',location.href),api=new URL('api/',root).pathname,original=window.fetch.bind(window);
 const direct=document.querySelector('meta[name="sokna-route-mode"]')?.content==='direct';
 const apiFile=new URL('api.php',root).pathname,validPath=/^[a-z0-9_-]+(?:\/[a-z0-9_-]+)*$/;
 function route(input){
  if(!direct)return input;
  const u=new URL(input,location.href);if(u.origin!==root.origin||!u.pathname.startsWith(root.pathname))return input;
  const name=u.pathname.slice(root.pathname.length);let entry=null,param=null,value=null;
  if(name.startsWith('api/')&&validPath.test(name.slice(4))){entry='api.php';param='route';value=name.slice(4);}
  else if(/^[a-z0-9-]+\.(?:html|js|css|png)$/.test(name)&&!['install.css','release-guard.js'].includes(name)){entry='asset.php';param='name';value=name;}
  if(!entry)return input;
  const target=new URL(entry,root);target.search=new URLSearchParams([[param,value],...u.searchParams]).toString();target.hash=u.hash;
  if(entry==='asset.php'&&!name.endsWith('.html')&&!target.searchParams.has('sokna_release'))target.searchParams.set('sokna_release',stamp);
  return target.href;
 }
 function apiPath(u){if(u.origin!==root.origin)return null;if(u.pathname.startsWith(api))return u.pathname.slice(api.length);if(direct&&u.pathname===apiFile&&u.searchParams.getAll('route').length===1&&validPath.test(u.searchParams.get('route')))return u.searchParams.get('route');return null;}
 window.SoknaRoute=Object.freeze({url:route,page:document.querySelector('meta[name="sokna-page"]')?.content||location.pathname.split('/').pop()||'events.html'});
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
  if(apiPath(url)===null)return original(input,init);
  if(stale)return new Response('{"error":"ui_reload_required"}',{status:409,headers:{'Content-Type':'application/json','X-Sokna-Reload':'required'}});
  const headers=new Headers(init?.headers??(input instanceof Request?input.headers:undefined));headers.set('X-Sokna-UI-Release',stamp);
  const mapped=route(url.href);const target=mapped===url.href?input:input instanceof Request?new Request(mapped,input):mapped;
  const r=await original(target,{...init,headers});
  if(r.headers.get('X-Sokna-Reload')==='required')show();
  return r;
 };
 document.addEventListener('submit',ev=>{
  const form=ev.target;if(!(form instanceof HTMLFormElement))return;
  const dest=new URL(form.action,location.href),path=apiPath(dest);
  if(path===null)return;
  if(stale){ev.preventDefault();show();return;}
  if(direct)form.action=route(dest.href);
  if(path==='maintenance/backup'){
   let input=form.querySelector('input[name="ui_release"]');
   if(!input){input=document.createElement('input');input.type='hidden';input.name='ui_release';form.append(input);}input.value=stamp;
  }
 },true);
 async function check(){if(stale)return;try{const r=await original(route(new URL('release',new URL('api/',root))),{cache:'no-store',headers:{'X-Sokna-UI-Release':stamp}});if(r.headers.get('X-Sokna-Reload')==='required')show();}catch{}}
 window.addEventListener('focus',check);document.addEventListener('visibilitychange',()=>{if(!document.hidden)check();});
 document.addEventListener('DOMContentLoaded',check,{once:true});setInterval(()=>{if(!document.hidden)check();},30000);
})();
