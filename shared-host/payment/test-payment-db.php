<?php
declare(strict_types=1);
require __DIR__.'/../phase1/TransactionCore.php';require __DIR__.'/PaymentDecision.php';require __DIR__.'/PaymentCoordinator.php';require __DIR__.'/../recovery/BusinessSnapshot.php';
use SoknaEvents\SharedHost\TransactionCore as C;
require_once __DIR__.'/../installer/Installer.php';require_once __DIR__.'/../update/MigrationJournal.php';require_once __DIR__.'/../recovery/Maintenance.php';
use SoknaEvents\Install\Installer;use SoknaEvents\Update\MigrationJournal as M;
use SoknaEvents\TicketKeyring;
if(getenv('GITHUB_ACTIONS')!=='true'||getenv('SOKNA_DISPOSABLE_DB')!=='YES'||!preg_match('/^[1-9][0-9]{0,4}$/D',(string)getenv('DB_PORT')))throw new RuntimeException('CI only');
function db():PDO{return new PDO('mysql:host=127.0.0.1;port='.getenv('DB_PORT').';dbname=sokna_shared_qa;charset=utf8mb4','events_qa','disposable-ci-only',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);}
function q(PDO $p,string $s,array $a=[]):PDOStatement{$q=$p->prepare($s);$q->execute($a);return $q;}
function id(int $n):string{return sprintf('00000000-0000-4000-8000-%012d',$n);}
function check(string $n,bool $v):void{if(!$v)throw new RuntimeException($n);echo "PASS $n\n";}
function reject(callable $f,string $reason,string $label):void{try{$f();}catch(RuntimeException $e){if($e->getMessage()!==$reason)throw $e;check($label,true);return;}throw new RuntimeException($label);}
$p=db();$g=new C($p,true);$phone='+989120000000';$provider='qa-provider';
$keys=[['version'=>'initial','key'=>base64_encode(random_bytes(32))]];$ring=new TicketKeyring($keys,'initial');
if(($argv[1]??'')==='race'){
 $deadline=microtime(true)+10;while(!is_file($argv[2])){if(microtime(true)>$deadline)exit(5);usleep(1000);}
 $job=json_decode(file_get_contents($argv[3]),true,16,JSON_THROW_ON_ERROR);$proof=$job['proof'];$ring=new TicketKeyring($job['keys'],'initial');$r=$g->reconcilePayment($proof['intent'],$proof,$ring->activeCrypto());echo $r['state'];exit;
}
check('fresh isolated candidate database',q($p,'SELECT DATABASE()')->fetchColumn()==='sokna_shared_qa'&&(int)$p->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()')->fetchColumn()===0);
$source=file_get_contents(__DIR__.'/../phase1/schema.sql');
foreach(explode(';',preg_replace('/^--.*$/m','',$source)) as $sql)if(trim($sql)!=='')$p->exec(trim($sql));
$statements=M::paymentStatements($p);foreach($statements as $sql)$p->exec($sql);
$schema=Installer::canonicalPaymentSchema($source,file_get_contents(__DIR__.'/candidate.sql'));
check('candidate 27 tables, existing product schema unchanged',(int)$p->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()")->fetchColumn()===27);
$p->exec("INSERT INTO organizations VALUES('installation','QA','Asia/Tehran')");$p->exec("INSERT INTO iam_mutex VALUES('installation')");
$hash=password_hash('disposable-payment-only',PASSWORD_ARGON2ID);
q($p,"INSERT INTO users VALUES(?,'installation',?,?,1,1,UTC_TIMESTAMP(6))",[id(1),'qa-payment-staff',$hash]);
q($p,"INSERT INTO users VALUES(?,'installation',?,?,0,1,UTC_TIMESTAMP(6))",[C::PUBLIC_AUDIT_ACTOR,C::PUBLIC_AUDIT_NAME,$hash]);
q($p,"INSERT INTO roles VALUES(?,'installation-manager')",[id(2)]);
foreach(['reservations.write','reservations.confirm','payments.manual','tickets.distribute','reports.read','reports.finance'] as $perm)q($p,'INSERT INTO role_permissions VALUES(?,?)',[id(2),$perm]);q($p,'INSERT INTO user_roles VALUES(?,?)',[id(1),id(2)]);
q($p,"INSERT INTO brand_profiles(id,org_id,revision,display_name,product_name,profile_json,created_at) VALUES(?,'installation',1,'QA historical','Events','{}',UTC_TIMESTAMP(6))",[id(31)]);
q($p,"INSERT INTO active_brands VALUES('installation',?)",[id(31)]);
for($n=10;$n<21;$n++){
 q($p,"INSERT INTO events(id,org_id,title,venue,timezone,starts_at,ends_at,capacity,status,registration_status,version) VALUES(?,'installation','QA payment','QA','Asia/Tehran',UTC_TIMESTAMP(6)+INTERVAL 1 DAY,UTC_TIMESTAMP(6)+INTERVAL 2 DAY,10,'scheduled','open',1)",[id($n)]);
 q($p,'INSERT INTO event_access VALUES(?,?)',[id(1),id($n)]);
 q($p,"INSERT INTO ticket_types VALUES(?,?,'QA type',?,NULL,1)",[id($n+100),id($n),$n===19?0:125000]);
 q($p,"INSERT INTO event_public_content(event_id,slug,visibility,summary,publish_at,version) VALUES(?,?,'public','QA',UTC_TIMESTAMP(6)-INTERVAL 1 SECOND,1)",[id($n),'qa-payment-'.$n]);
}
function hold(int $n):array{global $g,$phone;$b=['event'=>id($n),'type'=>id($n+100),'first'=>'QA','last'=>'Customer','quantity'=>1,'key'=>bin2hex(random_bytes(16)),'event_version'=>1,'expected_amount_irr'=>$n===19?'0':'125000','code'=>null];$r=$g->holdPublic($phone,$b);return [$r['reservation_id'],$b['key']];}
function prep(int $n):array{global $g,$phone,$provider;[$r,$k]=hold($n);$i=$g->preparePayment($phone,$r,$k,$provider);return [$r,$k,$i['intent']];}
function bind(string $i,string $auth):void{global $g,$provider;if(!$g->claimPaymentDispatch($i))throw new RuntimeException('claim');$g->bindPaymentAuthority($i,$provider,$auth);}
function proof(string $i,string $auth,string $receipt='qa-receipt'):array{global $provider;return ['intent'=>$i,'provider'=>$provider,'authority'=>$auth,'outcome'=>'verified','amount_irr'=>'125000','receipt'=>$receipt];}
function reconcile(string $i,array $p):array{global $g,$ring;return $g->reconcilePayment($i,$p,$ring->activeCrypto());}
function counts(string $r):array{global $p;return [(int)q($p,'SELECT COUNT(*) FROM payment_entries WHERE reservation_id=?',[$r])->fetchColumn(),(int)q($p,'SELECT COUNT(*) FROM tickets WHERE reservation_id=?',[$r])->fetchColumn()];}
[$r,$k,$i]=prep(10);
reject(fn()=>(new C(db()))->preparePayment($phone,$r,$k,$provider),'payment disabled','candidate off by default');
reject(fn()=>$g->preparePayment('+989120000001',$r,$k,$provider),'payment unavailable','wrong owner cannot create payment');
reject(fn()=>$g->preparePayment($phone,$r,str_repeat('0',32),$provider),'payment unavailable','wrong booking key cannot create payment');
check('exact preparation reuses intent and server price',$g->preparePayment($phone,$r,$k,$provider)['intent']===$i&&$g->preparePayment($phone,$r,$k,$provider)['amount_irr']==='125000');
reject(fn()=>$g->preparePayment($phone,$r,$k,'other'),'payment provider locked','provider cannot switch');
reject(fn()=>$g->bindPaymentAuthority($i,$provider,'auth-10'),'payment dispatch required','authority before durable claim denied');
check('dispatch claimed exactly once',$g->claimPaymentDispatch($i)&&!$g->claimPaymentDispatch($i));
check('crash or timeout before authority never redispatches',!$g->claimPaymentDispatch($i)&&q($p,'SELECT state FROM payment_intents WHERE id=?',[$i])->fetchColumn()==='dispatching');
reject(fn()=>reconcile($i,proof($i,'auth-10')),'payment authority required','no credit without bound authority');
$g->bindPaymentAuthority($i,$provider,'auth-10');
reject(fn()=>$g->bindPaymentAuthority($i,$provider,'other'),'payment authority locked','authority cannot change');
$manual=['event'=>id(10),'reservation'=>$r,'amount_irr'=>'125000','method'=>'cash','reference'=>null,'key'=>bin2hex(random_bytes(16))];
reject(fn()=>$g->confirmManual(id(1),'1',$manual,$ring->activeCrypto()),'online payment requires reconciliation','manual confirmation blocked while payment pending');
$pr=proof($i,'auth-10');$unknown=array_replace($pr,['outcome'=>'unknown','amount_irr'=>null,'receipt'=>null]);
check('unknown persisted without ledger or ticket',reconcile($i,$unknown)['state']==='unknown'&&counts($r)===[0,0]);
check('verified proof commits receipt ticket and intent',reconcile($i,$pr)['state']==='credited'&&counts($r)===[1,1]&&q($p,'SELECT status FROM reservations WHERE id=?',[$r])->fetchColumn()==='confirmed');
check('online ledger distinguished from manual receipt',q($p,'SELECT method FROM payment_entries WHERE reservation_id=?',[$r])->fetchColumn()==='online');
check('exact verified replay no duplicate',reconcile($i,$pr)['state']==='credited'&&counts($r)===[1,1]);
check('owner ticket decryptable after online credit',strlen($g->retrievePublicTicket($phone,$r,$k,$ring)['token'])===64);
check('contradiction flags review without undoing credit',reconcile($i,array_replace($pr,['receipt'=>'other']))['review']&&q($p,'SELECT state FROM payment_intents WHERE id=?',[$i])->fetchColumn()==='credited'&&counts($r)===[1,1]);
[$r2,$k2,$i2]=prep(11);$g->claimPaymentDispatch($i2);
reject(fn()=>$g->bindPaymentAuthority($i2,$provider,'auth-10'),'payment authority collision','provider authority unique');
$g->bindPaymentAuthority($i2,$provider,'auth-11');
check('receipt collision cannot credit second reservation',reconcile($i2,proof($i2,'auth-11'))['state']==='review'&&counts($r2)===[0,0]);
[$r3,$k3,$i3]=prep(12);bind($i3,'auth-12');q($p,'UPDATE reservations SET expires_at=UTC_TIMESTAMP(6)-INTERVAL 1 SECOND WHERE id=?',[$r3]);
check('late verified payment recorded for review, not ticket',reconcile($i3,proof($i3,'auth-12','late-12'))['state']==='review'&&counts($r3)===[0,0]);
[$r4,$k4,$i4]=prep(13);bind($i4,'auth-13');
check('mismatched exact amount requires review',reconcile($i4,array_replace(proof($i4,'auth-13','receipt-13'),['amount_irr'=>'125001']))['state']==='review'&&counts($r4)===[0,0]);
[$r5,$k5,$i5]=prep(14);bind($i5,'auth-14');$f=array_replace(proof($i5,'auth-14'),['outcome'=>'definite_failure','amount_irr'=>null,'receipt'=>null]);
check('definite failure no credit',reconcile($i5,$f)['state']==='failed'&&counts($r5)===[0,0]);
check('late success after definite failure goes to review',reconcile($i5,proof($i5,'auth-14','late-14'))['state']==='review'&&counts($r5)===[0,0]);
[$free,$fk]=hold(19);reject(fn()=>$g->preparePayment($phone,$free,$fk,$provider),'payment unavailable','free booking excluded from gateway');
[$r6,$k6,$i6]=prep(15);bind($i6,'auth-15');
$barrier=sys_get_temp_dir().'/qa-pay-'.bin2hex(random_bytes(16));$file=$barrier.'.json';$mask=umask(0077);try{file_put_contents($file,json_encode(['proof'=>proof($i6,'auth-15','receipt-15'),'keys'=>$keys],JSON_THROW_ON_ERROR));}finally{umask($mask);}$workers=[];
foreach([1,2] as $n){$proc=proc_open([PHP_BINARY,__FILE__,'race',$barrier,$file],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);if(!is_resource($proc))throw new RuntimeException('worker');fclose($pipes[0]);$workers[]=[$proc,$pipes];}
touch($barrier);$out=[];try{foreach($workers as [$proc,$pipes]){$out[]=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);if(proc_close($proc)!==0)throw new RuntimeException($err);}}finally{unlink($barrier);unlink($file);}
check('parallel verification produces one ledger and ticket',$out===['credited','credited']&&counts($r6)===[1,1]);
// Real persistence with a synthetic provider adapter; no network or credentials.
$gateway=new class implements \SoknaEvents\Payment\PaymentGateway{
 public int $starts=0;public bool $timeout=true;public array $seen=[];
 public function initiate(array $b):array{$this->starts++;$this->seen=$b;return ['authority'=>'qa-coordinator-auth'];}
 public function verify(array $b):array{if($this->timeout)throw new RuntimeException('synthetic timeout');return ['intent'=>$b['intent'],'provider'=>$b['provider'],'authority'=>$b['authority'],'outcome'=>'verified','amount_irr'=>$b['amount_irr'],'receipt'=>'qa-coordinator-receipt'];}
};
$coordinator=new \SoknaEvents\Payment\PaymentCoordinator($provider,$gateway,$g->preparePayment(...),$g->claimPaymentDispatch(...),$g->bindPaymentAuthority(...),$g->paymentVerificationDescriptor(...),fn($id,$proof)=>reconcile($id,$proof));
[$r8,$k8]=hold(17);$s=$coordinator->start($phone,$r8,$k8);$i8=$s['intent'];
check('coordinator creates durable intent and binds actual stored authority',$s['state']==='pending'&&$gateway->seen===['intent'=>$i8,'provider'=>$provider,'amount_irr'=>'125000']&&$g->paymentVerificationDescriptor($i8)['authority']==='qa-coordinator-auth'&&!isset($s['authority']));
check('coordinator retries start without external re-dispatch',$coordinator->start($phone,$r8,$k8)===$s&&$gateway->starts===1);
check('coordinator persists unknown verification without finance',$coordinator->refresh($i8)['state']==='unknown'&&counts($r8)===[0,0]);
$gateway->timeout=false;check('coordinator reconciles verified response into actual ledger and ticket',$coordinator->refresh($i8)['state']==='credited'&&counts($r8)===[1,1]);
check('coordinator verified retry remains exactly one credit',$coordinator->refresh($i8)['state']==='credited'&&counts($r8)===[1,1]);
[$r7,$k7,$i7]=prep(16);bind($i7,'auth-16');
check('concurrent writer used the same durable ticket key',strlen($g->retrievePublicTicket($phone,$r6,$k6,$ring)['token'])===64);
[$r9,$k9,$i9]=prep(18);check('ambiguous initiation fixture',$g->claimPaymentDispatch($i9));
$wrong=proof($i7,'auth-16','receipt-16');$wrong['intent']=str_repeat('f',32);
check('mismatched proof identifier retained for review',reconcile($i7,$wrong)['state']==='review');
$report=$g->eventReport(id(1),'1',id(10));$online=$report['online_payments'];
check('finance report distinguishes credited ledger from review flag',$online['total']===1&&$online['credited']===1&&$online['review_required']===1&&$online['receipts_irr']==='125000'&&$online['refunds_irr']==='0'&&$report['finance']['receipts_irr']==='125000');
$report=$g->eventReport(id(1),'1',id(18));$online=$report['online_payments'];
check('ambiguous initiation is not a receipt and other event stays excluded',$online['total']===1&&$online['dispatching']===1&&$online['credited']===0&&$online['receipts_irr']==='0');
check('payment review report has no provider identifiers or customer data',array_keys($online)===['total','prepared','dispatching','pending','unknown','credited','review','failed','review_required','receipts_irr','refunds_irr']);
q($p,"DELETE FROM role_permissions WHERE role_id=? AND permission='reports.finance'",[id(2)]);
$report=$g->eventReport(id(1),'1',id(10));check('report-only actor receives no financial payment evidence',$report['finance']===null&&!isset($report['online_payments']));
q($p,'INSERT INTO role_permissions VALUES(?,?)',[id(2),'reports.finance']);
$list=$g->paymentWorklist(id(1),'1',['event'=>id(10),'filter'=>'attention','after'=>null,'limit'=>10]);
check('financial worklist exposes credited contradiction and authoritative receipt',count($list['rows'])===1&&$list['rows'][0]['review_required']&&$list['rows'][0]['received_irr']==='125000'&&!isset($list['rows'][0]['authority'],$list['rows'][0]['provider']));
check('worklist scopes ambiguous dispatch to correct event',$g->paymentWorklist(id(1),'1',['event'=>id(18),'filter'=>'attention','after'=>null,'limit'=>10])['rows'][0]['state']==='dispatching');
q($p,"DELETE FROM role_permissions WHERE role_id=? AND permission='reports.finance'",[id(2)]);
reject(fn()=>$g->paymentWorklist(id(1),'1',['event'=>id(10),'filter'=>'all','after'=>null,'limit'=>10]),'forbidden','worklist denies report-only staff');
q($p,'INSERT INTO role_permissions VALUES(?,?)',[id(2),'reports.finance']);
$root=sys_get_temp_dir().'/payment-backup-'.bin2hex(random_bytes(16));mkdir($root,0700);foreach(['media','work','target','bad'] as $d)mkdir($root.'/'.$d,0700);
$pw='Synthetic payment recovery only 1405!';
$release=Installer::RELEASE;
$B=\SoknaEvents\Recovery\BusinessSnapshot::class;
$archive=$B::capture($p,$root.'/media',$keys,$schema,$release,$root.'/work',$pw);
$plain=$root.'/work/read.zip';\SoknaEvents\Recovery\maintenance_secure_backup_decrypt_file($archive['path'],$plain,$pw);
$m=$B::inspect($plain,$schema,$release);
check('version 2 archive contains both payment tables and exact manifest',$m['format']===$B::PAYMENT_FORMAT&&count($m['tables'])===27&&$m['tables']['payment_intents']['rows']===9&&$m['tables']['payment_observations']['rows']>0);
reject(fn()=>$B::inspect($plain,file_get_contents(__DIR__.'/../phase1/schema.sql'),$release),'incompatible backup','legacy schema cannot silently omit payment evidence');
function target(string $name,string $schema):PDO{
 $p=new PDO('mysql:host=127.0.0.1;port='.getenv('DB_PORT').';dbname='.$name,'events_qa','disposable-ci-only',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
 new C($p,true);foreach(explode(';',preg_replace('/^--.*$/m','',$schema)) as $sql)if(trim($sql)!=='')$p->exec(trim($sql));return $p;
}
$restoreRoot=$root.'/target';$token=bin2hex(random_bytes(32));file_put_contents($restoreRoot.'/install-token.json',json_encode(['sha256'=>hash('sha256',$token)]));chmod($restoreRoot.'/install-token.json',0600);
$fields=['db_host'=>'127.0.0.1','db_port'=>getenv('DB_PORT'),'db_name'=>'sokna_payment_restore','db_user'=>'events_qa','db_password'=>'disposable-ci-only'];
$installer=new Installer($restoreRoot);$p2=Installer::connect($fields);
reject(fn()=>$installer->restore($fields,$token,'https://restore.invalid','/events',$source,$archive['path'],$pw),'incompatible backup','installer rejects legacy schema for payment archive');
check('incompatible restore makes no database or journal changes',(int)$p2->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()")->fetchColumn()===0&&!file_exists($restoreRoot.'/install-state.json'));
$installer->restore($fields,$token,'https://restore.invalid','/events',$schema,$archive['path'],$pw);
$cfg=$installer->readPrivate('config.json');$restored=$cfg['keys'];
file_put_contents($restoreRoot.'/schema.sql',$schema);chmod($restoreRoot.'/schema.sql',0600);
[$checked,$payment]=Installer::installedConnection($cfg,$restoreRoot.'/schema.sql');check('restored canonical installed contract accepts all 27 tables',$payment&&M::fingerprint($checked)===M::fingerprint($p2));$g2=new C($p2,true);$ring2=new TicketKeyring($restored,'initial');
check('actual installer restore publishes target configuration only after success',$cfg['schema']===hash('sha256',$schema)&&$cfg['prefix']==='/events'&&$cfg['origin']==='https://restore.invalid'&&$installer->readPrivate('install-state.json')['phase']==='restored'&&!file_exists($restoreRoot.'/install-token.json'));
if(M::fingerprint($p2)!==M::fingerprint($p)){
 foreach($p->query('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() ORDER BY TABLE_NAME')->fetchAll(PDO::FETCH_COLUMN) as $table){
  if(!preg_match('/^[a-z_]+$/D',$table))throw new RuntimeException('fixture schema');
  $left=$p->query('SHOW CREATE TABLE '.$table)->fetch(PDO::FETCH_NUM)[1];$right=$p2->query('SHOW CREATE TABLE '.$table)->fetch(PDO::FETCH_NUM)[1];
  if($left!==$right)echo "SCHEMA DIFF ".$table."\nSOURCE ".$left."\nRESTORE ".$right."\n";
 }
}
check('actual restore target matches exact schema fingerprint',M::fingerprint($p2)===M::fingerprint($p));
check('restore preserves ticket keyring and rotates only human identity',$restored===$keys&&$g2->valid(id(1),'2')&&!$g2->valid(id(1),'1')&&!$g2->valid(C::PUBLIC_AUDIT_ACTOR,'1')&&q($p2,'SELECT auth_epoch FROM users WHERE id=?',[C::PUBLIC_AUDIT_ACTOR])->fetchColumn()==1);
foreach(['payment_intents'=>'id','payment_observations'=>'intent_id,proof_sha256','payment_entries'=>'id','tickets'=>'id'] as $table=>$order){
 check('restored '.$table.' matches all original rows',$p->query("SELECT * FROM $table ORDER BY $order")->fetchAll(PDO::FETCH_ASSOC)===$p2->query("SELECT * FROM $table ORDER BY $order")->fetchAll(PDO::FETCH_ASSOC));
}
check('restored credited owner QR equals original',$g2->retrievePublicTicket($phone,$r,$k,$ring2)===$g->retrievePublicTicket($phone,$r,$k,$ring));
check('restored ambiguous dispatch never resends',$g2->preparePayment($phone,$r9,$k9,$provider)['state']==='dispatching'&&!$g2->claimPaymentDispatch($i9));
check('restored verified replay cannot create second credit',$g2->reconcilePayment($i,$pr,$ring2->activeCrypto())['state']==='credited'&&(int)q($p2,'SELECT COUNT(*) FROM payment_entries WHERE reservation_id=?',[$r])->fetchColumn()===1);
check('restored late and contradictory evidence stay under review',$g2->preparePayment($phone,$r3,$k3,$provider)['state']==='review'&&$g2->preparePayment($phone,$r,$k,$provider)['review']===true);
reject(fn()=>new C($p2),'payment disabled','legacy runtime refuses payment schema');
// Rewrite an internally consistent manifest but corrupt one observation. Structural
// checks pass; semantic restore must refuse and roll back every inserted row.
$bad=$root.'/work/bad.zip';copy($plain,$bad);$z=new ZipArchive();$z->open($bad);$name='db/payment_observations.rows';$rows=explode("\n",trim($z->getFromName($name)));$row=json_decode($rows[0],true);$idx=array_search('proof_intent',$m['tables']['payment_observations']['columns'],true);$row[$idx]=base64_encode(str_repeat('0',32));$rows[0]=json_encode($row,JSON_THROW_ON_ERROR);$data=implode("\n",$rows)."\n";$z->addFromString($name,$data);$z->setCompressionName($name,ZipArchive::CM_STORE);$m['files'][$name]=['bytes'=>strlen($data),'sha256'=>hash('sha256',$data)];$z->addFromString('manifest.json',json_encode($m,JSON_THROW_ON_ERROR));$z->setCompressionName('manifest.json',ZipArchive::CM_STORE);$z->close();
$p3=target('sokna_payment_bad',rtrim($source)."\n\n".implode(";\n",$statements).";\n");
reject(fn()=>$B::restoreEmpty($p3,$root.'/bad',$bad,$schema,$release),'payment evidence mismatch','semantic payment evidence tamper rejected after structural validation');
check('failed semantic restore leaves empty database and media',(int)$p3->query('SELECT COUNT(*) FROM users')->fetchColumn()===0&&(int)$p3->query('SELECT COUNT(*) FROM payment_entries')->fetchColumn()===0&&count(scandir($root.'/bad'))===2);
// Run the deliberate DDL fault only AFTER exact-schema snapshot/restore qualification.
 // MySQL may rewrite CHECK literal charset introducers during ALTER even after the
 // temporary check is removed. Never weaken the migration fingerprint for this fixture.
 [$r7,$k7,$i7]=prep(20);bind($i7,'auth-20');
$p->exec("ALTER TABLE tickets ADD CONSTRAINT qa_payment_fault CHECK(reservation_id<>'".$r7."')");
try{reconcile($i7,proof($i7,'auth-20','receipt-20'));throw new RuntimeException('failure not triggered');}catch(PDOException){}
check('actual ticket write failure rolls back ledger intent and observation',counts($r7)===[0,0]&&q($p,'SELECT state FROM payment_intents WHERE id=?',[$i7])->fetchColumn()==='pending'&&q($p,'SELECT COUNT(*) FROM payment_observations WHERE intent_id=?',[$i7])->fetchColumn()==0&&q($p,'SELECT status FROM reservations WHERE id=?',[$r7])->fetchColumn()==='held');
// Remove the disposable failure constraint after exercising rollback.
// MySQL and MariaDB use different DROP CHECK/CONSTRAINT syntax.
$p->exec(str_contains(strtolower((string)$p->query('SELECT VERSION()')->fetchColumn()),'mariadb')?'ALTER TABLE tickets DROP CONSTRAINT qa_payment_fault':'ALTER TABLE tickets DROP CHECK qa_payment_fault');
echo "PAYMENT_DB_QA_PASS; synthetic verification and independent recovery only\n";

