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
 try{$g->holdPlain(id($actor),'1',body(13,23,'race-'.$actor));echo 'held';}catch(RuntimeException $e){if($e->getMessage()!=='capacity insufficient')throw $e;echo 'capacity';}exit;
}
$p=db();$g=new TransactionCore($p);
check('dedicated empty schema and ordinary non-root account',(string)$p->query('SELECT DATABASE()')->fetchColumn()==='sokna_shared_qa'&&str_starts_with((string)$p->query('SELECT CURRENT_USER()')->fetchColumn(),'events_qa@')&&(int)$p->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()")->fetchColumn()===0);
$sql=preg_replace('/^--.*$/m','',file_get_contents(__DIR__.'/schema.sql'));foreach(explode(';',$sql) as $statement){$statement=trim($statement);if($statement!=='')$p->exec($statement);}
check('all 12 core tables are InnoDB',(int)$p->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND ENGINE='InnoDB'")->fetchColumn()===12);
$p->exec("INSERT INTO organizations VALUES('installation','QA','Asia/Tehran')");
$hash=password_hash('disposable-test-only',PASSWORD_ARGON2ID);
foreach([1,2,3] as $i)execq($p,"INSERT INTO users VALUES(?,'installation',?,?,1,1,UTC_TIMESTAMP(6))",[id($i),'qa-'.$i,$hash]);
execq($p,"INSERT INTO roles VALUES(?,'qa-write')",[id(4)]);execq($p,"INSERT INTO role_permissions VALUES(?,'reservations.write')",[id(4)]);
foreach([1,2,3] as $i)execq($p,'INSERT INTO user_roles VALUES(?,?)',[id($i),id(4)]);
foreach([11=>4,12=>4,13=>1,14=>4] as $i=>$cap)execq($p,"INSERT INTO events(id,org_id,title,venue,timezone,starts_at,ends_at,capacity,status,registration_status,version) VALUES(?,'installation','QA','QA','Asia/Tehran',UTC_TIMESTAMP(6)+INTERVAL 1 DAY,UTC_TIMESTAMP(6)+INTERVAL 2 DAY,?,'scheduled','open',1)",[id($i),$cap]);
foreach([[1,11],[1,13],[1,14],[2,13],[3,12]] as [$u,$e])execq($p,'INSERT INTO event_access VALUES(?,?)',[id($u),id($e)]);
foreach([[21,11,125000,2],[22,12,100000,null],[23,13,100000,null],[24,14,0,null],[25,11,200000,null]] as [$t,$e,$price,$quota])execq($p,"INSERT INTO ticket_types VALUES(?,?,'QA type',?,?,1)",[id($t),id($e),$price,$quota]);
check('lookup and epoch preserved',password_verify('disposable-test-only',$g->lookup('qa-1')['hash'])&&$g->valid(id(1),'1')&&!$g->valid(id(1),'2'));
reject(fn()=>$g->holdPlain(id(1),'1',body(12,22,'outside')),'forbidden');check('event scope denied',true);
reject(fn()=>$g->holdPlain(id(1),'2',body(11,21,'stale')),'unauthorized');check('stale epoch denied',true);
$r=$g->holdPlain(id(1),'1',body(11,21,'first',2));check('integer money and quantity exact',$r['amount_irr']==='250000'&&$r['quantity']===2&&$r['status']==='held');
check('exact replay returns original id',$g->holdPlain(id(1),'1',body(11,21,'first',2))==$r&&(int)$p->query('SELECT COUNT(*) FROM reservations')->fetchColumn()===1);
reject(fn()=>$g->holdPlain(id(1),'1',body(11,21,'first')),'idempotency mismatch');check('changed replay rejected',true);
reject(fn()=>$g->holdPlain(id(1),'1',body(11,21,'quota')),'capacity insufficient');check('ticket quota enforced',true);
reject(fn()=>$g->holdPlain(id(1),'1',body(11,22,'wrong-type')),'invalid ticket type');check('cross-event ticket rejected',true);
$p->exec("UPDATE reservations SET expires_at=UTC_TIMESTAMP(6)-INTERVAL 1 SECOND");
check('expired hold releases quota',$g->holdPlain(id(1),'1',body(11,21,'fresh',2))['quantity']===2);
$g->holdPlain(id(1),'1',body(11,25,'other-type',2));
reject(fn()=>$g->holdPlain(id(1),'1',body(11,25,'event-full')),'capacity insufficient');check('event-wide capacity enforced across types',true);
execq($p,"UPDATE events SET registration_from=UTC_TIMESTAMP(6)+INTERVAL 1 HOUR WHERE id=?",[id(14)]);
reject(fn()=>$g->holdPlain(id(1),'1',body(14,24,'window')),'registration closed');check('registration window enforced',true);
execq($p,"UPDATE events SET registration_from=NULL WHERE id=?",[id(14)]);
$before=[];foreach(['reservations','reservation_items','idempotency_records'] as $t)$before[$t]=(int)$p->query("SELECT COUNT(*) FROM $t")->fetchColumn();
$p->exec('RENAME TABLE audit_events TO qa_audit_unavailable');
$failed=false;try{$g->holdPlain(id(1),'1',body(14,24,'rollback'));}catch(PDOException $e){$failed=true;}finally{$p->exec('RENAME TABLE qa_audit_unavailable TO audit_events');}
$unchanged=$failed;foreach($before as $t=>$count)$unchanged=$unchanged&&(int)$p->query("SELECT COUNT(*) FROM $t")->fetchColumn()===$count;
check('audit failure rolls back reservation, item and idempotency',$unchanged);
check('same key can retry after rollback; zero amount exact',$g->holdPlain(id(1),'1',body(14,24,'rollback'))['amount_irr']==='0');
execq($p,'UPDATE users SET auth_epoch=2 WHERE id=?',[id(1)]);
reject(fn()=>$g->holdPlain(id(1),'1',body(14,24,'after-revoke')),'unauthorized');check('epoch rotation rejects existing actor',!$g->valid(id(1),'1'));
execq($p,'UPDATE users SET auth_epoch=1 WHERE id=?',[id(1)]);
$barrier=sys_get_temp_dir().'/sokna-race-'.bin2hex(random_bytes(12));$workers=[];
foreach([1,2] as $actor){$proc=proc_open([PHP_BINARY,__FILE__,'worker',(string)$actor,$barrier],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);if(!is_resource($proc))throw new RuntimeException('worker failed');fclose($pipes[0]);$workers[]=[$proc,$pipes];}
touch($barrier);$out=[];try{foreach($workers as [$proc,$pipes]){$out[]=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);if(proc_close($proc)!==0)throw new RuntimeException('worker failure '.$err);}}finally{unlink($barrier);}
sort($out);check('concurrent independent actors cannot oversell',$out===['capacity','held']&&(int)$p->query("SELECT COUNT(*) FROM reservations WHERE event_id='".id(13)."'")->fetchColumn()===1);
$bad=false;try{execq($p,"UPDATE reservations SET admitted_count=quantity+1 WHERE id=?",[$r['reservation_id']]);}catch(PDOException){$bad=true;}check('database CHECK rejects invalid count',$bad);
$bad=false;try{execq($p,"UPDATE reservation_items SET event_id=? WHERE reservation_id=?",[id(12),$r['reservation_id']]);}catch(PDOException){$bad=true;}check('composite FK rejects mismatched event',$bad);
check('each persisted reservation has exactly one audit and item',(int)$p->query('SELECT COUNT(*) FROM reservations')->fetchColumn()===(int)$p->query('SELECT COUNT(*) FROM audit_events')->fetchColumn()&&(int)$p->query('SELECT COUNT(*) FROM reservations')->fetchColumn()===(int)$p->query('SELECT COUNT(*) FROM reservation_items')->fetchColumn());
echo "SHARED_HOST_PHASE1_CORE_ONLY_PASS; NOT INSTALLABLE\n";
