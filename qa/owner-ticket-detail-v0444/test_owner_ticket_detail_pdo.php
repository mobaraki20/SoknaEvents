<?php
declare(strict_types=1);
require __DIR__.'/account_seed.php';require __DIR__.'/../src/AccountLab.php';require __DIR__.'/../src/ContinuityLab.php';require __DIR__.'/../src/OwnerTicketDetailLab.php';
use SoknaEvents\AccountLab\{AccountLab,ContinuityLab,OwnerTicketDetailLab};
$checks=[];
try {
 $pub=new PDO($dsn,'events_account_qa','disposable-account-only',$opts);$key=random_bytes(32);$otp=new AccountLab($pub,$key);$c=new ContinuityLab($pub,$key);$d=new OwnerTicketDetailLab($pub,$key);
 function enroll($otp,$c,$mobile,$ip){$nonce=AccountLab::nonce();$code='';$id=$otp->request($mobile,$ip,$nonce,function($m,$v)use(&$code){$code=$v;});$a=$c->login($id,$mobile,$nonce,$code,ContinuityLab::newSecret());if(!is_array($a))throw new RuntimeException('fixture enrollment failed');return [$nonce,$a];}
 $admin->exec(file_get_contents(__DIR__.'/../candidate/024_account_continuity_lab.sql'));
 $admin->exec(file_get_contents(__DIR__.'/../candidate/owner_ticket_detail_lab.sql'));
 $admin->exec('GRANT EXECUTE ON FUNCTION account_lab_login(uuid,text,text,text,text,text),account_lab_ticket_detail(text,text,uuid) TO events_account_qa');
 [$n1,$l1]=enroll($otp,$c,'09000000601','192.0.2.1');[$n2,$l2]=enroll($otp,$c,'09000000602','192.0.2.2');
 $rid=$h['reservation_id'];$get=fn()=> $d->detail($l1['token'],$n1,$rid);
 test('legacy confirmed reservation is not owned',$get()===null);
 // Synthetic existing fixture only. No claim/transfer route is created.
 query($admin,'UPDATE reservations SET public_account_lab_id=? WHERE id=?',[$l1['account'],$rid]);
 $v=$get();test('owner gets correct reservation and event',$v['reservation']===$rid&&$v['event']===$e);
 test('confirmed partial admission image advisory',$v['status']==='confirmed'&&$v['ticket_status']==='issued'&&$v['image_available']===true&&$v['remaining']===1);
 $fields=array_keys($v);sort($fields);test('exact safe projection',$fields===['booking_code','event','event_status','image_available','quantity','remaining','reservation','starts_at','status','ticket_status','title','venue']);
 test('foreign owner denied',$d->detail($l2['token'],$n2,$rid)===null);
 test('wrong browser denied',$d->detail($l1['token'],$n2,$rid)===null);
 test('unknown reservation same null',$d->detail($l1['token'],$n1,'a3000000-0000-4000-8000-000000000099')===null);
 test('random token denied',$d->detail(AccountLab::nonce(),$n1,$rid)===null);
 test('malformed token rejected',$d->detail('bad',$n1,$rid)===null);
 $held=query($admin,"SELECT id FROM reservations WHERE event_id=? AND status='held' LIMIT 1",[$e])->fetchColumn();
 if(!is_string($held))throw new RuntimeException('fixture held reservation unavailable');
 query($admin,'UPDATE reservations SET public_account_lab_id=? WHERE id=?',[$l1['account'],$held]);
 $hv=$d->detail($l1['token'],$n1,$held);test('held not yet issued',$hv['status']==='held'&&$hv['ticket_status']==='not_issued'&&$hv['image_available']===false);
 query($admin,"UPDATE reservations SET expires_at=now()-interval '1 second' WHERE id=?",[$held]);
 test('expired hold derived without mutation',$d->detail($l1['token'],$n1,$held)['status']==='expired'&&query($admin,'SELECT status FROM reservations WHERE id=?',[$held])->fetchColumn()==='held');
 query($admin,"UPDATE reservations SET status='cancelled' WHERE id=?",[$held]);test('cancelled reservation no image',$d->detail($l1['token'],$n1,$held)['status']==='cancelled'&&$d->detail($l1['token'],$n1,$held)['image_available']===false);
 $audit=(int)$admin->query('SELECT count(*) FROM audit_events')->fetchColumn();$ticket=(int)$admin->query('SELECT count(*) FROM tickets')->fetchColumn();
 test('repeated reads have no audit or ticket writes',$get()===$v&&(int)$admin->query('SELECT count(*) FROM audit_events')->fetchColumn()===$audit&&(int)$admin->query('SELECT count(*) FROM tickets')->fetchColumn()===$ticket);
 denied('direct ticket material read denied',fn()=>$pub->query('SELECT token_ciphertext FROM events_core.tickets'));
 denied('staff runtime cannot execute owner projection',fn()=>$pdo->query('SELECT events_core.account_lab_ticket_detail(NULL,NULL,NULL)'));
 query($admin,"UPDATE reservations SET admitted_count=quantity WHERE id=?",[$rid]);test('fully admitted image unavailable',$get()['image_available']===false&&$get()['remaining']===0);
 query($admin,"UPDATE reservations SET admitted_count=1 WHERE id=?",[$rid]);
 query($admin,"UPDATE events SET status='completed' WHERE id=?",[$e]);test('completed event image unavailable',$get()['image_available']===false);
 query($admin,"UPDATE events SET status='active' WHERE id=?",[$e]);
 query($admin,"UPDATE tickets SET status='revoked',revoked_at=now() WHERE id=?",[$r['ticket_id']]);test('revoked ticket image unavailable',$get()['image_available']===false&&$get()['ticket_status']==='revoked');
 query($admin,"UPDATE public_account_lab SET enabled=false WHERE id=?",[$l1['account']]);test('disabled owner denied',$get()===null);
 query($admin,"UPDATE public_account_lab SET enabled=true WHERE id=?",[$l1['account']]);
 $otp->logout($l1['token'],$n1);test('logout denies detail',$get()===null);
 test('other account still active',$otp->session($l2['token'],$n2)===$l2['account']);
} finally { $pass=count($checks)===21&&!in_array(false,array_column($checks,'passed'),true);file_put_contents(__DIR__.'/owner-ticket-detail-pdo-results.json',json_encode(['scope'=>'disposable PostgreSQL 001–024 synthetic fixture, advisory detail only','checks'=>$checks,'all_pass'=>$pass],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));if(!$pass)throw new RuntimeException('detail qualification incomplete'); }
