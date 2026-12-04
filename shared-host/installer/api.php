<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
try{
 [$origin,$prefix]=sokna_route();$root=sokna_root();
 $requestPath=parse_url($_SERVER['REQUEST_URI']??'',PHP_URL_PATH);
 $exclusive=in_array($requestPath,[$prefix.'/api/maintenance/backup',$prefix.'/api/maintenance/offsite',$prefix.'/api/providers/change'],true);
 if(sokna_has_control($root)){require_once sokna_fixed($root,'Slots.php');$runtimeLock=\SoknaEvents\Update\Slots::runtimeLock($root,$exclusive);}
 else{require_once $root.'/core/Maintenance.php';$runtimeLock=\SoknaEvents\Recovery\Maintenance::lock($root,$exclusive);}
 $core=sokna_core($root);$i=sokna_load($root,$core);
 if(!$i->installed())throw new RuntimeException('not_installed');$cfg=$i->readPrivate('config.json');
 if($cfg['release']!==$i::RELEASE||$cfg['origin']!==$origin||$cfg['prefix']!==$prefix||!is_string($cfg['schema']??null)||hash_file('sha256',$core.'/schema.sql')!==$cfg['schema'])throw new RuntimeException('configuration');
 // The release stamp is a stale-client guard, not an authentication credential.
 if(sokna_has_control($root)){
  $state=(new \SoknaEvents\Update\Slots($root))->state();$current=$state['current'];
  header('X-Sokna-UI-Release: '.$current);
  $presented=$_SERVER['HTTP_X_SOKNA_UI_RELEASE']??null;
  if($requestPath===$prefix.'/api/maintenance/backup'&&array_key_exists('ui_release',$_POST)){
   $presented=$_POST['ui_release'];unset($_POST['ui_release']);
  }
  if($presented!==null&&(!is_string($presented)||$presented!==$current)){
   http_response_code(409);header('X-Sokna-Reload: required');header('Cache-Control: no-store');header('Content-Type: application/json');echo '{"error":"ui_reload_required"}';exit;
  }
  if($requestPath===$prefix.'/api/release'&&($_SERVER['REQUEST_METHOD']??'')==='GET'){
   header('Cache-Control: no-store');header('Content-Type: application/json');echo json_encode(['release'=>$current],JSON_THROW_ON_ERROR);exit;
  }
 }
 require_once $core.'/PortableWeb.php';
 require_once $core.'/BackupWorker.php';
 [$p,$paymentSchema]=$i::installedConnection($cfg,$core.'/schema.sql');$c=new \SoknaEvents\SharedHost\TransactionCore($p,$paymentSchema);
 $ring=new \SoknaEvents\TicketKeyring($cfg['keys'],'initial');
 if($paymentSchema&&str_starts_with($requestPath,$prefix.'/api/customer/')&&is_file($core.'/CustomerRuntime.php')){
  require_once $core.'/CustomerRuntime.php';\SoknaEvents\OtpLab\CustomerRuntime::serve($root,$cfg,$c,$ring);
 }
 $providers=null;$poll=null;$paymentPoll=null;
 if(is_file($core.'/ProviderSettings.php')){
  require_once $core.'/ProviderSettings.php';$providers=new \SoknaEvents\SmsLab\ProviderSettings($root);
  if(\SoknaEvents\SmsLab\ProviderSettings::qualified('payment'))$paymentPoll=function($actor,$epoch,$b)use($providers,$cfg,$c,$ring){$service=$providers->paymentForReview($cfg,$c,$ring);if($service===null)throw new RuntimeException('payment unavailable');return $service->staffRefresh($actor,$epoch,$b);};
  if(\SoknaEvents\SmsLab\ProviderSettings::qualified('sms'))$poll=function($actor,$epoch,$event,$attempt)use($providers,$cfg,$c,$ring){
   $services=$providers->services($cfg,$c,$ring);if($services===null)throw new RuntimeException('sms unavailable');
   return $services['sms']->staffRefresh($actor,$epoch,$event,$attempt);
  };
 }
 (new \SoknaEvents\SharedHost\PortableWeb($c,$ring,$origin,$prefix,$root.'/sessions',$root.'/media',$cfg['dummy'],$cfg['rate'],function(string $password,string $mode)use($p,$root,$cfg,$runtimeLock){$r=$mode==='automatic'?\SoknaEvents\Recovery\BackupWorker::exportAutomatic($root,$cfg,$password):\SoknaEvents\Recovery\Maintenance::capture($p,$root,$cfg,$password);if(isset($r['work']))register_shutdown_function(fn()=>\SoknaEvents\Recovery\Maintenance::clean($r['work']));\SoknaEvents\Recovery\BackupWorker::recordPortable($root,$cfg,$r['receipt']);flock($runtimeLock,LOCK_UN);return $r;},fn()=>\SoknaEvents\Recovery\BackupWorker::status($root),fn(string $sha)=>\SoknaEvents\Recovery\BackupWorker::confirmOffsite($root,$cfg,$sha),false,$paymentSchema,is_file($core.'/TicketSmsService.php'),$providers===null?null:$providers->status(...),$providers===null?null:$providers->change(...),$poll,$paymentPoll))->serve();
}catch(Throwable){http_response_code(503);header('Cache-Control: no-store');header('Content-Type: application/json');echo '{"error":"unavailable"}';}
