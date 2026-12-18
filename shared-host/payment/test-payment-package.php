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
function db(string $name):array{if(getenv('SOKNA_FACTORY_SCHEMA')==='delivery-v3')$name=str_replace('sokna_pay_package','sokna_delivery_package',$name);return ['db_host'=>'127.0.0.1','db_port'=>getenv('DB_PORT'),'db_name'=>$name,'db_user'=>'events_qa','db_password'=>'disposable-ci-only'];}
$delivery=getenv('SOKNA_FACTORY_SCHEMA')==='delivery-v3';$tableCount=$delivery?28:27;
$token=file_get_contents($tokenPath);$schema=file_get_contents($root.'/core/schema.sql');
check('exact packaged canonical schema recognized',Installer::schemaHasPayment($schema));
$slots=new Slots($root);check('fixed loader verifies 27-table package core before install',$slots->activeCore()===$root.'/core');
$i=new Installer($root);$fields=db('sokna_pay_package')+['admin_user'=>'qa-manager','admin_password'=>bin2hex(random_bytes(20)),'brand'=>'Package QA'];
$installed=$i->run($fields,$token,'https://source.invalid','',$schema);
$cfg=$i->readPrivate('config.json');[$p,$payment]=Installer::installedConnection($cfg,$root.'/core/schema.sql');$c=new C($p,$payment);
check('actual packaged installer and installed runtime use 27 tables',$installed['tables']===$tableCount&&$payment&&$c->publishedBrand()['display_name']==='Package QA');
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
 check('actual 27-table package restores portable automatic backup',$payment2&&$out['keys']===$cfg['keys']&&$out['rate']!==$cfg['rate']&&$out['prefix']==='/events'&&$out['db']['db_name']===($delivery?'sokna_delivery_package_restore':'sokna_pay_package_restore'));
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
check('refresh of unpaid reservation creates no payment intent',$pay->refresh($phone,$res,$bookingKey)===['reservation'=>$res,'state'=>'not_started','review'=>false,'redirect'=>null]&&count($calls)===0&&(int)$p->query('SELECT COUNT(*) FROM payment_intents')->fetchColumn()===0);
try{$pay->refresh('+989120000001',$res,$bookingKey);throw new RuntimeException('wrong owner refresh');}catch(RuntimeException $e){if($e->getMessage()!=='payment unavailable')throw $e;}
check('wrong mobile cannot read unpaid intent status or initiate provider request',count($calls)===0&&(int)$p->query('SELECT COUNT(*) FROM payment_intents')->fetchColumn()===0);
try{$pay->start('+989120000001',$res,$bookingKey);throw new RuntimeException('wrong owner');}catch(RuntimeException $e){if($e->getMessage()!=='payment unavailable')throw $e;}
check('wrong mobile cannot initiate provider request',count($calls)===0);
$started=$pay->start($phone,$res,$bookingKey);
check('actual package customer bridge binds server price and returns fixed provider redirect',$started['state']==='pending'&&$started['amount_irr']==='125000'&&$started['redirect']==='https://www.zarinpal.com/pg/StartPay/'.$auth&&count($calls)===1);
check('repeated payment start does not dispatch twice',$pay->start($phone,$res,$bookingKey)===$started&&count($calls)===1);
check('unknown verification leaves no ticket and no online receipt',$pay->refresh($phone,$res,$bookingKey)['state']==='unknown'&&$c->retrievePublicTicket($phone,$res,$bookingKey,$ring,$root.'/media')===null&&(int)$p->query("SELECT COUNT(*) FROM payment_entries WHERE method='online'")->fetchColumn()===0);
$outcome='verified';$credited=$pay->refresh($phone,$res,$bookingKey);
check('server verification creates exact ledger and owner ticket in installed package',$credited['state']==='credited'&&strlen($c->retrievePublicTicket($phone,$res,$bookingKey,$ring,$root.'/media')['token'])===64&&(int)$p->query("SELECT SUM(amount_irr) FROM payment_entries WHERE method='online'")->fetchColumn()===125000);
check('credited refresh never contacts provider again and never duplicates receipt',$pay->refresh($phone,$res,$bookingKey)===$credited&&count($calls)===3&&(int)$p->query("SELECT COUNT(*) FROM payment_entries WHERE method='online'")->fetchColumn()===1);

if($delivery){
 require_once $root.'/core/ProviderSettings.php';
 $settings=new \SoknaEvents\SmsLab\ProviderSettings($root);
 $smsCred=['api_key'=>str_repeat('Q',32),'otp_template'=>'qa-template','sender'=>'10004346'];
 $payCred=['merchant_id'=>$merchant];
 $st=$settings->status();check('delivery provider settings default off and unconfigured',$st['version']===0&&!$st['sms']['configured']&&!$st['payment']['configured']&&!$st['recovery_review_required']);
 $st=$settings->change(['kind'=>'sms','action'=>'configure','version'=>0,'credentials'=>$smsCred]);
 check('private configuration is write-only, versioned and inactive',$st['version']===1&&$st['sms']['configured']&&!$st['sms']['active']&&($st['sms']['qualified']===false)&&!str_contains(json_encode($st),$smsCred['api_key'])&&(fileperms($root.'/providers.json')&0077)===0);
 $st=$settings->change(['kind'=>'payment','action'=>'configure','version'=>1,'credentials'=>$payCred]);
 check('payment staging performs no network request and does not expose merchant ID',$st['version']===2&&$st['payment']['configured']&&!$st['payment']['active']&&!str_contains(json_encode($st),$merchant)&&$settings->services($cfg,$c,$ring)===null);
 foreach(['sms','payment'] as $kind){
  try{$settings->change(['kind'=>$kind,'action'=>'enable','version'=>2,'credentials'=>[]]);throw new RuntimeException('activation allowed');}catch(RuntimeException $e){if($e->getMessage()!=='provider activation closed')throw $e;}
 }
 check('live provider activation remains closed even with credentials',$settings->status()===$st);
 try{$settings->change(['kind'=>'sms','action'=>'clear','version'=>1,'credentials'=>[]]);throw new RuntimeException('stale accepted');}catch(RuntimeException $e){if($e->getMessage()!=='stale provider settings')throw $e;}
 check('stale settings change cannot overwrite current revision',$settings->status()===$st);
 check('ticket SMS starts off independently of configured OTP and payment',!$st['sms']['ticket_enabled']&&!$st['sms']['ticket_active']);
 $beforePolicy=$st;$st=$settings->change(['kind'=>'sms','action'=>'ticket-enable','version'=>$st['version'],'credentials'=>[]]);check('ticket SMS choice never activates an unqualified service or changes payment',$st['sms']['ticket_enabled']&&!$st['sms']['ticket_active']&&$st['payment']===$beforePolicy['payment']);
 $providerEnvelope=json_decode(file_get_contents($root.'/providers.json'),true,16,JSON_THROW_ON_ERROR);
 check('ticket opt-in retains the exact historical four-field provider envelope',array_keys($providerEnvelope)===['format','version','sms','payment']&&$providerEnvelope['sms']['credentials']===$smsCred&&$providerEnvelope['payment']['credentials']===$payCred);
 $policyFile=$root.'/ticket-sms-policy.json';$policy=json_decode(file_get_contents($policyFile),true,8,JSON_THROW_ON_ERROR);
 check('private ticket policy binds provider revision without credentials',($policy['enabled']??false)===true&&$policy['provider_sha256']===hash('sha256',json_encode($providerEnvelope,JSON_THROW_ON_ERROR))&&(fileperms($policyFile)&0077)===0);
 $st=$settings->change(['kind'=>'sms','action'=>'ticket-disable','version'=>$st['version'],'credentials'=>[]]);check('ticket SMS opt-out preserves OTP and payment configuration',!$st['sms']['ticket_enabled']&&$st['sms']['configured']&&$st['payment']===$beforePolicy['payment']);
 // Exercise both additional providers through the installed service composition,
 // using the same persisted OTP/SMS boundaries and only injected synthetic transport.
 $alternates=[
  'smsir'=>['provider'=>'smsir','api_key'=>str_repeat('S',32),'otp_template'=>'123','sender'=>'30001234','parameter'=>'Code'],
  'melipayamak'=>['provider'=>'melipayamak','api_key'=>str_repeat('M',32),'otp_template'=>'123','sender'=>'30001234','username'=>'qa-panel'],
  'faraz'=>['provider'=>'faraz','api_key'=>str_repeat('F',32),'otp_template'=>'qa-pattern','sender'=>'30001234','parameter'=>'code']
 ];
 foreach($alternates as $provider=>$cred){
  $st=$settings->change(['kind'=>'sms','action'=>'configure','version'=>$st['version'],'credentials'=>$cred]);
  check('private provider choice stages '.$provider,$st['sms']['provider']===$provider&&$st['sms']['configured']&&!$st['sms']['active']&&$settings->services($cfg,$c,$ring)===null&&!str_contains(json_encode($st),$cred['api_key']));
 }
 // Faraz has documented submission only. Direct adapter fixture must not open production composition.
 $farazCalls=[];$farazCred=$alternates['faraz'];
 $faraz=new \SoknaEvents\SmsLab\AlternateSmsGateway('faraz',$farazCred,function($url,$raw,$method,$headers)use(&$farazCalls,$farazCred){
  $farazCalls[]=$url;$b=json_decode($raw,true,8,JSON_THROW_ON_ERROR);
  if($method!=='POST'||!in_array('Api-Key: '.$farazCred['api_key'],$headers,true))throw new RuntimeException('fixture header');
  if($url==='https://api.iranpayamak.com/ws/v1/sms/pattern'&&$b===['code'=>'qa-pattern','attributes'=>['code'=>'012345'],'recipient'=>'09120000000','line_number'=>'30001234','number_format'=>'english'])return [201,'{"status":"success","data":123,"messages":null}'];
  if($url==='https://api.iranpayamak.com/ws/v1/sms/simple'&&$b['recipients']===['09120000000']&&$b['line_number']==='30001234'&&$b['number_format']==='english'&&str_contains($b['text'],'#ticket='))return [201,'{"status":"success","data":456,"messages":null}'];
  throw new RuntimeException('fixture faraz');
 });
 $faraz->otp($phone,'012345');
 $farazSent=$faraz->send($phone,'https://source.invalid/events-public.html#ticket='.str_repeat('a',32));
 check('Faraz documented pattern and simple submission only',$farazSent['state']==='accepted'&&$farazSent['message_id']==='456'&&count($farazCalls)===2);
 check('Faraz unverified delivery stays unknown without network',$faraz->status('456')['state']==='unknown'&&count($farazCalls)===2);
 check('Faraz zero ID or ambiguous HTTP never accepted',\SoknaEvents\SmsLab\SmsContract::farazSubmission(201,'{"status":"success","data":0}')['state']==='unknown'&&\SoknaEvents\SmsLab\SmsContract::farazSubmission(200,'{"status":"success","data":456}')['state']==='unknown');
 // Separate reservations keep one durable send per ticket and preserve prior provider test.
 $altEvent='00000000-0000-4000-8000-000000000033';
 $c->saveEvent($actor,'1',['id'=>$altEvent,'version'=>0,'title'=>'QA alternate SMS','venue'=>'QA','starts_at'=>$start,'ends_at'=>$end,'capacity'=>12,'slug'=>'qa-alternate-sms','summary'=>'Synthetic','price_irr'=>'0']);
 foreach([1=>'schedule',2=>'open',3=>'publish'] as $version=>$action)$c->eventAction($actor,'1',$altEvent,$version,$action);
 $altType=$c->tariffList($actor,'1',$altEvent)['tariffs'][0]['id'];
 foreach(['smsir','melipayamak'] as $provider){
  $cred=$alternates[$provider];$transportCalls=[];$otpValue=null;
  $transport=function($url,$raw,$method,$headers)use($provider,$cred,&$transportCalls,&$otpValue){
   $transportCalls[]=$url;
   if($provider==='smsir'){
    if(!in_array('x-api-key: '.$cred['api_key'],$headers,true))throw new RuntimeException('fixture header');
    if($url==='https://api.sms.ir/v1/send/verify'){
     $b=json_decode($raw,true,8,JSON_THROW_ON_ERROR);
     if($method!=='POST'||$b['mobile']!=='09120000000'||$b['templateId']!==123||$b['parameters'][0]['name']!=='Code')throw new RuntimeException('fixture verify');
     $otpValue=$b['parameters'][0]['value'];return [200,'{"status":1,"data":{"messageId":111}}'];
    }
    if($url==='https://api.sms.ir/v1/send/bulk'){
     $b=json_decode($raw,true,8,JSON_THROW_ON_ERROR);
     if($method!=='POST'||$b['mobiles']!==['09120000000']||$b['lineNumber']!==30001234||!str_contains($b['messageText'],'#ticket='))throw new RuntimeException('fixture send');
     return [200,'{"status":1,"data":{"messageIds":[222]}}'];
    }
    if($url==='https://api.sms.ir/v1/send/222'&&$method==='GET'&&$raw==='')return [200,'{"status":1,"data":{"messageId":222,"deliveryState":1}}'];
   }else{
    parse_str($raw,$b);$base='https://rest.payamak-panel.com/api/SendSMS/';
    if($url===$base.'BaseServiceNumber'&&$method==='POST'&&$b['username']===$cred['username']&&$b['password']===$cred['api_key']&&$b['to']==='09120000000'&&$b['bodyId']==='123'){
     $otpValue=$b['text'];return [200,'{"RetStatus":1,"StrRetStatus":"Ok","Value":"123456789012345678"}'];
    }
    if($url===$base.'SendSMS'&&$method==='POST'&&$b['to']==='09120000000'&&$b['from']==='30001234'&&str_contains($b['text'],'#ticket='))return [200,'{"RetStatus":1,"StrRetStatus":"Ok","Value":"123456789012345679"}'];
    if($url===$base.'GetDeliveries2'&&$method==='POST'&&$b['recID']==='123456789012345679'&&$b['UserName']===$cred['username'])return [200,'{"RetStatus":1,"StrRetStatus":"Ok","Value":"1"}'];
   }
   throw new RuntimeException('unexpected synthetic request');
  };
  $svc=\SoknaEvents\SmsLab\ProviderSettings::assemble($cfg,$c,$ring,$cred,null,$transport);
  ($svc['sender'])($phone,'012345');check('installed alternate OTP transport '.$provider,$otpValue==='012345');
  $altSel=['event'=>$altEvent,'type'=>$altType,'quantity'=>1,'code'=>null];$altQuote=$c->quotePublic($altSel);$altKey=bin2hex(random_bytes(16));
  $held=$c->holdPublic($phone,$altSel+['first'=>'QA','last'=>'Alternate','key'=>$altKey,'event_version'=>$altQuote['event_version'],'expected_amount_irr'=>$altQuote['amount_irr']]);
  $altRes=$held['reservation_id'];
  // Public free hold may need the standard manual confirmation flow; same existing core.
  if($held['status']!=='confirmed')$c->confirmManual($actor,'1',['event'=>$altEvent,'reservation'=>$altRes,'amount_irr'=>'0','method'=>'none','reference'=>null,'key'=>bin2hex(random_bytes(16))],$ring->activeCrypto());
  check('alternate provider durable send '.$provider,$svc['sms']->request($phone,$altRes,$altKey)['state']==='accepted'&&$svc['sms']->request($phone,$altRes,$altKey)['state']==='accepted'&&count($transportCalls)===2);
  $p->prepare('UPDATE ticket_sms_attempts SET checked_at=UTC_TIMESTAMP(6)-INTERVAL 31 SECOND WHERE reservation_id=?')->execute([$altRes]);
  check('alternate provider durable delivery '.$provider,$svc['sms']->refresh($phone,$altRes,$altKey)['state']==='delivered'&&$svc['sms']->refresh($phone,$altRes,$altKey)['state']==='delivered'&&count($transportCalls)===3);
 }
 $st=$settings->change(['kind'=>'sms','action'=>'configure','version'=>$st['version'],'credentials'=>$smsCred]);
 $sendCalls=0;$statusCalls=0;$statusMode='mismatch';
 $gatewaySms=new \SoknaEvents\SmsLab\KavenegarTicketGateway($smsCred['api_key'],$smsCred['sender'],function($url,$form,$method)use(&$sendCalls,&$statusCalls,&$statusMode,$phone,$bookingKey,$smsCred){
  parse_str($form,$v);
  if($url==='https://api.kavenegar.com/v1/'.$smsCred['api_key'].'/sms/send.json'){
   $sendCalls++;if($method!=='POST'||$v['receptor']!=='09120000000'||$v['sender']!==$smsCred['sender']||!str_ends_with($v['message'],'https://source.invalid/events-public.html#ticket='.$bookingKey))throw new RuntimeException('fixture link');
   return [200,json_encode(['return'=>['status'=>200],'entries'=>[['messageid'=>98765,'status'=>1]]])];
  }
  $statusCalls++;if($url!=='https://api.kavenegar.com/v1/'.$smsCred['api_key'].'/sms/status.json'||$method!=='GET'||$v!==['messageid'=>'98765'])throw new RuntimeException('fixture status');
  return [200,json_encode(['return'=>['status'=>200],'entries'=>[['messageid'=>$statusMode==='mismatch'?98766:98765,'status'=>10]]])];
 });
 $account=$gatewaySms->account();$template=$gatewaySms->template();
 $sms=new \SoknaEvents\SmsLab\TicketSmsService($c,'kavenegar',$account,$template,'https://source.invalid/events-public.html',$gatewaySms->send(...),$gatewaySms->status(...));
 try{$sms->request('+989120000001',$res,$bookingKey);throw new RuntimeException('wrong owner');}catch(RuntimeException $e){if($e->getMessage()!=='sms unavailable')throw $e;}
 check('wrong owner cannot dispatch ticket SMS',$sendCalls===0);
 check('local SMS status before claim is read-only',$sms->state($phone,$res,$bookingKey)===['state'=>'not_requested','review'=>false,'retry_allowed'=>false]&&$sendCalls===0&&$statusCalls===0);
 check('one durable ticket SMS claim and no repeated dispatch',$sms->request($phone,$res,$bookingKey)['state']==='accepted'&&$sms->request($phone,$res,$bookingKey)['state']==='accepted'&&$sendCalls===1);
 $storedSms=$p->query("SELECT * FROM ticket_sms_attempts WHERE provider='kavenegar'")->fetchAll(PDO::FETCH_ASSOC);
 check('local accepted status does not poll, send, or mutate the ledger',$sms->state($phone,$res,$bookingKey)===['state'=>'accepted','review'=>false,'retry_allowed'=>false]&&$sendCalls===1&&$statusCalls===0&&$storedSms===$p->query("SELECT * FROM ticket_sms_attempts WHERE provider='kavenegar'")->fetchAll(PDO::FETCH_ASSOC));
 try{$sms->state('+989120000001',$res,$bookingKey);throw new RuntimeException('wrong owner local SMS status');}catch(RuntimeException $e){if($e->getMessage()!=='sms unavailable')throw $e;}
 check('delivery status cooldown prevents repeated provider polling',$sms->refresh($phone,$res,$bookingKey)['state']==='accepted'&&$statusCalls===0);
 $p->exec("UPDATE ticket_sms_attempts SET checked_at=UTC_TIMESTAMP(6)-INTERVAL 31 SECOND");
 check('wrong provider receipt cannot fabricate delivery',$sms->refresh($phone,$res,$bookingKey)['state']==='accepted'&&$statusCalls===1);
 $p->exec("UPDATE ticket_sms_attempts SET checked_at=UTC_TIMESTAMP(6)-INTERVAL 31 SECOND");
 $statusMode='delivered';$row=$p->query("SELECT * FROM ticket_sms_attempts WHERE provider='kavenegar'")->fetch(PDO::FETCH_ASSOC);
 $wrong=$c->ownerSmsDescriptor($phone,$res,$bookingKey,'kavenegar',str_repeat('0',64),$template);
 check('different provider account never receives old message coordinates',$wrong['review']&&$wrong['poll']===null);
 check('authorized staff refresh reaches exact provider status adapter',$sms->staffRefresh($actor,'1',$event,$row['id'])['state']==='delivered'&&$statusCalls===2);
 check('terminal delivery never contacts provider again',$sms->refresh($phone,$res,$bookingKey)['state']==='delivered'&&$statusCalls===2);
 $row=$p->query("SELECT * FROM ticket_sms_attempts WHERE provider='kavenegar'")->fetch(PDO::FETCH_ASSOC);
 $final=$c->observeTicketSms($row['id'],(int)$row['version'],$account,$template,\SoknaEvents\SmsLab\SmsContract::result('kavenegar','failed','98765','6'));
 check('delivery contradiction requires review without downgrading',$final['state']==='delivered'&&$final['review']);
 $filter=['event'=>$event,'reservation'=>$res,'before'=>null,'before_id'=>null,'limit'=>20];
 $report=$c->smsReport($actor,'1',$filter);
 check('event-scoped SMS report masks recipient and omits provider IDs',$report['counts']['delivered']===1&&$report['counts']['review']===1&&$report['rows'][0]['recipient_mask']==='0912*****00'&&!isset($report['rows'][0]['message_id'],$report['rows'][0]['account_revision']));
 // Two distinct public bookings: definite rejection allows exactly one explicit retry; unknown never does.
 $retryCases=[];
 foreach(['definite','unknown'] as $case){
  $sel=['event'=>$altEvent,'type'=>$altType,'quantity'=>1,'code'=>null];$q=$c->quotePublic($sel);$rk=bin2hex(random_bytes(16));
  $h=$c->holdPublic($phone,$sel+['first'=>'QA','last'=>'Retry','key'=>$rk,'event_version'=>$q['event_version'],'expected_amount_irr'=>$q['amount_irr']]);$rr=$h['reservation_id'];
  if($h['status']!=='confirmed')$c->confirmManual($actor,'1',['event'=>$altEvent,'reservation'=>$rr,'amount_irr'=>'0','method'=>'none','reference'=>null,'key'=>bin2hex(random_bytes(16))],$ring->activeCrypto());
  $smsCalls=0;$fake=new \SoknaEvents\SmsLab\TicketSmsService($c,'kavenegar',$account,$template,'https://source.invalid/events-public.html',function()use(&$smsCalls,$case){$smsCalls++;return $case==='unknown'?\SoknaEvents\SmsLab\SmsContract::result('kavenegar','unknown'):($smsCalls===1?\SoknaEvents\SmsLab\SmsContract::kavenegarResponse(418,'{"return":{"status":418}}'):\SoknaEvents\SmsLab\SmsContract::result('kavenegar','accepted','98766','1'));});
  $first=$fake->request($phone,$rr,$rk);$before=$fake->state($phone,$rr,$rk);
  check('retry case '.$case.' auto replay never dispatches',$fake->request($phone,$rr,$rk)===$first&&$smsCalls===1);
  check('retry case '.$case.' local evidence gates explicit retry',$before['retry_allowed']===($case==='definite'));
  $result=$fake->retry($phone,$rr,$rk);$after=$fake->state($phone,$rr,$rk);$fake->retry($phone,$rr,$rk);
  check('retry case '.$case.' bounded dispatch and authoritative receipt',$smsCalls===($case==='definite'?2:1)&&$result['state']===($case==='definite'?'accepted':'unknown')&&$after['retry_allowed']===false);
  $retryCases[]=[$rr,$rk,$after];
 }
 $third=dirname($dest,2).'/delivery-final-restore/private';
 $cap=Maintenance::capture($p,$root,$cfg,$pw);
 check('nonempty delivery evidence captured by business snapshot',is_file($cap['path'])&&$cap['receipt']['verified']);
 $rest3=new Installer($third);$rest3->restore(db('sokna_sms_restore'),$token,'https://delivery-restore.invalid','/events',$schema,$cap['path'],$pw);
 $cfg3=$rest3->readPrivate('config.json');[$p3,$payment3]=Installer::installedConnection($cfg3,$third.'/core/schema.sql');$c3=new C($p3,$payment3);
 check('fresh restore preserves delivered evidence and review flag',$c3->smsReport($actor,'2',$filter)===$report);
 foreach($retryCases as [$rr,$rk,$expected]){$d=$c3->ownerSmsDescriptor($phone,$rr,$rk,'kavenegar',$account,$template,false);check('restored retry receipt remains non-retryable',$d['state']===$expected['state']&&$d['retry_allowed']===false);}
 check('restored ticket link remains deduplicated and provider off',$c3->claimTicketSms($phone,$res,$bookingKey,'kavenegar',$account,$template)['claimed']===false&&CustomerRuntime::configuration($third)===null);
 $restoredSettings=(new \SoknaEvents\SmsLab\ProviderSettings($third))->status();
 check('restored installation has no provider secrets and requires independent reconciliation',$restoredSettings['version']===0&&!$restoredSettings['sms']['configured']&&!$restoredSettings['payment']['configured']&&$restoredSettings['recovery_review_required']);
 // Independent alternate provider cases and exact package manager reconciliation.
 $altPayEvent='00000000-0000-4000-8000-000000000034';
 $c->saveEvent($actor,'1',['id'=>$altPayEvent,'version'=>0,'title'=>'QA alternate payment','venue'=>'QA','starts_at'=>$start,'ends_at'=>$end,'capacity'=>12,'slug'=>'qa-alternate-payment','summary'=>'Synthetic','price_irr'=>'125000']);
 foreach([1=>'schedule',2=>'open',3=>'publish'] as $version=>$action)$c->eventAction($actor,'1',$altPayEvent,$version,$action);
 $altPayType=$c->tariffList($actor,'1',$altPayEvent)['tariffs'][0]['id'];
 foreach(['zibal','vandar'] as $provider){
  $payCredAlt=['provider'=>$provider,'api_key'=>str_repeat('P',32)];
  $st=$settings->change(['kind'=>'payment','action'=>'configure','version'=>$st['version'],'credentials'=>$payCredAlt]);
  check('private payment selection stages '.$provider,$st['payment']['provider']===$provider&&$st['payment']['configured']&&!$st['payment']['active']&&$settings->services($cfg,$c,$ring)===null&&!str_contains(json_encode($st),$payCredAlt['api_key']));
  $seen=[];$verifyCount=0;$intent=null;$paid=false;$mismatch=false;$receipt=$provider==='zibal'?54322:54323;
  $transportPay=function($url,$raw)use($provider,$payCredAlt,&$seen,&$verifyCount,&$intent,&$paid,&$mismatch,$receipt){
   $b=json_decode($raw,true,8,JSON_THROW_ON_ERROR);$seen[]=$url;
   if($provider==='zibal'){
    if($b['merchant']!==$payCredAlt['api_key'])throw new RuntimeException('fixture merchant');
    if($url==='https://gateway.zibal.ir/v1/request'){
     if($b['amount']!==125000||$b['callbackUrl']!=='https://source.invalid/events-public.html')throw new RuntimeException('fixture request');
     $intent=$b['orderId'];return [200,'{"result":100,"trackId":123456789}'];
    }
    if($url==='https://gateway.zibal.ir/v1/verify'&&$b['trackId']===123456789){
     $verifyCount++;if($verifyCount===1)return [503,''];return [200,json_encode(['result'=>201,'status'=>1,'amount'=>$mismatch?125001:125000,'refNumber'=>$receipt,'orderId'=>$intent])];
    }
   }else{
    if($b['api_key']!==$payCredAlt['api_key'])throw new RuntimeException('fixture key');
    if($url==='https://ipg.vandar.io/api/v3/send'){
     if($b['amount']!==125000||$b['callback_url']!=='https://source.invalid/events-public.html')throw new RuntimeException('fixture request');
     $intent=$b['factorNumber'];return [200,'{"status":1,"token":"SyntheticVandarToken"}'];
    }
    if($b['token']!=='SyntheticVandarToken')throw new RuntimeException('fixture token');
    if($url==='https://ipg.vandar.io/api/v3/transaction')return [200,json_encode(['status'=>1,'code'=>$paid?2:1,'amount'=>$mismatch?'125001':'125000','transId'=>$receipt,'factorNumber'=>$intent])];
    if($url==='https://ipg.vandar.io/api/v3/verify'){$verifyCount++;$paid=true;return [503,''];}
   }
   throw new RuntimeException('unexpected synthetic payment request');
  };
  $svc=\SoknaEvents\SmsLab\ProviderSettings::assemble($cfg,$c,$ring,$smsCred,$payCredAlt,fn()=>throw new RuntimeException('no SMS here'),$transportPay);
  $bridge=$svc['payment'];$selection=['event'=>$altPayEvent,'type'=>$altPayType,'quantity'=>1,'code'=>null];$quoted=$c->quotePublic($selection);$keyAlt=bin2hex(random_bytes(16));
  $held=$c->holdPublic($phone,$selection+['first'=>'QA','last'=>'Gateway','key'=>$keyAlt,'event_version'=>$quoted['event_version'],'expected_amount_irr'=>$quoted['amount_irr']]);$resAlt=$held['reservation_id'];
  $paymentAlt=$bridge->start($phone,$resAlt,$keyAlt);
  check('alternate payment fixed redirect '.$provider,$paymentAlt['state']==='pending'&&$paymentAlt['redirect']===($provider==='zibal'?'https://gateway.zibal.ir/start/123456789':'https://ipg.vandar.io/v3/SyntheticVandarToken')&&count($seen)===1);
  check('alternate initiation does not dispatch twice '.$provider,$bridge->start($phone,$resAlt,$keyAlt)===$paymentAlt&&count($seen)===1);
  check('alternate ambiguous verify remains unpaid '.$provider,$bridge->refresh($phone,$resAlt,$keyAlt)['state']==='unknown'&&$c->retrievePublicTicket($phone,$resAlt,$keyAlt,$ring)===null);
  $staff=['event'=>$altPayEvent,'intent'=>$paymentAlt['intent'],'resolve'=>false,'reason'=>'','key'=>bin2hex(random_bytes(16)),'username'=>$fields['admin_user'],'password'=>$fields['admin_password']];
  // Staff has the same provider and exact persisted coordinates; never receives them from the request.
  $beginStaff=fn($command)=>$c->beginStaffReconcile($actor,'1',array_diff_key($command,['username'=>true,'password'=>true]));
  $ackStaff=function($command,$result)use($c,$actor,$provider){$pending=$c->staffReconcilePending($actor,'1');check('exact durable staff verification receipt '.$provider,$pending['pending']['key']===$command['key']&&$pending['outcome']['state']==='completed'&&$pending['outcome']['receipt']==$result);check('explicit staff receipt acknowledgement '.$provider,$c->finishStaffReconcileReview($actor,'1',['key'=>$command['key'],'fence'=>false])['receipt']==$result&&$c->staffReconcilePending($actor,'1')['pending']===null);};
  check('staff verification intent armed '.$provider,$beginStaff($staff)['outcome']===['state'=>'armed']);
  $settled=$bridge->staffRefresh($actor,'1',$staff);
  check('manager reconciles alternate verified transaction '.$provider,$settled['state']==='credited'&&strlen($c->retrievePublicTicket($phone,$resAlt,$keyAlt,$ring)['token'])===64&&($provider==='vandar'?$verifyCount===1:$verifyCount===2));
  check('alternate credited refresh no new provider call '.$provider,$bridge->refresh($phone,$resAlt,$keyAlt)['state']==='credited');
  $ackStaff($staff,$settled);
  // Contradictory actual provider evidence is retained without undoing credit.
  $staff['key']=bin2hex(random_bytes(16));$beginStaff($staff);
  $mismatch=true;$contradiction=$bridge->staffRefresh($actor,'1',$staff);
  check('staff verification contradiction flags review '.$provider,$contradiction['state']==='credited'&&$contradiction['review']);
  $ackStaff($staff,$contradiction);
  $mismatch=false;$resolve=array_replace($staff,['resolve'=>true,'reason'=>'Synthetic matching provider evidence after comparison','key'=>bin2hex(random_bytes(16))]);
  // Use fresh manager reauthentication window for the second half of this disposable fixture.
  $p->prepare('DELETE FROM iam_reauth_window WHERE actor=?')->execute([$actor]);
  $beginStaff($resolve);$resolved=$bridge->staffRefresh($actor,'1',$resolve);
  check('fresh matching proof clears only credited review '.$provider,$resolved['state']==='credited'&&!$resolved['review']&&$c->eventReport($actor,'1',$altPayEvent)['online_payments']['receipts_irr']===($provider==='zibal'?'125000':'250000'));
  $ackStaff($resolve,$resolved);
  $p->prepare('DELETE FROM iam_reauth_window WHERE actor=?')->execute([$actor]);
 }
 $st=$settings->change(['kind'=>'payment','action'=>'configure','version'=>$st['version'],'credentials'=>$payCred]);
 // Refund record is a separate manual attestation; no provider call or new schema.
 $list=$c->paymentWorklist($actor,'1',['event'=>$event,'filter'=>'all','after'=>null,'limit'=>10]);
 check('actual package finance worklist projects ledger separately from intent',count($list['rows'])===1&&$list['rows'][0]['received_irr']==='125000'&&$list['rows'][0]['remaining_irr']==='125000'&&!$list['rows'][0]['can_record_external_refund']);
 $pd=$c->paymentDetail($actor,'1',['event'=>$event,'intent'=>$credited['intent']]);
 check('scoped financial detail separates verified and unknown evidence',count($pd['observations'])===2&&$pd['receipt']==='54321'&&$pd['authority']===$auth&&$pd['can_note']&&!isset($pd['phone']));
 $note=['event'=>$event,'intent'=>$credited['intent'],'state'=>'credited','review'=>false,'reason'=>'Synthetic comparison with bank statement','key'=>bin2hex(random_bytes(16))];
 $noted=$c->notePaymentReview($actor,'1',$note);
 check('review note is idempotent and does not change the payment',$noted==$c->notePaymentReview($actor,'1',$note)&&count($c->paymentDetail($actor,'1',['event'=>$event,'intent'=>$credited['intent']])['notes'])===1&&$pay->refresh($phone,$res,$bookingKey)===$credited);
 $detail=$c->reservationAdjustment($actor,'1',$event,$res);
 $cancel=$c->adjustReservation($actor,'1',['event'=>$event,'reservation'=>$res,'version'=>$detail['version'],'operation'=>'cancel','first'=>null,'last'=>null,'amount_irr'=>null,'method'=>null,'reason'=>'Synthetic cancellation','key'=>bin2hex(random_bytes(16))]);
 $list=$c->paymentWorklist($actor,'1',['event'=>$event,'filter'=>'attention','after'=>null,'limit'=>10]);
 check('cancelled credited reservation appears in refund worklist',$list['rows'][0]['can_record_external_refund']&&$list['rows'][0]['reservation_version']===$cancel['version']);
 $refund=['event'=>$event,'intent'=>$credited['intent'],'version'=>$cancel['version'],'amount_irr'=>'50000','method'=>'card_to_card','reference'=>'QA-REFUND-001','reason'=>'Synthetic external refund recorded','key'=>bin2hex(random_bytes(16)),'confirmed'=>true,'username'=>$fields['admin_user'],'password'=>$fields['admin_password']];
 $rejectRefund=function(array $b,string $error)use($c,$actor){try{$c->recordExternalRefund($actor,'1',$b);throw new RuntimeException('unexpected refund');}catch(RuntimeException $e){if($e->getMessage()!==$error)throw $e;}};
 $rejectRefund(array_replace($refund,['password'=>'wrong synthetic password']),'invalid reauthentication');
 check('external refund requires fresh manager credentials',(int)$p->query("SELECT COUNT(*) FROM payment_entries WHERE kind='refund'")->fetchColumn()===0);
 $result=$c->recordExternalRefund($actor,'1',$refund);
 check('external partial refund writes ledger and does not contact gateway',$result['mode']==='manager_attested_external'&&$result['remaining_irr']==='75000'&&count($calls)===3&&$c->retrievePublicTicket($phone,$res,$bookingKey,$ring,$root.'/media')===null);
 check('exact refund retry returns original result',$c->recordExternalRefund($actor,'1',$refund)==$result);
 $rejectRefund(array_replace($refund,['version'=>$result['version'],'key'=>bin2hex(random_bytes(16))]),'idempotency mismatch');
 $rejectRefund(array_replace($refund,['version'=>$result['version'],'key'=>bin2hex(random_bytes(16)),'reference'=>'QA-REFUND-002','amount_irr'=>'75001']),'refund exceeds balance');
 $reportFinance=$c->eventReport($actor,'1',$event);
 check('refund reference cannot be duplicated or exceed remaining ledger',$reportFinance['online_payments']['receipts_irr']==='125000'&&$reportFinance['online_payments']['refunds_irr']==='50000'&&$reportFinance['finance']['refunds_irr']==='50000'&&$reportFinance['finance']['net_irr']==='200000');
 // A provider-panel completed refund is distinctly booked as online, not a new receipt.
 $panel=array_replace($refund,['version'=>$result['version'],'method'=>'online','reference'=>'QA-PANEL-REFUND-002','amount_irr'=>'25000','key'=>bin2hex(random_bytes(16))]);
 $p->prepare('DELETE FROM iam_reauth_window WHERE actor=?')->execute([$actor]);
 $panelResult=$c->recordExternalRefund($actor,'1',$panel);
 check('completed panel refund recorded separately without a gateway call',$panelResult['remaining_irr']==='50000'&&count($calls)===3&&(int)$p->query("SELECT COUNT(*) FROM payment_entries WHERE kind='refund' AND method='online'")->fetchColumn()===1);
 $rejectRefund(array_replace($panel,['version'=>$panelResult['version'],'method'=>'card_to_card','key'=>bin2hex(random_bytes(16))]),'idempotency mismatch');
 check('same completed refund reference cannot be repeated by changing method',$c->recordExternalRefund($actor,'1',$panel)==$panelResult);
 $reportFinance=$c->eventReport($actor,'1',$event);
 check('panel refund and external transfer are aggregated once in finance',$reportFinance['online_payments']['receipts_irr']==='125000'&&$reportFinance['online_payments']['refunds_irr']==='75000'&&$reportFinance['finance']['refunds_irr']==='75000');
 $capRefund=Maintenance::capture($p,$root,$cfg,$pw);
 check('refunded ledger can be captured by existing 28-table snapshot',$capRefund['receipt']['verified']);
 $fourth=dirname($dest,2).'/delivery-refund-restore/private';
 $rest4=new Installer($fourth);$rest4->restore(db('sokna_refund_restore'),$token,'https://refund-restore.invalid','/events',$schema,$capRefund['path'],$pw);
 $cfg4=$rest4->readPrivate('config.json');[$p4,$payment4]=Installer::installedConnection($cfg4,$fourth.'/core/schema.sql');$c4=new C($p4,$payment4);
 foreach(['payment_entries'=>'id','refunds'=>'id','payment_intents'=>'id','payment_observations'=>'intent_id,proof_sha256','tickets'=>'id','ticket_sms_attempts'=>'id','audit_events'=>'id','idempotency_records'=>'scope,actor_key,idem_key'] as $table=>$order){
  check('refund recovery preserves '.$table,$p->query("SELECT * FROM $table ORDER BY $order")->fetchAll(PDO::FETCH_ASSOC)===$p4->query("SELECT * FROM $table ORDER BY $order")->fetchAll(PDO::FETCH_ASSOC));
 }
 $f4=$c4->eventReport($actor,'2',$event);
 check('restored financial totals include external refund and unchanged receipt',$f4['finance']===$reportFinance['finance']&&$f4['online_payments']===$reportFinance['online_payments']);
 $work4=$c4->paymentWorklist($actor,'2',['event'=>$event,'filter'=>'attention','after'=>null,'limit'=>10]);
 check('restored case keeps partial refund and remaining balance',$work4['rows'][0]['remaining_irr']==='50000'&&$work4['rows'][0]['refunded_irr']==='75000'&&$work4['rows'][0]['reservation_version']===$panelResult['version']);
 check('restored cancelled reservation cannot yield ticket',$c4->retrievePublicTicket($phone,$res,$bookingKey,new TicketKeyring($cfg4['keys'],'initial'),$fourth.'/media')===null);
 check('restored refund exact replay does not duplicate ledger',$c4->recordExternalRefund($actor,'2',$refund)==$result&&$c4->recordExternalRefund($actor,'2',$panel)==$panelResult&&(int)$p4->query("SELECT COUNT(*) FROM payment_entries WHERE kind='refund'")->fetchColumn()===2);
 check('post-refund restore leaves all real services closed',(new \SoknaEvents\SmsLab\ProviderSettings($fourth))->status()['recovery_review_required']&&(new \SoknaEvents\SmsLab\ProviderSettings($fourth))->services($cfg4,$c4,new TicketKeyring($cfg4['keys'],'initial'))===null);
 // Compare real restored state against synthetic external effects occurring after the earlier backup.
 $oldReview=new \SoknaEvents\SmsLab\ProviderSettings($dest);
 $oldStatus=$oldReview->recoveryReview($p2,['action'=>'status'],$actor);
 $newReview=new \SoknaEvents\SmsLab\ProviderSettings($fourth);
 $newStatus=$newReview->recoveryReview($p4,['action'=>'status'],$actor);
 check('authenticated snapshot start and sealed archive digest retained on restore',!$oldStatus['full_history_required']&&$oldStatus['source']['snapshot_started_at']<=$oldStatus['source']['snapshot_finished_at']&&$newStatus['source']['archive_sha256']===$capRefund['receipt']['sha256']&&!$newStatus['completed']);
 $comparePayment=['action'=>'compare','kind'=>'payment','account'=>$gateway->provider(),'reference'=>$auth,'amount_irr'=>'125000','state'=>'credited','receipt'=>'54321','method'=>null];
 $compareRefund=['action'=>'compare','kind'=>'refund','account'=>$gateway->provider(),'reference'=>'QA-PANEL-REFUND-002','amount_irr'=>'25000','state'=>'completed','receipt'=>'54321','method'=>'online'];
 $compareSms=['action'=>'compare','kind'=>'sms','account'=>'kavenegar:'.$account,'reference'=>'98765','amount_irr'=>null,'state'=>'delivered','receipt'=>null,'method'=>null];
 foreach([$comparePayment,$compareRefund,$compareSms] as $case)check('effect after earlier backup is missing '.$case['kind'],$oldReview->recoveryReview($p2,$case,$actor)['result']==='missing');
 check('exact restored payment and panel refund compare correctly',$newReview->recoveryReview($p4,$comparePayment,$actor)['result']==='matched'&&$newReview->recoveryReview($p4,$compareRefund,$actor)['result']==='matched');
 check('incorrect external amount persists as a finding and contradicted SMS remains for review',$newReview->recoveryReview($p4,array_replace($comparePayment,['amount_irr'=>'125001']),$actor)['result']==='mismatch'&&$newReview->recoveryReview($p4,$compareSms,$actor)['result']==='needs_review'&&count($newReview->recoveryReview($p4,['action'=>'status'],$actor)['open_findings'])===1);
 check('corrected evidence clears the same finding without changing ledger',$newReview->recoveryReview($p4,$comparePayment,$actor)['result']==='matched'&&$newReview->recoveryReview($p4,['action'=>'status'],$actor)['open_findings']===[]);
 $page=$newReview->recoveryReview($p4,['action'=>'inventory','kind'=>'payment','after'=>null,'limit'=>1],$actor);
 check('bounded local inventory exposes stored coordinates only to reconciliation',count($page['rows'])===1&&is_string($page['next'])&&!isset($page['rows'][0]['phone_snapshot'],$page['rows'][0]['api_key']));
 $base=['action'=>'confirm','source_id'=>$oldStatus['source_id'],'ledger_sha256'=>$oldStatus['ledger_sha256'],'payment_statement_sha256'=>str_repeat('1',64),'sms_statement_sha256'=>str_repeat('2',64),'covered_from'=>$oldStatus['source']['snapshot_started_at'],'covered_through'=>gmdate('c'),'source_stopped'=>true,'all_accounts'=>true,'external_unmatched'=>3,'retain_unknown_sms'=>false,'confirmed'=>true];
 $rejectRecovery=function($svc,$db,$req,$error)use($actor){try{$svc->recoveryReview($db,$req,$actor);throw new RuntimeException('unexpected recovery completion');}catch(RuntimeException $e){if($e->getMessage()!==$error)throw $e;}};
 $rejectRecovery($oldReview,$p2,$base,'recovery reconciliation incomplete');
 $rejectRecovery($oldReview,$p2,array_replace($base,['external_unmatched'=>0]),'recovery findings unresolved');
 check('missing post-backup effects persist and prevent global recovery completion',$oldReview->status()['recovery_review_required']&&count($oldReview->recoveryReview($p2,['action'=>'status'],$actor)['open_findings'])===3);
 $typo=$newReview->recoveryReview($p4,array_replace($comparePayment,['reference'=>'UNRELATED-INPUT']),$actor);
 $dismissed=$newReview->recoveryReview($p4,['action'=>'dismiss','finding'=>$typo['finding'],'reason'=>'Synthetic unrelated report row entered by mistake','confirmed'=>true],$actor);
 check('explicit input correction does not fabricate payment',$dismissed['dismissed']&&$newReview->recoveryReview($p4,['action'=>'status'],$actor)['open_findings']===[]&&$newReview->recoveryReview($p4,['action'=>'status'],$actor)['dismissed_findings']===1);
 $base=array_replace($base,['source_id'=>$newStatus['source_id'],'ledger_sha256'=>$newStatus['ledger_sha256'],'covered_from'=>$newStatus['source']['snapshot_started_at'],'external_unmatched'=>0]);
 $rejectRecovery($newReview,$p4,array_replace($base,['ledger_sha256'=>str_repeat('f',64)]),'stale recovery inventory');
 $rejectRecovery($newReview,$p4,array_replace($base,['covered_from'=>gmdate('c',strtotime($newStatus['source']['snapshot_started_at'])+1)]),'recovery coverage incomplete');
 $rejectRecovery($newReview,$p4,$base,'recovery cases unresolved');
 check('known SMS contradiction cannot silently disappear',$newReview->status()['recovery_review_required']);
 $complete=$newReview->recoveryReview($p4,array_replace($base,['retain_unknown_sms'=>true]),$actor);
 check('manager attestation bound to exact local ledger and reports closes only recovery review',$complete['mode']==='manager_attested_statement_comparison'&&$complete['unresolved_sms_retained']===2&&!$newReview->status()['recovery_review_required']&&$newReview->services($cfg4,$c4,new TicketKeyring($cfg4['keys'],'initial'))===null);
 check('reconciliation does not alter payment, refund or SMS ledger',$newReview->recoveryReview($p4,['action'=>'status'],$actor)['ledger_sha256']===$newStatus['ledger_sha256']);
 $statePath=$fourth.'/install-state.json';$state=json_decode(file_get_contents($statePath),true,32,JSON_THROW_ON_ERROR);
 $broken=$state;$broken['recovery_review']['findings_sha256']=str_repeat('0',64);Maintenance::writePrivate($statePath,$broken,true);
 check('damaged reconciliation receipt fails closed',$newReview->status()['recovery_review_required']);
 Maintenance::writePrivate($statePath,$state,true);
 $legacy=$state;unset($legacy['recovery_source'],$legacy['recovery_review'],$legacy['recovery_findings']);Maintenance::writePrivate($statePath,$legacy,true);
 $legacyStatus=$newReview->recoveryReview($p4,['action'=>'status'],$actor);
 check('legacy backup requires whole external history, not guessed cutoff',$legacyStatus['full_history_required']&&$legacyStatus['source']['snapshot_started_at']===null&&$newReview->status()['recovery_review_required']);
 $legacyReq=array_replace($base,['source_id'=>$legacyStatus['source_id'],'ledger_sha256'=>$legacyStatus['ledger_sha256'],'retain_unknown_sms'=>true]);
 $rejectRecovery($newReview,$p4,$legacyReq,'recovery coverage incomplete');
 check('legacy partial coverage cannot close existing gate',$newReview->status()['recovery_review_required']);
 Maintenance::writePrivate($statePath,$state,true);
 echo "DELIVERY_CANDIDATE_QA_PASS\n";
}
echo "PAYMENT_PACKAGE_QA_PASS; no production provider or installation\n";
