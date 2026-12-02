<?php
declare(strict_types=1);
// Disposable cumulative PostgreSQL fixture only. No external SMS.
require __DIR__.'/test_registration_pdo.php';
require __DIR__.'/../src/OtpLab.php';
use SoknaEvents\OtpLab\{OtpLab,PgOtpStore};
foreach(glob(__DIR__.'/0[012][0-9]*.sql') as $f)if((int)basename($f)>=9)$admin->exec(file_get_contents($f));
$checks=[];
$signature='events_core.otp_lab_issue(uuid,text,text,text,text),events_core.otp_lab_consume(uuid,text,text,text)';
$key=random_bytes(32);$nonce=bin2hex(random_bytes(32));$store=new PgOtpStore($pdo);$otp=new OtpLab($store,$key);$mobile='09000000001';$ip='192.0.2.1';$calls=0;$code='';$sink=function($m,$c)use(&$calls,&$code){$calls++;$code=$c;};
function age(PDO $a,string $id):void{query($a,"UPDATE events_core.public_otp_lab SET issued_at=issued_at-interval '61 seconds',expires_at=expires_at-interval '61 seconds' WHERE id=?",[$id]);}
try{
 denied('staff direct OTP table denied',fn()=>$pdo->query('SELECT * FROM events_core.public_otp_lab'));
 denied('staff issue function denied',fn()=>$store->issue('aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',str_repeat('a',64),str_repeat('b',64),str_repeat('c',64),str_repeat('d',64)));
 denied('staff consume function denied',fn()=>$store->consume('aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',str_repeat('a',64),str_repeat('c',64),str_repeat('d',64)));
 // Grant strictly within disposable fixture, revoke in finally. No grant in candidate migration.
 $admin->exec('GRANT EXECUTE ON FUNCTION '.$signature.' TO events_runtime');
 try{
  $id=$otp->request($mobile,$ip,$nonce,$sink);test('issued once after commit',is_string($id)&&$calls===1);
  test('60 second cooldown across phone variants',$otp->request('+989000000001',$ip,$nonce,$sink)===null&&$calls===1);
  $row=query($admin,'SELECT phone_tag,browser_tag,verifier,extract(epoch FROM expires_at-issued_at)::integer AS ttl FROM public_otp_lab WHERE id=?',[$id])->fetch(PDO::FETCH_ASSOC);
  test('only keyed tags and TTL 180',strlen($row['phone_tag'])===64&&strlen($row['verifier'])===64&&$row['phone_tag']!==hash('sha256','+989000000001')&&(int)$row['ttl']===180);
  test('wrong browser does not consume',!$otp->verify($id,$mobile,bin2hex(random_bytes(32)),$code));
  test('wrong phone does not consume',!$otp->verify($id,'09000000002',$nonce,$code));
  $wrong=$code==='000000'?'111111':'000000';
  for($i=0;$i<3;$i++)test('first challenge wrong '.($i+1),!$otp->verify($id,$mobile,$nonce,$wrong));
  $old=$code;age($admin,$id);$second=$otp->request($mobile,$ip,$nonce,$sink);test('resend claim after cooldown',is_string($second)&&$second!==$id&&$calls===2);
  test('previous challenge invalidated',!$otp->verify($id,$mobile,$nonce,$old));
  $wrong=$code==='000000'?'111111':'000000';for($i=0;$i<2;$i++)test('second challenge wrong '.($i+1),!$otp->verify($second,$mobile,$nonce,$wrong));
  test('five cumulative failures block correct code',!$otp->verify($second,$mobile,$nonce,$code));age($admin,$second);test('resend cannot reset failure budget',$otp->request($mobile,$ip,$nonce,$sink)===null&&$calls===2);
  $mobile2='09000000002';$third=$otp->request($mobile2,$ip,$nonce,$sink);test('separate number allowed',is_string($third));
  test('valid code consumed once',$otp->verify($third,$mobile2,$nonce,$code));test('replay rejected',!$otp->verify($third,$mobile2,$nonce,$code));
  $m3='09000000003';$expired=$otp->request($m3,$ip,$nonce,$sink);query($admin,"UPDATE public_otp_lab SET issued_at=issued_at-interval '4 minutes',expires_at=expires_at-interval '4 minutes' WHERE id=?",[$expired]);test('expired code denied',!$otp->verify($expired,$m3,$nonce,$code));
  $m4='09000000004';for($i=0;$i<3;$i++){ $x=$otp->request($m4,'192.0.2.2',$nonce,$sink);test('issue within rolling limit '.($i+1),is_string($x));age($admin,$x); }test('fourth request blocked',$otp->request($m4,'192.0.2.2',$nonce,$sink)===null);
  for($i=10;$i<20;$i++)test('IP quota request '.$i,is_string($otp->request(sprintf('09000000%03d',$i),'192.0.2.3',$nonce,$sink)));
  test('eleventh IP request blocked',$otp->request('09000000020','::ffff:192.0.2.3',$nonce,$sink)===null);
  // Separate actual connection; same challenge can be consumed only once.
  $m5='09000000005';$x=$otp->request($m5,'192.0.2.4',$nonce,$sink);$saved=$code;$other=new PDO($dsn,'events_runtime','disposable-runtime-only',$opts);$o2=new OtpLab(new PgOtpStore($other),$key);test('independent connection consumes',$o2->verify($x,$m5,$nonce,$saved));test('first connection cannot replay',!$otp->verify($x,$m5,$nonce,$saved));
  $pdo->beginTransaction();try{test('uncommitted verify blocked',$otp->verify($x,$m5,$nonce,$saved)===false);$before=$calls;try{$otp->request('09000000006','192.0.2.6',$nonce,$sink);test('uncommitted issue blocked',false);}catch(RuntimeException $ex){test('uncommitted issue blocked',$ex->getMessage()==='otp store unavailable'&&$calls===$before);}}finally{$pdo->rollBack();}
  // Controlled real lock contention; synthetic tags, no phone, code or API key in worker arguments.
  $gate=new PDO($dsn,'qa','disposable-test-only',$opts);$monitor=new PDO($dsn,'qa','disposable-test-only',$opts);
  $worker='require $argv[1];$in=json_decode(stream_get_contents(STDIN),true,8,JSON_THROW_ON_ERROR);$p=new PDO(getenv("SOKNA_PDO_DSN"),"events_runtime","disposable-runtime-only",[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);$s=new \SoknaEvents\OtpLab\PgOtpStore($p);echo json_encode($in[0]==="issue"?$s->issue(...$in[1]):$s->consume(...$in[1]));';
  $race=function(string $operation,array $inputs)use($gate,$monitor,$worker){$procs=[];$gate->beginTransaction();$gate->query('SELECT pg_advisory_xact_lock(724012,20)');try{foreach($inputs as $idx=>$input){$proc=proc_open([PHP_BINARY,'-r',$worker,__DIR__.'/../src/OtpLab.php'],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);if(!is_resource($proc))throw new RuntimeException('worker failed');fwrite($pipes[0],json_encode([$operation,$input],JSON_THROW_ON_ERROR));fclose($pipes[0]);$procs[]=[$proc,$pipes];$until=microtime(true)+6;do{$waiting=(int)$monitor->query("SELECT count(DISTINCT pid) FROM pg_stat_activity WHERE usename='events_runtime' AND datname=current_database() AND wait_event_type='Lock' AND cardinality(pg_blocking_pids(pid))>0 AND query LIKE 'SELECT events_core.otp_lab_".$operation."(%'")->fetchColumn();if($waiting===$idx+1)break;usleep(25000);}while(microtime(true)<$until);test($operation.' distinct waiters '.($idx+1),$waiting===$idx+1);}$gate->commit();$result=[];foreach($procs as [$proc,$pipes]){$result[]=json_decode(stream_get_contents($pipes[1]),true,8,JSON_THROW_ON_ERROR);fclose($pipes[1]);fclose($pipes[2]);if(proc_close($proc)!==0)throw new RuntimeException('worker exit');}$procs=[];return $result;}finally{if($gate->inTransaction())$gate->rollBack();foreach($procs as [$proc,$pipes]){if(is_resource($proc))proc_terminate($proc);foreach($pipes as $pipe)if(is_resource($pipe))fclose($pipe);if(is_resource($proc))proc_close($proc);}}};
  $id1='aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaa1';$id2='aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaa2';$tag=str_repeat('e',64);$it=str_repeat('f',64);$bt=str_repeat('0',64);$vt=str_repeat('1',64);
  test('concurrent issue exactly one claim',$race('issue',[[$id1,$tag,$it,$bt,$vt],[$id2,$tag,$it,$bt,$vt]])===[true,false]);
  test('concurrent verify exactly one consume',$race('consume',[[$id1,$tag,$bt,$vt],[$id1,$tag,$bt,$vt]])===[true,false]);
  // Isolated fixture rows for global hourly quota, no SMS dispatch.
  $admin->exec("INSERT INTO public_otp_lab(id,phone_tag,ip_tag,browser_tag,verifier,issued_at,expires_at) SELECT gen_random_uuid(),repeat('a',64),repeat('b',64),repeat('c',64),repeat('d',64),now(),now()+interval '3 minutes' FROM generate_series(1,100)");
  $before=$calls;test('global hourly cap prevents dispatch',$otp->request('09000000099','192.0.2.99',$nonce,$sink)===null&&$calls===$before);
 }finally{$admin->exec('REVOKE EXECUTE ON FUNCTION '.$signature.' FROM events_runtime');}
 denied('staff issue closed after test',fn()=>$store->issue('aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',str_repeat('a',64),str_repeat('b',64),str_repeat('c',64),str_repeat('d',64)));
 test('legacy reservations and ticket preserved',(int)query($admin,'SELECT count(*) FROM tickets WHERE id=? AND status=\'active\'',[$r['ticket_id']])->fetchColumn()===1);
}finally{file_put_contents(__DIR__.'/otp-pdo-results.json',json_encode(['scope'=>'disposable PostgreSQL 001–020 lab, fake SMS sink only','checks'=>$checks,'all_pass'=>!in_array(false,array_column($checks,'passed'),true)],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));echo count($checks)." checks\n";}
