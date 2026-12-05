<?php
declare(strict_types=1);
// Candidate bootstrap. Private directory is prepared using hosting File Manager.
ini_set('display_errors','0');
function sokna_root():string{
 $doc=realpath($_SERVER['DOCUMENT_ROOT']??'');$web=realpath(__DIR__);
 if(!$doc||!$web)throw new RuntimeException('document_root');
 $root=dirname($doc).'/sokna-events-private';
 // Optional path override: edit this PHP file in hosting File Manager, never expose credentials here.
 $override=__DIR__.'/private-location.php';if(is_file($override))$root=require $override;
 if(!is_string($root)||realpath($root)!==$root||$root===$doc||str_starts_with($root,$doc.'/')||$root===$web||str_starts_with($root,$web.'/')||str_starts_with($doc,$root.'/')||(fileperms($root)&0077)!==0)throw new RuntimeException('private_root');
 return $root;
}
function sokna_route():array{
 if(($_SERVER['HTTPS']??'')!=='on')throw new RuntimeException('https_required');
 $host=$_SERVER['HTTP_HOST']??'';if(!preg_match('/^[a-z0-9.-]+(?::[0-9]{1,5})?$/D',$host))throw new RuntimeException('host');
 $script=$_SERVER['SCRIPT_NAME']??'';$prefix=dirname($script);if($prefix==='/')$prefix='';
 if(!preg_match('~^(?:/[a-zA-Z0-9_-]+)*$~D',$prefix))throw new RuntimeException('prefix');
 return ['https://'.$host,$prefix];
}
function sokna_load(string $root,?string $core=null):\SoknaEvents\Install\Installer{
 $core??=sokna_core($root);
 require_once $core.'/TransactionCore.php';
 require_once $core.'/Installer.php';
 return new \SoknaEvents\Install\Installer($root);
}

function sokna_has_control(string $root):bool{
 foreach(['control','release-state.json','baseline-components.json','release-trust.pub','releases','engine','rescue'] as $name){$p=$root.'/'.$name;if(file_exists($p)||is_link($p))return true;}
 return false;
}
function sokna_anchor(string $root):?\SoknaEvents\Update\ControlAnchor{
 if(!defined('SOKNA_CONTROL_V2'))return null;
 $p=$root.'/control/ControlAnchor.php';if(!is_file($p)||is_link($p)||realpath($p)!==$p)throw new RuntimeException('control unavailable');
 require_once $p;return new \SoknaEvents\Update\ControlAnchor($root);
}
function sokna_runtime_lock(string $root,bool $exclusive){
 if(sokna_anchor($root)!==null)return \SoknaEvents\Update\ControlAnchor::runtimeLock($root,$exclusive);
 require_once sokna_fixed($root,'Slots.php');return \SoknaEvents\Update\Slots::runtimeLock($root,$exclusive);
}
function sokna_fixed(string $root,string $name,bool $rescue=false):string{
 if(!in_array($name,['Slots.php','Dispatch.php','FixedGate.php','EmergencyExport.php'],true))throw new RuntimeException('control unavailable');
 $anchor=$rescue?null:sokna_anchor($root);$dir=$anchor===null?$root.'/control':$anchor->activeDir();$p=$dir.'/'.$name;clearstatcache(true);
 if(!is_dir($dir)||is_link($dir)||realpath($dir)!==$dir||!is_file($p)||is_link($p)||realpath($p)!==$p)throw new RuntimeException('control unavailable');
 return $p;
}
function sokna_core(string $root):string{
 if(!defined('SOKNA_CONTROL_V2')&&!sokna_has_control($root))return $root.'/core'; // legacy QA package without updater
 require_once sokna_fixed($root,'Slots.php');return (new \SoknaEvents\Update\Slots($root))->activeCore();
}

/** Shared installed API dispatcher. Composition can only be supplied by trusted PHP code;
 * the public entrypoint always calls without it. No request parameter or environment switch. */
function sokna_dispatch(?\Closure $customerComposition=null):void{
try{
 [$origin,$prefix]=sokna_route();$root=sokna_root();
 $requestPath=parse_url($_SERVER['REQUEST_URI']??'',PHP_URL_PATH);
 $exclusive=in_array($requestPath,[$prefix.'/api/maintenance/backup',$prefix.'/api/maintenance/offsite',$prefix.'/api/providers/change',$prefix.'/api/providers/recovery-review'],true);
 if(sokna_has_control($root)||defined('SOKNA_CONTROL_V2')){$runtimeLock=sokna_runtime_lock($root,$exclusive);}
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
   header('Cache-Control: no-store');header('Content-Type: application/json');echo json_encode(['release'=>$current,'product_version'=>defined($i::class.'::PRODUCT_VERSION')?constant($i::class.'::PRODUCT_VERSION'):null,'build_id'=>defined($i::class.'::BUILD_ID')?constant($i::class.'::BUILD_ID'):null,'sequence'=>$state['sequence']],JSON_THROW_ON_ERROR);exit;
  }
 }
 require_once $core.'/PortableWeb.php';
 require_once $core.'/BackupWorker.php';
 [$p,$paymentSchema,$allocatedSeats]=$i::installedConnection($cfg,$core.'/schema.sql');$c=new \SoknaEvents\SharedHost\TransactionCore($p,$paymentSchema,$allocatedSeats);
 $ring=new \SoknaEvents\TicketKeyring($cfg['keys'],'initial');
 if($paymentSchema&&str_starts_with($requestPath,$prefix.'/api/customer/')&&is_file($core.'/CustomerRuntime.php')){
  require_once $core.'/CustomerRuntime.php';
  if($customerComposition!==null){$services=$customerComposition($root,$cfg,$c,$ring);\SoknaEvents\OtpLab\CustomerRuntime::web($root,$cfg,$c,$ring,$services['sender'],$services['payment'],$services['sms'])->serve();}
  \SoknaEvents\OtpLab\CustomerRuntime::serve($root,$cfg,$c,$ring);
 }
 $providers=null;$poll=null;$paymentPoll=null;
 if(is_file($core.'/ProviderSettings.php')){
  require_once $core.'/ProviderSettings.php';$providers=new \SoknaEvents\SmsLab\ProviderSettings($root);
  if(\SoknaEvents\SmsLab\ProviderSettings::qualified('payment'))$paymentPoll=function($actor,$epoch,$b)use($providers,$cfg,$c,$ring){$service=$providers->paymentForReview($cfg,$c,$ring);if($service===null)throw new RuntimeException('payment unavailable');return $service->staffRefresh($actor,$epoch,$b);};
  if(\SoknaEvents\SmsLab\ProviderSettings::qualified('sms'))$poll=function($actor,$epoch,$event,$attempt)use($providers,$cfg,$c,$ring){
   $service=$providers->smsForReview($cfg,$c,$ring);if($service===null)throw new RuntimeException('sms unavailable');
   return $service->staffRefresh($actor,$epoch,$event,$attempt);
  };
 }
 (new \SoknaEvents\SharedHost\PortableWeb($c,$ring,$origin,$prefix,$root.'/sessions',$root.'/media',$cfg['dummy'],$cfg['rate'],function(string $password,string $mode)use($p,$root,$cfg,$runtimeLock){$r=$mode==='automatic'?\SoknaEvents\Recovery\BackupWorker::exportAutomatic($root,$cfg,$password):\SoknaEvents\Recovery\Maintenance::capture($p,$root,$cfg,$password);if(isset($r['work']))register_shutdown_function(fn()=>\SoknaEvents\Recovery\Maintenance::clean($r['work']));\SoknaEvents\Recovery\BackupWorker::recordPortable($root,$cfg,$r['receipt']);flock($runtimeLock,LOCK_UN);return $r;},fn()=>\SoknaEvents\Recovery\BackupWorker::status($root),fn(string $sha)=>\SoknaEvents\Recovery\BackupWorker::confirmOffsite($root,$cfg,$sha),false,$paymentSchema,is_file($core.'/TicketSmsService.php'),$providers===null?null:$providers->status(...),$providers===null?null:$providers->change(...),$poll,$paymentPoll,$providers===null?null:fn(array $review,string $actor)=>$providers->recoveryReview($p,$review,$actor)))->serve();
}catch(Throwable){http_response_code(503);header('Cache-Control: no-store');header('Content-Type: application/json');echo '{"error":"unavailable"}';}
}
