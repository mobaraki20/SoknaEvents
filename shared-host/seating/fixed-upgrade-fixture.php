<?php
declare(strict_types=1);
// Disposable test driver; each call is a fresh PHP request/class context. Never packaged.
if(PHP_SAPI!=='cli'||getenv('SOKNA_DISPOSABLE_DB')!=='YES'||getenv('GITHUB_ACTIONS')!=='true')throw new RuntimeException('CI only');
[$script,$op,$root]=$argv;
use SoknaEvents\Install\Installer;use SoknaEvents\SharedHost\TransactionCore;use SoknaEvents\TicketKeyring;use SoknaEvents\Update\Slots;use SoknaEvents\Update\Dispatch;use SoknaEvents\Update\FixedGate;use SoknaEvents\Update\MigrationJournal;use SoknaEvents\Update\EmergencyExport;use SoknaEvents\Recovery\Maintenance;
function emit(array $d):never{echo json_encode($d,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);exit;}
function db(string $name):array{if(!preg_match('/^sokna_upgrade_[a-z0-9_]+$/D',$name))throw new RuntimeException('fixture database');return ['db_host'=>'127.0.0.1','db_port'=>getenv('DB_PORT'),'db_name'=>$name,'db_user'=>'events_qa','db_password'=>'disposable-ci-only'];}
function uuid():string{return sprintf('00000000-0000-4000-8000-%012d',random_int(1,999999999999));}
function key16():string{return bin2hex(random_bytes(16));}
function beginEvent(TransactionCore $g,string $actor,string $epoch,string $id,string $slug,int $cap):void{$start=(new DateTimeImmutable('now',new DateTimeZone('Asia/Tehran')))->modify('+1 day');$g->saveEvent($actor,$epoch,['id'=>$id,'version'=>0,'title'=>'رویداد آزمایش ارتقا','venue'=>'سالن آزمایشی','starts_at'=>$start->format('Y-m-d\TH:i'),'ends_at'=>$start->modify('+2 hours')->format('Y-m-d\TH:i'),'capacity'=>$cap,'slug'=>$slug,'summary'=>'Synthetic upgrade fixture','price_irr'=>'125000']);}
function material(TransactionCore $g,array $cfg,string $root,string $actor,string $epoch,string $event,string $res):array{$ring=new TicketKeyring($cfg['keys'],'initial');$t=$g->retrieveTicket($actor,$epoch,$event,$res,$ring,null,$root.'/media');return ['ticket_sha256'=>hash('sha256',json_encode($t,JSON_THROW_ON_ERROR)),'finance'=>$g->eventReport($actor,$epoch,$event)['finance'],'keyring_sha256'=>hash('sha256',json_encode($cfg['keys'],JSON_THROW_ON_ERROR)),'seats'=>$t['display']['seats']??[]];}
if($op==='control'||$op==='rescue'){
 require $root.'/control/FixedGate.php';(new FixedGate($root))->authorize($argv[3],'https://upgrade.invalid','');
 if($op==='control'){require $root.'/control/Dispatch.php';try{emit(['ok'=>true,'status'=>Dispatch::run($root,$argv[4],$argv[5]??null)]);}catch(RuntimeException $e){emit(['ok'=>false,'error'=>$e->getMessage()]);}}
 require $root.'/control/EmergencyExport.php';$r=EmergencyExport::export($root,$argv[4],$argv[5]);if(!copy($r['path'],$argv[6]))throw new RuntimeException('fixture export');chmod($argv[6],0600);Maintenance::clean($r['work']);emit(['sha256'=>hash_file('sha256',$argv[6]),'schema'=>$r['schema'],'kind'=>$r['kind']]);
}
require $root.'/control/Slots.php';$slots=new Slots($root);$core=$slots->activeCore();require $core.'/TransactionCore.php';require $core.'/Installer.php';$i=new Installer($root);$schema=file_get_contents($core.'/schema.sql');
if($op==='install')emit($i->run(db($argv[3])+['admin_user'=>'qa-manager','admin_password'=>'Disposable QA upgrade password 1405!','brand'=>'Synthetic upgrade'],file_get_contents($argv[4]),'https://upgrade.invalid','',$schema));
if($op==='restore'){require_once $core.'/Maintenance.php';emit($i->restore(db($argv[3]),file_get_contents($argv[4]),'https://upgrade.invalid','',$schema,$argv[5],$argv[6]));}
$cfg=$i->readPrivate('config.json');[$p]=Installer::installedConnection($cfg,$core.'/schema.sql');$actor=$p->query("SELECT id FROM users WHERE username='qa-manager'")->fetchColumn();$epoch=(string)$p->query("SELECT auth_epoch FROM users WHERE username='qa-manager'")->fetchColumn();
$g=new TransactionCore($p,true);
if($op==='plan'){
 require $root.'/control/MigrationJournal.php';$target=file_get_contents($argv[3]);$steps=[];foreach([...MigrationJournal::VENUE_TABLES,MigrationJournal::ALLOCATION_SQL] as $sql){$before=MigrationJournal::fingerprint($p);$p->exec($sql);$steps[]=['before'=>$before,'after'=>MigrationJournal::fingerprint($p),'sql'=>$sql];}Installer::assertAllocationMigration($schema,$target,$p,$steps);$plan=['format'=>MigrationJournal::ALLOCATION_FORMAT,'product'=>'sokna-events','from'=>hash('sha256',$schema),'to'=>hash('sha256',$target),'steps'=>$steps];file_put_contents($argv[4],json_encode($plan,JSON_THROW_ON_ERROR));emit(['tables'=>(int)$p->query('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()')->fetchColumn(),'plan_sha256'=>hash_file('sha256',$argv[4])]);
}
if($op==='ga'){
 $event=uuid();beginEvent($g,$actor,$epoch,$event,'historic-ga',10);$g->eventAction($actor,$epoch,$event,1,'schedule');$g->eventAction($actor,$epoch,$event,2,'open');$base=$g->tariffList($actor,$epoch,$event)['tariffs'][0]['id'];$h=$g->holdStandard($actor,$epoch,['event'=>$event,'type'=>$base,'first'=>'QA','last'=>'Historic','phone'=>null,'source'=>'in_person','quantity'=>2,'key'=>key16()]);$ring=new TicketKeyring($cfg['keys'],'initial');$g->confirmManual($actor,$epoch,['event'=>$event,'reservation'=>$h['reservation_id'],'amount_irr'=>$h['amount_irr'],'method'=>'cash','reference'=>null,'key'=>key16()],$ring->activeCrypto());emit(['event'=>$event,'reservation'=>$h['reservation_id'],'material'=>material($g,$cfg,$root,$actor,$epoch,$event,$h['reservation_id'])]);
}
if($op==='read')emit(['tables'=>(int)$p->query('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()')->fetchColumn(),'material'=>material($g,$cfg,$root,$actor,$epoch,$argv[3],$argv[4])]);
if($op==='seat'){
 // Explicit trusted synthetic opt-in only after proving the installed default gate remains closed.
 if(!class_exists(\SoknaEvents\SharedHost\VenueLayout::class)||!$g->venueSchema())throw new RuntimeException('missing candidate');
 $event=uuid();$venue=uuid();$section=uuid();$row=uuid();$seat=uuid();$standing=uuid();
 $layout=['sections'=>[['id'=>$section,'name'=>'ویژه','level'=>'همکف','kind'=>'seated','capacity'=>0,'x'=>0,'y'=>0,'rows'=>[['id'=>$row,'label'=>'A','x'=>2,'y'=>2,'seats'=>[['id'=>$seat,'number'=>'1','offset'=>0,'state'=>'available']]]]],['id'=>$standing,'name'=>'آزاد','level'=>'همکف','kind'=>'general','capacity'=>2,'x'=>8,'y'=>2,'rows'=>[]]],'markers'=>[['kind'=>'stage','label'=>'صحنه','level'=>'همکف','x'=>2,'y'=>0,'width'=>3,'height'=>1]]];
 $g->venueSave($actor,$epoch,['id'=>$venue,'revision'=>0,'name'=>'سالن آزمایشی','location'=>'مرکز','layout'=>$layout,'key'=>key16()]);beginEvent($g,$actor,$epoch,$event,'upgraded-seat',3);$base=$g->tariffList($actor,$epoch,$event)['tariffs'][0]['id'];$g->venueAttach($actor,$epoch,['event'=>$event,'version'=>1,'venue'=>$venue,'revision'=>1,'base'=>$base,'rules'=>[],'key'=>key16()]);
 try{$g->eventAction($actor,$epoch,$event,2,'schedule');throw new LogicException('gate opened');}catch(RuntimeException $e){if($e->getMessage()!=='seating sales unavailable')throw $e;}
 $g=new TransactionCore($p,true,true);$v=2;foreach(['schedule','open','publish'] as $action)$v=$g->eventAction($actor,$epoch,$event,$v,$action)['version'];
 $h=$g->holdStandard($actor,$epoch,['event'=>$event,'places'=>[['place'=>'seat:'.$seat,'quantity'=>1],['place'=>'section:'.$standing,'quantity'=>1]],'first'=>'QA','last'=>'Seat','phone'=>null,'source'=>'in_person','quantity'=>2,'key'=>key16()]);$ring=new TicketKeyring($cfg['keys'],'initial');$g->confirmManual($actor,$epoch,['event'=>$event,'reservation'=>$h['reservation_id'],'amount_irr'=>$h['amount_irr'],'method'=>'cash','reference'=>null,'key'=>key16()],$ring->activeCrypto());emit(['event'=>$event,'reservation'=>$h['reservation_id'],'gate_closed'=>true,'material'=>material($g,$cfg,$root,$actor,$epoch,$event,$h['reservation_id'])]);
}
throw new RuntimeException('fixture operation');
