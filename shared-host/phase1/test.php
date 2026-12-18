<?php
declare(strict_types=1);
require __DIR__.'/TransactionCore.php';
use SoknaEvents\SharedHost\TransactionCore;
// This script creates fixtures only on a fresh isolated CI database, never on a host.
if(getenv('GITHUB_ACTIONS')!=='true'||getenv('SOKNA_DISPOSABLE_DB')!=='YES'||!preg_match('/^[1-9][0-9]{0,4}$/D',(string)getenv('DB_PORT')))throw new RuntimeException('CI only');
function db():PDO{return new PDO('mysql:host=127.0.0.1;port='.getenv('DB_PORT').';dbname=sokna_shared_qa;charset=utf8mb4','events_qa','disposable-ci-only',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);}
function check(string $n,bool $v):void{echo ($v?'PASS ':'FAIL ').$n.PHP_EOL;if(!$v)throw new RuntimeException($n);}
function reject(callable $f,string $reason):void{try{$f();}catch(RuntimeException $e){if($e->getMessage()===$reason)return;throw $e;}throw new RuntimeException('expected rejection: '.$reason);}
function id(int $n):string{return sprintf('00000000-0000-4000-8000-%012d',$n);}
function body(int $event,int $type,string $key,int $qty=1):array{return ['event'=>id($event),'type'=>id($type),'first'=>'مهمان','last'=>'آزمایشی','phone'=>null,'source'=>'in_person','quantity'=>$qty,'key'=>$key];}
function execq(PDO $p,string $s,array $a=[]):void{$q=$p->prepare($s);$q->execute($a);}
if(($argv[1]??'')==='worker'){
 $g=new TransactionCore(db());$actor=(int)$argv[2];$barrier=$argv[3];$deadline=microtime(true)+10;
 while(!is_file($barrier)){if(microtime(true)>$deadline)exit(5);usleep(1000);}
 try{$g->holdStandard(id($actor),'1',body(13,23,'race-'.$actor));echo 'held';}catch(RuntimeException $e){if($e->getMessage()!=='capacity insufficient')throw $e;echo 'capacity';}exit;
}

if(($argv[1]??'')==='adjust-race-worker'){
 $job=json_decode(file_get_contents($argv[2]),true,32,JSON_THROW_ON_ERROR);
 $g=new TransactionCore(db());$actor=id($job['actor']);$deadline=microtime(true)+10;
 while(!is_file($argv[3])){if(microtime(true)>$deadline)exit(5);usleep(1000);}
 try{
  $r=match($job['op']){
   'confirm'=>$g->confirmManual($actor,'1',$job['body'],new \SoknaEvents\TicketCrypto(random_bytes(32),'qa-race')),
   'adjust'=>$g->adjustReservation($actor,'1',$job['body']),
   'admit'=>$g->admitQr($actor,'1',$job['event'],$job['token'],1,$job['key']),
   default=>throw new RuntimeException('unexpected worker operation')
  };echo json_encode(['ok'=>true,'result'=>$r],JSON_THROW_ON_ERROR);
 }catch(RuntimeException $e){if(!in_array($e->getMessage(),['stale reservation','reservation not confirmable','adjustment unavailable','invalid ticket','refund exceeds balance'],true))throw $e;echo json_encode(['ok'=>false,'reason'=>$e->getMessage()],JSON_THROW_ON_ERROR);}
 exit;
}

$p=db();$g=new TransactionCore($p);
check('dedicated empty schema and ordinary non-root account',(string)$p->query('SELECT DATABASE()')->fetchColumn()==='sokna_shared_qa'&&str_starts_with((string)$p->query('SELECT CURRENT_USER()')->fetchColumn(),'events_qa@')&&(int)$p->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()")->fetchColumn()===0);
$sql=preg_replace('/^--.*$/m','',file_get_contents(__DIR__.'/schema.sql'));foreach(explode(';',$sql) as $statement){$statement=trim($statement);if($statement!=='')$p->exec($statement);}
check('all 25 core tables are InnoDB',(int)$p->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND ENGINE='InnoDB'")->fetchColumn()===25);
$p->exec("INSERT INTO organizations VALUES('installation','QA','Asia/Tehran')");
$p->exec("INSERT INTO iam_mutex VALUES('installation')");
$hash=password_hash('disposable-test-only',PASSWORD_ARGON2ID);
foreach([1,2,3] as $i)execq($p,"INSERT INTO users VALUES(?,'installation',?,?,1,1,UTC_TIMESTAMP(6))",[id($i),'qa-'.$i,$hash]);
execq($p,"INSERT INTO roles VALUES(?,'qa-write')",[id(4)]);execq($p,"INSERT INTO role_permissions VALUES(?,'reservations.write')",[id(4)]);
foreach([1,2,3] as $i)execq($p,'INSERT INTO user_roles VALUES(?,?)',[id($i),id(4)]);
foreach([11=>4,12=>4,13=>1,14=>4] as $i=>$cap)execq($p,"INSERT INTO events(id,org_id,title,venue,timezone,starts_at,ends_at,capacity,status,registration_status,version) VALUES(?,'installation','QA','QA','Asia/Tehran',UTC_TIMESTAMP(6)+INTERVAL 1 DAY,UTC_TIMESTAMP(6)+INTERVAL 2 DAY,?,'scheduled','open',1)",[id($i),$cap]);
foreach([[1,11],[1,13],[1,14],[2,13],[3,12]] as [$u,$e])execq($p,'INSERT INTO event_access VALUES(?,?)',[id($u),id($e)]);
foreach([[21,11,125000,2],[22,12,100000,null],[23,13,100000,null],[24,14,0,null],[25,11,200000,null]] as [$t,$e,$price,$quota])execq($p,"INSERT INTO ticket_types VALUES(?,?,'QA type',?,?,1)",[id($t),id($e),$price,$quota]);
check('lookup and epoch preserved',password_verify('disposable-test-only',$g->lookup('qa-1')['hash'])&&$g->valid(id(1),'1')&&!$g->valid(id(1),'2'));
reject(fn()=>$g->holdStandard(id(1),'1',body(12,22,'outside')),'forbidden');check('event scope denied',true);
reject(fn()=>$g->holdStandard(id(1),'2',body(11,21,'stale')),'unauthorized');check('stale epoch denied',true);
$r=$g->holdStandard(id(1),'1',body(11,21,'first',2));check('integer money and quantity exact',$r['amount_irr']==='250000'&&$r['quantity']===2&&$r['status']==='held');
check('exact replay returns original id',$g->holdStandard(id(1),'1',body(11,21,'first',2))==$r&&(int)$p->query('SELECT COUNT(*) FROM reservations')->fetchColumn()===1);
reject(fn()=>$g->holdStandard(id(1),'1',body(11,21,'first')),'idempotency mismatch');check('changed replay rejected',true);
reject(fn()=>$g->holdStandard(id(1),'1',body(11,21,'quota')),'capacity insufficient');check('ticket quota enforced',true);
reject(fn()=>$g->holdStandard(id(1),'1',body(11,22,'wrong-type')),'invalid ticket type');check('cross-event ticket rejected',true);
$p->exec("UPDATE reservations SET expires_at=UTC_TIMESTAMP(6)-INTERVAL 1 SECOND");
check('expired hold releases quota',$g->holdStandard(id(1),'1',body(11,21,'fresh',2))['quantity']===2);
$g->holdStandard(id(1),'1',body(11,25,'other-type',2));
reject(fn()=>$g->holdStandard(id(1),'1',body(11,25,'event-full')),'capacity insufficient');check('event-wide capacity enforced across types',true);
execq($p,"UPDATE events SET registration_from=UTC_TIMESTAMP(6)+INTERVAL 1 HOUR WHERE id=?",[id(14)]);
reject(fn()=>$g->holdStandard(id(1),'1',body(14,24,'window')),'registration closed');check('registration window enforced',true);
execq($p,"UPDATE events SET registration_from=NULL WHERE id=?",[id(14)]);
$before=[];foreach(['reservations','reservation_items','idempotency_records'] as $t)$before[$t]=(int)$p->query("SELECT COUNT(*) FROM $t")->fetchColumn();
$p->exec('RENAME TABLE audit_events TO qa_audit_unavailable');
$failed=false;try{$g->holdStandard(id(1),'1',body(14,24,'rollback'));}catch(PDOException $e){$failed=true;}finally{$p->exec('RENAME TABLE qa_audit_unavailable TO audit_events');}
$unchanged=$failed;foreach($before as $t=>$count)$unchanged=$unchanged&&(int)$p->query("SELECT COUNT(*) FROM $t")->fetchColumn()===$count;
check('audit failure rolls back reservation, item and idempotency',$unchanged);
check('same key can retry after rollback; zero amount exact',$g->holdStandard(id(1),'1',body(14,24,'rollback'))['amount_irr']==='0');
execq($p,'UPDATE users SET auth_epoch=2 WHERE id=?',[id(1)]);
reject(fn()=>$g->holdStandard(id(1),'1',body(14,24,'after-revoke')),'unauthorized');check('epoch rotation rejects existing actor',!$g->valid(id(1),'1'));
execq($p,'UPDATE users SET auth_epoch=1 WHERE id=?',[id(1)]);
$barrier=sys_get_temp_dir().'/sokna-race-'.bin2hex(random_bytes(12));$workers=[];
foreach([1,2] as $actor){$proc=proc_open([PHP_BINARY,__FILE__,'worker',(string)$actor,$barrier],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);if(!is_resource($proc))throw new RuntimeException('worker failed');fclose($pipes[0]);$workers[]=[$proc,$pipes];}
touch($barrier);$out=[];try{foreach($workers as [$proc,$pipes]){$out[]=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);if(proc_close($proc)!==0)throw new RuntimeException('worker failure '.$err);}}finally{unlink($barrier);}
sort($out);check('concurrent independent actors cannot oversell',$out===['capacity','held']&&(int)$p->query("SELECT COUNT(*) FROM reservations WHERE event_id='".id(13)."'")->fetchColumn()===1);
$bad=false;try{execq($p,"UPDATE reservations SET admitted_count=quantity+1 WHERE id=?",[$r['reservation_id']]);}catch(PDOException){$bad=true;}check('database CHECK rejects invalid count',$bad);
$bad=false;try{execq($p,"UPDATE reservation_items SET event_id=? WHERE reservation_id=?",[id(12),$r['reservation_id']]);}catch(PDOException){$bad=true;}check('composite FK rejects mismatched event',$bad);
check('each persisted reservation has exactly one audit and item',(int)$p->query('SELECT COUNT(*) FROM reservations')->fetchColumn()===(int)$p->query('SELECT COUNT(*) FROM audit_events')->fetchColumn()&&(int)$p->query('SELECT COUNT(*) FROM reservations')->fetchColumn()===(int)$p->query('SELECT COUNT(*) FROM reservation_items')->fetchColumn());

// Automatic offers: current price and historical replay share the same transaction.
use SoknaEvents\SharedHost\AutomaticOffers;
check('maximum integer price and quantity do not overflow percent arithmetic',AutomaticOffers::calculate(100000,1000000000000,2,99,0,0)['discount_irr']==='99000000000000000');
check('no configured offer returns null',AutomaticOffers::calculate(3,125001,0,0,0,0)===null);
execq($p,"INSERT INTO role_permissions VALUES(?,'events.manage')",[id(4)]);
execq($p,"INSERT INTO events(id,org_id,title,venue,timezone,starts_at,ends_at,capacity,status,registration_status,version) VALUES(?,'installation','QA offers','QA','Asia/Tehran',UTC_TIMESTAMP(6)+INTERVAL 1 DAY,UTC_TIMESTAMP(6)+INTERVAL 2 DAY,20,'scheduled','open',1)",[id(15)]);
execq($p,'INSERT INTO event_access VALUES(?,?)',[id(1),id(15)]);
execq($p,"INSERT INTO ticket_types VALUES(?,?,'QA offer type',125001,NULL,1)",[id(26),id(15)]);
reject(fn()=>$g->setOffers(id(3),'1',id(15),1,3,20,2,1),'forbidden');check('offer edits require event management scope',true);
check('versioned offer management',$g->setOffers(id(1),'1',id(15),1,3,20,2,1)['version']===2);
reject(fn()=>$g->setOffers(id(1),'1',id(15),1,2,10,0,0),'stale or immutable event');check('stale offer edit refused',true);
$gift=$g->holdStandard(id(1),'1',body(15,26,'gift',3));
check('gift wins against smaller group offer',$gift['gross_irr']==='375003'&&$gift['discount_irr']==='125001'&&$gift['amount_irr']==='250002'&&$gift['automatic_offer']['kind']==='gift'&&$gift['automatic_offer']['event_version']===2);
$g->setOffers(id(1),'1',id(15),2,2,50,1,1);
$tie=$g->holdStandard(id(1),'1',body(15,26,'tie',2));check('equal discount favors gift',$tie['automatic_offer']['kind']==='gift'&&$tie['discount_irr']==='125001');
$g->setOffers(id(1),'1',id(15),3,3,33,0,0);
$group=$g->holdStandard(id(1),'1',body(15,26,'group',3));check('group discount rounds down in exact rials',$group['discount_irr']==='123750'&&$group['amount_irr']==='251253'&&$group['automatic_offer']['kind']==='group');
check('changed event offer preserves exact historical replay',$g->holdStandard(id(1),'1',body(15,26,'gift',3))==$gift);
$q=$p->prepare('SELECT i.unit_price_irr,i.discount_irr,i.line_total_irr,r.automatic_offer FROM reservation_items i JOIN reservations r ON r.id=i.reservation_id WHERE r.id=?');$q->execute([$gift['reservation_id']]);$stored=$q->fetch(PDO::FETCH_ASSOC);
check('base price, actual discount, final sale and event version retained',(string)$stored['unit_price_irr']==='125001'&&(string)$stored['discount_irr']==='125001'&&(string)$stored['line_total_irr']==='250002'&&json_decode($stored['automatic_offer'],true)==$gift['automatic_offer']);
check('single immutable-style audit per automatic offer and three management edits',(int)$p->query("SELECT COUNT(*) FROM audit_events WHERE action='reservation.automatic_offer'")->fetchColumn()===3&&(int)$p->query("SELECT COUNT(*) FROM audit_events WHERE action='event.offers'")->fetchColumn()===3);
$bad=false;try{execq($p,'UPDATE events SET group_percent=100 WHERE id=?',[id(15)]);}catch(PDOException){$bad=true;}check('database rejects invalid discount configuration',$bad);
echo "SHARED_HOST_STANDARD_HOLD_AND_OFFERS_PASS; NOT INSTALLABLE\n";

use SoknaEvents\TicketCrypto;
$crypto=new TicketCrypto(random_bytes(32),'qa-v1');
foreach(['reservations.confirm','payments.manual','tickets.distribute','admission.confirm:event','reservations.discount'] as $perm)execq($p,'INSERT INTO role_permissions VALUES(?,?)',[id(4),$perm]);
execq($p,"INSERT INTO brand_profiles(id,org_id,revision,display_name,product_name,profile_json,created_at) VALUES(?,'installation',1,'QA historical','Events','{}',UTC_TIMESTAMP(6))",[id(31)]);
execq($p,"INSERT INTO active_brands VALUES('installation',?)",[id(31)]);
execq($p,"INSERT INTO events(id,org_id,title,venue,timezone,starts_at,ends_at,admission_from,admission_to,capacity,status,registration_status,version,group_min,group_percent) VALUES(?,'installation','QA financial','QA venue','Asia/Tehran',UTC_TIMESTAMP(6)+INTERVAL 1 DAY,UTC_TIMESTAMP(6)+INTERVAL 2 DAY,UTC_TIMESTAMP(6)-INTERVAL 1 HOUR,UTC_TIMESTAMP(6)+INTERVAL 1 HOUR,20,'scheduled','open',1,2,20)",[id(16)]);
execq($p,'INSERT INTO event_access VALUES(?,?)',[id(1),id(16)]);
execq($p,"INSERT INTO ticket_types VALUES(?,?,'QA paid',125001,NULL,1)",[id(27),id(16)]);
execq($p,"INSERT INTO ticket_types VALUES(?,?,'QA free',0,NULL,1)",[id(28),id(16)]);
$m=body(16,27,str_repeat('a',32),2);
reject(fn()=>$g->holdDiscount(id(3),'1',$m,'fixed',100,'QA reason'),'forbidden');check('manual discount requires event scope',true);
$manual=$g->holdDiscount(id(1),'1',$m,'percent',10,'QA reason');
check('manual discount does not stack automatic offer',$manual['gross_irr']==='250002'&&$manual['discount_irr']==='25000'&&$manual['amount_irr']==='225002'&&!isset($manual['automatic_offer']));
check('manual reason persisted',($p->query("SELECT manual_discount_reason FROM reservations WHERE id='".$manual['reservation_id']."'")->fetchColumn())==='QA reason');
check('manual exact replay',$g->holdDiscount(id(1),'1',$m,'percent',10,'QA reason')==$manual);
reject(fn()=>$g->holdStandard(id(1),'1',$m),'idempotency mismatch');check('manual versus plain replay conflict',true);
reject(fn()=>$g->holdDiscount(id(1),'1',body(16,27,str_repeat('b',32)),'fixed',125001,'QA'),'discount outside paid amount');check('full manual discount denied',true);
function cb(string $res,string $amount,string $method,string $key,int $event=16):array{return ['event'=>id($event),'reservation'=>$res,'amount_irr'=>$amount,'method'=>$method,'reference'=>null,'key'=>$key];}
$conf=cb($manual['reservation_id'],'225002','cash','confirm-manual');
reject(fn()=>$g->confirmManual(id(3),'1',$conf,$crypto),'forbidden');check('confirm scope denied',true);
$wrong=$conf;$wrong['amount_irr']='225001';reject(fn()=>$g->confirmManual(id(1),'1',$wrong,$crypto),'amount or category mismatch');check('exact payable total enforced',true);
$wrong=$conf;$wrong['method']='none';reject(fn()=>$g->confirmManual(id(1),'1',$wrong,$crypto),'amount or category mismatch');check('paid reservation cannot use no-payment method',true);
execq($p,"DELETE FROM role_permissions WHERE role_id=? AND permission='payments.manual'",[id(4)]);
reject(fn()=>$g->confirmManual(id(1),'1',$conf,$crypto),'forbidden');check('separate financial permission required',true);
execq($p,"INSERT INTO role_permissions VALUES(?,'payments.manual')",[id(4)]);
$p->exec('RENAME TABLE audit_events TO qa_audit_unavailable');
$fail=false;try{$g->confirmManual(id(1),'1',$conf,$crypto);}catch(PDOException){$fail=true;}finally{$p->exec('RENAME TABLE qa_audit_unavailable TO audit_events');}
check('confirm audit failure rolls back ledger, ticket and reservation',$fail&&(int)$p->query('SELECT COUNT(*) FROM payment_entries')->fetchColumn()===0&&(int)$p->query('SELECT COUNT(*) FROM tickets')->fetchColumn()===0&&$p->query("SELECT status FROM reservations WHERE id='".$manual['reservation_id']."'")->fetchColumn()==='held');
$confirmed=$g->confirmManual(id(1),'1',$conf,$crypto);
check('payment and one encrypted ticket confirmed atomically',$confirmed['amount_irr']==='225002'&&$confirmed['status']==='confirmed'&&(string)$p->query('SELECT amount_irr FROM payment_entries')->fetchColumn()==='225002'&&(int)$p->query('SELECT COUNT(*) FROM tickets')->fetchColumn()===1);
check('confirmation replay returns original ticket',$g->confirmManual(id(1),'1',$conf,new TicketCrypto(random_bytes(32),'other'))==$confirmed);
$again=$conf;$again['key']='another-confirm';reject(fn()=>$g->confirmManual(id(1),'1',$again,$crypto),'reservation not confirmable');check('new key cannot charge twice',true);
$wrong=$conf;$wrong['reference']='changed';reject(fn()=>$g->confirmManual(id(1),'1',$wrong,$crypto),'idempotency mismatch');check('changed confirmation replay denied',true);
$material=$g->retrieveTicket(id(1),'1',id(16),$manual['reservation_id'],$crypto,'qa-v1');
$stored=$p->query('SELECT token_hash,token_ciphertext FROM tickets')->fetch(PDO::FETCH_ASSOC);
check('token encrypted and hash matches, never in confirm response',hash_equals($stored['token_hash'],hash('sha256',$material['token']))&&!str_contains($stored['token_ciphertext'],$material['token'])&&!str_contains(json_encode($confirmed),$material['token']));
reject(fn()=>$g->retrieveTicket(id(3),'1',id(16),$manual['reservation_id'],$crypto,'qa-v1'),'forbidden');check('ticket distribution scope enforced',true);
execq($p,"INSERT INTO brand_profiles(id,org_id,revision,display_name,product_name,profile_json,created_at) VALUES(?,'installation',2,'QA new','Events','{}',UTC_TIMESTAMP(6))",[id(32)]);
execq($p,"UPDATE active_brands SET brand_profile_id=? WHERE org_id='installation'",[id(32)]);
check('historical ticket display and token unchanged after brand switch',$g->retrieveTicket(id(1),'1',id(16),$manual['reservation_id'],$crypto,'qa-v1')===$material&&$material['display']['brand']==='QA historical');
$free=$g->holdStandard(id(1),'1',body(16,28,'free-confirm'));
$freeC=$g->confirmManual(id(1),'1',cb($free['reservation_id'],'0','none','free-payment'),$crypto);
check('free reservation issues ticket without financial receipt',$freeC['status']==='confirmed'&&(int)$p->query('SELECT COUNT(*) FROM payment_entries')->fetchColumn()===1&&(int)$p->query('SELECT COUNT(*) FROM tickets')->fetchColumn()===2);
$expired=$g->holdStandard(id(1),'1',body(16,27,'will-expire'));
execq($p,'UPDATE reservations SET expires_at=UTC_TIMESTAMP(6)-INTERVAL 1 SECOND WHERE id=?',[$expired['reservation_id']]);
reject(fn()=>$g->confirmManual(id(1),'1',cb($expired['reservation_id'],$expired['amount_irr'],'cash','late'),$crypto),'reservation not confirmable');check('expired hold cannot be revived',true);
check('bounded expiry idempotent',$g->expireHolds(id(1),'1',id(16),1)===1&&$g->expireHolds(id(1),'1',id(16),1)===0);
$token=$material['token'];check('QR preview only reads state',$g->previewQr(id(1),'1',id(16),$token)['status']==='valid'&&(int)$p->query('SELECT COUNT(*) FROM admissions')->fetchColumn()===0);
check('foreign-event token returns invalid',$g->previewQr(id(1),'1',id(11),$token)===['status'=>'invalid']);
reject(fn()=>$g->previewQr(id(3),'1',id(16),$token),'forbidden');check('QR scope enforced',true);
execq($p,'UPDATE events SET admission_to=UTC_TIMESTAMP(6)-INTERVAL 1 SECOND WHERE id=?',[id(16)]);
check('closed admission preview',$g->previewQr(id(1),'1',id(16),$token)['status']==='closed');
reject(fn()=>$g->admitQr(id(1),'1',id(16),$token,1,'closed'),'admission closed');
execq($p,'UPDATE events SET admission_to=UTC_TIMESTAMP(6)+INTERVAL 1 HOUR WHERE id=?',[id(16)]);
$ad=$g->admitQr(id(1),'1',id(16),$token,1,'admit-first');check('partial group admission exact',$ad['admitted']===1&&$ad['remaining']===1&&$g->previewQr(id(1),'1',id(16),$token)['status']==='partial');
 $replayed=$g->admitQr(id(1),'1',id(16),$token,1,'admit-first');
// MySQL native JSON canonicalizes object key order; compare exact key set and strict value types independently of order.
$expected=$ad;ksort($expected);ksort($replayed);
check('admission replay exact fields and types',$replayed===$expected);
check('admission replay does not add ledger row',(int)$p->query('SELECT COUNT(*) FROM admissions')->fetchColumn()===1);
reject(fn()=>$g->admitQr(id(1),'1',id(16),$token,2,'admit-first'),'idempotency mismatch');check('changed admission replay denied',true);
reject(fn()=>$g->admitQr(id(1),'1',id(16),$token,2,'too-many'),'admission exceeds remaining');check('admission cannot exceed quantity',true);
$history=$g->previewQr(id(1),'1',id(16),$token)['recent_admissions'];check('server admission history is exact and account scoped',count($history)===1&&$history[0]['quantity']===1&&$history[0]['by_current_account']===true&&array_keys($history[0])===['quantity','recorded_at','by_current_account','entry_source']&&$history[0]['entry_source']==='ticket_code');
reject(fn()=>$g->admitQr(id(1),'1',id(16),$token,1,'stale-preview',0),'stale admission preview');check('stale observed count cannot create another admission or receipt',(int)$p->query('SELECT COUNT(*) FROM admissions')->fetchColumn()===1&&(int)$p->query("SELECT COUNT(*) FROM idempotency_records WHERE scope='admit' AND idem_key='stale-preview'")->fetchColumn()===0);
$ad2=$g->admitQr(id(1),'1',id(16),$token,1,'admit-last',1);$boundReplay=$g->admitQr(id(1),'1',id(16),$token,1,'admit-last',1);$boundExpected=$ad2;ksort($boundReplay);ksort($boundExpected);check('bound admission exact replay remains idempotent',$boundReplay===$boundExpected);check('full admission and used state',$ad2['remaining']===0&&$g->previewQr(id(1),'1',id(16),$token)['status']==='used');
reject(fn()=>$g->retrieveTicket(id(1),'1',id(16),$manual['reservation_id'],$crypto,'qa-v1'),'ticket unavailable');check('used ticket cannot be redistributed',true);
$recent=$g->recentStaffRegistration(id(1),'1',id(16));check('recent registration returns own committed holds and confirms only',count(array_filter($recent['rows'],fn($x)=>$x['id']===$manual['reservation_id']&&$x['operation']==='confirm'&&$x['status']==='confirmed'))===1&&count($recent['rows'])<=10);reject(fn()=>$g->recentStaffRegistration(id(3),'1',id(16)),'forbidden');reject(fn()=>$g->recentStaffRegistration(id(1),'2',id(16)),'unauthorized');check('recent receipts enforce event scope and current epoch',true);
execq($p,'INSERT INTO event_access VALUES(?,?)',[id(2),id(16)]);try{$other=$g->previewQr(id(2),'1',id(16),$token)['recent_admissions'];check('authorized second account can see count and time but not identity or private keys',count($other)===2&&$other[0]['by_current_account']===false&&$other[1]['by_current_account']===false);check('recent registration never enumerates another account receipts',$g->recentStaffRegistration(id(2),'1',id(16))['rows']===[]);}finally{execq($p,'DELETE FROM event_access WHERE user_id=? AND event_id=?',[id(2),id(16)]);}
echo "SHARED_HOST_PAYMENT_TICKET_ADMISSION_PASS; NOT INSTALLABLE\n";

execq($p,"INSERT INTO role_permissions VALUES(?,'reservations.complimentary')",[id(4)]);
$guestBody=body(16,27,str_repeat('c',32),2);
reject(fn()=>$g->holdGuest(id(1),'1',$guestBody,'invited',null,'QA'),'invalid complimentary request');check('invited guest requires inviter',true);
$guest=$g->holdGuest(id(1),'1',$guestBody,'invited','QA inviter','QA event invitation');
$guestRow=$p->query("SELECT r.category,r.inviter_name,r.complimentary_reason,i.unit_price_irr,i.discount_irr,i.line_total_irr FROM reservations r JOIN reservation_items i ON i.reservation_id=r.id WHERE r.id='".$guest['reservation_id']."'")->fetch(PDO::FETCH_ASSOC);
check('complimentary retains base price and inviter with zero payable',$guest['amount_irr']==='0'&&$guestRow['category']==='invited'&&$guestRow['inviter_name']==='QA inviter'&&$guestRow['complimentary_reason']==='QA event invitation'&&(string)$guestRow['unit_price_irr']==='125001'&&(string)$guestRow['discount_irr']==='250002'&&(string)$guestRow['line_total_irr']==='0');
check('guest exact replay',$g->holdGuest(id(1),'1',$guestBody,'invited','QA inviter','QA event invitation')==$guest);
reject(fn()=>$g->holdStandard(id(1),'1',$guestBody),'idempotency mismatch');check('guest cannot be changed by replay',true);
$guestConf=$g->confirmManual(id(1),'1',cb($guest['reservation_id'],'0','none','guest-confirm'),$crypto);
check('complimentary ticket without payment',$guestConf['status']==='confirmed'&&(int)$p->query('SELECT COUNT(*) FROM payment_entries')->fetchColumn()===1);
execq($p,"INSERT INTO events(id,org_id,title,venue,timezone,starts_at,ends_at,capacity,status,registration_status,version,group_min,group_percent) VALUES(?,'installation','QA codes','QA','Asia/Tehran',UTC_TIMESTAMP(6)+INTERVAL 1 DAY,UTC_TIMESTAMP(6)+INTERVAL 2 DAY,50,'scheduled','open',1,2,20)",[id(17)]);
execq($p,'INSERT INTO event_access VALUES(?,?)',[id(1),id(17)]);
execq($p,"INSERT INTO ticket_types VALUES(?,?,'QA code type',100000,NULL,1)",[id(29),id(17)]);
$until=(new DateTimeImmutable('now',new DateTimeZone('Asia/Tehran')))->modify('+1 day')->format('Y-m-d\TH:i');
check('versioned event discount code creation',$g->setDiscountCode(id(1),'1',id(17),1,'SAVE10','percent',10,1,$until,false)['version']===2);
$weak=$g->holdCode(id(1),'1',body(17,29,str_repeat('d',32),2),'SAVE10');
check('automatic offer beats weaker code and consumes no code quota',$weak['code_applied']===false&&$weak['discount_irr']==='40000'&&(int)$p->query('SELECT COUNT(*) FROM reservations WHERE discount_code_id IS NOT NULL')->fetchColumn()===0);
$strong=$g->holdCode(id(1),'1',body(17,29,str_repeat('e',32)),'SAVE10');
check('winning code applied with exact price and durable identity',$strong['code_applied']===true&&$strong['amount_irr']==='90000'&&$strong['automatic_offer']['kind']==='code');
reject(fn()=>$g->holdCode(id(1),'1',body(17,29,str_repeat('f',32)),'SAVE10'),'code unavailable');check('code maximum uses enforced',true);
execq($p,'UPDATE reservations SET expires_at=UTC_TIMESTAMP(6)-INTERVAL 1 SECOND WHERE id=?',[$strong['reservation_id']]);
$next=$g->holdCode(id(1),'1',body(17,29,str_repeat('1',32)),'SAVE10');
check('expired hold releases code quota',$next['code_applied']===true);
check('code disable versioned',$g->setDiscountCode(id(1),'1',id(17),2,'SAVE10',null,null,null,null,true)['version']===3);
check('disabled code preserves historical replay',$g->holdCode(id(1),'1',body(17,29,str_repeat('1',32)),'SAVE10')==$next);
reject(fn()=>$g->holdCode(id(1),'1',body(17,29,str_repeat('2',32)),'SAVE10'),'code unavailable');check('disabled code rejects new reservations',true);
echo "SHARED_HOST_COMPLIMENTARY_AND_CODES_PASS; NOT INSTALLABLE\n";

foreach(['reservations.cancel','payments.refund','reports.read','reports.finance'] as $perm)execq($p,'INSERT INTO role_permissions VALUES(?,?)',[id(4),$perm]);
execq($p,"INSERT INTO roles VALUES(?,'qa-report-only')",[id(41)]);
execq($p,"INSERT INTO role_permissions VALUES(?,'reports.read')",[id(41)]);
execq($p,"INSERT INTO role_permissions VALUES(?,'reservations.write')",[id(41)]);
execq($p,"INSERT INTO users VALUES(?,'installation','qa-report',?,1,1,UTC_TIMESTAMP(6))",[id(42),$hash]);
execq($p,'INSERT INTO user_roles VALUES(?,?)',[id(42),id(41)]);
execq($p,"INSERT INTO events(id,org_id,title,venue,timezone,starts_at,ends_at,admission_from,admission_to,capacity,status,registration_status,version) VALUES(?,'installation','QA adjustments','QA','Asia/Tehran',UTC_TIMESTAMP(6)+INTERVAL 1 DAY,UTC_TIMESTAMP(6)+INTERVAL 2 DAY,UTC_TIMESTAMP(6)-INTERVAL 1 HOUR,UTC_TIMESTAMP(6)+INTERVAL 1 HOUR,20,'scheduled','open',1)",[id(18)]);
foreach([1,2,42] as $u)execq($p,'INSERT INTO event_access VALUES(?,?)',[id($u),id(18)]);
execq($p,"INSERT INTO ticket_types VALUES(?,?,'QA adjustment type',100000,NULL,1)",[id(30),id(18)]);
function adj(string $res,int $version,string $op,string $key,?string $first=null,?string $last=null,?string $amount=null,?string $method=null,int $event=18):array{return ['event'=>id($event),'reservation'=>$res,'version'=>$version,'operation'=>$op,'first'=>$first,'last'=>$last,'amount_irr'=>$amount,'method'=>$method,'reason'=>'QA reason','key'=>$key];}
function key32(int $n):string{return sprintf('%032x',$n);}
$h=$g->holdStandard(id(1),'1',body(18,30,'adjust-hold',2));$rid=$h['reservation_id'];
check('held correction available before confirmation',$g->reservationAdjustment(id(1),'1',id(18),$rid)['can_correct']===true);
$correct=adj($rid,1,'correct',key32(101),'نام تازه','خانوادگی تازه');
$cm=$g->prepareAdjustment(id(1),'1',$correct);$cx=['event'=>id(18),'reservation'=>$rid,'key'=>$correct['key'],'mode'=>'read'];$unknown=$g->reviewAdjustment(id(1),'1',$cx);check('durable correction marker has no false negative receipt',$unknown['pending']&&!$unknown['recorded']&&!$unknown['fenced']&&!$g->reservationAdjustment(id(1),'1',id(18),$rid)['can_correct']);
 $competing=$correct;$competing['key']=key32(198);reject(fn()=>$g->adjustReservation(id(1),'1',$competing),'pending management');
 $x=$g->adjustReservation(id(1),'1',$correct);$out=$g->reviewAdjustment(id(1),'1',$cx);check('durable correction returns exact recorded version after lost response',$out['recorded']&&$out['pending']&&$out['version']===$x['version']);$cx['mode']='ack';check('exact correction acknowledgement releases marker',!$g->reviewAdjustment(id(1),'1',$cx)['pending']);
check('held correction increments version and keeps price',$x['version']===2&&$g->reservationAdjustment(id(1),'1',id(18),$rid)['first']==='نام تازه');
check('correction replay preserves result',$g->adjustReservation(id(1),'1',$correct)==$x);
reject(fn()=>$g->adjustReservation(id(1),'1',adj($rid,1,'correct',key32(102),'A','B')),'stale reservation');check('stale correction rejected',true);
$conf=$g->confirmManual(id(1),'1',cb($rid,'200000','cash','adjust-confirm',18),$crypto);
$tk=$g->retrieveTicket(id(1),'1',id(18),$rid,$crypto,'qa-v1');
check('ticket uses corrected snapshot',$tk['display']['first']==='نام تازه'&&$tk['display']['last']==='خانوادگی تازه');
reject(fn()=>$g->adjustReservation(id(1),'1',adj($rid,3,'correct',key32(103),'C','D')),'adjustment unavailable');check('confirmed name correction refused',true);
$info=$g->reservationAdjustment(id(42),'1',id(18),$rid);check('adjustment financial fields redacted without refund permission',$info['finance']===null&&!$info['can_cancel']&&!$info['can_refund']);
$cancel=adj($rid,3,'cancel',key32(104));
reject(fn()=>$g->adjustReservation(id(42),'1',$cancel),'forbidden');check('cancel requires separate permission',true);
$receiptBefore=$p->query("SELECT * FROM payment_entries WHERE reservation_id='".$rid."' AND kind='receipt'")->fetch(PDO::FETCH_ASSOC);
$g->prepareAdjustment(id(1),'1',$cancel);$cq=['event'=>id(18),'reservation'=>$rid,'key'=>$cancel['key'],'mode'=>'read'];check('restricted account sees no privileged pending adjustment coordinates',($g->reservationAdjustment(id(42),'1',id(18),$rid)['pending_restricted']??false)===true&&!isset($g->reservationAdjustment(id(42),'1',id(18),$rid)['pending_adjustment']));reject(fn()=>$g->reviewAdjustment(id(42),'1',$cq),'forbidden');
 $cancelled=$g->adjustReservation(id(1),'1',$cancel);$cq['mode']='ack';check('cancellation marker acknowledged without another cancellation',$g->reviewAdjustment(id(1),'1',$cq)['recorded']);
check('cancellation revokes ticket and preserves original ledger',$cancelled['status']==='cancelled'&&$g->previewQr(id(1),'1',id(18),$tk['token'])===['status'=>'invalid']&&$p->query("SELECT * FROM payment_entries WHERE id='".$receiptBefore['id']."'")->fetch(PDO::FETCH_ASSOC)===$receiptBefore);
check('cancel does not automatically refund',$g->reservationAdjustment(id(1),'1',id(18),$rid)['finance']['remaining_irr']==='200000');
$refund=adj($rid,4,'refund',key32(105),null,null,'75000','cash');
reject(fn()=>$g->adjustReservation(id(42),'1',$refund),'forbidden');check('refund permission independent',true);
$fenced=$refund;$fenced['key']=key32(199);$g->prepareAdjustment(id(1),'1',$fenced);$fq=['event'=>id(18),'reservation'=>$rid,'key'=>$fenced['key'],'mode'=>'ack'];reject(fn()=>$g->reviewAdjustment(id(1),'1',$fq),'pending management');$fq['mode']='fence';$fo=$g->reviewAdjustment(id(1),'1',$fq);check('explicit fence is not a recorded refund',$fo['fenced']&&!$fo['recorded']&&!$fo['pending']);reject(fn()=>$g->adjustReservation(id(1),'1',$fenced),'idempotency review required');
 $g->prepareAdjustment(id(1),'1',$refund);$rr=$g->adjustReservation(id(1),'1',$refund);$rq=['event'=>id(18),'reservation'=>$rid,'key'=>$refund['key'],'mode'=>'read'];$ro=$g->reviewAdjustment(id(1),'1',$rq);check('exact refund receipt retains amount and version',$ro['recorded']&&$ro['pending']&&$ro['recorded_irr']==='75000'&&$ro['version']===$rr['version']);$rq['mode']='ack';check('refund acknowledgement has no second ledger entry',!$g->reviewAdjustment(id(1),'1',$rq)['pending']);
check('partial refund and receipt relation',$rr['version']===5&&$g->reservationAdjustment(id(1),'1',id(18),$rid)['finance']['remaining_irr']==='125000'&&(int)$p->query("SELECT COUNT(*) FROM refunds WHERE receipt_entry_id='".$receiptBefore['id']."'")->fetchColumn()===1);
check('refund replay creates no second ledger entry',$g->adjustReservation(id(1),'1',$refund)==$rr&&(int)$p->query("SELECT COUNT(*) FROM refunds WHERE receipt_entry_id='".$receiptBefore['id']."'")->fetchColumn()===1);
reject(fn()=>$g->adjustReservation(id(1),'1',adj($rid,5,'refund',key32(106),null,null,'125001','cash')),'refund exceeds balance');check('refund cannot exceed remaining receipt',true);
$p->exec('RENAME TABLE audit_events TO qa_audit_unavailable');
$fail=false;try{$g->adjustReservation(id(1),'1',adj($rid,5,'refund',key32(107),null,null,'125000','cash'));}catch(PDOException){$fail=true;}finally{$p->exec('RENAME TABLE qa_audit_unavailable TO audit_events');}
check('refund audit failure rolls back ledger and version',$fail&&$g->reservationAdjustment(id(1),'1',id(18),$rid)['version']===5&&$g->reservationAdjustment(id(1),'1',id(18),$rid)['finance']['remaining_irr']==='125000');
$g->adjustReservation(id(1),'1',adj($rid,5,'refund',key32(107),null,null,'125000','cash'));
check('full refund closes refund eligibility',!$g->reservationAdjustment(id(1),'1',id(18),$rid)['can_refund']&&$g->reservationAdjustment(id(1),'1',id(18),$rid)['finance']['remaining_irr']==='0');
check('original receipt byte values preserved through refunds',$p->query("SELECT * FROM payment_entries WHERE id='".$receiptBefore['id']."'")->fetch(PDO::FETCH_ASSOC)===$receiptBefore);
$report=$g->eventReport(id(1),'1',id(18));
check('report separates cancelled sales, gross receipts, refunds and net',$report['confirmed_people']===0&&$report['cancelled_bookings']===1&&$report['finance']['sales_irr']==='0'&&$report['finance']['receipts_irr']==='200000'&&$report['finance']['refunds_irr']==='200000'&&$report['finance']['net_irr']==='0');
check('report-only finance masked',$g->eventReport(id(42),'1',id(18))['finance']===null);
reject(fn()=>$g->eventReport(id(42),'1',id(16)),'forbidden');check('report scope enforced',true);
$paid=$g->holdStandard(id(1),'1',body(18,30,'event-cancel-paid'));
$g->confirmManual(id(1),'1',cb($paid['reservation_id'],'100000','pos','event-cancel-confirm',18),$crypto);
$paidTk=$g->retrieveTicket(id(1),'1',id(18),$paid['reservation_id'],$crypto,'qa-v1');
$expired=$g->holdStandard(id(1),'1',body(18,30,'event-cancel-expired'));
execq($p,'UPDATE reservations SET expires_at=UTC_TIMESTAMP(6)-INTERVAL 1 SECOND WHERE id=?',[$expired['reservation_id']]);
$held=$g->holdStandard(id(1),'1',body(18,30,'event-cancel-live'));
$ec=$g->cancelEvent(id(1),'1',id(18),1,'QA cancel event',key32(108));
check('event cancellation expires old holds and revokes live tickets',$ec['cancelled_bookings']===2&&$ec['expired_bookings']===1&&$ec['revoked_tickets']===1&&$g->previewQr(id(1),'1',id(18),$paidTk['token'])===['status'=>'invalid']);
check('event cancellation preserves paid balance pending manual refund',$g->reservationAdjustment(id(1),'1',id(18),$paid['reservation_id'])['finance']['remaining_irr']==='100000');
check('event cancellation replay exact',$g->cancelEvent(id(1),'1',id(18),1,'QA cancel event',key32(108))==$ec);
reject(fn()=>$g->holdStandard(id(1),'1',body(18,30,'after-event-cancel')),'registration closed');check('cancelled event cannot create holds',true);
reject(fn()=>$g->cancelEvent(id(1),'1',id(16),1,'QA admitted event',key32(109)),'participation requires review');check('event with participation cannot be cancelled',true);
reject(fn()=>$g->adjustReservation(id(1),'1',adj($manual['reservation_id'],4,'cancel',key32(110),null,null,null,null,16)),'adjustment unavailable');check('admitted reservation cancellation denied',true);
echo "SHARED_HOST_ADJUSTMENT_REFUNDS_REPORT_PASS; NOT INSTALLABLE\n";

function raceAdjust(array $jobs):array{
 $dir=sys_get_temp_dir().'/sokna-adjust-race-'.bin2hex(random_bytes(12));
 if(!mkdir($dir,0700))throw new RuntimeException('cannot create race directory');
 $barrier=$dir.'/start';$workers=[];$results=[];
 try{
  foreach($jobs as $i=>$job){
   $file=$dir.'/'.$i.'.json';file_put_contents($file,json_encode($job,JSON_THROW_ON_ERROR));chmod($file,0600);
   $proc=proc_open([PHP_BINARY,__FILE__,'adjust-race-worker',$file,$barrier],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
   if(!is_resource($proc))throw new RuntimeException('worker failed');
   fclose($pipes[0]);$workers[]=[$proc,$pipes];
  }
  touch($barrier);
  foreach($workers as $i=>[$proc,$pipes]){
   $out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$code=proc_close($proc);unset($workers[$i]);
   if($code!==0)throw new RuntimeException('worker failed '.$err);
   $results[]=json_decode($out,true,32,JSON_THROW_ON_ERROR);
  }
  return $results;
 }finally{foreach($workers as [$proc,$pipes]){proc_terminate($proc);foreach($pipes as $pipe){if(is_resource($pipe))fclose($pipe);}proc_close($proc);}foreach(glob($dir.'/*') as $file)unlink($file);rmdir($dir);}
}
execq($p,"INSERT INTO events(id,org_id,title,venue,timezone,starts_at,ends_at,admission_from,admission_to,capacity,status,registration_status,version) VALUES(?,'installation','QA races','QA','Asia/Tehran',UTC_TIMESTAMP(6)+INTERVAL 1 DAY,UTC_TIMESTAMP(6)+INTERVAL 2 DAY,UTC_TIMESTAMP(6)-INTERVAL 1 HOUR,UTC_TIMESTAMP(6)+INTERVAL 1 HOUR,20,'scheduled','open',1)",[id(19)]);
foreach([1,2] as $u)execq($p,'INSERT INTO event_access VALUES(?,?)',[id($u),id(19)]);
execq($p,"INSERT INTO ticket_types VALUES(?,?,'QA race type',100000,NULL,1)",[id(39),id(19)]);
function rowFor(PDO $p,string $rid):array{$q=$p->prepare('SELECT status,version,admitted_count FROM reservations WHERE id=?');$q->execute([$rid]);return $q->fetch(PDO::FETCH_ASSOC);}
function countFor(PDO $p,string $table,string $rid):int{$q=$p->prepare("SELECT COUNT(*) FROM $table WHERE reservation_id=?");$q->execute([$rid]);return (int)$q->fetchColumn();}
$h=$g->holdStandard(id(1),'1',body(19,39,'race-confirm-cancel'));$rid=$h['reservation_id'];
$r=raceAdjust([['actor'=>1,'op'=>'confirm','body'=>cb($rid,'100000','cash','race-confirm',19)],['actor'=>2,'op'=>'adjust','body'=>adj($rid,1,'cancel',key32(201),null,null,null,null,19)]]);
$state=rowFor($p,$rid);
check('confirm and cancel race permits exactly one winner',count(array_filter($r,fn($x)=>$x['ok']))===1&&($r[0]['ok']?($state['status']==='confirmed'&&$r[1]['reason']==='stale reservation'&&countFor($p,'tickets',$rid)===1&&countFor($p,'payment_entries',$rid)===1):($state['status']==='cancelled'&&$r[0]['reason']==='reservation not confirmable'&&countFor($p,'tickets',$rid)===0&&countFor($p,'payment_entries',$rid)===0)));
$h=$g->holdStandard(id(1),'1',body(19,39,'race-admit-cancel'));$rid=$h['reservation_id'];
$g->confirmManual(id(1),'1',cb($rid,'100000','cash','race-admit-confirm',19),$crypto);
$tk=$g->retrieveTicket(id(1),'1',id(19),$rid,$crypto,'qa-v1');
$r=raceAdjust([['actor'=>1,'op'=>'admit','event'=>id(19),'token'=>$tk['token'],'key'=>'race-admit'],['actor'=>2,'op'=>'adjust','body'=>adj($rid,2,'cancel',key32(202),null,null,null,null,19)]]);
$state=rowFor($p,$rid);
check('admit and cancel race cannot admit a revoked ticket',count(array_filter($r,fn($x)=>$x['ok']))===1&&($r[0]['ok']?($state['status']==='confirmed'&&(int)$state['admitted_count']===1&&$r[1]['reason']==='stale reservation'&&countFor($p,'admissions',$rid)===1):($state['status']==='cancelled'&&$r[0]['reason']==='invalid ticket'&&countFor($p,'admissions',$rid)===0)));
$h=$g->holdStandard(id(1),'1',body(19,39,'race-refund-hold'));$rid=$h['reservation_id'];
$g->confirmManual(id(1),'1',cb($rid,'100000','cash','race-refund-confirm',19),$crypto);
$g->adjustReservation(id(1),'1',adj($rid,2,'cancel',key32(203),null,null,null,null,19));
$r=raceAdjust([['actor'=>1,'op'=>'adjust','body'=>adj($rid,3,'refund',key32(204),null,null,'70000','cash',19)],['actor'=>2,'op'=>'adjust','body'=>adj($rid,3,'refund',key32(205),null,null,'70000','pos',19)]]);
$i=$g->reservationAdjustment(id(1),'1',id(19),$rid);
check('two concurrent refunds cannot exceed original receipt',count(array_filter($r,fn($x)=>$x['ok']))===1&&$i['finance']['refunded_irr']==='70000'&&$i['finance']['remaining_irr']==='30000'&&countFor($p,'payment_entries',$rid)===2);
echo "SHARED_HOST_ADJUSTMENT_CONCURRENCY_PASS; NOT INSTALLABLE\n";

execq($p,"INSERT INTO role_permissions VALUES(?,'iam.manage')",[id(4)]);
foreach([[51,'stage-admission',['admission.confirm:event']],[52,'stage-report-reader',['reports.read']],[53,'stage-registration',['payments.manual','reservations.confirm','reservations.write','tickets.distribute']]] as [$r,$name,$permissions]){
 execq($p,'INSERT INTO roles VALUES(?,?)',[id($r),$name]);foreach($permissions as $perm)execq($p,'INSERT INTO role_permissions VALUES(?,?)',[id($r),$perm]);
}
$mgr='disposable-test-only';$staffPw=bin2hex(random_bytes(18));$newPw=bin2hex(random_bytes(18));$reenablePw=bin2hex(random_bytes(18));$dummy=password_hash(bin2hex(random_bytes(24)),PASSWORD_ARGON2ID);
$dir=$g->staffDirectory(id(1),'1');
check('IAM directory bounded and excludes credentials',count($dir['roles'])===3&&!str_contains(json_encode($dir),$hash)&&!str_contains(json_encode($dir),'password_hash'));
reject(fn()=>$g->staffDirectory(id(42),'1'),'forbidden');check('nonmanager directory denied',true);
$created=$g->createStaff(id(1),'1','qa-1',$mgr,'qa-lifecycle',$staffPw,id(51),[id(19)]);
$staff=$created['id'];
$readUser=function()use($g,$staff){return array_values(array_filter($g->staffDirectory(id(1),'1')['users'],fn($u)=>$u['id']===$staff))[0];};
$u=$readUser();
check('created worker has exact role and event scope',$u['roles']===['stage-admission']&&$u['event_ids']===[id(19)]&&$u['lifecycle_manageable']&&$u['epoch']==='1');
$a=$g->loginStaff('qa-lifecycle',$staffPw,$dummy,time());$b=$g->loginStaff('qa-lifecycle',$staffPw,$dummy,time());
check('two independent sessions share only current epoch',$a['epoch']==='1'&&$b['epoch']==='1'&&$a['csrf']!==$b['csrf']);
reject(fn()=>$g->staffDirectory($staff,$a['epoch']),'forbidden');check('worker cannot manage accounts',true);
reject(fn()=>$g->previewQr($staff,$a['epoch'],id(18),str_repeat('a',64)),'forbidden');check('worker cannot use outside event',true);
check('admission worker can preview in assigned event',$g->previewQr($staff,$a['epoch'],id(19),str_repeat('a',64))===['status'=>'invalid']);
reject(fn()=>$g->changeStaff($staff,'1','qa-lifecycle',$staffPw,$staff,'1','password',$newPw),'self change forbidden');check('self password change blocked through IAM',true);
$u2=$g->changeStaff(id(1),'1','qa-1',$mgr,$staff,'1','password',$newPw);
check('password rotation increments epoch and invalidates both sessions',$u2['epoch']==='2'&&!$g->valid($a['actor'],$a['epoch'])&&!$g->valid($b['actor'],$b['epoch']));
reject(fn()=>$g->loginStaff('qa-lifecycle',$staffPw,$dummy,time()),'invalid credentials');check('old password refused',true);
$c=$g->loginStaff('qa-lifecycle',$newPw,$dummy,time());
$u3=$g->changeStaff(id(1),'1','qa-1',$mgr,$staff,'2','role',null,id(52),[id(18)]);
check('role and scope change invalidates old epoch',$u3['epoch']==='3'&&!$g->valid($staff,$c['epoch'])&&$readUser()['event_ids']===[id(18)]);
$d=$g->loginStaff('qa-lifecycle',$newPw,$dummy,time());
check('new report role sees assigned event without finance',$g->eventReport($staff,$d['epoch'],id(18))['finance']===null);
reject(fn()=>$g->eventReport($staff,$d['epoch'],id(19)),'forbidden');check('previous event scope removed',true);
$u4=$g->changeStaff(id(1),'1','qa-1',$mgr,$staff,'3','disable');
check('disable blocks login and prior session',$u4['enabled']===false&&$u4['epoch']==='4'&&!$g->valid($staff,$d['epoch']));
reject(fn()=>$g->loginStaff('qa-lifecycle',$newPw,$dummy,time()),'invalid credentials');check('disabled credentials rejected',true);
$u5=$g->changeStaff(id(1),'1','qa-1',$mgr,$staff,'4','reenable',$reenablePw);
check('reenable requires new password and never revives older sessions',$u5['epoch']==='5'&&$u5['enabled']===true&&!$g->valid($staff,'1')&&!$g->valid($staff,'2')&&!$g->valid($staff,'3')&&!$g->valid($staff,'4'));
$g->loginStaff('qa-lifecycle',$reenablePw,$dummy,time());
reject(fn()=>$g->changeStaff(id(1),'1','qa-1',$mgr,$staff,'5','role',null,id(52),[id(18)]),'reauthentication rate limited');check('five successful writes share one reauth budget',true);
execq($p,'UPDATE iam_reauth_window SET opened_at=UTC_TIMESTAMP(6)-INTERVAL 6 MINUTE WHERE actor=?',[id(1)]);
reject(fn()=>$g->changeStaff(id(1),'1','qa-1','wrong-password',$staff,'5','disable'),'invalid reauthentication');
check('failed password consumes independent committed slot',(int)$p->query("SELECT attempts FROM iam_reauth_window WHERE actor='".id(1)."'")->fetchColumn()===1);
reject(fn()=>$g->changeStaff(id(1),'1','qa-1',$mgr,$staff,'4','disable'),'stale account');check('stale account mutation denied',true);
reject(fn()=>$g->changeStaff(id(1),'1','qa-1',$mgr,$staff,'5','role',null,id(4),[id(18)]),'forbidden');check('manager role cannot be delegated',true);
reject(fn()=>$g->changeStaff(id(1),'1','qa-1',$mgr,$staff,'5','role',null,id(52),[id(12)]),'forbidden');check('scope cannot expand beyond manager',true);
$noop=$g->changeStaff(id(1),'1','qa-1',$mgr,$staff,'5','role',null,id(52),[id(18)]);
check('unchanged role and scope preserves epoch',$noop['changed']===false&&$noop['epoch']==='5');
$manager=array_values(array_filter($g->staffDirectory(id(1),'1')['users'],fn($u)=>$u['id']===id(1)))[0];
check('manager protected from lifecycle edits',!$manager['lifecycle_manageable']&&$manager['event_ids']===[]);
$aud=$p->query("SELECT safe_before_json,safe_after_json FROM audit_events WHERE entity_type='user'")->fetchAll(PDO::FETCH_ASSOC);
check('IAM audit contains metadata but no hashes or credentials',count($aud)===5&&!str_contains(json_encode($aud),'argon2')&&!str_contains(json_encode($aud),$staffPw)&&!str_contains(json_encode($aud),$newPw)&&!str_contains(json_encode($aud),$reenablePw));
echo "SHARED_HOST_STAFF_LIFECYCLE_PASS; NOT INSTALLABLE\n";

$lockDb=db();$lockDb->beginTransaction();
try{
 $lockDb->query("SELECT org_id FROM iam_mutex WHERE org_id='installation' FOR UPDATE")->fetchColumn();
 $holdWhileIam=$g->holdStandard(id(2),'1',body(19,39,'iam-mutex-independent'));
 check('IAM mutex does not block unrelated event audit foreign keys',$holdWhileIam['status']==='held');
}finally{$lockDb->rollBack();}
echo "SHARED_HOST_IAM_LOCK_ISOLATION_PASS; NOT INSTALLABLE\n";

$start=(new DateTimeImmutable('now',new DateTimeZone('Asia/Tehran')))->modify('+2 days')->format('Y-m-d\TH:i');
$end=(new DateTimeImmutable($start,new DateTimeZone('Asia/Tehran')))->modify('+2 hours')->format('Y-m-d\TH:i');
$eb=['id'=>id(61),'version'=>0,'title'=>'رویداد آزمایشی','venue'=>'کافه','starts_at'=>$start,'ends_at'=>$end,'capacity'=>10,'slug'=>'portable-event','summary'=>'معرفی','price_irr'=>'250000'];
reject(fn()=>$g->saveEvent($staff,'5',$eb),'forbidden');check('event creation requires manager permission',true);
$e=$g->saveEvent(id(1),'1',$eb);
check('create event with draft catalog and creator scope without epoch change',$e['version']===1&&$g->valid(id(1),'1')&&$g->tariffList(id(1),'1',id(61))['editable']===true&&$g->publishedEvents()['events']===[]);
$dup=$eb;$dup['id']=id(62);reject(fn()=>$g->saveEvent(id(1),'1',$dup),'event or slug already exists');check('duplicate slug refused',true);
$tar=$g->tariffList(id(1),'1',id(61));$first=$tar['tariffs'][0]['id'];
reject(fn()=>$g->saveTariff(id(1),'1',id(61),1,$first,'عمومی','250000',false),'one enabled tariff required');check('cannot disable last enabled tariff',true);
$second=$g->saveTariff(id(1),'1',id(61),1,null,'VIP','500000',true);
check('second tariff independent price and version',$second['version']===2&&count($g->tariffList(id(1),'1',id(61))['tariffs'])===2);
reject(fn()=>$g->saveTariff(id(1),'1',id(61),2,null,'vip','300000',true),'duplicate tariff name');check('case-insensitive duplicate tariff denied',true);
reject(fn()=>$g->saveTariff(id(1),'1',id(61),1,$first,'عمومی','260000',true),'stale or immutable tariff catalog');check('stale tariff write rejected',true);
$pricesBefore=array_column($g->tariffList(id(1),'1',id(61))['tariffs'],'price_irr','id');
$m=$eb;unset($m['price_irr']);$m['version']=2;$m['title']='عنوان تازه';
check('metadata update does not overwrite tariff prices',$g->saveEvent(id(1),'1',$m)['version']===3&&array_column($g->tariffList(id(1),'1',id(61))['tariffs'],'price_irr','id')===$pricesBefore);
check('catalog cannot publish before schedule', (function()use($g){reject(fn()=>$g->eventAction(id(1),'1',id(61),3,'publish'),'cannot publish');return true;})());
check('schedule then open registration',$g->eventAction(id(1),'1',id(61),3,'schedule')['version']===4&&$g->eventAction(id(1),'1',id(61),4,'open')['version']===5);
reject(fn()=>$g->saveTariff(id(1),'1',id(61),5,$first,'عمومی','260000',true),'stale or immutable tariff catalog');check('scheduled tariff catalog frozen',true);
$g->eventAction(id(1),'1',id(61),5,'publish');
$public=$g->publishedEvents()['events'];
check('published catalog exposes only allowed fields and minimum enabled price',count($public)===1&&$public[0]['slug']==='portable-event'&&$public[0]['price_irr']==='250000'&&!isset($public[0]['id'])&&!isset($public[0]['version']));
$rows=$g->manageEvents(id(1),'1')['events'];check('management date round trip in Tehran',count($rows)===1&&$rows[0]['starts_at']===$start&&$rows[0]['type_count']===2&&$rows[0]['title']==='عنوان تازه');
$h=$g->holdStandard(id(1),'1',['event'=>id(61),'type'=>$second['type_id'],'first'=>'QA','last'=>'Guest','phone'=>null,'source'=>'in_person','quantity'=>2,'key'=>'catalog-hold']);
check('new tariff actually used in reservation',$h['amount_irr']==='1000000');
$m['version']=6;$m['venue']='دیگر';reject(fn()=>$g->saveEvent(id(1),'1',$m),'active reservations');check('active reservation protects venue',true);
$m['venue']=$eb['venue'];$m['capacity']=1;reject(fn()=>$g->saveEvent(id(1),'1',$m),'active reservations');check('active reservation protects capacity',true);
$g->eventAction(id(1),'1',id(61),6,'unpublish');check('unpublished catalog disappears',$g->publishedEvents()['events']===[]);
$g->eventAction(id(1),'1',id(61),7,'publish');
$g->cancelEvent(id(1),'1',id(61),8,'QA cancellation',key32(301));
check('cancel archives public catalog and removes public listing',$g->publishedEvents()['events']===[]&&$p->query("SELECT visibility FROM event_public_content WHERE event_id='".id(61)."'")->fetchColumn()==='archived');
echo "SHARED_HOST_EVENT_CATALOG_PASS; NOT INSTALLABLE\n";

execq($p,"INSERT INTO role_permissions VALUES(?,'brand.manage')",[id(4)]);
$root=sys_get_temp_dir().'/sokna-media-'.bin2hex(random_bytes(12));mkdir($root,0700);
try{
 $im=imagecreatetruecolor(32,24);imagefill($im,0,0,imagecolorallocate($im,12,34,56));ob_start();imagepng($im);$img=base64_encode(ob_get_clean());
 $brand=$g->readBrand(id(1),'1');$b=['revision'=>$brand['revision'],'display_name'=>'سکنا آزمایشی','product_name'=>'رویدادها','palette'=>'navy','phone'=>'+989123456789','email'=>'qa@example.invalid','logo_action'=>'replace','image'=>$img];
 reject(fn()=>$g->saveBrand($staff,'5',$b,$root),'forbidden');check('brand permission before file write',glob($root.'/*')===[]);
 $a=$g->saveBrand(id(1),'1',$b,$root);$logo=$a['logo_id'];$raw=$g->brandImage($logo,$root);
 check('brand logo immutable JPEG and settings revision',$a['revision']===$brand['revision']+1&&$a['palette']==='navy'&&getimagesizefromstring($raw)[2]===IMAGETYPE_JPEG&&hash('sha256',$raw)===hash_file('sha256',$root.'/'.$logo.'.jpg'));
 reject(fn()=>$g->saveBrand(id(1),'1',$b,$root),'stale profile');check('stale brand revision blocked without new file',count(glob($root.'/*'))===1);
 $b['revision']=$a['revision'];$b['logo_action']='keep';$b['image']=null;
 check('unchanged brand does not create revision',$g->saveBrand(id(1),'1',$b,$root)==$a);
 $eb2=$eb;$eb2['id']=id(62);$eb2['slug']='portable-media';$g->saveEvent(id(1),'1',$eb2);
 $g->changeMedia(id(1),'1',id(62),1,'cover',null,$img,$root);
 $cover=$g->manageMedia(id(1),'1',id(62))['images'][0]['id'];
 check('draft cover restricted to authorized staff',$g->eventImage(null,null,$cover,$root)===null&&is_string($g->eventImage(id(1),'1',$cover,$root)));
 $g->changeMedia(id(1),'1',id(62),2,'gallery',null,$img,$root);
 check('independent gallery and cover stored',$g->manageMedia(id(1),'1',id(62))['version']===3&&count($g->manageMedia(id(1),'1',id(62))['images'])===2);
 reject(fn()=>$g->changeMedia(id(1),'1',id(62),2,'cover',null,$img,$root),'stale or immutable event');check('media stale revision rejected',true);
 $g->eventAction(id(1),'1',id(62),3,'schedule');$g->eventAction(id(1),'1',id(62),4,'open');$g->eventAction(id(1),'1',id(62),5,'publish');
 check('published event media visible without account',count($g->publishedMedia()['images'])===2&&is_string($g->eventImage(null,null,$cover,$root)));
 $type=$g->tariffList(id(1),'1',id(62))['tariffs'][0]['id'];$h=$g->holdStandard(id(1),'1',['event'=>id(62),'type'=>$type,'first'=>'QA','last'=>'Visual','phone'=>null,'source'=>'in_person','quantity'=>1,'key'=>'visual-hold']);
 $k1=random_bytes(32);$k2=random_bytes(32);$ring=new \SoknaEvents\TicketKeyring([['version'=>'visual1','key'=>base64_encode($k1)],['version'=>'visual2','key'=>base64_encode($k2)]],'visual1');
 $g->confirmManual(id(1),'1',cb($h['reservation_id'],'250000','cash','visual-confirm',62),$ring->activeCrypto());
 $hist=$g->retrieveTicket(id(1),'1',id(62),$h['reservation_id'],$ring,null,$root);
 check('ticket includes revision palette and verified embedded historical logo',$hist['visual']['palette']==='navy'&&$hist['visual']['revision']===$a['revision']&&base64_decode($hist['visual']['logo_jpeg'],true)===$raw);
 $b['display_name']='برند تازه';$b['palette']='plum';$b['logo_action']='remove';
 $new=$g->saveBrand(id(1),'1',$b,$root);$ring2=new \SoknaEvents\TicketKeyring([['version'=>'visual1','key'=>base64_encode($k1)],['version'=>'visual2','key'=>base64_encode($k2)]],'visual2');
 check('historic ticket unchanged after key rotation and logo removal',$g->retrieveTicket(id(1),'1',id(62),$h['reservation_id'],$ring2,null,$root)===$hist&&$g->brandImage($logo,$root)===null&&$new['logo_id']===null);
 execq($p,'INSERT INTO event_access VALUES(?,?)',[id(42),id(62)]);
 $report=$g->eventReport(id(42),'1',id(62),$root);
 check('current report uses new brand without exposing finance',$report['visual']['revision']===$new['revision']&&$report['visual']['palette']==='plum'&&$report['visual']['logo_jpeg']===null&&$report['finance']===null);
 $path=$root.'/'.$logo.'.jpg';file_put_contents($path,'corrupt');reject(fn()=>$g->retrieveTicket(id(1),'1',id(62),$h['reservation_id'],$ring2,null,$root),'historical logo unavailable');check('corrupted historical logo fails closed',true);file_put_contents($path,$raw);
 $g->eventAction(id(1),'1',id(62),6,'unpublish');
 check('unpublish withdraws public media immediately',$g->publishedMedia()['images']===[]&&$g->eventImage(null,null,$cover,$root)===null);
 $g->changeMedia(id(1),'1',id(62),7,'remove',$cover,null,$root);check('removed cover no longer accessible but immutable bytes retained',$g->eventImage(id(1),'1',$cover,$root)===null&&is_file($root.'/'.$cover.'.jpg'));
}finally{foreach(glob($root.'/*') as $path)unlink($path);rmdir($root);}
echo "SHARED_HOST_VISUAL_MEDIA_PASS; NOT INSTALLABLE\n";
