<?php
declare(strict_types=1);
require __DIR__.'/../src/Runtime.php';require __DIR__.'/../src/Registration.php';require __DIR__.'/../src/EventManagement.php';require __DIR__.'/../src/EventReport.php';
use SoknaEvents\{Runtime,PgGateway,TicketCrypto,PgRegistrationReadGateway,EventManagement,PgEventManagementGateway,EventReport,PgEventReportGateway};
$dsn=getenv('SOKNA_PDO_DSN');if(getenv('SOKNA_DISPOSABLE_DB')!=='YES'||!is_string($dsn)||!preg_match('/^pgsql:host=127\.0\.0\.1;port=[0-9]+;dbname=sokna_events_qa_[a-z0-9_]+$/D',$dsn))exit(2);
$opts=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false];$admin=new PDO($dsn,'qa','disposable-test-only',$opts);$admin->exec('SET ROLE events_owner;SET search_path=events_core,pg_catalog');$pdo=new PDO($dsn,'events_runtime','disposable-runtime-only',$opts);
$a='11111111-1111-4111-8111-111111111111';$e='22222222-2222-4222-8222-222222222222';$t='33333333-3333-4333-8333-333333333333';$role='44444444-4444-4444-8444-444444444444';
$runtime=new Runtime(new PgGateway($pdo),new TicketCrypto(random_bytes(32),'qa-v2'),password_hash(bin2hex(random_bytes(32)),PASSWORD_ARGON2ID));$s=$runtime->login('qa-staff','disposable-staff-only',1000);$manage=new EventManagement(new PgEventManagementGateway($pdo));$reg=new PgRegistrationReadGateway($pdo);$report=new EventReport(new PgEventReportGateway($pdo));$checks=[];
function c(string $name,bool $v):void{global $checks;$checks[]=['name'=>$name,'passed'=>$v];echo "$name ".($v?'PASS':'FAIL').PHP_EOL;if(!$v)throw new RuntimeException($name);}
function reject(string $name,string $state,callable $fn):void{try{$fn();}catch(PDOException $ex){c($name,$ex->getCode()===$state);return;}c($name,false);}
function q(PDO $p,string $sql,array $args=[]):PDOStatement{$st=$p->prepare($sql);$st->execute($args);return $st;}
try{
 $body=fn($n,$qty)=>['event'=>$e,'type'=>$t,'first'=>'QA','last'=>'Fixture','phone'=>null,'source'=>'instagram','quantity'=>$qty,'key'=>sprintf('%032x',$n)];
 $hold=fn($b,$op='hold')=>$runtime->mutate($s,$s['csrf'],$op,$b,1000);
 $set=fn($v,$min,$percent,$paid,$free)=>$manage->request($a,'action',['id'=>$e,'version'=>$v,'action'=>'offers','group_min'=>$min,'group_percent'=>$percent,'gift_paid'=>$paid,'gift_free'=>$free]);
 $rep=fn()=>$report->request($a,'summary',['event'=>$e]);
 c('defaults disabled',$reg->catalog($a,$e)[0]['group_min']===0&&$reg->catalog($a,$e)[0]['gift_paid']===0);
 $historical=$hold(array_replace($body(99,2),['key'=>'hold-1']));c('old pre-migration hold replay unchanged',$historical['amount_irr']==='200000'&&!isset($historical['automatic_offer']));
 q($admin,"DELETE FROM role_permissions WHERE role_id=? AND permission='events.manage'",[$role]);reject('unauthorized offer edit','42501',fn()=>$set(1,3,10,3,1));q($admin,'INSERT INTO role_permissions VALUES(?,?)',[$role,'events.manage']);
 c('both rules saved versioned',$set(1,3,10,3,1)['version']===2);
 reject('stale offer edit denied','23514',fn()=>$set(1,3,20,3,1));
 c('catalog reflects both rules',$reg->catalog($a,$e)[0]['group_percent']===10&&$reg->catalog($a,$e)[0]['gift_free']===1);
 $plain=$hold($body(1,2));c('below threshold no discount',$plain['amount_irr']==='200000'&&!isset($plain['automatic_offer']));
 $group=$hold($body(2,3));c('three people group discount',$group['amount_irr']==='270000'&&$group['discount_irr']==='30000'&&$group['automatic_offer']['kind']==='group');
 $gift=$hold($body(3,4));c('four people gift beats group',$gift['quantity']===4&&$gift['amount_irr']==='300000'&&$gift['automatic_offer']['gift_count']===1);
 $repeat=$hold($body(4,8));c('gift repeats full groups',$repeat['amount_irr']==='600000'&&$repeat['automatic_offer']['gift_count']===2);
 c('all gifts consume capacity',$rep()['available']===10);
 $manual=$hold($body(5,4)+['kind'=>'percent','value'=>'5','reason'=>'synthetic'],'discount_hold');c('manual lower than auto cannot worsen price',$manual['amount_irr']==='300000'&&$manual['automatic_offer']['kind']==='gift');
 $manual2=$hold($body(6,4)+['kind'=>'percent','value'=>'30','reason'=>'synthetic'],'discount_hold');c('larger manual wins without stacking',$manual2['amount_irr']==='280000'&&$manual2['automatic_offer']===null);
 $guest=$hold($body(7,1)+['category'=>'invited','inviter'=>'QA','reason'=>'synthetic'],'guest_hold');c('guest flow unaffected',$guest['amount_irr']==='0'&&!isset($guest['automatic_offer']));
 reject('gift cannot bypass capacity','23514',fn()=>$hold($body(8,4)));
 c('one capacity remains',$rep()['available']===1);
 $rows=$reg->page($a,$e,null,20)['rows'];$g=array_values(array_filter($rows,fn($x)=>$x['id']===$gift['reservation_id']))[0];c('snapshot rule and discount projected',$g['automatic_offer']['kind']==='gift'&&$g['discount_irr']==='100000');
 c('disable rules without touching existing prices',$set(2,0,0,0,0)['version']===3&&$hold($body(3,4))===$gift);
 c('last seat no discount after disabling',$hold($body(9,1))['amount_irr']==='100000');
 reject('capacity full','23514',fn()=>$hold($body(10,1)));
 $conf=['event'=>$e,'reservation'=>$gift['reservation_id'],'amount_irr'=>'300000','method'=>'cash','reference'=>null,'key'=>'qa-offer-confirm'];$v=$runtime->mutate($s,$s['csrf'],'confirm',$conf,1000);c('confirm uses original discounted amount',$v['status']==='confirmed'&&$v['amount_irr']==='300000'&&$rep()['finance']['net_irr']==='500000');
 reject('runtime cannot bypass offer via old hold','42501',fn()=>q($pdo,'SELECT events_core.hold_reservation(?,?,?,?,?,?,?,?,?,?)',[$a,$e,$t,'QA','Fixture',null,'instagram',1,'qa-bypass',str_repeat('a',64)]));
 reject('runtime cannot directly write discounts','42501',fn()=>$pdo->exec('UPDATE events_core.reservation_items SET discount_irr=0'));
}finally{
 file_put_contents(__DIR__.'/offers-pdo-results.json',json_encode(['scope'=>'disposable PostgreSQL 001-017, real runtime/management/registration/report; synthetic only','checks'=>$checks,'all_pass'=>count($checks)===23&&!in_array(false,array_column($checks,'passed'),true)],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));
 if(count($checks)!==23||in_array(false,array_column($checks,'passed'),true))exit(1);
}
