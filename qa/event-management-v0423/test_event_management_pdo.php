<?php
declare(strict_types=1);
ini_set('zend.exception_ignore_args','1');
require __DIR__.'/test_registration_pdo.php';
require __DIR__.'/../src/EventManagement.php';
use SoknaEvents\{EventManagement,PgEventManagementGateway};
$managementChecks=[];
function mcheck(string $name,bool $ok):void{global $managementChecks;$managementChecks[]=['name'=>$name,'passed'=>$ok];echo $name.' '.($ok?'PASS':'FAIL').PHP_EOL;if(!$ok)throw new RuntimeException($name);}
function mrejected(string $name,string $state,callable $fn):void{try{$fn();}catch(PDOException $ex){mcheck($name,$ex->getCode()===$state);return;}mcheck($name,false);}
try{
 $admin->exec(file_get_contents(__DIR__.'/009_ticket_delivery_boundary.sql'));
 $admin->exec(file_get_contents(__DIR__.'/010_event_management_boundary.sql'));
 $admin->exec("UPDATE users SET enabled=1 WHERE username='qa-staff'");
 $svc=new EventManagement(new PgEventManagementGateway($pdo));
 $id='88888888-8888-4888-8888-888888888888';$other='99999999-9999-4999-8999-999999999999';$day=(new DateTimeImmutable('+2 days',new DateTimeZone('Asia/Tehran')))->format('Y-m-d');
 $draft=['id'=>$id,'version'=>0,'title'=>'QA new event','venue'=>'QA venue','starts_at'=>$day.'T17:00','ends_at'=>$day.'T19:00','capacity'=>4,'price_irr'=>'100000','slug'=>'qa-event-new','summary'=>'<img src=x> synthetic public text'];
 $save=fn(array $body)=>$svc->request($a,'save',$body);
 $act=fn(int $version,string $op)=>$svc->request($a,'action',['id'=>$id,'version'=>$version,'action'=>$op]);
 $item=fn()=>array_values(array_filter($svc->request($a,'list',[])['events'],fn($v)=>$v['id']===$id))[0];
 mcheck('no manager permission no event list',$svc->request($a,'list',[])['events']===[]);
 mrejected('nonmanager cannot create','42501',fn()=>$save($draft));
 query($admin,'INSERT INTO role_permissions VALUES(?,?)',[$role,'events.manage']);
 query($admin,"INSERT INTO users VALUES(?,'installation','qa-other',?,1,now())",[$other,password_hash(bin2hex(random_bytes(32)),PASSWORD_ARGON2ID)]);query($admin,'INSERT INTO user_roles VALUES(?,?)',[$other,$role]);
 mcheck('draft created atomic',$save($draft)===['id'=>$id,'version'=>1]);
 $row=$item();$type=$row['type_id'];mcheck('draft has one price and closed registration',$row['status']==='draft'&&$row['visibility']==='draft'&&$row['registration_status']==='closed'&&$row['type_count']===1&&$row['price_irr']==='100000');
 mcheck('Tehran time and admission boundaries', $row['starts_at']===$draft['starts_at']&&(int)query($admin,'SELECT count(*) FROM events WHERE id=? AND registration_to=starts_at AND admission_from=starts_at AND admission_to=ends_at',[$id])->fetchColumn()===1);
 mcheck('draft not public',$svc->published()['events']===[]);
 mrejected('draft cannot publish','23514',fn()=>$act(1,'publish'));
 mrejected('same create id cannot duplicate','23505',fn()=>$save($draft));
 $duplicate=array_replace($draft,['id'=>'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa']);mrejected('duplicate slug rejected atomically','23505',fn()=>$save($duplicate));
 mcheck('failed create rolled back',(int)query($admin,'SELECT count(*) FROM events WHERE id=?',[$duplicate['id']])->fetchColumn()===0);
 mcheck('other manager no event access',$svc->request($other,'list',[])['events']===[]);
 mrejected('other manager cannot edit','42501',fn()=>$svc->request($other,'save',array_replace($draft,['version'=>1])));
 mrejected('other manager cannot publish','42501',fn()=>$svc->request($other,'action',['id'=>$id,'version'=>1,'action'=>'publish']));
 mcheck('schedule distinct from publication',$act(1,'schedule')['version']===2&&$item()['visibility']==='draft');
 mrejected('stale action denied','23514',fn()=>$act(1,'open'));
 mcheck('publish does not open registration',$act(2,'publish')['version']===3&&$item()['registration_status']==='closed');
 $pub=$svc->published()['events'];$fields=array_keys($pub[0]);sort($fields);mcheck('public exact allowlist no private data',count($pub)===1&&$fields===['ends_at','price_irr','slug','starts_at','summary','title','venue']&&$pub[0]['slug']===$draft['slug']);
 mcheck('explicit open registration',$act(3,'open')['version']===4&&$item()['registration_status']==='open');
 $hold=['event'=>$id,'type'=>$type,'first'=>'QA','last'=>'Fixture','phone'=>null,'source'=>'instagram','quantity'=>2,'key'=>'event-hold-1'];
 $h=$runtime->mutate($s,$s['csrf'],'hold',$hold,1000);mcheck('existing hold uses new event price',$h['status']==='held'&&$h['amount_irr']==='200000');
 $edited=array_replace($draft,['version'=>4,'price_irr'=>'120000','capacity'=>3,'title'=>'QA edited']);
 mrejected('capacity cannot drop below occupied','23514',fn()=>$save(array_replace($edited,['capacity'=>1])));
 mrejected('cannot reschedule occupied event','23514',fn()=>$save(array_replace($edited,['starts_at'=>$day.'T18:00'])));
 mrejected('slug remains immutable','23514',fn()=>$save(array_replace($edited,['slug'=>'new-slug'])));
 mcheck('edit raises version and updates current price',$save($edited)['version']===5&&$item()['price_irr']==='120000'&&$item()['capacity']===3);
 mcheck('previous price snapshot unchanged',(string)query($admin,'SELECT line_total_irr FROM reservation_items WHERE reservation_id=?',[$h['reservation_id']])->fetchColumn()==='200000');
 mrejected('stale edit rejected','23514',fn()=>$save($edited));
 $newHold=array_replace($hold,['quantity'=>1,'key'=>'event-hold-2']);$h2=$runtime->mutate($s,$s['csrf'],'hold',$newHold,1000);mcheck('new hold has updated price',$h2['amount_irr']==='120000');
 mrejected('capacity remains enforced','23514',fn()=>$runtime->mutate($s,$s['csrf'],'hold',array_replace($newHold,['key'=>'event-hold-3']),1000));
 mcheck('close does not remove publication',$act(5,'close')['version']===6&&count($svc->published()['events'])===1);
 mcheck('unpublish removes public projection',$act(6,'unpublish')['version']===7&&$svc->published()['events']===[]);
 mcheck('audit records only successful mutations',(int)query($admin,"SELECT count(*) FROM audit_events WHERE entity_type='event' AND entity_id=?",[$id])->fetchColumn()===7);
 mrejected('runtime direct event read denied','42501',fn()=>$pdo->query('SELECT * FROM events_core.events'));
 mrejected('runtime direct price write denied','42501',fn()=>$pdo->exec('UPDATE events_core.ticket_types SET price_irr=0'));
 $admin->exec("UPDATE users SET enabled=0 WHERE username='qa-staff'");mcheck('disabled manager list denied',$svc->request($a,'list',[])['events']===[]);
 mrejected('disabled manager cannot mutate','42501',fn()=>$act(7,'publish'));
}finally{
 file_put_contents(__DIR__.'/event-management-pdo-results.json',json_encode(['scope'=>'disposable PostgreSQL 001-010, PHP gateway, scoped management, existing reservation commands; not browser/production','checks'=>$managementChecks,'all_pass'=>count($managementChecks)===34&&!in_array(false,array_column($managementChecks,'passed'),true)],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));
 if(count($managementChecks)!==34||in_array(false,array_column($managementChecks,'passed'),true))exit(1);
}
