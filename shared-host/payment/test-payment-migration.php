<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'||getenv('SOKNA_DISPOSABLE_DB')!=='YES'||getenv('GITHUB_ACTIONS')!=='true')throw new RuntimeException('CI only');
require __DIR__.'/../phase1/TransactionCore.php';require __DIR__.'/../installer/Installer.php';require __DIR__.'/../recovery/BusinessSnapshot.php';require __DIR__.'/../update/MigrationJournal.php';
use SoknaEvents\Install\Installer;use SoknaEvents\SharedHost\TransactionCore as C;use SoknaEvents\Recovery\BusinessSnapshot as B;use SoknaEvents\Update\MigrationJournal as M;use SoknaEvents\TicketKeyring;
function check(string $n,bool $v):void{if(!$v)throw new RuntimeException($n);echo "PASS $n\n";}
function reject(callable $f,string $reason,string $n):void{try{$f();}catch(RuntimeException $e){if($e->getMessage()!==$reason)throw $e;check($n,true);return;}throw new RuntimeException($n);}
function root():string{$r=sys_get_temp_dir().'/payment-migration-'.bin2hex(random_bytes(16));mkdir($r,0700);return $r;}
function writePrivate(string $p,string $v):void{file_put_contents($p,$v);chmod($p,0600);}
function dbFields(string $name):array{return ['db_host'=>'127.0.0.1','db_port'=>getenv('DB_PORT'),'db_name'=>$name,'db_user'=>'events_qa','db_password'=>'disposable-ci-only'];}
function provision(PDO $p,string $schema):void{foreach(explode(';',preg_replace('/^--.*$/m','',$schema)) as $sql)if(trim($sql)!=='')$p->exec(trim($sql));}
$source=file_get_contents(__DIR__.'/../phase1/schema.sql');$extension=file_get_contents(__DIR__.'/candidate.sql');
$target=null;
$r=root();$token=bin2hex(random_bytes(32));writePrivate($r.'/install-token.json',json_encode(['sha256'=>hash('sha256',$token)]));
$b=dbFields('sokna_pay_migration')+['admin_user'=>'qa-manager','admin_password'=>bin2hex(random_bytes(20)),'brand'=>'QA payment migration'];
$i=new Installer($r);$i->run($b,$token,'https://source.invalid','',$source);$cfg=$i->readPrivate('config.json');$p=Installer::connect($b);$g=new C($p);$actor=$p->query('SELECT id FROM users WHERE enabled=1')->fetchColumn();
$event='00000000-0000-4000-8000-000000000031';$start=(new DateTimeImmutable('now',new DateTimeZone('Asia/Tehran')))->modify('+1 day')->format('Y-m-d\TH:i');$end=(new DateTimeImmutable($start,new DateTimeZone('Asia/Tehran')))->modify('+2 hours')->format('Y-m-d\TH:i');
$g->saveEvent($actor,'1',['id'=>$event,'version'=>0,'title'=>'QA migration','venue'=>'QA','starts_at'=>$start,'ends_at'=>$end,'capacity'=>12,'slug'=>'qa-migration','summary'=>'Synthetic','price_irr'=>'125000']);$g->eventAction($actor,'1',$event,1,'schedule');$g->eventAction($actor,'1',$event,2,'open');
$type=$g->tariffList($actor,'1',$event)['tariffs'][0]['id'];$ring=new TicketKeyring($cfg['keys'],'initial');
$h=$g->holdStandard($actor,'1',['event'=>$event,'type'=>$type,'first'=>'QA','last'=>'Historic','phone'=>null,'source'=>'in_person','quantity'=>1,'key'=>'migration-hold']);
$g->confirmManual($actor,'1',['event'=>$event,'reservation'=>$h['reservation_id'],'amount_irr'=>'125000','method'=>'cash','reference'=>null,'key'=>'migration-confirm'],$ring->activeCrypto());
$ticket=$g->retrieveTicket($actor,'1',$event,$h['reservation_id'],$ring,null,$r.'/media');
$ledger=$p->query('SELECT * FROM payment_entries')->fetchAll(PDO::FETCH_ASSOC);
$from=hash('sha256',$source);
$ref=Installer::connect(dbFields('sokna_pay_mig_ref'));provision($ref,$source);
// Diagnostic output is schema-only and from a disposable fixture.
echo $ref->query('SHOW CREATE TABLE payment_entries')->fetch(PDO::FETCH_NUM)[1].PHP_EOL;
echo json_encode($ref->query("SELECT t.CONSTRAINT_NAME,c.CHECK_CLAUSE FROM information_schema.TABLE_CONSTRAINTS t JOIN information_schema.CHECK_CONSTRAINTS c ON c.CONSTRAINT_SCHEMA=t.CONSTRAINT_SCHEMA AND c.CONSTRAINT_NAME=t.CONSTRAINT_NAME WHERE t.TABLE_SCHEMA=DATABASE() AND t.TABLE_NAME='payment_entries' AND t.CONSTRAINT_TYPE='CHECK'")->fetchAll(PDO::FETCH_ASSOC),JSON_THROW_ON_ERROR).PHP_EOL;
// Use the very same reviewed DDL sequence for clean provision and upgrade.
// No weakening of SHOW CREATE fingerprints; the target contract includes the
// engine-specific constraint replacement chosen from actual baseline metadata.
$steps=[];$statements=M::paymentStatements($ref);
$engineTarget=rtrim($source)."\n\n".implode(";\n",$statements).";\n";
$target=Installer::canonicalPaymentSchema($source,$extension);
$to=hash('sha256',$target);
$expected=array_values(array_filter(array_map('trim',explode(';',preg_replace('/^--.*$/m','',$extension)))));
check('factory uses exact candidate table statements',array_slice($statements,1)===$expected);
foreach($statements as $sql){$old=M::fingerprint($ref);$ref->exec($sql);$steps[]=['before'=>$old,'after'=>M::fingerprint($ref),'sql'=>$sql];}
$freshFields=dbFields('sokna_pay_mig_fresh')+['admin_user'=>'qa-manager','admin_password'=>bin2hex(random_bytes(20)),'brand'=>'QA payment clean'];
$fresh=Installer::connect($freshFields);$freshRoot=root();$freshToken=bin2hex(random_bytes(32));
writePrivate($freshRoot.'/install-token.json',json_encode(['sha256'=>hash('sha256',$freshToken)]));
$freshInstaller=new Installer($freshRoot);
$wrongTarget=str_replace($statements[0],str_contains($statements[0],'MODIFY COLUMN')?'ALTER TABLE payment_entries DROP CHECK wrong':'ALTER TABLE payment_entries MODIFY COLUMN method VARCHAR(16)',$engineTarget);
reject(fn()=>$freshInstaller->run($freshFields,$freshToken,'https://fresh.invalid','/events',$wrongTarget),'schema_engine','wrong engine schema refused before DDL');
check('wrong engine leaves empty database and no journal',(int)$fresh->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()")->fetchColumn()===0&&!file_exists($freshRoot.'/install-state.json'));
$installed=$freshInstaller->run($freshFields,$freshToken,'https://fresh.invalid','/events',$target);
$freshCfg=$freshInstaller->readPrivate('config.json');
writePrivate($freshRoot.'/schema.sql',$target);[$checked,$payment]=Installer::installedConnection($freshCfg,$freshRoot.'/schema.sql');
check('installed connection accepts exact canonical payment catalog',$payment&&M::fingerprint($checked)===M::fingerprint($fresh));
$wrongCfg=$freshCfg;$wrongCfg['schema']=str_repeat('f',64);
reject(fn()=>Installer::installedConnection($wrongCfg,$freshRoot.'/schema.sql'),'schema mismatch','installed connection refuses untrusted schema digest');
check('actual installer provisions exact candidate schema and consumes token',$installed['tables']===27&&$freshCfg['schema']===$to&&$freshCfg['prefix']==='/events'&&!file_exists($freshRoot.'/install-token.json'));
$qa=$fresh->prepare('SELECT username,enabled,auth_epoch FROM users WHERE id=?');$qa->execute([C::PUBLIC_AUDIT_ACTOR]);$u=$qa->fetch(PDO::FETCH_ASSOC);
$qr=$fresh->prepare('SELECT COUNT(*) FROM user_roles WHERE user_id=?');$qr->execute([C::PUBLIC_AUDIT_ACTOR]);
check('candidate installer creates disabled audit principal without roles',$u['username']===C::PUBLIC_AUDIT_NAME&&(int)$u['enabled']===0&&(int)$u['auth_epoch']===1&&(int)$qr->fetchColumn()===0);
reject(fn()=>new C($fresh),'payment disabled','fresh candidate does not enable default runtime');
check('clean provision and migration use exact same DDL target fingerprint',M::fingerprint($fresh)===M::fingerprint($ref));
$key=sodium_crypto_sign_keypair();$sk=sodium_crypto_sign_secretkey($key);writePrivate($r.'/release-trust.pub',base64_encode(sodium_crypto_sign_publickey($key)));
$plan=['format'=>M::PAYMENT_FORMAT,'product'=>'sokna-events','from'=>$from,'to'=>$to,'steps'=>$steps];$raw=json_encode($plan,JSON_THROW_ON_ERROR);$sig=sodium_crypto_sign_detached($raw,$sk);$j=new M($r);
$wrong=$plan;$wrong['steps'][1]['sql']='CREATE TABLE arbitrary(id INT) ENGINE=InnoDB';$w=json_encode($wrong);
reject(fn()=>$j->validatePlan($w,sodium_crypto_sign_detached($w,$sk),$from,$to),'unsupported DDL','signed arbitrary CREATE still rejected');
$pw='Synthetic pre-payment migration 1405!';$work=root();$a=B::capture($p,$r.'/media',$cfg['keys'],$source,Installer::RELEASE,$work,$pw);$n='sokna-recovery-'.bin2hex(random_bytes(16)).'.skb';rename($a['path'],$r.'/backups/'.$n);
$receipt=['name'=>$n,'sha256'=>$a['sha256'],'verified'=>true];writePrivate($r.'/backups/'.$n.'.json',json_encode($receipt));
reject(fn()=>$j->start($p,$raw,str_repeat('x',64),$from,$to,$receipt),'migration signature','invalid signature rejected');
reject(fn()=>$j->start($p,$raw,$sig,$from,$to,[]),'recovery point','verified recovery point mandatory');
$state=$j->start($p,$raw,$sig,$from,$to,$receipt);$state=$j->step($p,$raw,$sig);
check('real method CHECK migration recorded at checkpoint',$state['phase']==='checkpoint'&&$state['next']===1&&M::fingerprint($p)===$steps[0]['after']);
$j=new M($r);$state=$j->step($p,$raw,$sig);check('reopened journal completes first new payment table',$state['next']===2&&$state['phase']==='checkpoint');
$state=$j->step($p,$raw,$sig);check('exact signed payment migration completes 27 tables',$state['phase']==='schema_complete'&&M::fingerprint($p)===M::fingerprint($fresh)&&(int)$p->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()")->fetchColumn()===27);
reject(fn()=>$j->step($p,$raw,$sig),'migration requires reconciliation','completed DDL cannot replay');
reject(fn()=>new C($p),'payment disabled','legacy core refuses migrated schema');
check('historical manual ledger unchanged',$p->query('SELECT * FROM payment_entries')->fetchAll(PDO::FETCH_ASSOC)===$ledger);
$g2=new C($p,true);check('historical ticket unchanged after schema migration',$g2->retrieveTicket($actor,'1',$event,$h['reservation_id'],$ring,null,$r.'/media')===$ticket);
check('new intent and evidence tables initially empty',(int)$p->query('SELECT COUNT(*) FROM payment_intents')->fetchColumn()===0&&(int)$p->query('SELECT COUNT(*) FROM payment_observations')->fetchColumn()===0);
$plain=$work.'/read.zip';\SoknaEvents\Recovery\maintenance_secure_backup_decrypt_file($r.'/backups/'.$n,$plain,$pw);
$dest=Installer::connect(dbFields('sokna_pay_mig_restore'));provision($dest,$source);$media=root();$keys=B::restoreEmpty($dest,$media,$plain,$source,Installer::RELEASE);
$restored=new C($dest);check('real pre-payment recovery point restores historical receipt and QR',$dest->query('SELECT * FROM payment_entries')->fetchAll(PDO::FETCH_ASSOC)===$ledger&&$restored->retrieveTicket($actor,'2',$event,$h['reservation_id'],new TicketKeyring($keys,'initial'),null,$media)===$ticket);
check('source recovery archive hash unchanged and journal remains publication gate',hash_file('sha256',$r.'/backups/'.$n)===$receipt['sha256']&&$j->state()['phase']==='schema_complete');
sodium_memzero($sk);echo "PAYMENT_MIGRATION_QA_PASS; publication intentionally disabled\n";
