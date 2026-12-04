<?php
declare(strict_types=1);
// The planner's real DB test prepares all ordinary-account fixtures. This follow-on tests the gated synthetic allocation profile.
require __DIR__.'/test-venue.php';
use SoknaEvents\SharedHost\TransactionCore;use SoknaEvents\SharedHost\AutomaticOffers;use SoknaEvents\TicketKeyring;use SoknaEvents\Recovery\BusinessSnapshot;use SoknaEvents\Install\Installer;use SoknaEvents\Update\MigrationJournal;
function execute(PDO $p,string $sql,array $args=[]):void{$s=$p->prepare($sql);$s->execute($args);}
function seatBody(string $event,array $places,?string $key=null):array{return ['event'=>$event,'first'=>'مهمان','last'=>'آزمایشی','phone'=>null,'source'=>'in_person','places'=>$places,'key'=>$key??key16()];}
function place(string $id,int $n=1):array{return ['place'=>$id,'quantity'=>$n];}
// Deliberate state setup in disposable QA DB only; production API still rejects opening or selling a planned event.
$gaReservation=$h['reservation_id'];$p->exec(file_get_contents(__DIR__.'/allocation-candidate.sql'));execute($p,"UPDATE events SET status='scheduled',registration_status='open',group_min=2,group_percent=10 WHERE id=?",[$event]);
$one='seat:'.id(3);$two='seat:'.id(4);$three='seat:'.id(7);$blocked='seat:'.id(5);$gaPlace='section:'.id(9);
check('same integer offers engine supports mixed prices and cheapest gift',AutomaticOffers::calculateLines([['quantity'=>1,'price'=>400000],['quantity'=>1,'price'=>100000]],2,10,1,1)['discount_irr']==='100000');
$giftLines=['z'=>['quantity'=>1,'price'=>400000],'a'=>['quantity'=>1,'price'=>100000]];$gift=AutomaticOffers::calculateLines($giftLines,2,10,1,1);check('gift allocated to cheapest historical tariff',AutomaticOffers::lineDiscounts($giftLines,$gift)===['z'=>0,'a'=>100000]);
$roundLines=['a'=>['quantity'=>1,'price'=>100001],'b'=>['quantity'=>1,'price'=>100002]];$round=AutomaticOffers::calculateLines($roundLines,2,33,0,0);check('rounding remainder distributed exactly across financial lines',array_sum(AutomaticOffers::lineDiscounts($roundLines,$round))===66000);
check('maximal gross arithmetic does not overflow',AutomaticOffers::calculateLines([['quantity'=>99999,'price'=>1000000000000],['quantity'=>1,'price'=>1000000000000]],2,99,0,0)['discount_irr']==='99000000000000000');
reject(fn()=>$g->holdAssigned($actor,$a,seatBody($event,[place($one),place($one)])),'invalid seat selection','duplicate seat request rejected');
reject(fn()=>$g->holdAssigned($actor,$a,seatBody($event,[place($blocked)])),'invalid or blocked place','blocked seat refused');
reject(fn()=>$g->holdAssigned($actor,'999',seatBody($event,[place($one)])),'unauthorized','stale session refused');
$before=(int)$p->query('SELECT COUNT(*) FROM reservations')->fetchColumn();$body=seatBody($event,[place($one),place($two),place($gaPlace,2)]);$h=$g->holdAssigned($actor,$a,$body);
check('four places in one reservation at three existing tariffs with exact discount',$h['quantity']===4&&$h['gross_irr']==='900000'&&$h['discount_irr']==='90000'&&$h['amount_irr']==='810000');
check('one reservation row only',(int)$p->query('SELECT COUNT(*) FROM reservations')->fetchColumn()===$before+1);
$items=$p->prepare('SELECT COUNT(*) n,SUM(quantity) qty,SUM(line_total_irr) total,SUM(discount_irr) discount FROM reservation_items WHERE reservation_id=?');$items->execute([$h['reservation_id']]);$v=$items->fetch(PDO::FETCH_ASSOC);check('historical per-tariff financial lines reconcile',(int)$v['n']===3&&(int)$v['qty']===4&&(int)$v['total']===810000&&(int)$v['discount']===90000);
$body['places']=array_reverse($body['places']);check('normalized selection order idempotent',same($g->holdAssigned($actor,$a,$body),$h));$body['places']=[place($three)];reject(fn()=>$g->holdAssigned($actor,$a,$body),'idempotency mismatch','changed idempotent selection refused');
reject(fn()=>$g->holdAssigned($actor,$a,seatBody($event,[place($three),place($one)])),'place unavailable','entire conflicting group rejected');
$qq=$p->prepare('SELECT COUNT(*) FROM seat_allocations WHERE place_key=?');$qq->execute([$three]);check('no partial allocation when any selected seat unavailable',(int)$qq->fetchColumn()===0);
reject(fn()=>$g->holdAssigned($actor,$a,seatBody($event,[place($gaPlace,9)])),'place unavailable','standing capacity enforced independently');
execute($p,'UPDATE reservations SET expires_at=UTC_TIMESTAMP(6)-INTERVAL 1 SECOND WHERE id=?',[$h['reservation_id']]);
$h2=$g->holdAssigned($actor,$a,seatBody($event,[place($one)]));check('ordinary expired hold frees place',$h2['amount_irr']==='400000');
$g->confirmManual($actor,$a,['event'=>$event,'reservation'=>$h2['reservation_id'],'amount_irr'=>'400000','method'=>'cash','reference'=>null,'key'=>key16()],(new TicketKeyring($cfg['keys'],'initial'))->activeCrypto());reject(fn()=>$g->holdAssigned($actor,$a,seatBody($event,[place($one)])),'place unavailable','confirmed sale locks seat using existing confirmation');
$h3=$g->holdAssigned($actor,$a,seatBody($event,[place($two)]));
// Synthetic pending/unknown intent fixture demonstrates conservative occupancy. No provider call and no online checkout enablement.
execute($p,"UPDATE reservations SET source='web',created_by=NULL,expires_at=UTC_TIMESTAMP(6)-INTERVAL 1 SECOND WHERE id=?",[$h3['reservation_id']]);
execute($p,"INSERT INTO payment_intents(id,reservation_id,provider,amount_irr,state,authority,review_required,created_at,updated_at) VALUES(?,?, 'synthetic',300000,'unknown','fixture-unknown',1,UTC_TIMESTAMP(6),UTC_TIMESTAMP(6))",[key16(),$h3['reservation_id']]);
reject(fn()=>$g->holdAssigned($actor,$a,seatBody($event,[place($two)])),'place unavailable','expired unknown payment never releases place');
// Two independent actors compete for one place, using the same event lock (not a browser lock or a shared-user lock).
$actor2=id(333);execute($p,"INSERT INTO users(id,org_id,username,password_hash,enabled,auth_epoch,created_at) SELECT ?,'installation','qa-allocation-second',password_hash,1,1,UTC_TIMESTAMP(6) FROM users WHERE id=?",[$actor2,$actor]);execute($p,"INSERT INTO roles(id,name) VALUES(?,'qa-seat-writer')",[id(334)]);execute($p,"INSERT INTO role_permissions(role_id,permission) VALUES(?,'reservations.write')",[id(334)]);execute($p,'INSERT INTO user_roles(user_id,role_id) VALUES(?,?)',[$actor2,id(334)]);execute($p,'INSERT INTO event_access(user_id,event_id) VALUES(?,?)',[$actor2,$event]);
if(!function_exists('pcntl_fork'))throw new RuntimeException('actual concurrent test requires pcntl');
$race=sys_get_temp_dir().'/sokna-seat-race-'.key16();mkdir($race,0700);$children=[];
// Close all inherited connections before fork: independent PDO sessions, no shared DB connection.
unset($g,$g2,$p,$p2,$mp,$items,$qq);
function fresh():PDO{return new PDO('mysql:host=127.0.0.1;port='.getenv('DB_PORT').';dbname=sokna_venue_qa;charset=utf8mb4','events_qa','disposable-ci-only',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);}
foreach([$actor,$actor2] as $idx=>$who){$pid=pcntl_fork();if($pid<0)throw new RuntimeException('fork failed');if($pid===0){try{$db=fresh();$core=new TransactionCore($db,true);$deadline=microtime(true)+5;while(!is_file($race.'/start')){if(microtime(true)>$deadline)throw new RuntimeException('barrier timeout');usleep(1000);}try{$core->holdAssigned($who,'1',seatBody($event,[place($three)]));$out='held';}catch(RuntimeException $e){if($e->getMessage()!=='place unavailable')throw $e;$out='capacity';}file_put_contents($race.'/'.$idx,$out);exit(0);}catch(Throwable $e){file_put_contents($race.'/'.$idx,'error: '.$e->getMessage());exit(1);}}$children[]=$pid;}
touch($race.'/start');$ok=true;foreach($children as $pid){pcntl_waitpid($pid,$status);$ok=$ok&&pcntl_wifexited($status)&&pcntl_wexitstatus($status)===0;}$out=[file_get_contents($race.'/0'),file_get_contents($race.'/1')];sort($out);check('different actors and real concurrent transactions cannot double-sell',$ok&&$out===['capacity','held']);
$p=fresh();$count=$p->prepare('SELECT COUNT(*) FROM seat_allocations WHERE event_id=? AND place_key=?');$count->execute([$event,$three]);check('only one winner persisted',(int)$count->fetchColumn()===1);
foreach(['0','1','start'] as $f)unlink($race.'/'.$f);rmdir($race);
$full=$schema."\n".file_get_contents(__DIR__.'/allocation-candidate.sql');$work=root();$sealed=BusinessSnapshot::capture($p,$r.'/media',$cfg['keys'],$full,Installer::RELEASE,$work,$pass);
// Restore confirmed, expired, unknown-payment and competing allocations into a fresh 31-table target.
$dest3=root();$b['db_name']='sokna_allocation_restore';$restore=new Installer($dest3);$restore->restore($b,token($dest3),'https://allocation-restore.invalid','',$full,$sealed['path'],$pass);$new3=$restore->readPrivate('config.json');file_put_contents($dest3.'/schema.sql',$full);[$p3]=Installer::installedConnection($new3,$dest3.'/schema.sql');$g3=new TransactionCore($p3,true);
check('encrypted 31-table restore retains full allocation history and original keys',(int)$p3->query('SELECT COUNT(*) FROM seat_allocations')->fetchColumn()===(int)$p->query('SELECT COUNT(*) FROM seat_allocations')->fetchColumn()&&$new3['keys']===$cfg['keys']);
reject(fn()=>$g3->holdAssigned($actor,'2',seatBody($event,[place($two)])),'place unavailable','restored unknown payment still blocks seat');
$ring3=new TicketKeyring($new3['keys'],'initial');$seatTicket=$g3->retrieveTicket($actor,'2',$event,$h2['reservation_id'],$ring3,null,$dest3.'/media');check('restored confirmed seat ticket remains authentic',is_string($seatTicket['token'])&&strlen($seatTicket['token'])===64);
$historic=$g3->retrieveTicket($actor,'2',$ga,$gaReservation,$ring3,null,$dest3.'/media');check('historical GA ticket unchanged in allocation restore',$historic===$ticket);
// Mutating historical labels without changing the map must block backup; do not silently restore a wrong seat.
execute($p,"UPDATE seat_allocations SET label_snapshot='invalid historical seat' WHERE reservation_id=?",[$h2['reservation_id']]);$badWork=root();reject(fn()=>BusinessSnapshot::capture($p,$r.'/media',$cfg['keys'],$full,Installer::RELEASE,$badWork,$pass),'allocation historical identity mismatch','inconsistent allocation backup rejected');
// Exercise the exact signed 28→31 plan against a disposable ordinary-account database.
// This qualifies the new journal, not the fixed updater already installed by an older release.
require_once __DIR__.'/../recovery/BackupWorker.php';
$migration=Installer::connectSchema($mc['db'],$old,$mc['schema']);
// Only the two empty candidate tables on the dedicated fingerprint fixture are reset.
$migration->exec('DROP TABLE event_seating');$migration->exec('DROP TABLE venue_layouts');
$sourceFingerprint=MigrationJournal::fingerprint($migration);$steps=[];
foreach([...MigrationJournal::VENUE_TABLES,MigrationJournal::ALLOCATION_SQL] as $sql){$before=MigrationJournal::fingerprint($migration);$migration->exec($sql);$steps[]=['before'=>$before,'after'=>MigrationJournal::fingerprint($migration),'sql'=>$sql];}
check('reviewed three additive steps equal exact clean 31-table schema',MigrationJournal::fingerprint($migration)===MigrationJournal::fingerprint($p3));
Installer::assertAllocationMigration($old,$full,$migration,$steps);
foreach(['seat_allocations','event_seating','venue_layouts'] as $name)$migration->exec('DROP TABLE '.$name);
check('isolated 28-table source fingerprint restored for journal test',MigrationJournal::fingerprint($migration)===$sourceFingerprint);
$pair=sodium_crypto_sign_keypair();$sk=sodium_crypto_sign_secretkey($pair);file_put_contents($mroot.'/release-trust.pub',base64_encode(sodium_crypto_sign_publickey($pair)));chmod($mroot.'/release-trust.pub',0600);
$from=hash('sha256',$old);$to=hash('sha256',$full);$raw=json_encode(['format'=>MigrationJournal::ALLOCATION_FORMAT,'product'=>'sokna-events','from'=>$from,'to'=>$to,'steps'=>$steps],JSON_THROW_ON_ERROR);$sig=sodium_crypto_sign_detached($raw,$sk);sodium_memzero($sk);sodium_memzero($pair);
$journal=new MigrationJournal($mroot);reject(fn()=>$journal->validatePlan($raw.' ',$sig,$from,$to),'migration signature','tampered signed seat migration rejected');
// Maintenance uses the active core schema beside its own source. Populate that path only in disposable CI.
$activeSchema=__DIR__.'/../recovery/schema.sql';if(file_exists($activeSchema)||is_link($activeSchema))throw new RuntimeException('fixture schema path exists');
$lock=\SoknaEvents\Recovery\Maintenance::lock($mroot,true);
try{
 file_put_contents($activeSchema,$old,LOCK_EX);
 $point=\SoknaEvents\Recovery\BackupWorker::recoveryPoint($migration,$mroot,$mc);
 $state=$journal->start($migration,$raw,$sig,$from,$to,$point['receipt']);check('signed allocation journal starts with verified native recovery point',$state['next']===0&&$state['phase']==='checkpoint');
 for($idx=0;$idx<3;$idx++){$state=$journal->step($migration,$raw,$sig);check('signed allocation DDL checkpoint '.($idx+1),$state['next']===$idx+1&&$state['fingerprint']===$steps[$idx]['after']);}
 check('signed journal completes actual 31-table DDL without publishing release',$state['phase']==='schema_complete'&&MigrationJournal::fingerprint($migration)===MigrationJournal::fingerprint($p3));
}finally{if(is_file($activeSchema))unlink($activeSchema);flock($lock,LOCK_UN);fclose($lock);}
echo "INTERNAL_ALLOCATION_QA_PASS; RECOVERY AND SIGNED DDL JOURNAL PASS; HTTP SALES AND FIXED-LOADER UPGRADE NOT QUALIFIED\n";

