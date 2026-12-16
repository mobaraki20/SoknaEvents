<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||getenv('SOKNA_DISPOSABLE_DB')!=='YES'||getenv('GITHUB_ACTIONS')!=='true')throw new RuntimeException('CI only');
require __DIR__.'/MigrationJournal.php';require __DIR__.'/Slots.php';
use SoknaEvents\Update\MigrationJournal as M;use SoknaEvents\Update\Slots;
function check(string $n,bool $v):void{if(!$v)throw new RuntimeException($n);echo "PASS $n\n";}
function reject(callable $f,string $reason,string $label):void{try{$f();}catch(Throwable $e){if($e->getMessage()!==$reason)throw $e;check($label,true);return;}throw new RuntimeException('unexpected success');}
function writePrivate(string $p,string $v):void{file_put_contents($p,$v);chmod($p,0600);}
function connect(string $name):PDO{return new PDO('mysql:host=127.0.0.1;port='.getenv('DB_PORT').';dbname='.$name,'events_qa','disposable-ci-only',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);}
function setup(PDO $p):void{$p->exec('CREATE TABLE qa_ledger(id INT PRIMARY KEY, amount BIGINT NOT NULL) ENGINE=InnoDB');$p->exec('INSERT INTO qa_ledger VALUES(1,250000)');}
function workspace(string $pk):array{
 $r=sys_get_temp_dir().'/migration-qa-'.bin2hex(random_bytes(12));mkdir($r,0700);foreach(['backups','releases','core'] as $d)mkdir($r.'/'.$d,0700);
 writePrivate($r.'/release-trust.pub',base64_encode($pk));
 foreach(Slots::CORE_FILES as $n)writePrivate($r.'/core/'.$n,$n==='schema.sql'?'CREATE TABLE qa_ledger(id INT);':'<?php // QA baseline');
 (new Slots($r))->initialize(hash_file('sha256',$r.'/core/schema.sql'));
 // Synthetic receipt only tests the journal gate; actual SKB1 recovery point is independently qualified.
 $n='sokna-recovery-'.bin2hex(random_bytes(16)).'.skb';writePrivate($r.'/backups/'.$n,'QA receipt fixture');$receipt=['name'=>$n,'sha256'=>hash_file('sha256',$r.'/backups/'.$n),'verified'=>true];writePrivate($r.'/backups/'.$n.'.json',json_encode($receipt));return [$r,$receipt];
}
$key=sodium_crypto_sign_keypair();$sk=sodium_crypto_sign_secretkey($key);$pk=sodium_crypto_sign_publickey($key);
$from=hash('sha256','source contract');$to=hash('sha256','target contract');
$a=connect('sokna_shared_qa');$ref=connect('sokna_migration_ref');$bad=connect('sokna_migration_bad');foreach([$a,$ref,$bad] as $p)setup($p);
$before=M::fingerprint($ref);$sql1='ALTER TABLE qa_ledger ADD COLUMN qa_note VARCHAR(40) NULL';$sql2='ALTER TABLE qa_ledger ADD COLUMN qa_flag INT NULL';$ref->exec($sql1);$mid=M::fingerprint($ref);$ref->exec($sql2);$after=M::fingerprint($ref);
$plan=['format'=>M::FORMAT,'product'=>'sokna-events','from'=>$from,'to'=>$to,'steps'=>[['before'=>$before,'after'=>$mid,'sql'=>$sql1],['before'=>$mid,'after'=>$after,'sql'=>$sql2]]];
$raw=json_encode($plan);$sig=sodium_crypto_sign_detached($raw,$sk);[$root,$receipt]=workspace($pk);$j=new M($root);$slots=new Slots($root);
reject(fn()=>$j->start($a,$raw,str_repeat('x',64),$from,$to,$receipt),'migration signature','invalid signature before any DDL');
$unsafe=$plan;$unsafe['steps'][0]['sql']='DROP TABLE qa_ledger';$u=json_encode($unsafe);
reject(fn()=>$j->start($a,$u,sodium_crypto_sign_detached($u,$sk),$from,$to,$receipt),'unsupported DDL','destructive SQL rejected even when signed');
reject(fn()=>$j->start($a,$raw,$sig,$from,$to,[]),'recovery point','missing recovery receipt rejects migration');
check('preflight leaves data and schema unchanged',M::fingerprint($a)===$before&&(int)$a->query('SELECT amount FROM qa_ledger')->fetchColumn()===250000);
$lock=Slots::runtimeLock($root,true);
try{$j->start($a,$raw,$sig,$from,$to,$receipt);$s=$j->step($a,$raw,$sig);}finally{flock($lock,LOCK_UN);fclose($lock);}
check('first DDL completes at durable checkpoint',$s['next']===1&&$s['phase']==='checkpoint'&&M::fingerprint($a)===$mid);
reject(fn()=>$slots->activeCore(),'database recovery required','old runtime blocked after DDL');
reject(fn()=>$slots->rollback(),'database recovery required','code rollback blocked after DDL');
$j=new M($root);
reject(fn()=>$j->step($a,$raw."\n",$sig),'migration plan changed','changed plan rejected on resume');
$a->exec('ALTER TABLE qa_ledger ADD COLUMN unexpected INT NULL');
reject(fn()=>$j->step($a,$raw,$sig),'schema drift','resume refuses unexpected schema');
$a->exec('ALTER TABLE qa_ledger DROP COLUMN unexpected');
$lock=Slots::runtimeLock($root,true);try{$s=$j->step($a,$raw,$sig);}finally{flock($lock,LOCK_UN);fclose($lock);}
check('exact checkpoint resumes and reaches target schema',$s['phase']==='schema_complete'&&M::fingerprint($a)===$after);
check('financial fixture unchanged after additive DDL',(int)$a->query('SELECT amount FROM qa_ledger')->fetchColumn()===250000);
reject(fn()=>$j->step($a,$raw,$sig),'migration requires reconciliation','completed migration cannot replay');
reject(fn()=>$slots->activeCore(),'database recovery required','no publication until coordinated release switch');
[$root2,$receipt2]=workspace($pk);$j2=new M($root2);$fault=$plan;$fault['steps']=[['before'=>$before,'after'=>$mid,'sql'=>'ALTER TABLE qa_ledger ADD COLUMN id INT NULL']];$r2=json_encode($fault);$s2=sodium_crypto_sign_detached($r2,$sk);
$lock=Slots::runtimeLock($root2,true);try{
 $j2->start($bad,$r2,$s2,$from,$to,$receipt2);
 $failed=false;try{$j2->step($bad,$r2,$s2);}catch(PDOException){$failed=true;}
 check('actual database DDL failure retains intent and data',$failed&&$j2->state()['phase']==='ddl_intent'&&(int)$bad->query('SELECT amount FROM qa_ledger')->fetchColumn()===250000);
 reject(fn()=>$j2->step($bad,$r2,$s2),'migration requires reconciliation','ambiguous DDL never retried automatically');
 reject(fn()=>(new Slots($root2))->rollback(),'database recovery required','failed migration cannot blindly roll back code');
}finally{flock($lock,LOCK_UN);fclose($lock);}
// Extend the real dual-engine migration boundary fixture only with the new
// signed additive format. The existing financial row is the FK parent.
$ddl='CREATE TABLE qa_annotations (id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY, ledger_id INT NOT NULL, memo VARCHAR(160) NOT NULL, FOREIGN KEY(ledger_id) REFERENCES qa_ledger(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin';
$newBefore=M::fingerprint($ref);check('additive table starts at matching engine fingerprint',M::fingerprint($a)===$newBefore);
$ref->exec($ddl);$newAfter=M::fingerprint($ref);
$newPlan=['format'=>M::ADDITIVE_FORMAT,'product'=>'sokna-events','from'=>$to,'to'=>hash('sha256','target contract extension'),'steps'=>[['before'=>$newBefore,'after'=>$newAfter,'sql'=>$ddl]]];
$nr=json_encode($newPlan,JSON_THROW_ON_ERROR);$ns=sodium_crypto_sign_detached($nr,$sk);[$root3,$receipt3]=workspace($pk);$j3=new M($root3);
foreach(['DROP TABLE qa_ledger','ALTER TABLE qa_ledger DROP COLUMN amount','ALTER TABLE qa_ledger MODIFY COLUMN amount VARCHAR(10) NOT NULL','CREATE TABLE qa_copy AS SELECT * FROM qa_ledger','ALTER TABLE qa_ledger ADD INDEX idx_amount (amount)'] as $forbidden){
 $denied=$newPlan;$denied['steps'][0]['sql']=$forbidden;$dr=json_encode($denied,JSON_THROW_ON_ERROR);
 reject(fn()=>$j3->validatePlan($dr,sodium_crypto_sign_detached($dr,$sk),$newPlan['from'],$newPlan['to']),'unsupported DDL','new signed format rejects '.$forbidden);
}
$lock=Slots::runtimeLock($root3,true);
try{$j3->start($a,$nr,$ns,$newPlan['from'],$newPlan['to'],$receipt3);$step=$j3->step($a,$nr,$ns);}finally{flock($lock,LOCK_UN);fclose($lock);}
check('new table and FK actual engine fingerprint equals signed target',$step['phase']==='schema_complete'&&M::fingerprint($a)===$newAfter);
$a->exec("INSERT INTO qa_annotations VALUES('00000000-0000-4000-8000-000000000001',1,'preserved')");
$orphanRejected=false;try{$a->exec("INSERT INTO qa_annotations VALUES('00000000-0000-4000-8000-000000000002',2,'orphan')");}catch(PDOException $e){$orphanRejected=$e->getCode()==='23000';}
check('actual FK enforces parent identity and original financial data remains',$orphanRejected&&(int)$a->query('SELECT amount FROM qa_ledger WHERE id=1')->fetchColumn()===250000&&(int)$a->query('SELECT COUNT(*) FROM qa_annotations')->fetchColumn()===1);
sodium_memzero($sk);echo "MIGRATION_BOUNDARY_QA_PASS; NO PRODUCTION MIGRATION\n";
