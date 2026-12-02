<?php
declare(strict_types=1);
// Disposable test only. Uses historical prerequisites before 009-019.
require __DIR__.'/test_registration_pdo.php';
$checks=[];
function sj(PDO $pdo,string $sql,array $args):array{return json_decode((string)query($pdo,$sql,$args)->fetchColumn(),true,512,JSON_THROW_ON_ERROR);}
function reject_sms(string $name,string $state,callable $fn):void{try{$fn();}catch(PDOException $ex){test($name,$ex->getCode()===$state);return;}test($name,false);}
try{
 foreach(glob(__DIR__.'/0[01][0-9]*.sql') as $f)if((int)basename($f)>=9)$admin->exec(file_get_contents($f));
 $admin->exec("UPDATE users SET enabled=1 WHERE username='qa-staff'");
 $res=$h['reservation_id'];$ticket=$r['ticket_id'];$acct='aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';$acct2='bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';
 $id1='cccccccc-cccc-4ccc-8ccc-ccccccccccc1';$id2='cccccccc-cccc-4ccc-8ccc-ccccccccccc2';$id3='cccccccc-cccc-4ccc-8ccc-ccccccccccc3';$id4='cccccccc-cccc-4ccc-8ccc-ccccccccccc4';
 $claim=fn($id,$provider='kavenegar',$account=null,$resend=null,$reservation=null,$actor=null,$event=null)=>sj($pdo,'SELECT events_core.runtime_sms_claim(?,?,?,?,?,?,?,?)',[$actor??$a,$event??$e,$reservation??$res,$id,$provider,$account??$acct,1,$resend]);
 $observe=fn($id,$ver,$state,$msg=null,$code=null,$provider='kavenegar',$account=null)=>sj($pdo,'SELECT events_core.runtime_sms_observe(?,?,?,?,?,?,?,?,?)',[$a,$e,$id,$ver,$provider,$account??$acct,$state,$msg,$code]);
 $report=fn($reservation=null,$limit=100,$before=null,$beforeId=null)=>sj($pdo,'SELECT events_core.runtime_sms_report(?,?,?,?,?,?)',[$a,$e,$reservation,$before,$beforeId,$limit]);
 reject_sms('no report permission','42501',fn()=>$report());
 reject_sms('no send permission','42501',fn()=>$claim($id1));
 query($admin,'INSERT INTO role_permissions VALUES(?,?)',[$role,'sms.read']);
 query($admin,'INSERT INTO role_permissions VALUES(?,?)',[$role,'sms.send']);
 reject_sms('send alone not ticket distribution','42501',fn()=>$claim($id1));
 query($admin,'INSERT INTO role_permissions VALUES(?,?)',[$role,'tickets.distribute']);
 test('empty report is not sent', $report($res)['counts']['attempts']===0&&$report($res)['rows']===[]);
 reject_sms('missing recipient blocked','23514',fn()=>$claim($id1));
 query($admin,'UPDATE reservations SET phone_snapshot=? WHERE id=?',['09000000001',$res]);
 $v=$claim($id1);test('first claim returns one dispatch authorization',$v['claimed']===true&&$v['state']==='requesting'&&$v['version']===1);
 test('same claim does not dispatch twice',$claim($id1)['claimed']===false);
 reject_sms('fresh ID cannot duplicate pending claim','23514',fn()=>$claim($id2));
 reject_sms('same ID cannot change account','23514',fn()=>$claim($id1,'kavenegar',$acct2));
 reject_sms('wrong event scope denied','42501',fn()=>$claim($id2,'kavenegar',null,null,null,null,'99999999-9999-4999-8999-999999999999'));
 reject_sms('accepted without message ID rejected','22023',fn()=>$observe($id1,1,'accepted'));
 $msg='98765432109876543210';$v=$observe($id1,1,'accepted',$msg,'1');test('accepted not delivered',$v['state']==='accepted'&&$report()['counts']['delivered']===0);
 test('message ID retained as exact string',query($admin,'SELECT message_id FROM ticket_sms_attempts WHERE id=?',[$id1])->fetchColumn()===$msg);
 reject_sms('wrong account observation rejected','23514',fn()=>$observe($id1,2,'sent',$msg,'4','kavenegar',$acct2));
 reject_sms('wrong message observation rejected','23514',fn()=>$observe($id1,2,'sent','123','4'));
 reject_sms('stale version rejected','23514',fn()=>$observe($id1,1,'sent',$msg,'4'));
 $v=$observe($id1,2,'sent',$msg,'4');test('sent distinct from delivered',$v['state']==='sent'&&$report()['counts']['sent']===1);
 $v=$observe($id1,3,'unknown',$msg);test('lookup error preserves sent',$v['state']==='sent');
 $v=$observe($id1,4,'accepted',$msg,'1');test('older accepted does not downgrade sent',$v['state']==='sent');
 $v=$observe($id1,5,'failed',$msg,'6');test('definite failure recorded',$v['state']==='failed'&&$report()['counts']['failed']===1);
 reject_sms('resend requires exact predecessor','23514',fn()=>$claim($id2,'smsir',$acct2));
 $v=$claim($id2,'smsir',$acct2,$id1);test('explicit resend creates separate provider revision',$v['claimed']===true&&$report()['counts']['attempts']===2);
 reject_sms('second resend cannot fork','23514',fn()=>$claim($id3,'smsir',$acct2,$id1));
 $v=$observe($id2,1,'unknown',null,null,'smsir',$acct2);test('ambiguous outcome recorded',$v['state']==='unknown');
 reject_sms('unknown blocks new dispatch','23514',fn()=>$claim($id3,'smsir',$acct2,$id2));
 $v=$observe($id2,2,'accepted','123456','1','smsir',$acct2);test('late receipt can reconcile unknown',$v['state']==='accepted');
 $v=$observe($id2,3,'delivered','123456',null,'smsir',$acct2);test('delivery confirmed separately',$v['state']==='delivered'&&$report()['counts']['delivered_tickets']===1);
 $v=$observe($id2,4,'unknown','123456',null,'smsir',$acct2);test('delivery never downgraded by failed lookup',$v['state']==='delivered');
 $v=$observe($id2,5,'failed','123456',null,'smsir',$acct2);test('contradictory terminal observation flags review',$v['review']===true&&$v['state']==='delivered');
 reject_sms('delivered cannot resend','23514',fn()=>$claim($id3,'smsir',$acct2,$id2));
 $rep=$report($res);$j=json_encode($rep);test('report masked only no phone provider ID secret or payload',count($rep['rows'])===2&&$rep['counts']['failed']===1&&$rep['counts']['delivered']===1&&$rep['counts']['review']===1&&str_contains($j,'0900*****01')&&!str_contains($j,'09000000001')&&!str_contains($j,$msg)&&!str_contains($j,'account_revision')&&!str_contains($j,'provider_code'));
 $p=$report(null,1);$row=$p['rows'][0];$next=$report(null,1,$row['created_at'],$row['id']);test('bounded cursor preserves total and no duplicate',count($p['rows'])===1&&count($next['rows'])===1&&$p['counts']['attempts']===2&&$next['rows'][0]['id']!==$row['id']);
 reject_sms('wrong reservation report rejected','23514',fn()=>$report('99999999-9999-4999-8999-999999999999'));
 reject_sms('oversize page denied','22023',fn()=>$report(null,101));
 reject_sms('direct table read denied','42501',fn()=>$pdo->query('SELECT * FROM events_core.ticket_sms_attempts'));
 reject_sms('direct table write denied','42501',fn()=>$pdo->exec("UPDATE events_core.ticket_sms_attempts SET state='delivered'"));
 test('original ticket and payment intact',(int)query($admin,'SELECT count(*) FROM tickets WHERE id=? AND status=\'active\' AND reservation_id=?',[$ticket,$res])->fetchColumn()===1&&(int)query($admin,"SELECT sum(amount_irr) FROM payment_entries WHERE reservation_id=? AND kind='receipt'",[$res])->fetchColumn()===200000);
 $admin->exec("UPDATE users SET enabled=0 WHERE username='qa-staff'");
 reject_sms('disabled actor cannot read report','42501',fn()=>$report());
 reject_sms('disabled actor cannot replay claim','42501',fn()=>$claim($id1));
}finally{
 file_put_contents(__DIR__.'/sms-attempt-pdo-results.json',json_encode(['scope'=>'disposable PostgreSQL 001-019 lab only; trusted fake receipt input; no real messages, no transport, no HTTP or OTP','checks'=>$checks,'all_pass'=>count($checks)===39&&!in_array(false,array_column($checks,'passed'),true)],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));
 if(count($checks)!==39||in_array(false,array_column($checks,'passed'),true))exit(1);
}
