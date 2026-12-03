<?php
declare(strict_types=1);
require __DIR__.'/TransactionCore.php';
use SoknaEvents\SharedHost\TransactionCore as C;
if(getenv('GITHUB_ACTIONS')!=='true'||getenv('SOKNA_DISPOSABLE_DB')!=='YES'||!preg_match('/^[1-9][0-9]{0,4}$/D',(string)getenv('DB_PORT')))throw new RuntimeException('CI only');
function db():PDO{return new PDO('mysql:host=127.0.0.1;port='.getenv('DB_PORT').';dbname=sokna_shared_qa;charset=utf8mb4','events_qa','disposable-ci-only',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);}
function q(PDO $p,string $s,array $a=[]):PDOStatement{$q=$p->prepare($s);$q->execute($a);return $q;}
function id(int $n):string{return sprintf('00000000-0000-4000-8000-%012d',$n);}
function check(string $n,bool $ok):void{if(!$ok)throw new RuntimeException($n);echo "PASS $n\n";}
function reject(callable $f,string $reason,string $label):void{try{$f();}catch(RuntimeException $e){if($e->getMessage()!==$reason)throw $e;check($label,true);return;}throw new RuntimeException($label);}
function body(int $e,int $t,string $amount='125000',int $qty=1,?string $key=null):array{return ['event'=>id($e),'type'=>id($t),'first'=>'مهمان','last'=>'آزمایشی','quantity'=>$qty,'key'=>$key??bin2hex(random_bytes(16)),'event_version'=>1,'expected_amount_irr'=>$amount,'code'=>null];}
$phone='+989120000000';$p=db();$g=new C($p);
if(($argv[1]??'')==='race'){
 while(!is_file($argv[2]))usleep(1000);
 try{
  if($argv[3]==='public')$g->holdPublic($phone,body(906,916));
  else $g->holdStandard(id(901),'1',['event'=>id(906),'type'=>id(916),'first'=>'Staff','last'=>'QA','phone'=>null,'source'=>'in_person','quantity'=>1,'key'=>'qa-staff-race']);
  echo 'held';
 }catch(RuntimeException $e){if($e->getMessage()!=='capacity insufficient')throw $e;echo 'capacity';}exit;
}
check('existing schema and ordinary account retained',(int)$p->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()")->fetchColumn()===25);
$hash=password_hash('disposable-public-qa-only',PASSWORD_ARGON2ID);
q($p,"INSERT INTO users VALUES(?,'installation',?,?,1,1,UTC_TIMESTAMP(6))",[id(901),'qa-public-staff',$hash]);
q($p,"INSERT INTO roles VALUES(?,'qa-public-staff-role')",[id(902)]);q($p,"INSERT INTO role_permissions VALUES(?,'reservations.write')",[id(902)]);q($p,'INSERT INTO user_roles VALUES(?,?)',[id(901),id(902)]);
foreach([903=>8,904=>2,905=>1,906=>1,907=>4,908=>4] as $e=>$capacity){
 q($p,"INSERT INTO events(id,org_id,title,venue,timezone,starts_at,ends_at,capacity,status,registration_status,version) VALUES(?,'installation','QA public','QA','Asia/Tehran',UTC_TIMESTAMP(6)+INTERVAL 1 DAY,UTC_TIMESTAMP(6)+INTERVAL 2 DAY,?,'scheduled','open',1)",[id($e),$capacity]);
 q($p,'INSERT INTO event_access VALUES(?,?)',[id(901),id($e)]);
 q($p,"INSERT INTO ticket_types VALUES(?,?,'QA type',?,?,1)",[id($e+10),id($e),$e===905?0:125000,$e===904?1:null]);
 q($p,"INSERT INTO event_public_content(event_id,slug,visibility,summary,publish_at,version) VALUES(?,?,'public','QA',UTC_TIMESTAMP(6)-INTERVAL 1 SECOND,1)",[id($e),'qa-public-'.$e]);
}
check('legacy catalog contract unchanged; checkout detail opts into version',!array_key_exists('event_version',$g->publicDetail('qa-public-903'))&&$g->publicDetail('qa-public-903',true)['event_version']===1);
reject(fn()=>$g->holdPublic($phone,body(903,913)),'public checkout unavailable','unprovisioned public audit actor fails closed');
q($p,"INSERT INTO users VALUES(?,'installation',?,?,0,1,UTC_TIMESTAMP(6))",[C::PUBLIC_AUDIT_ACTOR,C::PUBLIC_AUDIT_NAME,password_hash(bin2hex(random_bytes(32)),PASSWORD_ARGON2ID)]);
check('system audit actor cannot authenticate',$g->lookup(C::PUBLIC_AUDIT_NAME)===null&&!$g->valid(C::PUBLIC_AUDIT_ACTOR,'1'));
reject(fn()=>$g->holdPublic($phone,body(903,913,'1')),'quote changed','tampered expected price rejected');
reject(fn()=>$g->holdPublic($phone,array_replace(body(903,913),['event_version'=>2])),'quote changed','stale event version rejected');
q($p,"UPDATE events SET group_min=3,group_percent=20,gift_paid=2,gift_free=1 WHERE id=?",[id(903)]);
$b=body(903,913,'250000',3);$count=(int)$p->query('SELECT COUNT(*) FROM reservations')->fetchColumn();
$quote=$g->quotePublic(array_intersect_key($b,array_flip(['event','type','quantity','code'])));
check('actual quote reuses automatic gift pricing without a reservation',$quote['event_version']===1&&$quote['gross_irr']==='375000'&&$quote['discount_irr']==='125000'&&$quote['amount_irr']==='250000'&&$quote['discount_kind']==='gift'&&(int)$p->query('SELECT COUNT(*) FROM reservations')->fetchColumn()===$count);
$r=$g->holdPublic($phone,$b);
check('same integer automatic gift pricing as staff',$r['amount_irr']==='250000'&&$r['gross_irr']==='375000'&&$r['automatic_offer']['kind']==='gift');
$row=q($p,'SELECT * FROM reservations WHERE id=?',[$r['reservation_id']])->fetch(PDO::FETCH_ASSOC);
check('public source and verified mobile persisted without staff impersonation',$row['created_by']===null&&$row['phone_snapshot']===$phone&&$row['source']==='web'&&$row['status']==='held');
check('public hold lasts fifteen minutes',(int)q($p,'SELECT TIMESTAMPDIFF(SECOND,created_at,expires_at) FROM reservations WHERE id=?',[$r['reservation_id']])->fetchColumn()===900);
check('exact public replay returns same reservation',$g->holdPublic($phone,$b)==$r);
reject(fn()=>$g->holdPublic('+989120000001',$b),'idempotency mismatch','different verified mobile cannot replay same key');
reject(fn()=>$g->holdPublic($phone,array_replace($b,['first'=>'Changed'])),'idempotency mismatch','changed request cannot replay same key');
reject(fn()=>$g->holdPublic($phone,body(903,913)),'active public hold','one active public hold per phone and event');
check('reservation status requires matching phone key and ID',$g->publicReservation($phone,$r['reservation_id'],$b['key'])['amount_irr']==='250000'&&$g->publicReservation('+989120000001',$r['reservation_id'],$b['key'])===null&&$g->publicReservation($phone,$r['reservation_id'],bin2hex(random_bytes(16)))===null&&$g->publicReservation($phone,id(903),$b['key'])===null);
q($p,"UPDATE event_public_content SET visibility='draft',publish_at=NULL WHERE event_id=?",[id(907)]);
reject(fn()=>$g->holdPublic($phone,body(907,917)),'public event unavailable','unpublished event cannot be booked');
q($p,"UPDATE events SET registration_status='paused' WHERE id=?",[id(908)]);
reject(fn()=>$g->holdPublic($phone,body(908,918)),'registration closed','paused event cannot be booked');
reject(fn()=>$g->holdPublic($phone,body(904,913)),'invalid ticket type','cross event type rejected');
$r2=$g->holdPublic($phone,body(904,914));
reject(fn()=>$g->quotePublic(['event'=>id(904),'type'=>id(914),'quantity'=>1,'code'=>null]),'capacity insufficient','quote observes occupied ticket quota');
reject(fn()=>$g->holdPublic('+989120000001',body(904,914)),'capacity insufficient','public shares ticket quota');
q($p,'UPDATE reservations SET expires_at=UTC_TIMESTAMP(6)-INTERVAL 1 SECOND WHERE id=?',[$r2['reservation_id']]);
check('expired public hold releases quota',$g->holdPublic('+989120000001',body(904,914))['status']==='held');
$free=$g->holdPublic($phone,body(905,915,'0'));
check('free reservation is a hold only, no issued ticket or payment',q($p,'SELECT COUNT(*) FROM payment_entries WHERE reservation_id=?',[$free['reservation_id']])->fetchColumn()==0&&q($p,'SELECT COUNT(*) FROM tickets WHERE reservation_id=?',[$free['reservation_id']])->fetchColumn()==0);
check('public audit explicit and committed with reservation',q($p,"SELECT COUNT(*) FROM audit_events WHERE entity_id=? AND actor_id=? AND action='public.reservation.held'",[$r['reservation_id'],C::PUBLIC_AUDIT_ACTOR])->fetchColumn()==1);
$barrier=sys_get_temp_dir().'/qa-public-race-'.bin2hex(random_bytes(12));$workers=[];
foreach(['staff','public'] as $kind){$proc=proc_open([PHP_BINARY,__FILE__,'race',$barrier,$kind],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);if(!is_resource($proc))throw new RuntimeException('worker');fclose($pipes[0]);$workers[]=[$proc,$pipes];}
touch($barrier);$out=[];try{foreach($workers as [$proc,$pipes]){$out[]=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);if(proc_close($proc)!==0)throw new RuntimeException($err);}}finally{unlink($barrier);}
sort($out);check('staff and public competing for last seat share capacity lock',$out===['capacity','held']&&q($p,'SELECT COUNT(*) FROM reservations WHERE event_id=?',[id(906)])->fetchColumn()==1);

$ring=new \SoknaEvents\TicketKeyring([['version'=>'qa-owner','key'=>base64_encode(random_bytes(32))]],'qa-owner');
foreach(['reservations.confirm','payments.manual','tickets.distribute','events.manage','admission.confirm:event'] as $perm)q($p,'INSERT INTO role_permissions VALUES(?,?)',[id(902),$perm]);
$rid=$r['reservation_id'];$event=id(903);
check('held reservation cannot expose owner ticket',$g->retrievePublicTicket($phone,$rid,$b['key'],$ring)===null);
$g->confirmManual(id(901),'1',['event'=>$event,'reservation'=>$rid,'amount_irr'=>'250000','method'=>'cash','reference'=>null,'key'=>bin2hex(random_bytes(16))],$ring->activeCrypto());
$owner=$g->retrievePublicTicket($phone,$rid,$b['key'],$ring);
check('same historic ticket for customer and authorized staff',is_array($owner)&&$owner===$g->retrieveTicket(id(901),'1',$event,$rid,$ring));
check('owner material requires original key and phone',$g->retrievePublicTicket('+989120000001',$rid,$b['key'],$ring)===null&&$g->retrievePublicTicket($phone,$rid,bin2hex(random_bytes(16)),$ring)===null);
$ledger=q($p,'SELECT * FROM payment_entries WHERE reservation_id=?',[$rid])->fetchAll(PDO::FETCH_ASSOC);
$body=['event'=>$event,'reservation'=>$rid,'ticket_version'=>1,'reason'=>'Synthetic lost ticket','key'=>bin2hex(random_bytes(16))];
reject(fn()=>$g->reissueTicket(id(3),'1',$body,$ring->activeCrypto()),'forbidden','outside event staff cannot replace ticket');
q($p,"DELETE FROM role_permissions WHERE role_id=? AND permission='tickets.distribute'",[id(902)]);
reject(fn()=>$g->reissueTicket(id(901),'1',$body,$ring->activeCrypto()),'forbidden','event management alone cannot replace ticket');
q($p,"INSERT INTO role_permissions VALUES(?,'tickets.distribute')",[id(902)]);
$new=$g->reissueTicket(id(901),'1',$body,$ring->activeCrypto());
check('replacement safe response and exact replay',$new['ticket_version']===2&&!isset($new['token'])&&$g->reissueTicket(id(901),'1',$body,$ring->activeCrypto())==$new);
reject(fn()=>$g->reissueTicket(id(901),'1',array_replace($body,['reason'=>'Changed']),$ring->activeCrypto()),'idempotency mismatch','changed replacement replay rejected');
$next=$g->retrievePublicTicket($phone,$rid,$b['key'],$ring);
check('new QR only; historic display unchanged',$next['token']!==$owner['token']&&$next['display']===$owner['display']);
check('one active and one revoked ticket with unchanged financial history',q($p,"SELECT COUNT(*) FROM tickets WHERE reservation_id=? AND status='active'",[$rid])->fetchColumn()==1&&q($p,"SELECT COUNT(*) FROM tickets WHERE reservation_id=? AND status='revoked'",[$rid])->fetchColumn()==1&&q($p,'SELECT * FROM payment_entries WHERE reservation_id=?',[$rid])->fetchAll(PDO::FETCH_ASSOC)===$ledger);
check('old QR invalid immediately',$g->previewQr(id(901),'1',$event,$owner['token'])['status']==='invalid');
reject(fn()=>$g->reissueTicket(id(901),'1',array_replace($body,['key'=>bin2hex(random_bytes(16))]),$ring->activeCrypto()),'stale ticket','stale expected ticket version rejected');
q($p,"UPDATE events SET admission_from=UTC_TIMESTAMP(6)-INTERVAL 1 HOUR,admission_to=UTC_TIMESTAMP(6)+INTERVAL 1 HOUR WHERE id=?",[$event]);
$g->admitQr(id(901),'1',$event,$next['token'],1,bin2hex(random_bytes(16)));
reject(fn()=>$g->reissueTicket(id(901),'1',array_replace($body,['ticket_version'=>2,'key'=>bin2hex(random_bytes(16))]),$ring->activeCrypto()),'reissue unavailable','partial admission forbids replacement');
check('partial admission retains same owner token',$g->retrievePublicTicket($phone,$rid,$b['key'],$ring)['token']===$next['token']);
$g->admitQr(id(901),'1',$event,$next['token'],2,bin2hex(random_bytes(16)));
check('fully admitted ticket unavailable to owner',$g->retrievePublicTicket($phone,$rid,$b['key'],$ring)===null);
echo "PUBLIC_TICKET_DB_QA_PASS; NO PAYMENT OR PRODUCT ROUTE ENABLED\n";

