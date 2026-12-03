<?php
declare(strict_types=1);
// Only disposable CI. Execute classes from the exact unpacked archive, not the repository.
if(PHP_SAPI!=='cli'||getenv('SOKNA_DISPOSABLE_DB')!=='YES'||getenv('GITHUB_ACTIONS')!=='true'||$argc!==4)throw new RuntimeException('CI only');
[$script,$root,$dest,$tokenPath]=$argv;
require $root.'/control/Slots.php';
require $root.'/core/TransactionCore.php';require $root.'/core/Installer.php';require $root.'/core/BackupWorker.php';
use SoknaEvents\Install\Installer;use SoknaEvents\SharedHost\TransactionCore as C;
use SoknaEvents\Recovery\{BackupWorker,Maintenance};use SoknaEvents\Update\Slots;use SoknaEvents\TicketKeyring;
function check(string $n,bool $v):void{if(!$v)throw new RuntimeException($n);echo "PASS $n\n";}
function db(string $name):array{return ['db_host'=>'127.0.0.1','db_port'=>getenv('DB_PORT'),'db_name'=>$name,'db_user'=>'events_qa','db_password'=>'disposable-ci-only'];}
$token=file_get_contents($tokenPath);$schema=file_get_contents($root.'/core/schema.sql');
check('exact packaged canonical schema recognized',Installer::schemaHasPayment($schema));
$slots=new Slots($root);check('fixed loader verifies 27-table package core before install',$slots->activeCore()===$root.'/core');
$i=new Installer($root);$fields=db('sokna_pay_package')+['admin_user'=>'qa-manager','admin_password'=>bin2hex(random_bytes(20)),'brand'=>'Package QA'];
$installed=$i->run($fields,$token,'https://source.invalid','',$schema);
$cfg=$i->readPrivate('config.json');[$p,$payment]=Installer::installedConnection($cfg,$root.'/core/schema.sql');$c=new C($p,$payment);
check('actual packaged installer and installed runtime use 27 tables',$installed['tables']===27&&$payment&&$c->publishedBrand()['display_name']==='Package QA');
$actor=$p->query('SELECT id FROM users WHERE enabled=1')->fetchColumn();
$event='00000000-0000-4000-8000-000000000031';$start=(new DateTimeImmutable('now',new DateTimeZone('Asia/Tehran')))->modify('+1 day')->format('Y-m-d\TH:i');$end=(new DateTimeImmutable($start,new DateTimeZone('Asia/Tehran')))->modify('+2 hours')->format('Y-m-d\TH:i');
$c->saveEvent($actor,'1',['id'=>$event,'version'=>0,'title'=>'QA package','venue'=>'QA','starts_at'=>$start,'ends_at'=>$end,'capacity'=>12,'slug'=>'qa-package','summary'=>'Synthetic','price_irr'=>'125000']);$c->eventAction($actor,'1',$event,1,'schedule');$c->eventAction($actor,'1',$event,2,'open');
$type=$c->tariffList($actor,'1',$event)['tariffs'][0]['id'];$ring=new TicketKeyring($cfg['keys'],'initial');
$h=$c->holdStandard($actor,'1',['event'=>$event,'type'=>$type,'first'=>'QA','last'=>'Package','phone'=>null,'source'=>'in_person','quantity'=>1,'key'=>'package-hold']);
$c->confirmManual($actor,'1',['event'=>$event,'reservation'=>$h['reservation_id'],'amount_irr'=>'125000','method'=>'cash','reference'=>null,'key'=>'package-confirm'],$ring->activeCrypto());
$ticket=$c->retrieveTicket($actor,'1',$event,$h['reservation_id'],$ring,null,$root.'/media');
check('manual reservation, receipt and ticket work in actual 27-table package',strlen($ticket['token'])===64&&(int)$p->query("SELECT SUM(amount_irr) FROM payment_entries WHERE kind='receipt'")->fetchColumn()===125000);
check('packaged automatic worker takes verified 27-table backup',BackupWorker::run($root)==='completed'&&BackupWorker::run($root)==='not_due');
$pw='Independent synthetic QA portable recovery!';
$export=BackupWorker::exportAutomatic($root,$cfg,$pw);
try{
 $restoreSlots=new Slots($dest);check('same exact package validates independent destination',$restoreSlots->activeCore()===$dest.'/core');
 $rest=new Installer($dest);$rest->restore(db('sokna_pay_package_restore'),$token,'https://restore.invalid','/events',$schema,$export['path'],$pw);
 $out=$rest->readPrivate('config.json');[$p2,$payment2]=Installer::installedConnection($out,$dest.'/core/schema.sql');$c2=new C($p2,$payment2);
 $r2=new TicketKeyring($out['keys'],'initial');
 check('actual 27-table package restores portable automatic backup',$payment2&&$out['keys']===$cfg['keys']&&$out['rate']!==$cfg['rate']&&$out['prefix']==='/events'&&$out['db']['db_name']==='sokna_pay_package_restore');
 check('package recovery preserves QR and ledger while rotating human session epoch',$c2->retrieveTicket($actor,'2',$event,$h['reservation_id'],$r2,null,$dest.'/media')===$ticket&&!$c2->valid($actor,'1')&&(int)$p2->query("SELECT SUM(amount_irr) FROM payment_entries WHERE kind='receipt'")->fetchColumn()===125000);
 check('payment tables remain empty without provider activation',(int)$p2->query('SELECT COUNT(*) FROM payment_intents')->fetchColumn()===0&&(int)$p2->query('SELECT COUNT(*) FROM payment_observations')->fetchColumn()===0);
}finally{Maintenance::clean($export['work']);}
echo "PAYMENT_PACKAGE_QA_PASS; no production provider or installation\n";
