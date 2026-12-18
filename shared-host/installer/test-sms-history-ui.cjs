'use strict';
// Actual renderer with synthetic DOM and read-only responses. No provider or database access.
const assert=require('node:assert/strict'),fs=require('node:fs'),vm=require('node:vm'),path=require('node:path');
let focused=null,frames=[],checks=0;
class Element{constructor(){this.children=[];this.textContent='';this.hidden=false;this.disabled=false;this.isConnected=true;}
 closest(){return this.hidden?this:null;}getClientRects(){return this.hidden?[]:[{}];}
 append(...items){this.children.push(...items);}replaceChildren(...items){this.children=items;}focus(){focused=this;}}
const names=['h2','summary','rows','note','next','first','prev','refresh','close'];const els=Object.fromEntries(names.map(k=>[k,new Element()]));
els.h2.textContent='سوابق پیامک بلیت';els.refresh.textContent='به‌روزرسانی سوابق';
const root=new Element();root.querySelector=s=>els[s==='h2'?s:s.slice(10,-1)];
const box={window:{},document:{createElement:()=>new Element()},requestAnimationFrame:f=>frames.push(f),Intl,Date};
vm.runInNewContext(fs.readFileSync(process.argv[2]||path.join(__dirname,'../product-ui/sms-report.js'),'utf8'),box);
const eq=(a,b)=>assert.equal(JSON.stringify(a),JSON.stringify(b));const check=(label,f)=>{f();checks++;console.log('PASS '+label);};
const id=n=>`00000000-0000-4000-8000-${String(n).padStart(12,'0')}`;
const event=id(500),other=id(501),reservation=id(600),calls=[];
const data=Array.from({length:21},(_,i)=>({id:id(21-i),reservation_id:reservation,state:'accepted',provider:'kavenegar',recipient_mask:'0912*****00',attempt_no:21-i,created_at:'2026-12-09T12:'+String(59-i).padStart(2,'0')+':00Z',checked_at:null,delivered_at:null,review_required:false}));
let fault=null,defer=null;
function response(b){return {event:b.event,reservation:b.reservation,ticket_state:b.reservation===null?null:'active',counts:{attempts:21,requesting:0,accepted:21,sent:0,delivered:0,failed:0,unknown:0,delivered_tickets:0,review:0},rows:b.before?data.slice(20):data.slice(0,20)};}
async function request(b){calls.push({...b});if(defer){const d=defer;defer=null;await d;}if(fault){const f=fault;fault=null;throw f;}return response(b);}
let task=null;const run=f=>{task=f();return task;};const report=box.window.SoknaSmsReport.create(root,request,run);
async function click(k){task=null;await els[k].onclick();await task;while(frames.length)frames.shift()();}
(async()=>{
 await report.open(event,null);
 check('initial first page actual renderer shows 20 and next',()=>{assert.equal(els.rows.children.length,20);assert.equal(els.next.hidden,false);assert.equal(els.first.hidden,true);assert.equal(els.prev.hidden,true);});
 check('visible first-page heading and programmatic focus target',()=>{assert.equal(els.h2.textContent,'سوابق پیامک بلیت · صفحه ۱');assert.equal(els.h2.tabIndex,-1);});
 const first={event,reservation:null,before:null,before_id:null,limit:20},second={...first,before:data[19].created_at,before_id:data[19].id};
 check('initial exact scope and cursor',()=>eq(calls.at(-1),first));
 fault=Error('read outage');await click('next');
 check('second-page failure clears rows and totals, retains first action and exact retry',()=>{eq(calls.at(-1),second);assert.equal(els.rows.children.length,0);assert.equal(els.summary.children.length,0);assert.equal(els.next.hidden,true);assert.equal(els.first.hidden,false);assert.equal(els.prev.hidden,false);assert.equal(els.refresh.textContent,'فقط بازخوانی همین صفحه');});
 check('failed page preserves visible target page number',()=>assert.equal(els.h2.textContent,'سوابق پیامک بلیت · صفحه ۲'));
 check('failed next page moves focus to visible read retry',()=>assert.equal(focused,els.refresh));
 await click('refresh');check('retry reads exactly same second-page coordinates',()=>{eq(calls.at(-1),second);assert.equal(els.rows.children.length,1);assert.equal(els.next.hidden,true);assert.equal(els.refresh.textContent,'به‌روزرسانی همین صفحه');});
 await click('refresh');check('ordinary refresh stays on second page',()=>eq(calls.at(-1),second));
 check('successful retry and refresh keep page two heading',()=>assert.equal(els.h2.textContent,'سوابق پیامک بلیت · صفحه ۲'));

 await click('prev');check('previous returns to exact first cursor and focuses heading',()=>{eq(calls.at(-1),first);assert.equal(els.rows.children.length,20);assert.equal(els.prev.hidden,true);assert.equal(focused,els.h2);});await click('next');check('next after previous returns to exact second cursor',()=>eq(calls.at(-1),second));
 fault=Object.assign(Error('forbidden'),{status:403});await click('refresh');check('permission denial exposes no prior rows or totals',()=>{assert.equal(els.rows.children.length,0);assert.equal(els.summary.children.length,0);assert.equal(els.note.textContent,'مجوز مشاهده سوابق پیامک را ندارید.');});
 await click('first');check('explicit first-page action resets coordinates and label',()=>{eq(calls.at(-1),first);assert.equal(els.refresh.textContent,'به‌روزرسانی سوابق');});
 check('explicit first page focuses current heading and resets label',()=>{assert.equal(focused,els.h2);assert.equal(els.h2.textContent,'سوابق پیامک بلیت · صفحه ۱');});
 await click('next');check('last page focuses visible heading after next button disappears',()=>{assert.equal(els.next.hidden,true);assert.equal(focused,els.h2);assert.equal(els.h2.textContent,'سوابق پیامک بلیت · صفحه ۲');});await click('close');const beforeClose=calls.length;await click('refresh');check('closed scope cannot trigger a request and clears data',()=>{assert.equal(calls.length,beforeClose);assert.equal(root.hidden,true);assert.equal(els.rows.children.length,0);});
 await report.open(other,reservation,'رزرو دیگر');check('new scope starts fresh and never carries prior page cursor',()=>{eq(calls.at(-1),{...first,event:other,reservation});assert.equal(els.refresh.textContent,'به‌روزرسانی سوابق');});
 check('new scope resets heading ordinal and preserves label',()=>assert.equal(els.h2.textContent,'سوابق پیامک بلیت · رزرو دیگر · صفحه ۱'));
 let release;defer=new Promise(r=>release=r);const old=report.open(event,null);await report.open(other,reservation);const count=els.rows.children.length;release();await old;check('late response from old scope ignored',()=>{assert.equal(els.rows.children.length,count);assert.equal(root.hidden,false);eq(calls.at(-1),{...first,event:other,reservation});});
 check('all operations remain reads with scoped cursor and no provider calls',()=>assert.ok(calls.every(b=>Object.keys(b).sort().join(',')==='before,before_id,event,limit,reservation')));
 const openerA=new Element(),openerB=new Element(),elsewhere=new Element();
 const flush=()=>{while(frames.length)frames.shift()();};
 await report.open(event,null,'',openerA);flush();check('explicit open focuses the visible report heading',()=>assert.equal(focused,els.h2));
 let reads=calls.length;await click('close');check('explicit close restores original event opener without reading or retaining rows',()=>{assert.equal(focused,openerA);assert.equal(calls.length,reads);assert.equal(root.hidden,true);assert.equal(els.rows.children.length,0);});
 await report.open(other,reservation,'رزرو دیگر',openerB);flush();await click('close');check('reservation history closes to its own opener',()=>assert.equal(focused,openerB));
 for(const field of ['isConnected','disabled','hidden']){const invalid=new Element();await report.open(event,null,'',invalid);flush();invalid[field]=field==='isConnected'?false:true;elsewhere.focus();await click('close');check('close does not focus '+field+' invalid opener',()=>assert.equal(focused,elsewhere));}
 await report.open(event,null,'',openerA);flush();elsewhere.focus();report.clear();check('external scope clear does not steal focus',()=>assert.equal(focused,elsewhere));
 let finish;defer=new Promise(r=>finish=r);const loading=report.open(event,null,'',openerA);await click('close');finish();await loading;flush();check('late response after close cannot reopen or steal focus',()=>{assert.equal(root.hidden,true);assert.equal(focused,openerA);assert.equal(els.rows.children.length,0);});
 console.log(`SMS_HISTORY_LOCAL_UI_PASS ${checks}`);
})().catch(e=>{console.error(e);process.exitCode=1;});
