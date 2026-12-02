<?php
declare(strict_types=1);
require __DIR__.'/account_seed.php';require __DIR__.'/../src/AccountLab.php';require __DIR__.'/../src/ContinuityLab.php';require __DIR__.'/../src/OwnerTicketDetailLab.php';require __DIR__.'/../src/TicketDelivery.php';require __DIR__.'/../src/OwnerTicketMaterialLab.php';
use SoknaEvents\AccountLab\{AccountLab,ContinuityLab,OwnerTicketMaterialLab};use SoknaEvents\{TicketCrypto,TicketKeyring};
$checks=[];
try {
 $pub=new PDO($dsn,'events_account_qa','disposable-account-only',$opts);$key=random_bytes(32);$otp=new AccountLab($pub,$key);$c=new ContinuityLab($pub,$key);
 $oldKey=random_bytes(32);$old=new TicketCrypto($oldKey,'qa-v1');$ring=new TicketKeyring([['version'=>'qa-v1','key'=>base64_encode($oldKey)],['version'=>'qa-v2','key'=>base64_encode(random_bytes(32))]],'qa-v2');$svc=new OwnerTicketMaterialLab($pub,$key,$ring);
 function enroll($otp,$c,$mobile,$ip){$nonce=AccountLab::nonce();$code='';$id=$otp->request($mobile,$ip,$nonce,function($m,$v)use(&$code){$code=$v;});$a=$c->login($id,$mobile,$nonce,$code,ContinuityLab::newSecret());if(!is_array($a))throw new RuntimeException('fixture enrollment failed');return [$nonce,$a];}
 $admin->exec(file_get_contents(__DIR__.'/../candidate/024_account_continuity_lab.sql'));
 $admin->exec(file_get_contents(__DIR__.'/../candidate/owner_ticket_material_lab.sql'));
 $admin->exec('GRANT EXECUTE ON FUNCTION account_lab_login(uuid,text,text,text,text,text),account_lab_ticket_material(text,text,uuid,uuid) TO events_account_qa');
 [$n1,$l1]=enroll($otp,$c,'09000000701','192.0.2.1');[$n2,$l2]=enroll($otp,$c,'09000000702','192.0.2.2');
 $rid=$h['reservation_id'];$tid=$r['ticket_id'];$get=fn()=> $svc->retrieve($l1['token'],$n1,$e,$rid);
 $audits=fn()=>(int)$admin->query("SELECT count(*) FROM audit_events WHERE action='ticket.owner_material_requested'")->fetchColumn();
 test('legacy fixture not owned',$get()===null&&$audits()===0);
 // Replace only the synthetic existing fixture material with a known disposable key version.
 $issued=$old->issue($e,$rid);$expected=$old->decrypt($issued['ciphertext'],$e,$rid);
 query($admin,'UPDATE tickets SET token_hash=?,token_ciphertext=?,key_version=? WHERE id=?',[$issued['hash'],$issued['ciphertext'],$issued['version'],$tid]);
 query($admin,'UPDATE reservations SET public_account_lab_id=? WHERE id=?',[$l1['account'],$rid]);
 $before=(int)$admin->query('SELECT count(*) FROM tickets')->fetchColumn();$paid=(int)$admin->query('SELECT count(*) FROM payment_entries')->fetchColumn();
 $v=$get();test('owner receives exact existing token after key rotation',is_array($v)&&hash_equals($expected,$v['token']));
 $fields=array_keys($v);sort($fields);test('safe response no encrypted material or account metadata',$fields===['display','event','reservation','token']&&$v['event']===$e&&$v['reservation']===$rid);
 $df=array_keys($v['display']);sort($df);test('card display exact allowlist',$df===['brand','event_title','first','last','quantity','starts_at','venue']&&$v['display']['quantity']===2);
 test('release audit attributed to owner not staff',$audits()===1&&query($admin,"SELECT actor_id IS NULL AND safe_after_json=jsonb_build_object('account_id',?::text) FROM audit_events WHERE action='ticket.owner_material_requested'",[$l1['account']])->fetchColumn()===true);
 test('repeated retrieval identical no new ticket',$get()===$v&&$audits()===2&&(int)$admin->query('SELECT count(*) FROM tickets')->fetchColumn()===$before);
 test('other account denied',$svc->retrieve($l2['token'],$n2,$e,$rid)===null);
 test('wrong browser denied',$svc->retrieve($l1['token'],$n2,$e,$rid)===null);
 $other='a3000000-0000-4000-8000-000000000099';test('unknown event denied',$svc->retrieve($l1['token'],$n1,$other,$rid)===null);
 test('unknown reservation denied',$svc->retrieve($l1['token'],$n1,$e,$other)===null);
 test('invalid input denied',$svc->retrieve('bad',$n1,$e,$rid)===null);
 test('denials do not record release',$audits()===2);
 denied('public role cannot read direct material',fn()=>$pub->query('SELECT token_ciphertext FROM events_core.tickets'));
 denied('staff runtime cannot invoke owner boundary',fn()=>$pdo->query('SELECT events_core.account_lab_ticket_material(NULL,NULL,NULL,NULL)'));
 denied('account role cannot use staff boundary',fn()=>$pub->query('SELECT events_core.runtime_ticket_material(NULL,NULL,NULL)'));
 $pub->exec('BEGIN ISOLATION LEVEL REPEATABLE READ');try{$blocked=query($pub,'SELECT events_core.account_lab_ticket_material(?,?,?,?)',[hash('sha256',$l1['token']),hash_hmac('sha256','sokna-otp-lab-v1|browser|'.$n1,$key),$e,$rid])->fetchColumn()===null;}finally{$pub->rollBack();}test('incompatible isolation rejected',$blocked&&$audits()===2);
 query($admin,'UPDATE reservations SET admitted_count=quantity WHERE id=?',[$rid]);test('fully admitted denied',$get()===null);query($admin,'UPDATE reservations SET admitted_count=1 WHERE id=?',[$rid]);
 query($admin,"UPDATE events SET status='completed' WHERE id=?",[$e]);test('completed event denied',$get()===null);query($admin,"UPDATE events SET status='active' WHERE id=?",[$e]);
 query($admin,"UPDATE tickets SET status='revoked',revoked_at=now() WHERE id=?",[$tid]);test('revoked ticket denied',$get()===null);query($admin,"UPDATE tickets SET status='active',revoked_at=NULL WHERE id=?",[$tid]);
 query($admin,'UPDATE public_account_lab SET enabled=false WHERE id=?',[$l1['account']]);test('disabled owner denied',$get()===null);query($admin,'UPDATE public_account_lab SET enabled=true WHERE id=?',[$l1['account']]);
 $otp->logout($l1['token'],$n1);test('logged out owner denied',$get()===null);
 test('no financial or ticket mutation by retrieval',(int)$admin->query('SELECT count(*) FROM payment_entries')->fetchColumn()===$paid&&(int)$admin->query('SELECT count(*) FROM tickets')->fetchColumn()===$before&&$audits()===2);
}finally{$pass=count($checks)===22&&!in_array(false,array_column($checks,'passed'),true);file_put_contents(__DIR__.'/owner-material-pdo-results.json',json_encode(['scope'=>'disposable PostgreSQL synthetic material release only','checks'=>$checks,'all_pass'=>$pass],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));if(!$pass)throw new RuntimeException('material qualification incomplete');}
