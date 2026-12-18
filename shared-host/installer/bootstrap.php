<?php
declare(strict_types=1);
// Candidate bootstrap. Private directory is prepared using hosting File Manager.
ini_set('display_errors','0');
// An include-only file never discloses content through a direct PHP request.
if(realpath($_SERVER['SCRIPT_FILENAME']??'')===__FILE__){http_response_code(404);exit;}
// Only the installer may select direct mode, by writing an exact private marker.
// A request cannot choose the server routing mode. Missing marker means legacy Rewrite.
function sokna_direct(string $root):bool{
 $p=$root.'/routing-mode.json';clearstatcache(true,$p);
 if(!file_exists($p)&&!is_link($p))return false;
 if(!is_file($p)||is_link($p)||realpath($p)!==$p||(fileperms($p)&0777)!==0600||filesize($p)>128||file_get_contents($p)!=="{\"format\":1,\"mode\":\"direct\"}\n")throw new RuntimeException('routing configuration');
 return true;
}
// Parse a single named transport selector; never accept array/duplicate aliases.
// Return the other raw query parameters unchanged for the existing API dispatcher.
function sokna_transport_query(string $key):array{
 $raw=$_SERVER['QUERY_STRING']??'';if(!is_string($raw)||strlen($raw)>8192)throw new RuntimeException('routing request');
 $parts=explode('&',$raw);$rest=[];$found=null;
 foreach($parts as $part){
  if($part==='')continue;
  $pair=explode('=',$part,2);$name=urldecode($pair[0]);
  if($name===$key){if($found!==null||count($pair)!==2)throw new RuntimeException('routing request');$found=urldecode($pair[1]);continue;}
  if(str_starts_with($name,$key.'[')||str_contains($name,"\0")||preg_match('/[\x00-\x20.]/',$name))throw new RuntimeException('routing request');
  $rest[]=$part;
 }
 if(!is_string($found)||!is_string($_GET[$key]??null)||$_GET[$key]!==$found)throw new RuntimeException('routing request');
 return [$found,implode('&',$rest)];
}
function sokna_direct_api(string $root,string $prefix):void{
 $direct=sokna_direct($root);$path=parse_url($_SERVER['REQUEST_URI']??'',PHP_URL_PATH);
 if($path!==$prefix.'/api.php')return;
 if(($_SERVER['SCRIPT_NAME']??'')!==$prefix.'/api.php')throw new RuntimeException('routing request');
 if(!$direct)throw new RuntimeException('routing unavailable');
 [$route,$query]=sokna_transport_query('route');
 if(strlen($route)>200||!preg_match('~^[a-z0-9_-]+(?:/[a-z0-9_-]+)*$~D',$route))throw new RuntimeException('routing request');
 // The existing authentication, CSRF, release guard and lock use this canonical path.
 unset($_GET['route']);$_SERVER['QUERY_STRING']=$query;
 $_SERVER['REQUEST_URI']=$prefix.'/api/'.$route.($query===''?'':'?'.$query);
}
function sokna_ui_path(string $name,string $root):string{
 if(!preg_match('/^[a-z0-9-]+\.html$/D',$name))throw new RuntimeException('routing request');
 return sokna_direct($root)?'asset.php?name='.rawurlencode($name):$name;
}

function sokna_navigation_url(string $name,string $root):string{try{return sokna_ui_path($name,$root);}catch(Throwable){return 'index.php';}}
function sokna_asset_url(string $name,string $release,bool $direct):string{
 if(!preg_match('/^[a-z0-9-]+\.(?:html|js|css|png)$/D',$name))throw new RuntimeException('routing request');
 if($direct)return 'asset.php?name='.rawurlencode($name).(str_ends_with($name,'.html')?'':'&sokna_release='.rawurlencode($release));
 return $name.(str_ends_with($name,'.html')?'':'?sokna_release='.rawurlencode($release));
}
function sokna_api_url(string $route,bool $direct):string{
 if(!preg_match('~^[a-z0-9_-]+(?:/[a-z0-9_-]+)*$~D',$route))throw new RuntimeException('routing request');
 return $direct?'api.php?route='.rawurlencode($route):'api/'.$route;
}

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
/** Recovery-review requests may race a scheduled backup. Wait briefly for the
 * existing exclusive lock; never overlap maintenance and never wait indefinitely. */
function sokna_wait_runtime_lock(callable $acquire,int $milliseconds){
 $deadline=microtime(true)+($milliseconds/1000);
 do{
  try{return $acquire();}
  catch(RuntimeException $e){
   if($e->getMessage()!=='maintenance_busy'||microtime(true)>=$deadline)throw $e;
   usleep(100000);
  }
 }while(true);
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
 sokna_direct_api($root,$prefix);
 $requestPath=parse_url($_SERVER['REQUEST_URI']??'',PHP_URL_PATH);
 $exclusive=in_array($requestPath,[$prefix.'/api/maintenance/backup',$prefix.'/api/maintenance/offsite',$prefix.'/api/providers/change',$prefix.'/api/providers/recovery-review'],true);
 $acquireLock=static function()use($root,$exclusive){
  if(sokna_has_control($root)||defined('SOKNA_CONTROL_V2'))return sokna_runtime_lock($root,$exclusive);
  require_once $root.'/core/Maintenance.php';return \SoknaEvents\Recovery\Maintenance::lock($root,$exclusive);
 };
 $runtimeLock=$requestPath===$prefix.'/api/providers/recovery-review'?sokna_wait_runtime_lock($acquireLock,5000):$acquireLock();
 $core=sokna_core($root);$i=sokna_load($root,$core);
 if(!$i->installed())throw new RuntimeException('not_installed');$cfg=$i->readPrivate('config.json');
 if($cfg['release']!==$i::RELEASE||$cfg['origin']!==$origin||$cfg['prefix']!==$prefix||!is_string($cfg['schema']??null)||hash_file('sha256',$core.'/schema.sql')!==$cfg['schema'])throw new RuntimeException('configuration');
 // Legacy installations have verified installer metadata but no signed release sequence.
 // Do not infer an anchored baseline or issue an anchored stale-client stamp for them.
 $releaseView=['release'=>$i::RELEASE,'product_version'=>defined($i::class.'::PRODUCT_VERSION')?constant($i::class.'::PRODUCT_VERSION'):null,'build_id'=>defined($i::class.'::BUILD_ID')?constant($i::class.'::BUILD_ID'):null,'sequence'=>null];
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
  $releaseView['release']=$current;$releaseView['sequence']=$state['sequence'];
 }
 if($requestPath===$prefix.'/api/release'&&($_SERVER['REQUEST_METHOD']??'')==='GET'){
  header('Cache-Control: no-store');header('Content-Type: application/json');echo json_encode($releaseView,JSON_THROW_ON_ERROR);exit;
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
 $backupTick=null;
 if(defined('SOKNA_CONTROL_V3')&&method_exists(\SoknaEvents\Recovery\BackupWorker::class,'requestDue')){
  if(!defined('SOKNA_REQUEST_BACKUP'))define('SOKNA_REQUEST_BACKUP',1);
  $backupTick=static function()use($root,$core,$runtimeLock){
   if(!\SoknaEvents\Recovery\BackupWorker::requestDue($root))return;
   register_shutdown_function(static function()use($root,$core,$runtimeLock){
    // Never hold a shared application lock while requesting the exclusive backup lock.
    if(is_resource($runtimeLock)){flock($runtimeLock,LOCK_UN);fclose($runtimeLock);}
    $lock=null;try{$lock=sokna_runtime_lock($root,true);if(sokna_core($root)!==$core)return;\SoknaEvents\Recovery\BackupWorker::run($root,$lock);}catch(Throwable){}finally{if(is_resource($lock))fclose($lock);}
   });
  };
 }
 (new \SoknaEvents\SharedHost\PortableWeb($c,$ring,$origin,$prefix,$root.'/sessions',$root.'/media',$cfg['dummy'],$cfg['rate'],function(string $password,string $mode)use($p,$root,$cfg,$runtimeLock){$r=$mode==='automatic'?\SoknaEvents\Recovery\BackupWorker::exportAutomatic($root,$cfg,$password):\SoknaEvents\Recovery\Maintenance::capture($p,$root,$cfg,$password);if(isset($r['work']))register_shutdown_function(fn()=>\SoknaEvents\Recovery\Maintenance::clean($r['work']));\SoknaEvents\Recovery\BackupWorker::recordPortable($root,$cfg,$r['receipt']);flock($runtimeLock,LOCK_UN);return $r;},fn()=>\SoknaEvents\Recovery\BackupWorker::status($root),fn(string $sha)=>\SoknaEvents\Recovery\BackupWorker::confirmOffsite($root,$cfg,$sha),false,$paymentSchema,is_file($core.'/TicketSmsService.php'),$providers===null?null:$providers->status(...),$providers===null?null:$providers->change(...),$poll,$paymentPoll,$providers===null?null:fn(array $review,string $actor)=>$providers->recoveryReview($p,$review,$actor),$backupTick))->serve();
}catch(Throwable){http_response_code(503);header('Cache-Control: no-store');header('Content-Type: application/json');echo '{"error":"unavailable"}';}
}
