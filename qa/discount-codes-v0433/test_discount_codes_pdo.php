<?php
declare(strict_types=1);
require __DIR__.'/../src/Runtime.php';require __DIR__.'/../src/Registration.php';require __DIR__.'/../src/EventManagement.php';require __DIR__.'/../src/EventReport.php';require __DIR__.'/../src/ReservationAdjustment.php';
use SoknaEvents\{Runtime,PgGateway,TicketCrypto,PgRegistrationReadGateway,EventManagement,PgEventManagementGateway,EventReport,PgEventReportGateway,ReservationAdjustment,PgReservationAdjustmentGateway};
$dsn=getenv('SOKNA_PDO_DSN');if(getenv('SOKNA_DISPOSABLE_DB')!=='YES'||!is_string($dsn)||!preg_match('/^pgsql:host=127\.0\.0\.1;port=[0-9]+;dbname=sokna_events_qa_[a-z0-9_]+$/D',$dsn))exit(2);
$opts=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false];$admin=new PDO($dsn,'qa','disposable-test-only',$opts);$admin->exec('SET ROLE events_owner;SET search_path=events_core,pg_catalog');$pdo=new PDO($dsn,'events_runtime','disposable-runtime-only',$opts);
$a='11111111-1111-4111-8111-111111111111';$e='22222222-2222-4222-8222-222222222222';$t='33333333-3333-4333-8333-333333333333';$role='44444444-4444-4444-8444-444444444444';
$runtime=new Runtime(new PgGateway($pdo),new TicketCrypto(random_bytes(32),'qa-v2'),password_hash(bin2hex(random_bytes(32)),PASSWORD_ARGON2ID));$s=$runtime->login('qa-staff','disposable-staff-only',1000);$manage=new EventManagement(new PgEventManagementGateway($pdo));$reg=new PgRegistrationReadGateway($pdo);$report=new EventReport(new PgEventReportGateway($pdo));$checks=[];
function c(string $name,bool $v):void{global $checks;$checks[]=['name'=>$name,'passed'=>$v];echo "$name ".($v?'PASS':'FAIL').PHP_EOL;if(!$v)throw new RuntimeException($name);}
function reject(string $name,string $state,callable $fn):void{try{$fn();}catch(PDOException $ex){c($name,$ex->getCode()===$state);return;}c($name,false);}
function q(PDO $p,string $sql,array $args=[]):PDOStatement{$st=$p->prepare($sql);$st->execute($args);return $st;}
try{
 $body=fn($n,$qty,$code)=>['event'=>$e,'type'=>$t,'first'=>'QA','last'=>'Fixture','phone'=>null,'source'=>'instagram','quantity'=>$qty,'key'=>sprintf('%032x',$n),'code'=>$code];
 $hold=fn($b)=>$runtime->mutate($s,$s['csrf'],'code_hold',$b,1000);
 $expiry=q($admin,"SELECT to_char((now()+interval '12 hours') AT TIME ZONE 'Asia/Tehran','YYYY-MM-DD\"T\"HH24:MI')")->fetchColumn();
 $create=fn($v,$code,$kind,$value,$max)=>$manage->request($a,'action',['id'=>$e,'version'=>$v,'action'=>'code_create','code'=>$code,'kind'=>$kind,'value'=>$value,'max_uses'=>$max,'expires_at'=>$expiry]);
 $disable=fn($v,$code)=>$manage->request($a,'action',['id'=>$e,'version'=>$v,'action'=>'code_disable','code'=>$code]);
 $codes=fn()=>array_values(array_filter($manage->request($a,'list',[])['events'],fn($x)=>$x['id']===$e))[0]['discount_codes'];
 $usage=fn($code)=>array_values(array_filter($codes(),fn($x)=>$x['code']===$code))[0]['used'];
 $rep=fn()=>$report->request($a,'summary',['event'=>$e]);
 c('no default codes',$codes()===[]);
 q($admin,"DELETE FROM role_permissions WHERE role_id=? AND permission='events.manage'",[$role]);reject('unauthorized code creation','42501',fn()=>$create(1,'QA20','percent','20',1));q($admin,'INSERT INTO role_permissions VALUES(?,?)',[$role,'events.manage']);
 c('code created with bounded quota and version',$create(1,'QA20','percent','20',1)['version']===2&&$usage('QA20')===0);
 reject('stale code creation','23514',fn()=>$create(1,'QA10','percent','10',1));
 reject('duplicate code rejected','23505',fn()=>$create(2,'QA20','percent','20',2));
 reject('unknown code rejected','23514',fn()=>$hold($body(1,1,'BAD')));
 $h=$hold($body(2,2,'QA20'));$id=$h['reservation_id'];c('percent calculated on total, all seats consumed',$h['amount_irr']==='160000'&&$h['discount_irr']==='40000'&&$h['code_applied']&&$usage('QA20')===1&&$rep()['available']===25);
 c('same request replay no extra usage',$hold($body(2,2,'QA20'))===$h&&$usage('QA20')===1);
 reject('different request same key denied','23514',fn()=>$hold($body(2,1,'QA20')));
 reject('last code use exhausted','23514',fn()=>$hold($body(3,1,'QA20')));
 q($admin,"UPDATE reservations SET expires_at=now()-interval '1 minute' WHERE id=?",[$id]);c('expired hold frees code quota without worker',$usage('QA20')===0);
 $h=$hold($body(4,1,'QA20'));$id=$h['reservation_id'];c('quota reusable after expired hold',$h['amount_irr']==='80000'&&$usage('QA20')===1);
 $confirm=fn($id,$key,$sum)=>$runtime->mutate($s,$s['csrf'],'confirm',['event'=>$e,'reservation'=>$id,'amount_irr'=>$sum,'method'=>'cash','reference'=>null,'key'=>$key],1000);
 reject('cannot confirm gross amount','23514',fn()=>$confirm($id,'wrong-amount','100000'));
 c('confirm exact discounted amount',$confirm($id,'code-confirm','80000')['amount_irr']==='80000'&&$rep()['finance']['discount_irr']==='20000'&&$rep()['finance']['net_irr']==='280000');
 $adj=new ReservationAdjustment(new PgReservationAdjustmentGateway($pdo));$d=$adj->request($a,'detail',['event'=>$e,'reservation'=>$id]);$adj->request($a,'change',['event'=>$e,'reservation'=>$id,'version'=>$d['version'],'operation'=>'cancel','reason'=>'synthetic cancellation','key'=>str_repeat('f',32)]);
 c('confirmed cancellation does not restore code quota',$usage('QA20')===1&&$rep()['finance']['discount_irr']==='0'&&$rep()['finance']['net_irr']==='280000');
 c('disable preserves snapshot and replay',$disable(2,'QA20')['version']===3&&$hold($body(4,1,'QA20'))===$h);
 reject('disabled code unavailable','23514',fn()=>$hold($body(5,1,'QA20')));
 c('fixed code created',$create(3,'QAFIX','fixed','20001',2)['version']===4);
 $manage->request($a,'action',['id'=>$e,'version'=>4,'action'=>'offers','group_min'=>3,'group_percent'=>10,'gift_paid'=>3,'gift_free'=>1]);
 $auto=$hold($body(6,4,'QAFIX'));c('better automatic offer wins and code not consumed',$auto['amount_irr']==='300000'&&!$auto['code_applied']&&$usage('QAFIX')===0&&$auto['automatic_offer']['kind']==='gift');
 $fixed=$hold($body(7,1,'QAFIX'));c('fixed rial discount exact',$fixed['amount_irr']==='79999'&&$fixed['code_applied']&&$usage('QAFIX')===1);
 $confirm($fixed['reservation_id'],'fixed-confirm','79999');c('discount value aggregated on confirmed paid only',$rep()['finance']['discount_irr']==='20001');
 q($admin,"UPDATE event_discount_codes SET expires_at=now()-interval '1 minute' WHERE event_id=? AND code='QAFIX'",[$e]);reject('expired code rejected','23514',fn()=>$hold($body(8,1,'QAFIX')));
 c('expired code replay preserved',$hold($body(7,1,'QAFIX'))===$fixed);
 reject('direct code table denied','42501',fn()=>$pdo->query('SELECT * FROM events_core.event_discount_codes'));
 c('codes absent from public projection',!str_contains(json_encode($manage->published()),'QAFIX'));
}finally{
 file_put_contents(__DIR__.'/discount-codes-pdo-results.json',json_encode(['scope'=>'disposable PostgreSQL 001-018 real runtime/management/registration/report; synthetic only','checks'=>$checks,'all_pass'=>count($checks)===25&&!in_array(false,array_column($checks,'passed'),true)],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));
 if(count($checks)!==25||in_array(false,array_column($checks,'passed'),true))exit(1);
}
