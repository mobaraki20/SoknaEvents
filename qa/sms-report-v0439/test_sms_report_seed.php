<?php
declare(strict_types=1);
// Isolated disposable PostgreSQL seed. Fake ticket-send receipt and fake report exchange ONLY.
require __DIR__.'/test_registration_pdo.php';
require __DIR__.'/../src/SmsReport.php';
require __DIR__.'/../sms-lab/SmsContract.php';
require __DIR__.'/../sms-lab/SmsHttpLab.php';
use SoknaEvents\{SmsReport,PgSmsReportGateway};
use SoknaEvents\SmsLab\{SmsContract,SmsHttpLab};
$checks=[];
function sj(PDO $pdo,string $sql,array $args):array{return json_decode((string)query($pdo,$sql,$args)->fetchColumn(),true,32,JSON_THROW_ON_ERROR);}
try{
 foreach(glob(__DIR__.'/0[01][0-9]*.sql') as $f)if((int)basename($f)>=9)$admin->exec(file_get_contents($f));
 $admin->exec("UPDATE users SET enabled=1 WHERE username='qa-staff'");
 $res=$h['reservation_id'];$ticket=$r['ticket_id'];$acct='aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';$id1='cccccccc-cccc-4ccc-8ccc-ccccccccccc1';$id2='cccccccc-cccc-4ccc-8ccc-ccccccccccc2';
 $claim=fn($id)=>sj($pdo,'SELECT events_core.runtime_sms_claim(?,?,?,?,?,?,?,?)',[$a,$e,$res,$id,'kavenegar',$acct,1,null]);
 $observe=fn($ver,$receipt)=>sj($pdo,'SELECT events_core.runtime_sms_observe(?,?,?,?,?,?,?,?,?)',[$a,$e,$id1,$ver,$receipt['provider'],$acct,$receipt['state'],$receipt['message_id'],$receipt['provider_code']]);
 $report=new SmsReport(new PgSmsReportGateway($pdo));$body=['event'=>$e,'reservation'=>$res,'before'=>null,'before_id'=>null,'limit'=>20];
 denied('no report permission',fn()=>$report->request($a,$body));
 foreach(['sms.read','sms.send','tickets.distribute'] as $perm)query($admin,'INSERT INTO role_permissions VALUES(?,?)',[$role,$perm]);
 denied('claim private even with staff permission',fn()=>$claim($id1));denied('observe private even with staff permission',fn()=>$observe(1,SmsContract::result('kavenegar','unknown')));
 test('empty report includes authoritative issued state',$report->request($a,$body)['ticket_state']==='active'&&$report->request($a,$body)['counts']['attempts']===0);
 $held=query($admin,"SELECT id FROM reservations WHERE event_id=? AND status='held' LIMIT 1",[$e])->fetchColumn();test('held has no ticket', $report->request($a,array_replace($body,['reservation'=>$held]))['ticket_state']==='not_issued');
 query($admin,'UPDATE reservations SET phone_snapshot=? WHERE id=?',['09000000001',$res]);
 // Test-only temporary execution grants, revoked before HTTP server starts. Never send a message.
 $sig='events_core.runtime_sms_claim(uuid,uuid,uuid,uuid,text,uuid,integer,uuid),events_core.runtime_sms_observe(uuid,uuid,uuid,integer,text,uuid,text,text,text)';
 $admin->exec('GRANT EXECUTE ON FUNCTION '.$sig.' TO events_runtime');
 try{
  // Two independent PDO sessions, competing for the same ticket while owner holds event lock.
  $monitor=new PDO($dsn,'qa','disposable-test-only',$opts);$gate=new PDO($dsn,'qa','disposable-test-only',$opts);
  $worker='[$actor,$ev,$res,$id,$acct]=array_slice($argv,1);$p=new PDO(getenv("SOKNA_PDO_DSN"),"events_runtime","disposable-runtime-only",[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);try{$q=$p->prepare("SELECT events_core.runtime_sms_claim(?,?,?,?,?,?,?,?)");$q->execute([$actor,$ev,$res,$id,"kavenegar",$acct,1,null]);echo $q->fetchColumn();}catch(PDOException $e){echo json_encode(["rejected"=>$e->getCode()]);}';
  $processes=[];$gate->beginTransaction();query($gate,'SELECT id FROM events_core.events WHERE id=? FOR UPDATE',[$e]);
  try{
   foreach([$id1,$id2] as $idx=>$id){$pipes=[];$proc=proc_open([PHP_BINARY,'-r',$worker,$a,$e,$res,$id,$acct],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);if(!is_resource($proc))throw new RuntimeException('worker failed');fclose($pipes[0]);$processes[]=[$proc,$pipes];$until=microtime(true)+6;do{$waiting=(int)$monitor->query("SELECT count(DISTINCT pid) FROM pg_stat_activity WHERE usename='events_runtime' AND datname=current_database() AND wait_event_type='Lock' AND cardinality(pg_blocking_pids(pid))>0 AND query LIKE 'SELECT events_core.runtime_sms_claim(%'")->fetchColumn();if($waiting===$idx+1)break;usleep(25000);}while(microtime(true)<$until);test('distinct DB claim waiters '.($idx+1),$waiting===$idx+1);}
   $gate->commit();$result=[];foreach($processes as [$proc,$pipes]){$result[]=json_decode(stream_get_contents($pipes[1]),true,16,JSON_THROW_ON_ERROR);fclose($pipes[1]);fclose($pipes[2]);proc_close($proc);}$processes=[];
   test('one concurrent claim wins and one rejects',$result[0]['claimed']===true&&$result[1]['rejected']==='23514');
  }finally{if($gate->inTransaction())$gate->rollBack();foreach($processes as [$proc,$pipes]){proc_terminate($proc);fclose($pipes[1]);fclose($pipes[2]);proc_close($proc);}}
  test('winning replay cannot dispatch again',$claim($id1)['claimed']===false);
  $id='98765432109876543210';
  // A synthetic vendor send envelope, not an actual send or an OTP request.
  $receipt=SmsContract::kavenegarResponse(200,'{"return":{"status":200},"entries":[{"messageid":"'.$id.'","status":1}]}');
  test('fake receipt acceptance persisted',$observe(1,$receipt)['state']==='accepted'&&$report->request($a,$body)['counts']['accepted']===1);
  $calls=0;$state=4;$wrong=false;$offline=false;
  $transport=new SmsHttpLab(function(array $wire)use(&$calls,&$state,&$wrong,&$offline,$id){$calls++;if($offline)throw new RuntimeException('synthetic timeout');if($wire['method']!=='GET'||!str_contains($wire['url'],'messageid='.$id))throw new RuntimeException('wrong synthetic descriptor');return ['http'=>200,'body'=>'{"return":{"status":200},"entries":[{"messageid":"'.($wrong?'123':$id).'","status":'.$state.'}]}'];});
  $status=$transport->report('kavenegar',$id,'synthetic-only');test('parsed report sent not delivered',$observe(2,$status)['state']==='sent'&&$report->request($a,$body)['counts']['delivered']===0);
  $wrong=true;$status=$transport->report('kavenegar',$id,'synthetic-only');test('unmatched receipt becomes unknown preserves sent',$status['state']==='unknown'&&$observe(3,$status)['state']==='sent');$wrong=false;
  $offline=true;$status=$transport->report('kavenegar',$id,'synthetic-only');test('timeout preserves sent no retry',$observe(4,$status)['state']==='sent'&&$calls===3);$offline=false;
  $state=10;$status=$transport->report('kavenegar',$id,'synthetic-only');test('parsed delivery report durable',$observe(5,$status)['state']==='delivered'&&$report->request($a,$body)['counts']['delivered_tickets']===1&&$calls===4);
 }finally{$admin->exec('REVOKE EXECUTE ON FUNCTION '.$sig.' FROM events_runtime');}
 denied('claim private again after fixture',fn()=>$claim($id2));
 $rep=$report->request($a,$body);$j=json_encode($rep);test('report scope and masked fields',$rep['event']===$e&&$rep['reservation']===$res&&$rep['ticket_state']==='active'&&$rep['counts']['attempts']===1&&str_contains($j,'0900*****01')&&!str_contains($j,'09000000001')&&!str_contains($j,$id)&&!str_contains($j,'account_revision')&&!str_contains($j,'synthetic-only'));
 denied('runtime direct table write denied',fn()=>$pdo->exec("UPDATE events_core.ticket_sms_attempts SET state='delivered'"));
 test('original ticket and payment unchanged',(int)query($admin,"SELECT count(*) FROM tickets WHERE id=? AND status='active'",[$ticket])->fetchColumn()===1&&(int)query($admin,"SELECT sum(amount_irr) FROM payment_entries WHERE reservation_id=? AND kind='receipt'",[$res])->fetchColumn()===200000);
 $other='99999999-9999-4999-8999-999999999999';query($admin,"INSERT INTO users VALUES(?,'installation','qa-no-sms',?,1,now())",[$other,password_hash('disposable-other-only',PASSWORD_ARGON2ID)]);query($admin,'INSERT INTO event_access VALUES(?,?)',[$other,$e]);
 file_put_contents(__DIR__.'/sms-fixture.json',json_encode(['event'=>$e,'reservation'=>$res,'held'=>$held],JSON_THROW_ON_ERROR));
}finally{
 file_put_contents(__DIR__.'/sms-report-pdo-results.json',json_encode(['scope'=>'disposable PostgreSQL 001-019 with fake receipt/report exchange; claim and observe grants removed before HTTP','checks'=>$checks,'all_pass'=>count($checks)===18&&!in_array(false,array_column($checks,'passed'),true)],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));
 if(count($checks)!==18||in_array(false,array_column($checks,'passed'),true))exit(1);
}
