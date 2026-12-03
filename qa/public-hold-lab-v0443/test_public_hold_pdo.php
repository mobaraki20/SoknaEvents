<?php
declare(strict_types=1);
require __DIR__.'/account_seed.php';require __DIR__.'/../src/AccountLab.php';require __DIR__.'/../src/MyTicketsLab.php';require __DIR__.'/../src/PublicHoldLab.php';
use SoknaEvents\AccountLab\{AccountLab,MyTicketsLab,PublicHoldLab};
$checks=[];
$admin->exec('GRANT EXECUTE ON FUNCTION account_lab_tickets(text,text,uuid,integer),account_lab_hold(text,text,uuid,uuid,text,text,integer,text,bigint,text) TO events_account_qa');
$pub=new PDO($dsn,'events_account_qa','disposable-account-only',$opts);$key=random_bytes(32);$svc=new AccountLab($pub,$key);$list=new MyTicketsLab($pub,$key);$hold=new PublicHoldLab($pub,$key);
function account($svc,$mobile,$ip){$n=AccountLab::nonce();$code='';$id=$svc->request($mobile,$ip,$n,function($m,$c)use(&$code){$code=$c;});$l=$svc->login($id,$mobile,$n,$code);if(!is_array($l))throw new RuntimeException('fixture login failed');return [$n,$l];}
function rejection($name,$fn,$state){try{$fn();}catch(PDOException $ex){test($name,$ex->getCode()===$state);return;}test($name,false);}
function reqkey(){return bin2hex(random_bytes(16));}
try {
 [$n1,$l1]=account($svc,'09000000401','192.0.2.1');[$n2,$l2]=account($svc,'09000000402','192.0.2.2');[$n3,$l3]=account($svc,'09000000403','192.0.2.3');
 $admin->exec("UPDATE events SET capacity=7,group_min=2,group_percent=10,gift_paid=3,gift_free=1 WHERE id='22222222-2222-4222-8222-222222222222'");
 query($admin,"INSERT INTO event_public_content(event_id,slug,visibility,publish_at,policy_revision,version) VALUES(?,'qa-public-hold','draft',now()-interval '1 minute',1,1)",[$e]);
 $cid='a2000000-0000-4000-8000-000000000001';query($admin,"INSERT INTO event_discount_codes(id,event_id,code,kind,value,max_uses,expires_at) VALUES(?,?,'LAB20','percent',20,1,now()+interval '1 day')",[$cid,$e]);
 $run=fn($l,$n,$qty,$k,$amount,$code=null,$event=null,$type=null)=>$hold->hold($l['token'],$n,$event??$e,$type??$t,'QA','Fixture',$qty,$k,$amount,$code);
 $k=reqkey();rejection('unpublished event blocked',fn()=>$run($l1,$n1,2,$k,'160000','LAB20'),'42501');
 query($admin,"UPDATE event_public_content SET visibility='public' WHERE event_id=?",[$e]);
 rejection('wrong browser denied',fn()=>$run($l1,$n2,2,$k,'160000','LAB20'),'42501');
 rejection('wrong type denied',fn()=>$run($l1,$n1,2,$k,'160000',null,null,'a2000000-0000-4000-8000-000000000099'),'42501');
 rejection('invalid code denied',fn()=>$run($l1,$n1,2,$k,'180000','BADCODE'),'23514');
 rejection('stale quote rejected',fn()=>$run($l1,$n1,2,$k,'200000','LAB20'),'23514');
 test('failed hold creates no owner reservation',(int)query($admin,'SELECT count(*) FROM reservations WHERE public_account_lab_id IS NOT NULL')->fetchColumn()===0);
 $first=$run($l1,$n1,2,$k,'160000','LAB20');$rid=$first['reservation_id'];
 test('code wins and net exact',$first['status']==='held'&&$first['gross_irr']==='200000'&&$first['discount_irr']==='40000'&&$first['amount_irr']==='160000'&&$first['code_applied']===true);
 test('owner stored atomically',query($admin,'SELECT public_account_lab_id FROM reservations WHERE id=?',[$rid])->fetchColumn()===$l1['account']);
 test('no staff impersonation or raw phone',query($admin,'SELECT created_by IS NULL AND phone_snapshot IS NULL AND source=\'web\' FROM reservations WHERE id=?',[$rid])->fetchColumn()===true);
 test('no ticket or payment created',(int)query($admin,'SELECT count(*) FROM tickets WHERE reservation_id=?',[$rid])->fetchColumn()===0&&(int)query($admin,'SELECT count(*) FROM payment_entries WHERE reservation_id=?',[$rid])->fetchColumn()===0);
 test('short hold expires in ten minutes',(int)query($admin,'SELECT extract(epoch from expires_at-created_at)::int FROM reservations WHERE id=?',[$rid])->fetchColumn()===600);
 test('exact replay returns same result',$run($l1,$n1,2,$k,'160000','LAB20')===$first);
 rejection('same key changed quantity blocked',fn()=>$run($l1,$n1,1,$k,'80000','LAB20'),'23514');
 rejection('second active hold blocked',fn()=>$run($l1,$n1,1,reqkey(),'100000'),'23514');
 rejection('last code share consumed',fn()=>$run($l2,$n2,1,reqkey(),'80000','LAB20'),'23514');
 test('owner sees new reservation',array_column($list->page($l1['token'],$n1,null)['rows'],'id')===[$rid]);
 test('other account cannot see hold',$list->page($l2['token'],$n2,null)['rows']===[]);
 // Historical holds consume 3, first public hold consumes 2: two seats remain.
 rejection('capacity counts historical and public holds',fn()=>$run($l2,$n2,3,reqkey(),'270000'),'23514');
 $second=$run($l2,$n2,2,$k,'180000');$rid2=$second['reservation_id'];
 test('same key different owner independent and group offer exact',$rid2!==$rid&&$second['discount_irr']==='20000'&&$second['amount_irr']==='180000');
 rejection('capacity exhausted',fn()=>$run($l3,$n3,1,reqkey(),'100000'),'23514');
 query($admin,"UPDATE reservations SET expires_at=now()-interval '1 second' WHERE id=?",[$rid]);
 query($admin,"UPDATE events SET capacity=9 WHERE id=?",[$e]);
 $third=$run($l3,$n3,4,reqkey(),'300000','LAB20');
 test('gift wins, unused code not consumed',$third['amount_irr']==='300000'&&$third['discount_irr']==='100000'&&$third['code_applied']===false&&(int)query($admin,'SELECT discount_code_usage(?,clock_timestamp())',[$cid])->fetchColumn()===0);
 test('gift seats count full quantity',(int)query($admin,'SELECT quantity FROM reservations WHERE id=?',[$third['reservation_id']])->fetchColumn()===4);
 test('expired reservation remains visible',($list->page($l1['token'],$n1,null)['rows'][0]['status']??null)==='expired');
 denied('public role direct reservation insert denied',fn()=>$pub->query('INSERT INTO events_core.reservations DEFAULT VALUES'));
 denied('staff runtime public hold denied',fn()=>$pdo->query('SELECT events_core.account_lab_hold(NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL,NULL)'));
 $svc->logout($l3['token'],$n3);rejection('revoked session cannot hold',fn()=>$run($l3,$n3,1,reqkey(),'100000'),'42501');
 test('historic ticket unchanged',query($admin,'SELECT status FROM tickets WHERE id=?',[$r['ticket_id']])->fetchColumn()==='active');
} finally {file_put_contents(__DIR__.'/public-hold-pdo-results.json',json_encode(['scope'=>'disposable PostgreSQL 001-023, synthetic verified account holds only; sequential capacity, no payment or HTTP','checks'=>$checks,'all_pass'=>count($checks)===27&&!in_array(false,array_column($checks,'passed'),true)],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));echo count($checks)." checks\n";}
