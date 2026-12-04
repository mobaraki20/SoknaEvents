<?php
declare(strict_types=1);
// Only disposable CI. Execute classes from the exact unpacked archive, not the repository.
if(PHP_SAPI!=='cli'||getenv('SOKNA_DISPOSABLE_DB')!=='YES'||getenv('GITHUB_ACTIONS')!=='true'||$argc!==4)throw new RuntimeException('CI only');
[$script,$root,$dest,$tokenPath]=$argv;
require $root.'/control/Slots.php';
require $root.'/core/TransactionCore.php';require $root.'/core/Installer.php';require $root.'/core/BackupWorker.php';
require $root.'/core/CustomerRuntime.php';
use SoknaEvents\OtpLab\{CustomerRuntime,OtpSmsSender,OtpLab,FileOtpStore,CustomerIdentity};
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
check('installed customer storage provisioned and provider off by default',is_file($root.'/customer/otp/challenges.json')&&is_dir($root.'/customer/sessions')&&CustomerRuntime::configuration($root)===null);
$senderCalls=0;$otpCode=null;
$sender=new OtpSmsSender(str_repeat('A',32),'qa-template',function($url,$body)use(&$senderCalls,&$otpCode){
 $senderCalls++;parse_str($body,$b);if($url!=='https://api.kavenegar.com/v1/'.str_repeat('A',32).'/verify/lookup.json'||$b['receptor']!=='09120000000'||$b['template']!=='qa-template')throw new RuntimeException('fixture contract');
 $otpCode=$b['token'];return [200,json_encode(['return'=>['status'=>200],'entries'=>[['messageid'=>12345,'status'=>1]]])];
});
$otp=new OtpLab(new FileOtpStore($root.'/customer/otp'),hash_hmac('sha256','sokna-customer-otp-v1',hex2bin($cfg['rate']),true));
$identity=new CustomerIdentity($otp,fn()=>true);$session=$identity->fresh();
check('exact packaged OTP sender and durable challenge use synthetic transport only',$identity->request($session,$session['csrf'],'09120000000','127.0.0.1',$sender->send(...))['pending']&&$senderCalls===1&&is_string($otpCode)&&$identity->verify($session,$session['csrf'],$otpCode)&&$identity->purchasePhone($session)==='+989120000000');
check('OTP code and full mobile not persisted in private challenge state',!str_contains(file_get_contents($root.'/customer/otp/challenges.json'),'09120000000')&&!str_contains(file_get_contents($root.'/customer/otp/challenges.json'),'"'.$otpCode.'"'));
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
 check('restored installation provisions fresh customer state with no provider credentials',is_file($dest.'/customer/otp/challenges.json')&&json_decode(file_get_contents($dest.'/customer/otp/challenges.json'),true)['rows']===[]&&count(scandir($dest.'/customer/sessions'))===2&&CustomerRuntime::configuration($dest)===null);
 $out=$rest->readPrivate('config.json');[$p2,$payment2]=Installer::installedConnection($out,$dest.'/core/schema.sql');$c2=new C($p2,$payment2);
 $r2=new TicketKeyring($out['keys'],'initial');
 check('actual 27-table package restores portable automatic backup',$payment2&&$out['keys']===$cfg['keys']&&$out['rate']!==$cfg['rate']&&$out['prefix']==='/events'&&$out['db']['db_name']==='sokna_pay_package_restore');
 check('package recovery preserves QR and ledger while rotating human session epoch',$c2->retrieveTicket($actor,'2',$event,$h['reservation_id'],$r2,null,$dest.'/media')===$ticket&&!$c2->valid($actor,'1')&&(int)$p2->query("SELECT SUM(amount_irr) FROM payment_entries WHERE kind='receipt'")->fetchColumn()===125000);
 check('payment tables remain empty without provider activation',(int)$p2->query('SELECT COUNT(*) FROM payment_intents')->fetchColumn()===0&&(int)$p2->query('SELECT COUNT(*) FROM payment_observations')->fetchColumn()===0);
}finally{Maintenance::clean($export['work']);}
// Real installed modules, fake provider transport. No request goes outside CI.
require_once $root.'/core/ZarinpalGateway.php';require_once $root.'/core/CustomerPayment.php';
$merchant='00000000-0000-4000-8000-000000000001';$auth='A'.str_repeat('1',35);$calls=[];$outcome='unknown';
$gateway=new \SoknaEvents\Payment\ZarinpalGateway($merchant,'https://source.invalid/events-public.html',function($url,$raw)use(&$calls,&$outcome,$merchant,$auth){
 $b=json_decode($raw,true,8,JSON_THROW_ON_ERROR);
 if($b['merchant_id']!==$merchant||$b['amount']!==125000)throw new RuntimeException('fixture exact amount');
 $calls[]=$url;
 if(str_ends_with($url,'/request.json')){
  if($b['currency']!=='IRR'||$b['callback_url']!=='https://source.invalid/events-public.html')throw new RuntimeException('fixture contract');
  return [200,json_encode(['data'=>['code'=>100,'authority'=>$auth],'errors'=>[]])];
 }
 if($b['authority']!==$auth)throw new RuntimeException('fixture authority');
 if($outcome==='unknown')return [503,''];
 return [200,json_encode(['data'=>['code'=>101,'ref_id'=>54321],'errors'=>[]])];
});
$pay=new \SoknaEvents\Payment\CustomerPayment($c,$ring,$gateway->provider(),$gateway,$gateway->redirect(...));
$c->eventAction($actor,'1',$event,3,'publish');
$sel=['event'=>$event,'type'=>$type,'quantity'=>1,'code'=>null];$quote=$c->quotePublic($sel);
$bookingKey=bin2hex(random_bytes(16));$phone=$identity->purchasePhone($session);
$public=$c->holdPublic($phone,$sel+['first'=>'QA','last'=>'Owner','key'=>$bookingKey,'event_version'=>$quote['event_version'],'expected_amount_irr'=>$quote['amount_irr']]);$res=$public['reservation_id'];
try{$pay->refresh($phone,$res,$bookingKey);throw new RuntimeException('refresh unexpectedly created intent');}catch(RuntimeException $e){if($e->getMessage()!=='payment unavailable')throw $e;}
check('refresh of unpaid reservation creates no payment intent',count($calls)===0&&(int)$p->query('SELECT COUNT(*) FROM payment_intents')->fetchColumn()===0);
try{$pay->start('+989120000001',$res,$bookingKey);throw new RuntimeException('wrong owner');}catch(RuntimeException $e){if($e->getMessage()!=='payment unavailable')throw $e;}
check('wrong mobile cannot initiate provider request',count($calls)===0);
$started=$pay->start($phone,$res,$bookingKey);
check('actual package customer bridge binds server price and returns fixed provider redirect',$started['state']==='pending'&&$started['amount_irr']==='125000'&&$started['redirect']==='https://www.zarinpal.com/pg/StartPay/'.$auth&&count($calls)===1);
check('repeated payment start does not dispatch twice',$pay->start($phone,$res,$bookingKey)===$started&&count($calls)===1);
check('unknown verification leaves no ticket and no online receipt',$pay->refresh($phone,$res,$bookingKey)['state']==='unknown'&&$c->retrievePublicTicket($phone,$res,$bookingKey,$ring,$root.'/media')===null&&(int)$p->query("SELECT COUNT(*) FROM payment_entries WHERE method='online'")->fetchColumn()===0);
$outcome='verified';$credited=$pay->refresh($phone,$res,$bookingKey);
check('server verification creates exact ledger and owner ticket in installed package',$credited['state']==='credited'&&strlen($c->retrievePublicTicket($phone,$res,$bookingKey,$ring,$root.'/media')['token'])===64&&(int)$p->query("SELECT SUM(amount_irr) FROM payment_entries WHERE method='online'")->fetchColumn()===125000);
check('credited refresh never contacts provider again and never duplicates receipt',$pay->refresh($phone,$res,$bookingKey)===$credited&&count($calls)===3&&(int)$p->query("SELECT COUNT(*) FROM payment_entries WHERE method='online'")->fetchColumn()===1);
echo "PAYMENT_PACKAGE_QA_PASS; no production provider or installation\n";
