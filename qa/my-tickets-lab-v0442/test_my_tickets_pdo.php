<?php
declare(strict_types=1);
require __DIR__.'/account_seed.php';require __DIR__.'/../src/AccountLab.php';require __DIR__.'/../src/MyTicketsLab.php';
use SoknaEvents\AccountLab\{AccountLab,MyTicketsLab};
$checks=[];
$admin->exec('GRANT EXECUTE ON FUNCTION account_lab_tickets(text,text,uuid,integer) TO events_account_qa');
$pub=new PDO($dsn,'events_account_qa','disposable-account-only',$opts);$key=random_bytes(32);$svc=new AccountLab($pub,$key);$list=new MyTicketsLab($pub,$key);
$code='';$sink=function($m,$c)use(&$code){$code=$c;};
function account($svc,$mobile,$ip,$sink){global $code;$n=AccountLab::nonce();$id=$svc->request($mobile,$ip,$n,$sink);$l=$svc->login($id,$mobile,$n,$code);if(!is_array($l))throw new RuntimeException('fixture login failed');return [$n,$l];}
function rejection($name,$fn,$state){try{$fn();}catch(PDOException $ex){test($name,$ex->getCode()===$state);return;}test($name,false);}
try{
 [$n1,$l1]=account($svc,'09000000301','192.0.2.1',$sink);[$n2,$l2]=account($svc,'09000000302','192.0.2.2',$sink);
 $page1=fn($after=null,$limit=20)=>$list->page($l1['token'],$n1,$after,$limit);$page2=fn()=>$list->page($l2['token'],$n2,null);
 query($admin,'UPDATE reservations SET phone_snapshot=? WHERE id=?',['+989000000301',$h['reservation_id']]);
 test('legacy matching phone remains invisible',$page1()===['next'=>null,'rows'=>[]]||$page1()===['rows'=>[],'next'=>null]);
 $ids=['a1000000-0000-4000-8000-000000000001','a1000000-0000-4000-8000-000000000002','a1000000-0000-4000-8000-000000000003','a1000000-0000-4000-8000-000000000004'];
 // Synthetic owner-only fixture inserts: this is not a public checkout or attachment function.
 foreach($ids as $i=>$id){$status=['held','confirmed','cancelled','held'][$i];query($admin,"INSERT INTO reservations(id,event_id,booking_code,first_name_snapshot,last_name_snapshot,phone_snapshot,source,category,status,quantity,expires_at,version,created_at,public_account_lab_id) VALUES(?, ?, ?, 'QA','Private','+989000000301','web','paid',?,1,CASE WHEN ?='held' THEN now()-interval '1 minute' ELSE NULL END,1,now(),?)",[$id,$e,'LAB-OWNER-'.($i+1),$status,$status,$i===3?$l2['account']:$l1['account']]);}
 foreach([1,2] as $i){query($admin,"INSERT INTO tickets(id,reservation_id,version,token_hash,token_ciphertext,key_version,brand_profile_id,display_snapshot_json,status,issued_at,revoked_at) VALUES(gen_random_uuid(),?,1,?,'fixture-not-retrievable','qa-v1',?,'{}',?,now(),CASE WHEN ?='revoked' THEN now() ELSE NULL END)",[$ids[$i],hash('sha256','synthetic-only-'.$i),$brand,$i===1?'active':'revoked',$i===1?'active':'revoked']);}
 $p=$page1();test('explicit owner only',array_column($p['rows'],'id')===array_slice($ids,0,3));
 test('other account isolated even with same phone snapshot',array_column($page2()['rows'],'id')===[$ids[3]]);
 test('expired hold derived without mutation',$p['rows'][0]['status']==='expired'&&query($admin,'SELECT status FROM reservations WHERE id=?',[$ids[0]])->fetchColumn()==='held');
 test('confirmed ticket status independent',$p['rows'][1]['status']==='confirmed'&&$p['rows'][1]['ticket_status']==='issued');
 test('cancelled revoked ticket status',$p['rows'][2]['status']==='cancelled'&&$p['rows'][2]['ticket_status']==='revoked');
 test('exact safe row fields',array_reduce($p['rows'],function($ok,$r){$k=array_keys($r);sort($k);return $ok&&$k===['booking_code','event_status','id','quantity','starts_at','status','ticket_status','title','venue'];},true));
 $p=$page1(null,2);test('bounded page and own cursor',count($p['rows'])===2&&$p['next']===$ids[1]);$p=$page1($p['next'],2);test('second page no duplicate',array_column($p['rows'],'id')===[$ids[2]]&&$p['next']===null);
 rejection('foreign cursor rejected',fn()=>$page1($ids[3]),'42501');rejection('legacy cursor rejected',fn()=>$page1($h['reservation_id']),'42501');
 rejection('nonexistent cursor same denial',fn()=>$page1('a1000000-0000-4000-8000-000000000099'),'42501');
 rejection('wrong browser denied',fn()=>$list->page($l1['token'],$n2,null),'42501');
 rejection('random token denied',fn()=>$list->page(AccountLab::nonce(),$n1,null),'42501');
 rejection('limit bound DB enforced',fn()=>query($pub,'SELECT events_core.account_lab_tickets(?,?,?,?)',[str_repeat('a',64),str_repeat('b',64),null,21]),'22023');
 denied('public direct owner mutation denied',fn()=>query($pub,'UPDATE events_core.reservations SET public_account_lab_id=? WHERE id=?',[$l1['account'],$ids[3]]));
 denied('public direct ticket read denied',fn()=>$pub->query('SELECT * FROM events_core.tickets'));
 denied('staff report boundary denied',fn()=>$pdo->query('SELECT events_core.account_lab_tickets(NULL,NULL,NULL,20)'));
 $svc->logout($l1['token'],$n1);rejection('logout denies page',fn()=>$page1(),'42501');test('other session unaffected',count($page2()['rows'])===1);
 query($admin,'UPDATE public_account_lab SET enabled=false WHERE id=?',[$l2['account']]);rejection('disabled owner denied',fn()=>$page2(),'42501');
 test('historical ticket unchanged',query($admin,'SELECT status FROM tickets WHERE id=?',[$r['ticket_id']])->fetchColumn()==='active');
}finally{file_put_contents(__DIR__.'/my-tickets-pdo-results.json',json_encode(['scope'=>'disposable PostgreSQL 001-022; synthetic fixture ownership only; no QR or checkout','checks'=>$checks,'all_pass'=>count($checks)>0&&!in_array(false,array_column($checks,'passed'),true)],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));echo count($checks)." checks\n";}
