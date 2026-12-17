<?php
declare(strict_types=1);
// Separate disposable installation for the existing payment CI. Not in any ZIP.
if(PHP_SAPI!=='cli'||getenv('GITHUB_ACTIONS')!=='true'||getenv('SOKNA_DISPOSABLE_DB')!=='YES'||$argc!==4)throw new RuntimeException('fixture only');
[$script,$root,$tokenFile,$origin]=$argv;
if(!preg_match('~^https://localhost:[0-9]{1,5}$~D',$origin))throw new RuntimeException('fixture only');
require $root.'/control/Slots.php';
require $root.'/core/TransactionCore.php';require $root.'/core/Installer.php';
$i=new \SoknaEvents\Install\Installer($root);$slot=new \SoknaEvents\Update\Slots($root);$dir=$slot->activeCore();
$password=bin2hex(random_bytes(24));
$b=['db_host'=>'127.0.0.1','db_port'=>getenv('DB_PORT'),'db_name'=>'sokna_checkout_browser','db_user'=>'events_qa','db_password'=>'disposable-ci-only','admin_user'=>'qa-checkout-manager','admin_password'=>$password,'brand'=>'Synthetic checkout'];
$i->run($b,file_get_contents($tokenFile),$origin,'/events',file_get_contents($dir.'/schema.sql'));
[$db,$payment,$allocated]=\SoknaEvents\Install\Installer::installedConnection($i->readPrivate('config.json'),$dir.'/schema.sql');
$seatMode=getenv('SOKNA_QA_SEAT_CHECKOUT')==='1';if($allocated!==$seatMode)throw new RuntimeException('actual installed seating profile mismatch');$c=new \SoknaEvents\SharedHost\TransactionCore($db,$payment,$allocated);$actor=$db->query('SELECT id FROM users WHERE enabled=1')->fetchColumn();
$event='00000000-0000-4000-8000-000000000031';$start=(new DateTimeImmutable('now',new DateTimeZone('Asia/Tehran')))->modify('+1 day');
$c->saveEvent($actor,'1',['id'=>$event,'version'=>0,'title'=>'ورکشاپ آزمایشی عطرسازی','venue'=>'سالن آزمایشی سکنا','starts_at'=>$start->format('Y-m-d\TH:i'),'ends_at'=>$start->modify('+2 hours')->format('Y-m-d\TH:i'),'capacity'=>12,'slug'=>'qa-checkout-browser','summary'=>'Synthetic','price_irr'=>'125000']);
$v=1;$places=[];
if($seatMode){
 $id=fn(int $n)=>sprintf('00000000-0000-4000-8000-%012d',$n);$key=fn()=>bin2hex(random_bytes(16));
 $seat=fn($n,$num,$offset,$state='available')=>['id'=>$id($n),'number'=>(string)$num,'offset'=>$offset,'state'=>$state];
 $layout=['sections'=>[['id'=>$id(101),'name'=>'سالن اصلی','level'=>'همکف','kind'=>'seated','capacity'=>0,'x'=>0,'y'=>0,'rows'=>[['id'=>$id(102),'label'=>'A','x'=>1,'y'=>2,'seats'=>[$seat(103,1,0),$seat(104,2,1),$seat(105,3,3),$seat(106,4,4,'blocked')]],['id'=>$id(107),'label'=>'B','x'=>1,'y'=>3,'seats'=>[$seat(108,1,0),$seat(109,2,1),$seat(110,3,3),$seat(111,4,4)]]]],['id'=>$id(112),'name'=>'جایگاه آزاد','level'=>'همکف','kind'=>'general','capacity'=>5,'x'=>1,'y'=>5,'rows'=>[]]],'markers'=>[['kind'=>'stage','label'=>'صحنه','level'=>'همکف','x'=>1,'y'=>0,'width'=>5,'height'=>1]]];
 $c->venueSave($actor,'1',['id'=>$id(100),'revision'=>0,'name'=>'سالن آزمایشی سکنا','location'=>'مرکز شهر','layout'=>$layout,'key'=>$key()]);
 $base=$c->tariffList($actor,'1',$event)['tariffs'][0]['id'];$t=$c->saveTariff($actor,'1',$event,$v++,$base,'پایه','75000',true)['type_id'];$low=$c->saveTariff($actor,'1',$event,$v++,null,'اقتصادی','50000',true)['type_id'];
 $c->venueAttach($actor,'1',['event'=>$event,'version'=>$v++,'venue'=>$id(100),'revision'=>1,'base'=>$base,'rules'=>[['target'=>'seat:'.$id(103),'type'=>$low]],'key'=>$key()]);$places=['seat:'.$id(103),'seat:'.$id(104),'seat:'.$id(105),'seat:'.$id(108),'seat:'.$id(109)];
}
foreach(['schedule','open','publish'] as $action)$c->eventAction($actor,'1',$event,$v++,$action);
// SE-PAM: only this disposable seat-sale event admits during the browser test.
// Real DB clock; leave purchase windows and other fixtures unchanged.
if($seatMode){$q=$db->prepare('UPDATE events SET admission_from=UTC_TIMESTAMP(6)-INTERVAL 1 MINUTE WHERE id=?');$q->execute([$event]);if($q->rowCount()!==1)throw new RuntimeException('fixture admission window');}
$large=null;$largePlaces=[];$reader=null;$smsEvent=null;$smsType=null;
if($seatMode){
 $large=$id(200);$rows=[];
 for($r=0;$r<30;$r++){$ss=[];for($j=0;$j<40;$j++){$sid=$id(1000+$r*40+$j);$ss[]=['id'=>$sid,'number'=>(string)($j+1),'offset'=>$j+intdiv($j,10),'state'=>'available'];$largePlaces[]=['place'=>'seat:'.$sid,'quantity'=>1];}$rows[]=['id'=>$id(300+$r),'label'=>'R'.($r+1),'x'=>1,'y'=>$r+2,'seats'=>$ss];}
 $layout=['sections'=>[['id'=>$id(201),'name'=>'سالن بزرگ','level'=>'همکف','kind'=>'seated','capacity'=>0,'x'=>0,'y'=>0,'rows'=>$rows]],'markers'=>[['kind'=>'stage','label'=>'صحنه','level'=>'همکف','x'=>10,'y'=>0,'width'=>24,'height'=>1]]];
 $c->venueSave($actor,'1',['id'=>$id(202),'revision'=>0,'name'=>'سالن ۱۲۰۰ صندلی آزمایشی','location'=>'مرکز','layout'=>$layout,'key'=>$key()]);
 $c->saveEvent($actor,'1',['id'=>$large,'version'=>0,'title'=>'رویداد آزمایشی سالن بزرگ','venue'=>'سالن بزرگ','starts_at'=>$start->format('Y-m-d\TH:i'),'ends_at'=>$start->modify('+2 hours')->format('Y-m-d\TH:i'),'capacity'=>1200,'slug'=>'qa-large-hall','summary'=>'Synthetic','price_irr'=>'1000']);
 $base=$c->tariffList($actor,'1',$large)['tariffs'][0]['id'];$c->venueAttach($actor,'1',['event'=>$large,'version'=>1,'venue'=>$id(202),'revision'=>1,'base'=>$base,'rules'=>[],'key'=>$key()]);$lv=2;foreach(['schedule','open','publish'] as $action)$c->eventAction($actor,'1',$large,$lv++,$action);
 // Separate ordinary public free event for read-only SMS history browser acceptance.
 $smsEvent=$id(9000);
 $c->saveEvent($actor,'1',['id'=>$smsEvent,'version'=>0,'title'=>'سوابق پیامک آزمایشی','venue'=>'سالن آزمایشی','starts_at'=>$start->format('Y-m-d\TH:i'),'ends_at'=>$start->modify('+2 hours')->format('Y-m-d\TH:i'),'capacity'=>25,'slug'=>'qa-sms-history-pages','summary'=>'Synthetic','price_irr'=>'0']);
 foreach([1=>'schedule',2=>'open',3=>'publish'] as $sv=>$sa)$c->eventAction($actor,'1',$smsEvent,$sv,$sa);
 $smsType=$c->tariffList($actor,'1',$smsEvent)['tariffs'][0]['id'];
 $role=$db->query("SELECT id FROM roles WHERE name='stage-report-reader'")->fetchColumn();if(!is_string($role))throw new RuntimeException('fixture role missing');
 $reader=['username'=>'qa-checkout-report','password'=>bin2hex(random_bytes(24))];$c->createStaff($actor,'1',$b['admin_user'],$password,$reader['username'],$reader['password'],$role,[$event,$large,$smsEvent],$key());
}
// Independent coupon event in the same disposable fixture. Expiry is derived from actual DB time.
// No clock/DB mutation: the existing 180-second browser OTP lifetime outlasts this code.
$couponEvent='00000000-0000-4000-8000-000000009901';
$c->saveEvent($actor,'1',['id'=>$couponEvent,'version'=>0,'title'=>'آزمایش اعتبار کد تخفیف','venue'=>'سالن آزمایشی','starts_at'=>$start->format('Y-m-d\TH:i'),'ends_at'=>$start->modify('+2 hours')->format('Y-m-d\TH:i'),'capacity'=>8,'slug'=>'qa-coupon-validity','summary'=>'Synthetic','price_irr'=>'125000','publish_open'=>true]);
$couponType=$c->tariffList($actor,'1',$couponEvent)['tariffs'][0]['id'];
$clock=(new DateTimeImmutable((string)$db->query('SELECT UTC_TIMESTAMP(6)')->fetchColumn(),new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Asia/Tehran'));
$short=$clock->modify('+2 minutes')->format('Y-m-d\TH:i');$long=$clock->modify('+2 hours')->format('Y-m-d\TH:i');
$c->setDiscountCode($actor,'1',$couponEvent,1,'QA-EXPIRED-118','percent',20,1,$short,false);
$c->setDiscountCode($actor,'1',$couponEvent,2,'QA-EXHAUSTED-118','percent',20,1,$long,false);
foreach(['QA-EXPIRED-118','QA-EXHAUSTED-118'] as $code){
 $q=$c->quotePublic(['event'=>$couponEvent,'type'=>$couponType,'quantity'=>1,'code'=>$code]);
 if($q['code_applied']!==true||$q['amount_irr']!=='100000'||$q['event_version']!==3)throw new RuntimeException('coupon fixture preflight');
}
echo json_encode(['coupon_event'=>$couponEvent,'coupon_type'=>$couponType,'coupon_short_expires'=>$short,'coupon_preflight'=>true,'sms_event'=>$smsEvent,'sms_type'=>$smsType,'large_event'=>$large,'large_places'=>$largePlaces,'reader'=>$reader,'username' =>$b['admin_user'],'password'=>$password,'event'=>$event,'places'=>$places],JSON_THROW_ON_ERROR);
