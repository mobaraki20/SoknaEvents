<?php
declare(strict_types=1);
namespace SoknaEvents\SharedHost;
use SoknaEvents\TicketKeyring;use RuntimeException;use Throwable;use PDOException;
require_once __DIR__.'/TransactionCore.php';
/** Candidate API boundary. Only the isolated QA front controller may instantiate this version. */
final class PortableWeb {
 public function __construct(private TransactionCore $core,private TicketKeyring $ring,private string $origin,private string $prefix,private string $sessionDir,private string $mediaDir,private string $dummy,private string $rateSecret,private ?\Closure $backup=null,private ?\Closure $backupStatus=null,private ?\Closure $offsite=null,private bool $reissueEnabled=false,private bool $managerReissueEnabled=false,private bool $smsReportEnabled=false,private ?\Closure $providerStatus=null,private ?\Closure $providerChange=null,private ?\Closure $smsPoll=null,private ?\Closure $paymentPoll=null,private ?\Closure $recoveryReview=null,private ?\Closure $backupTick=null){
  if(!preg_match('~^https://[a-z0-9.-]+(?::[0-9]+)?$~D',$origin)||!preg_match('~^(?:/[a-zA-Z0-9_-]+)*$~D',$prefix))throw new RuntimeException('invalid route configuration');
  foreach([$sessionDir,$mediaDir] as $path)if(realpath($path)!==$path||!is_dir($path)||(fileperms($path)&0077)!==0||!is_writable($path))throw new RuntimeException('private storage unavailable');
 }
 private function json(int $code,array $v):never{http_response_code($code);header('Content-Type: application/json; charset=utf-8');if(session_status()===PHP_SESSION_ACTIVE)session_write_close();echo json_encode($v,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);exit;}
 private function returnBackup():never{
  // Use the canonical installed asset path (including direct transport).
  $url=function_exists('sokna_navigation_url')&&function_exists('sokna_root')?\sokna_navigation_url('maintenance.html',\sokna_root()):'maintenance.html';
  if(session_status()===PHP_SESSION_ACTIVE)session_write_close();http_response_code(303);header('Location: '.$this->prefix.'/'.$url);exit;
 }
 private function image(?string $v):never{if($v===null)$this->json(404,['error'=>'not_found']);header('Content-Type: image/jpeg');header('Content-Length: '.strlen($v));if(session_status()===PHP_SESSION_ACTIVE)session_write_close();echo $v;exit;}
 private static function fields(array $b,array $k):void{if(count($b)!==count($k)||array_diff($k,array_keys($b)))throw new RuntimeException('invalid fields');}
 private static function money(mixed $v):int{if(!is_string($v)||!preg_match('/^(0|[1-9][0-9]{0,16}|100000000000000000)$/D',$v))throw new RuntimeException('invalid amount');return (int)$v;}
 private function fresh():void{if(!session_regenerate_id(true))throw new RuntimeException('session unavailable');$_SESSION=['csrf'=>bin2hex(random_bytes(32))];}
 /** Ordinary manager's bounded read-only support report. Independent rescue credentials remain separate.
  * The installed dispatcher already verified the active code and database contract.
  * No raw configuration, paths, account identity, transaction data or logs are exported. */
 private function supportReport():array{
  $report=['format'=>'sokna-events-manager-support-v1','generated_at'=>gmdate('c'),'php'=>PHP_VERSION,'extensions'=>[],'limits'=>[],'product'=>null,'control'=>null,'database'=>['contract_verified'=>null],'backup'=>null,'providers'=>null,'storage'=>['disk_free_bytes'=>null,'private_root_writable'=>null,'session_storage_writable'=>null,'media_storage_writable'=>null,'private_permissions_restricted'=>null,'upload_temp_status'=>'unknown']];
  foreach(['pdo_mysql','sodium','session','fileinfo','gd','mbstring','openssl','zip','curl'] as $ext)$report['extensions'][$ext]=extension_loaded($ext);
  foreach(['upload_max_filesize','post_max_size','memory_limit','max_execution_time','max_input_time'] as $k){$v=(string)ini_get($k);$report['limits'][$k]=preg_match('/^-?[0-9]+[KMG]?$/iD',$v)?$v:null;}
  if(function_exists('sokna_root')&&function_exists('sokna_core'))try{
   $root=\sokna_root();if($this->sessionDir!==$root.'/sessions'||$this->mediaDir!==$root.'/media'||\sokna_core($root)!==__DIR__)throw new RuntimeException('support unavailable');
   $report['database']['contract_verified']=true;
   // Fixed allowlist of booleans and numeric capacity. No path, owner, raw exception or write probe.
   $writable=static function(string $p):?bool{return function_exists('is_dir')&&function_exists('is_writable')?@is_dir($p)&&@is_writable($p):null;};
   $free=function_exists('disk_free_space')?@disk_free_space($root):false;
   if(is_float($free)&&is_finite($free)&&$free>=0&&$free<PHP_INT_MAX)$report['storage']['disk_free_bytes']=(int)$free;
   $report['storage']['private_root_writable']=$writable($root);
   $report['storage']['session_storage_writable']=$writable($this->sessionDir);
   $report['storage']['media_storage_writable']=$writable($this->mediaDir);
   $mode=function_exists('fileperms')?@fileperms($root):false;
   if($mode!==false)$report['storage']['private_permissions_restricted']=($mode&0077)===0;
   $configured=trim((string)ini_get('upload_tmp_dir'));$primary=$configured!==''?$writable($configured):null;
   $fallback=function_exists('sys_get_temp_dir')?$writable(sys_get_temp_dir()):null;
   $report['storage']['upload_temp_status']=$primary===true?'configured':($fallback===true?($configured===''?'system':'fallback'):(($configured===''||$primary===false)&&$fallback===false?'unavailable':'unknown'));

   if(class_exists(\SoknaEvents\Update\Slots::class,false)){
    $slots=new \SoknaEvents\Update\Slots($root);$state=$slots->state();$identity=\SoknaEvents\Update\Slots::coreIdentity(__DIR__);
    $report['product']=['release'=>$state['current'],'sequence'=>$state['sequence'],'high_water'=>$state['high_water'],'phase'=>$state['phase'],'schema_sha256'=>$state['schema'],'product_version'=>$identity['product_version'],'build_id'=>$identity['build_id']];
   }
   if(function_exists('sokna_anchor')&&($anchor=\sokna_anchor($root))!==null){$a=$anchor->status();$report['control']=[];foreach(['control_protocol','control_sequence','control_high_water'] as $k)$report['control'][$k]=is_int($a[$k]??null)?$a[$k]:null;$report['control']['control_phase']=in_array($a['control_phase']??null,['ready','staged','probing','recovery_required'],true)?$a['control_phase']:null;$report['control']['control_files_verified']=is_bool($a['control_files_verified']??null)?$a['control_files_verified']:null;}
  }catch(Throwable){} // Unknown remains null; do not infer identity or health.
  try{if($this->backupStatus!==null){$b=($this->backupStatus)();$report['backup']=[];foreach(['backup_due','worker_seen','worker_active','offsite_due','request_trigger_available','automatic_export_available','post_migration_export_available'] as $k)$report['backup'][$k]=is_bool($b[$k]??null)?$b[$k]:null;$report['backup']['last_verified_at']=is_int($b['last_verified_at']??null)&&$b['last_verified_at']>0&&$b['last_verified_at']<=time()?$b['last_verified_at']:null;$report['backup']['worker_status']=in_array($b['worker_status']??null,['unknown','running','interrupted','busy','failed','not_due','completed'],true)?$b['worker_status']:null;}}catch(Throwable){}
  try{if($this->providerStatus!==null){$v=($this->providerStatus)();$report['providers']=[];foreach(['curl','recovery_review_required','recovery_review_available'] as $k)$report['providers'][$k]=is_bool($v[$k]??null)?$v[$k]:null;foreach(['sms','payment'] as $kind){$report['providers'][$kind]=[];foreach(['configured','qualified','active'] as $k)$report['providers'][$kind][$k]=is_bool($v[$kind][$k]??null)?$v[$kind][$k]:null;}}}catch(Throwable){}
  return $report;
 }
 private function routineBootstrap():array{
  // Called only after the installed API's manager, CSRF, origin and release checks.
  // No existing web entrypoint, trust key, rescue file or bootstrap is replaced.
  try{
   if(!function_exists('sokna_anchor')||!function_exists('sokna_root')||!defined('SOKNA_CONTROL_V2'))return ['available'=>false,'reason'=>'control_required'];
   $root=\sokna_root();$anchor=\sokna_anchor($root);if($anchor===null)return ['available'=>false,'reason'=>'control_required'];
   $dir=$anchor->activeDir();$dispatch=$dir.'/Dispatch.php';if(!is_file($dispatch)||!preg_match('/^ public const ROUTINE_ABI=1;$/m',file_get_contents($dispatch)))return ['available'=>false,'reason'=>'control_required'];
   $script=$_SERVER['SCRIPT_FILENAME']??'';if(!is_string($script)||realpath($script)!==$script||basename($script)!=='api.php')throw new RuntimeException('gateway path');
   $web=dirname($script);$path=$web.'/routine-update.php';
   // V3 roots provision this entrypoint during signed transfer or fresh setup.
   // The loaded anchor (including the signed transfer selector) and activeDir()
   // above have already verified the control generation and selected files.
   // Never provision a V2 gateway on a V3 root or accept an arbitrary PHP file.
   if(\SoknaEvents\Update\ControlAnchor::FORMAT==='sokna-events-control-release-v3'){
    clearstatcache(true,$path);$st=@lstat($path);
    if($st===false)return ['available'=>false,'reason'=>'gateway_unavailable'];
    $trusted=[4932=>'20399d64b30e35f26d8d663332c1111994bf28e2e763c7dcb62ad9e561751096',5106=>'3a76347815d0e3217ee0fd59375ba2390aea906473ddf3ba1855f2b950ba3ac6',7237=>'ca5fdeebdac2ae1e5b237379557ec5c7f261fe43f1e5159b180f9d26bf2f7609'];
    $expected=$trusted[$st['size']]??null;
    if(defined('SOKNA_V3_TRANSFER_SEQUENCE')){
     // A historical transfer has its own installation-bound signed catalog.
     // Recheck the catalog, rather than assuming every future transfer has
     // the same gateway bytes as the first historical transfer.
     $read=static function(string $p,int $max):string{clearstatcache(true,$p);if(!is_file($p)||is_link($p)||realpath($p)!==$p||(fileperms($p)&0077)!==0||filesize($p)>$max)throw new RuntimeException('gateway trust');$v=file_get_contents($p,false,null,0,$max+1);if(!is_string($v)||strlen($v)>$max)throw new RuntimeException('gateway trust');return $v;};
     $raw=$read($root.'/control-root-v3/transfer.json',65536);$sig=$read($root.'/control-root-v3/transfer.sig',64);$pk=base64_decode(trim($read($root.'/release-trust.pub',256)),true);
     if(!is_string($pk)||strlen($pk)!==32||strlen($sig)!==64||!sodium_crypto_sign_verify_detached($sig,"SOKNA-CONTROL-ROOT-TRANSFER-V3\0".$raw,$pk))throw new RuntimeException('gateway trust');
     $m=json_decode($raw,true,16,JSON_THROW_ON_ERROR);$cfg=json_decode($read($root.'/config.json',1048576),true,16,JSON_THROW_ON_ERROR);
     if(($m['format']??null)!=='sokna-events-root-transfer-v3'||($m['product']??null)!=='sokna-events'||($m['sequence']??null)!==SOKNA_V3_TRANSFER_SEQUENCE||!is_string($cfg['rate']??null)||!preg_match('/^[a-f0-9]{64}$/D',$cfg['rate'])||!is_string($m['installation']??null)||!hash_equals($m['installation'],hash_hmac('sha256','sokna-control-installation-v2',$cfg['rate'])))throw new RuntimeException('gateway trust');
     $entry=$m['files']['routine-update.php']??null;$expected=is_array($entry)&&($entry['bytes']??null)===$st['size']&&is_string($entry['sha256']??null)&&preg_match('/^[a-f0-9]{64}$/D',$entry['sha256'])?$entry['sha256']:null;
    }
    $matches=$expected!==null&&($st['mode']&0170000)===0100000&&($st['mode']&0022)===0&&$st['uid']===fileowner($web)&&$st['nlink']===1&&realpath($path)===$path;
    $digest=$matches?hash_file('sha256',$path):false;
    $matches=is_string($digest)&&hash_equals($expected,$digest);
    return ['available'=>$matches,'reason'=>$matches?'existing_gateway':'gateway_collision'];
   }
   $bytes=<<<'GATEWAY'
<?php
declare(strict_types=1);
// Stable, add-only gateway. Every action is checked by the signed active control.
// An interrupted exclusive creation cannot execute a partial gateway: the closure must parse fully.
(static function():void{
if(basename(__FILE__)!=='routine-update.php'){http_response_code(404);exit;}
require __DIR__.'/bootstrap.php';
header('Cache-Control: no-store, private');header('Referrer-Policy: same-origin');header('X-Content-Type-Options: nosniff');header('X-Robots-Tag: noindex, nofollow');
try{
 [$origin,$prefix]=sokna_route();$root=sokna_root();$anchor=sokna_anchor($root);
 if($anchor===null||($_SERVER['SCRIPT_NAME']??'')!==$prefix.'/routine-update.php')throw new RuntimeException('routine unavailable');
 $method=$_SERVER['REQUEST_METHOD']??'';$archive=null;$action=null;
 if($method==='GET'&&$_GET===[]){
  $dir=$anchor->activeDir();require_once $dir.'/Dispatch.php';
  if(!defined(\SoknaEvents\Update\Dispatch::class.'::ROUTINE_ABI')||\SoknaEvents\Update\Dispatch::ROUTINE_ABI!==1)throw new RuntimeException('routine unavailable');
  $nonce=base64_encode(random_bytes(24));header('Content-Type: text/html; charset=utf-8');header("Content-Security-Policy: default-src 'none'; script-src 'nonce-$nonce'; style-src 'nonce-$nonce'; connect-src 'self'; form-action 'none'; frame-ancestors 'none'; base-uri 'none'");
  echo \SoknaEvents\Update\Dispatch::routinePage($nonce,sokna_navigation_url('maintenance.html',$root));exit;
 }
 header('Content-Type: application/json; charset=utf-8');header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'; base-uri 'none'");
 if($method==='GET'&&$_GET===['status'=>'1'])$action='status';
 elseif($method==='GET'&&$_GET===['login'=>'1'])$action='login-challenge';
 elseif($method==='POST'&&$_GET===[]&&($_SERVER['HTTP_ORIGIN']??'')===$origin&&(int)($_SERVER['CONTENT_LENGTH']??0)<=34603008+65536){
  $action=$_POST['action']??null;$keys=match($action){'inspect'=>['action'],'start'=>['action','archive_sha256','confirmed','release'],'next','cancel'=>['action','job','phase'],'login'=>['action','password','username'],default=>throw new RuntimeException('request')};$actual=array_keys($_POST);sort($actual);if($keys!==$actual)throw new RuntimeException('request');foreach($_POST as $k=>$v)if(!is_string($v)||strlen($v)>($action==='login'&&$k==='password'?1024:128))throw new RuntimeException('request');
  if(in_array($action,['inspect','start'],true)){$f=$_FILES['archive']??null;if(count($_FILES)!==1||!is_array($f)||($f['error']??null)!==UPLOAD_ERR_OK||!is_int($f['size']??null)||$f['size']<1||$f['size']>34603008||!is_string($f['tmp_name']??null)||!is_uploaded_file($f['tmp_name']))throw new RuntimeException('archive required');$archive=$f['tmp_name'];}elseif($_FILES!==[])throw new RuntimeException('request');
 }else throw new RuntimeException('request');
 $r=$anchor->run('routine-'.$action,$archive);if(!is_array($r['routine']??null))throw new RuntimeException('routine unavailable');echo json_encode(['routine'=>$r['routine']],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
}catch(Throwable $e){
 $code=$e->getMessage();$http=match($code){'unauthorized','credentials'=>401,'rate limited'=>429,'forbidden','csrf','origin'=>403,'maintenance_busy'=>503,'routine changed','pending update'=>409,default=>400};http_response_code($http);header('Content-Type: application/json; charset=utf-8');
 $message=match($code){'unauthorized'=>'نشست مدیر معتبر نیست. دوباره وارد شوید.','credentials'=>'نام کاربری یا رمز عبور تأیید نشد.','rate limited'=>'تعداد تلاش‌های ورود زیاد است. بعداً دوباره تلاش کنید.','forbidden','csrf','origin'=>'مجوز این درخواست تأیید نشد.','maintenance_busy'=>'عملیات دیگری در حال اجراست؛ وضعیت را دوباره بررسی کنید.','routine changed','pending update'=>'وضعیت تغییر کرده است. ابتدا وضعیت را دوباره بررسی کنید.','archive required'=>'فایل ZIP معتبر انتخاب کنید؛ محدودیت اندازه بارگذاری هاست را بررسی کنید.','routine incompatible'=>'این بسته برای مسیر عادی سازگار نیست. بسته مناسب را دریافت کنید.','signature'=>'امضای بسته معتبر نیست.','routine unavailable'=>'مسیر عادی آماده نیست؛ از ابزار مستقل نگهداری استفاده کنید.','database recovery required'=>'بازیابی مستقل لازم است. عملیات را تکرار نکنید.',default=>'درخواست تأیید نشد. بسته، نسخه مبدأ و وضعیت سامانه را بررسی کنید.'};echo json_encode(['message'=>$message],JSON_UNESCAPED_UNICODE);
}
})();
GATEWAY;
   $bytes.="\n";
   $matches=static function()use($path,$bytes):bool{clearstatcache(true,$path);return !is_link($path)&&is_file($path)&&realpath($path)===$path&&filesize($path)===strlen($bytes)&&hash_equals(hash('sha256',$bytes),hash_file('sha256',$path));};
   if(file_exists($path)||is_link($path))return ['available'=>$matches(),'reason'=>$matches()?'existing_gateway':'gateway_collision'];
   if(!is_writable($web))return ['available'=>false,'reason'=>'host_permissions'];
   // Exclusive creation never truncates an existing file, works without hard links, and
   // publishes no usable PHP until the complete closure is written. Fail closed on a
   // crash/partial file; never overwrite a path that does not match the signed template.
   $old=umask(0022);try{$f=@fopen($path,'xb');}finally{umask($old);}if(!$f)return ['available'=>$matches(),'reason'=>$matches()?'existing_gateway':'host_permissions'];
   try{if(fwrite($f,$bytes)!==strlen($bytes)||!fflush($f)||!fsync($f))throw new RuntimeException('gateway write');}finally{fclose($f);}
   return ['available'=>$matches(),'reason'=>$matches()?'created_gateway':'gateway_collision'];
  }catch(Throwable){return ['available'=>false,'reason'=>'gateway_unavailable'];}
 }
 public function serve():never{
  header('Cache-Control: no-store, private');header('X-Content-Type-Options: nosniff');header('Referrer-Policy: no-referrer');header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");
  try{
   if(($_SERVER['HTTPS']??'')!=='on'||($_SERVER['HTTP_HOST']??'')!==substr($this->origin,8))$this->json(404,['error'=>'not_found']);
   $raw=$_SERVER['REQUEST_URI']??'';$path=parse_url($raw,PHP_URL_PATH);$method=$_SERVER['REQUEST_METHOD']??'';
   if(!is_string($path)||!str_starts_with($path,$this->prefix.'/api/'))$this->json(404,['error'=>'not_found']);
   $path=substr($path,strlen($this->prefix));if(!preg_match('~^/api/[a-z0-9/_-]+$~D',$path))$this->json(404,['error'=>'not_found']);
   $c=$this->core;
   if($method==='GET'){
    if($path==='/api/public/events')$this->json(200,$c->publishedEvents());
    if($path==='/api/public/media')$this->json(200,$c->publishedMedia());
    if($path==='/api/public/brand')$this->json(200,$c->publishedBrand());
    if(preg_match('~^/api/public/catalog/([a-z0-9][a-z0-9-]{0,79})$~D',$path,$m)){$d=$c->publicDetail($m[1]);$this->json($d===null?404:200,$d??['error'=>'not_found']);}
    if($path==='/api/brand/logo')$this->image($c->brandImage($_GET['id']??'',$this->mediaDir));
   }
   ini_set('session.use_strict_mode','1');ini_set('session.use_only_cookies','1');ini_set('session.use_trans_sid','0');
   session_save_path($this->sessionDir);session_name(($this->prefix===''?'__Host-':'__Secure-').'sokna-'.substr(hash('sha256',$this->origin.$this->prefix),0,20));
   session_set_cookie_params(['lifetime'=>0,'path'=>$this->prefix.'/','secure'=>true,'httponly'=>true,'samesite'=>'Strict']);
   if(!session_start())throw new RuntimeException('session unavailable');
   $_SESSION['csrf']??=bin2hex(random_bytes(32));$a=$_SESSION['actor']??null;$e=$_SESSION['epoch']??null;
   $auth=is_string($a)&&is_string($e)&&is_int($_SESSION['expires']??null)&&$_SESSION['expires']>time()&&$c->valid($a,$e);
   $stale=$a!==null&&!$auth;if($stale)$this->fresh();
   if($method==='GET'&&$path==='/api/session'&&$auth&&$this->backupTick!==null&&$c->canMaintain($a,$e)){($this->backupTick)();}
   if($method==='GET'&&$path==='/api/session')$this->json(200,['authenticated'=>$auth,'csrf'=>$_SESSION['csrf'],'nav_events'=>$auth&&$c->feature($a,$e,'events.manage'),'nav_registration'=>$auth&&$c->feature($a,$e,'reservations.write'),'nav_admission'=>$auth&&$c->feature($a,$e,'admission.confirm:event'),'nav_reports'=>$auth&&$c->feature($a,$e,'reports.read'),'staff_admin'=>$auth&&$c->feature($a,$e,'iam.manage'),'staff_lifecycle'=>$auth&&$c->feature($a,$e,'iam.manage'),'brand_settings'=>$auth&&$c->feature($a,$e,'brand.manage'),'maintenance'=>$this->backup!==null&&$auth&&$c->canMaintain($a,$e)]+($this->managerReissueEnabled?['ticket_management'=>$auth&&$c->feature($a,$e,'iam.manage')]:[])+($this->smsReportEnabled?['sms_report'=>$auth&&$c->feature($a,$e,'reports.read')]:[])+($this->providerStatus!==null?['provider_settings'=>$auth&&$c->canMaintain($a,$e)]:[])+($this->smsPoll!==null?['sms_poll'=>$auth&&$c->feature($a,$e,'events.manage')&&$c->feature($a,$e,'reports.read')]:[])+($this->managerReissueEnabled?['payment_reconcile_receipt'=>$auth&&$c->feature($a,$e,'reports.finance')&&$c->canMaintain($a,$e),'payment_reconcile_deferred'=>$auth&&$c->feature($a,$e,'reports.finance')&&$c->canMaintain($a,$e)]:[])+($this->paymentPoll!==null?['payment_poll'=>$auth&&$c->feature($a,$e,'iam.manage')&&$c->feature($a,$e,'reports.finance')]:[]));
   if($method==='GET'&&$path==='/api/media/image'){
    $variant=$_GET['variant']??'full';$id=$_GET['id']??'';
    if(!is_string($id)||!in_array($variant,['full','thumb'],true))$this->json(400,['error'=>'fields']);
    $raw=$c->eventImage($auth?$a:null,$auth?$e:null,$id,$this->mediaDir);
    if(session_status()===PHP_SESSION_ACTIVE)session_write_close();
    $this->image($raw!==null&&$variant==='thumb'?ImageCodec::thumbnail($raw):$raw);
   }
   if($method!=='POST')$this->json(405,['error'=>'method']);
   if(($_SERVER['HTTP_ORIGIN']??'')!==$this->origin)$this->json(403,['error'=>'origin']);
   if($stale)$this->json(401,['error'=>'unauthorized']);
   if($path==='/api/maintenance/backup'&&$this->backup!==null){
    if(!$auth)$this->json(401,['error'=>'unauthorized']);
    if(strtolower(trim(explode(';',$_SERVER['CONTENT_TYPE']??'')[0]))!=='application/x-www-form-urlencoded'||(int)($_SERVER['CONTENT_LENGTH']??0)>8192)$this->json(400,['error'=>'fields']);
    $tagged=array_key_exists('backup_request',$_POST);$requestId=$_POST['backup_request']??null;$form=$_POST+['mode'=>'fresh'];unset($form['backup_request']);self::fields($form,['csrf','username','password','backup_password','mode']);foreach($form as $v)if(!is_string($v))$this->json(400,['error'=>'fields']);
    if(!hash_equals($_SESSION['csrf'],$_POST['csrf']))$this->json(403,['error'=>'csrf']);
    if(!in_array($form['mode'],['fresh','automatic','post-migration'],true))$this->json(400,['error'=>'fields']);
    // The session lock covers the command from claim to archive readiness.
    // A native attachment is not evidence that the browser saved its bytes.
    if(!$tagged&&isset($_SESSION['backup_request'])&&$_SESSION['backup_request']['state']!=='closed')$this->json(409,['error'=>'backup_pending']);
    if($tagged){
     $command=$_SESSION['backup_request']??null;
     if(!is_string($requestId)||!is_array($command)||($command['id']??null)!==$requestId||($command['state']??null)!=='armed'||($command['mode']??null)!==$form['mode'])$this->json(409,['error'=>'stale_backup_request']);
     $_SESSION['backup_request']['state']='started';
    }
    try{$c->authorizeBackup($a,$e,$_POST['username'],$_POST['password']);}
    catch(Throwable $ex){if(!$tagged)throw $ex;$_SESSION['backup_request']['state']='rejected';$this->returnBackup();}
    try{
    if($form['mode']==='post-migration'){
     // Use the installed, already locked backup route; old stable bootstrap
     // callbacks only know fresh/automatic and must never silently select fresh.
     if(!function_exists('sokna_root')||!function_exists('sokna_core'))throw new RuntimeException('recovery unavailable');
     $root=\sokna_root();if($this->sessionDir!==$root.'/sessions'||$this->mediaDir!==$root.'/media'||realpath($root)!==$root||\sokna_core($root)!==__DIR__)throw new RuntimeException('recovery unavailable');
     require_once __DIR__.'/Installer.php';require_once __DIR__.'/BackupWorker.php';
     $cfg=(new \SoknaEvents\Install\Installer($root))->readPrivate('config.json');
     if(($cfg['origin']??null)!==$this->origin||($cfg['prefix']??null)!==$this->prefix||($cfg['schema']??null)!==hash_file('sha256',__DIR__.'/schema.sql'))throw new RuntimeException('recovery unavailable');
     $archive=\SoknaEvents\Recovery\BackupWorker::exportPostMigration($root,$cfg,$form['backup_password']);
     register_shutdown_function(fn()=>\SoknaEvents\Recovery\Maintenance::clean($archive['work']));
     \SoknaEvents\Recovery\BackupWorker::recordPortable($root,$cfg,$archive['receipt']);
     header('X-Backup-Source-SHA256: '.$archive['source_sha256']);header('X-Backup-Schema: '.$archive['schema']);header('X-Backup-Kind: post-migration');header('X-Backup-Created-At: '.$archive['receipt']['created_at']);
    }else $archive=($this->backup)($_POST['backup_password'],$form['mode']);
    $r=$archive['receipt'];$stream=fopen($archive['path'],'rb');
    if(!$stream)throw new RuntimeException('archive read');
    if($tagged){$_SESSION['backup_request']['state']='generated';$_SESSION['backup_request']['receipt']=array_intersect_key($r,array_flip(['name','sha256','bytes','created_at']));}
    }catch(Throwable $ex){if(!$tagged)throw $ex;$_SESSION['backup_request']['state']='unknown';$this->returnBackup();}
    session_write_close();header('Content-Type: application/octet-stream');header('Content-Disposition: attachment; filename="'.$r['name'].'"');header('Content-Length: '.$r['bytes']);
    header('X-Backup-SHA256: '.$r['sha256']);fpassthru($stream);fclose($stream);exit;
   }
   if(!hash_equals($_SESSION['csrf'],$_SERVER['HTTP_X_CSRF_TOKEN']??''))$this->json(403,['error'=>'csrf']);
   if(strtolower(trim(explode(';',$_SERVER['CONTENT_TYPE']??'')[0]))!=='application/json')$this->json(415,['error'=>'content_type']);
   $large=in_array($path,['/api/brand/save','/api/media/upload'],true);if($large&&!$auth)$this->json(401,['error'=>'unauthorized']);
   $limit=$large?5596800:(in_array($path,['/api/venues/save','/api/venues/attach'],true)&&$auth?600000:($auth&&in_array($path,['/api/hold','/api/guest-hold','/api/discount-hold','/api/code-hold','/api/registration/begin','/api/ticket/reissue-authorized','/api/ticket/reissue-prepare'],true)?150000:16384));$raw=file_get_contents('php://input',false,null,0,$limit+1);if($raw===false||strlen($raw)>$limit)$this->json(413,['error'=>'body_size']);
   try{$b=json_decode($raw,true,32,JSON_THROW_ON_ERROR);}catch(Throwable){$this->json(400,['error'=>'json']);}
   if(!is_array($b)||array_is_list($b)&&$b!==[])$this->json(400,['error'=>'fields']);
   if($path==='/api/login'){
    if($auth)$this->json(409,['error'=>'already_authenticated']);self::fields($b,['username','password']);
    if(!is_string($b['username'])||!is_string($b['password'])||strlen($b['username'])>128||strlen($b['password'])>1024)$this->json(400,['error'=>'fields']);
    if(!$c->loginSlot($b['username'],$_SERVER['REMOTE_ADDR']??'',$this->rateSecret)){$this->json(429,['error'=>'rate_limit']);}
    try{$s=$c->loginStaff($b['username'],$b['password'],$this->dummy,time());}catch(RuntimeException){$this->json(401,['error'=>'credentials']);}
    $this->fresh();$_SESSION=$s;$this->json(200,['authenticated'=>true,'csrf'=>$s['csrf']]);
   }
   if($path==='/api/public/ticket-link'){
    if(strlen($raw)>512||!$c->publicTicketLinkSlot($_SERVER['REMOTE_ADDR']??'',$this->rateSecret))$this->json(429,['error'=>'rate_limit']);
    try{$ticket=$c->retrieveLinkedTicket($b,$this->ring,$this->mediaDir);}catch(RuntimeException|\TypeError|\ValueError){$ticket=null;}
    $this->json($ticket===null?404:200,$ticket??['error'=>'not_found']);
   }
   if(!$auth)$this->json(401,['error'=>'unauthorized']);
   if($path==='/api/logout'){self::fields($b,[]);$this->fresh();$this->json(200,['authenticated'=>false,'csrf'=>$_SESSION['csrf']]);}
   if($path==='/api/maintenance/routine-bootstrap'){self::fields($b,[]);if(!$c->canMaintain($a,$e))$this->json(403,['error'=>'forbidden']);$this->json(200,$this->routineBootstrap());}
   if($path==='/api/maintenance/support'&&$this->backupStatus!==null){self::fields($b,[]);if(!$c->canMaintain($a,$e))$this->json(403,['error'=>'forbidden']);$this->json(200,$this->supportReport());}
   if($path==='/api/maintenance/status'&&$this->backupStatus!==null){self::fields($b,[]);if(!$c->canMaintain($a,$e))$this->json(403,['error'=>'forbidden']);$this->json(200,($this->backupStatus)()+['backup_request'=>$_SESSION['backup_request']??null]);}
   if($path==='/api/maintenance/backup-request'&&$this->backup!==null&&$this->backupStatus!==null){
    if(!$c->canMaintain($a,$e))$this->json(403,['error'=>'forbidden']);
    $current=$_SESSION['backup_request']??null;
    if(($b['action']??null)==='prepare'){
     self::fields($b,['action','mode']);if(!in_array($b['mode'],['fresh','automatic','post-migration'],true))$this->json(400,['error'=>'fields']);
     if($current!==null&&$current['state']!=='closed')$this->json(409,['error'=>'backup_pending']);
     $current=['id'=>bin2hex(random_bytes(16)),'mode'=>$b['mode'],'state'=>'armed','receipt'=>null];$_SESSION['backup_request']=$current;$this->json(200,$current);
    }
    self::fields($b,['action','id']);if(!in_array($b['action'],['received','retry'],true)||!is_string($b['id'])||!is_array($current)||$current['id']!==$b['id']||$current['state']==='closed')$this->json(409,['error'=>'stale_backup_request']);
    if($b['action']==='received'){
     $latest=($this->backupStatus)()['last_portable']??null;$receipt=$current['receipt'];
     if($current['state']!=='generated'||!is_array($receipt)||!is_array($latest)||count($receipt)!==4||array_filter($receipt,fn($v,$k)=>($latest[$k]??null)!==$v,ARRAY_FILTER_USE_BOTH))$this->json(409,['error'=>'stale_backup_receipt']);
    }
    // Explicit closure fences a late tagged request; no download completion is inferred.
    $current['state']='closed';$current['outcome']=$b['action'];$_SESSION['backup_request']=$current;$this->json(200,$current);
   }
   if($path==='/api/maintenance/offsite'&&$this->offsite!==null){
    self::fields($b,['username','password','sha256','confirmed']);
    if($b['confirmed']!==true||!is_string($b['username'])||!is_string($b['password'])||!is_string($b['sha256'])||strlen($b['username'])>128||strlen($b['password'])>1024)$this->json(400,['error'=>'fields']);
    $command=$_SESSION['backup_request']??null;$receipt=is_array($command)?($command['receipt']??null):null;$latest=$this->backupStatus!==null?(($this->backupStatus)()['last_portable']??null):null;
    if(($command['state']??null)!=='closed'||($command['outcome']??null)!=='received'||!is_array($receipt)||count($receipt)!==4||!is_array($latest)||array_filter($receipt,fn($v,$k)=>($latest[$k]??null)!==$v,ARRAY_FILTER_USE_BOTH)||!is_string($receipt['sha256']??null)||!hash_equals($receipt['sha256'],$b['sha256']))$this->json(409,['error'=>'stale_backup_receipt']);
    $c->authorizeBackup($a,$e,$b['username'],$b['password']);
    $this->json(200,($this->offsite)($b['sha256']));
   }
   if($path==='/api/providers/status'&&$this->providerStatus!==null){
    self::fields($b,[]);if(!$c->canMaintain($a,$e))$this->json(403,['error'=>'forbidden']);$this->json(200,($this->providerStatus)());
   }
   if($path==='/api/providers/recovery-review'&&$this->recoveryReview!==null){
    self::fields($b,['review','username','password']);if(!is_array($b['review'])||!$c->canMaintain($a,$e))$this->json(403,['error'=>'forbidden']);
    if(in_array($b['review']['action']??null,['confirm','dismiss'],true)){
     if(!is_string($b['username'])||!is_string($b['password']))throw new RuntimeException('invalid fields');
     $c->authorizeBackup($a,$e,$b['username'],$b['password']);
    }elseif($b['username']!==null||$b['password']!==null)throw new RuntimeException('invalid fields');
    $this->json(200,($this->recoveryReview)($b['review'],$a));
   }
   if($path==='/api/providers/change'&&$this->providerChange!==null){
    self::fields($b,['username','password','change']);
    if(!is_string($b['username'])||!is_string($b['password'])||!is_array($b['change']))throw new RuntimeException('invalid fields');
    $c->authorizeBackup($a,$e,$b['username'],$b['password']);$this->json(200,($this->providerChange)($b['change']));
   }
   if($path==='/api/sms/refresh'&&$this->smsPoll!==null){
    self::fields($b,['event','attempt']);$this->json(200,($this->smsPoll)($a,$e,$b['event'],$b['attempt']));
   }
   if($path==='/api/payment/reconcile-begin'&&$this->paymentPoll!==null)$this->json(200,$c->beginStaffReconcile($a,$e,$b));
   if($path==='/api/payment/reconcile'&&$this->paymentPoll!==null)$this->json(200,($this->paymentPoll)($a,$e,$b));
   // All actor/epoch values derive exclusively from server session.
   $c->managementWire($path,$raw);
   $c->registrationWire($path,$b,($_SERVER['HTTP_X_SOKNA_REGISTRATION_INTENT']??'')==='1');
   $r=match($path){
    '/api/manage/list'=>$this->emptyCall($b,fn()=>$c->manageEvents($a,$e)),
    '/api/manage/pending'=>$this->emptyCall($b,fn()=>$c->managementPending($a,$e)),
    '/api/manage/begin'=>$c->beginManagement($a,$e,$b),
    '/api/manage/receipt'=>$c->managementReceipt($a,$e,$b),
    '/api/manage/ack'=>$c->acknowledgeManagement($a,$e,$b),
    '/api/manage/fence'=>$c->fenceManagement($a,$e,$b),
    '/api/manage/release-restricted'=>$this->emptyCall($b,fn()=>$c->releaseRestrictedManagement($a,$e)),
    '/api/venues/list'=>$this->emptyCall($b,fn()=>$c->venues($a,$e)),
    '/api/venues/detail'=>$c->venueDetail($a,$e,$b),
    '/api/venues/save'=>$c->venueSave($a,$e,$b),
    '/api/venues/event'=>$c->venueEvent($a,$e,$b),
    '/api/venues/attach'=>$c->venueAttach($a,$e,$b),
    '/api/venues/detach'=>$c->venueDetach($a,$e,$b),
    '/api/venues/copy-pricing'=>$c->venueCopyPricing($a,$e,$b),
    '/api/manage/save'=>$c->saveEvent($a,$e,$b),
    '/api/manage/action'=>$this->manage($a,$e,$b),
    '/api/registration/events'=>$this->emptyCall($b,fn()=>$c->scopedEvents($a,$e,'registration')),
    '/api/staff/events'=>$this->emptyCall($b,fn()=>$c->scopedEvents($a,$e,'staff')),
    '/api/report/events'=>$this->emptyCall($b,fn()=>$c->scopedEvents($a,$e,'report')),
    '/api/registration/code-quote'=>$c->staffCodeQuote($a,$e,$b),
    '/api/registration/catalog'=>$this->checked($b,['event'],fn()=>$c->registrationCatalog($a,$e,$b['event'])),
    '/api/registration/receipt'=>$c->staffOperationReceipt($a,$e,$b),
    '/api/registration/pending'=>$this->emptyCall($b,fn()=>$c->registrationPending($a,$e)),
    '/api/registration/begin'=>$c->beginRegistration($a,$e,$b),
    '/api/registration/review'=>$c->reviewRegistration($a,$e,$b),
    '/api/registration/recent'=>$this->checked($b,['event'],fn()=>$c->recentStaffRegistration($a,$e,$b['event'])),
    '/api/registration/contact'=>$c->contactHistory($a,$e,$b),
    '/api/registration/contact-profiles'=>$c->contactProfiles($a,$e,$b),
    '/api/registration/contact-detail'=>$c->contactDetail($a,$e,$b),
    '/api/registration/contact-pending'=>$this->emptyCall($b,fn()=>$c->contactPending($a,$e)),
    '/api/registration/contact-begin'=>$c->beginContact($a,$e,$b),
    '/api/registration/contact-resolve'=>$c->resolveContact($a,$e,$b),
    '/api/registration/contact-save'=>$c->saveContact($a,$e,$b),
    '/api/registration/contact-link-state'=>$c->contactLinkState($a,$e,$b),
    '/api/registration/contact-link'=>$c->linkContact($a,$e,$b),
    '/api/registration/page'=>$this->checked($b,array_key_exists('query',$b)?['event','after','limit','query']:['event','after','limit'],fn()=>$c->registrationPage($a,$e,$b['event'],$b['after'],$b['limit'],$b['query']??null)),
    '/api/sms/report'=>$this->smsReportEnabled?$c->smsReport($a,$e,$b):null,
    '/api/payment/reconcile-pending'=>$this->managerReissueEnabled?$this->emptyCall($b,fn()=>$c->staffReconcilePending($a,$e)):null,
    '/api/payment/reconcile-finish'=>$this->managerReissueEnabled?$c->finishStaffReconcileReview($a,$e,$b):null,
    '/api/payment/reconcile-defer'=>$this->managerReissueEnabled?$c->deferStaffReconcile($a,$e,$b):null,
    '/api/payment/reconcile-deferred'=>$this->managerReissueEnabled?$c->staffReconcileDeferred($a,$e,$b):null,
    '/api/payment/reconcile-successor'=>$this->managerReissueEnabled?$c->staffReconcileSuccessor($a,$e,$b):null,
    '/api/payment/reconcile-successor-ack'=>$this->managerReissueEnabled?$c->acknowledgeStaffReconcileSuccessor($a,$e,$b):null,
    '/api/payment/detail'=>$this->managerReissueEnabled?$c->paymentDetail($a,$e,$b):null,
    '/api/payment/review-note'=>$this->managerReissueEnabled?$c->notePaymentReview($a,$e,$b):null,
    '/api/payment/worklist'=>$this->managerReissueEnabled?$c->paymentWorklist($a,$e,$b):null,
    '/api/payment/external-refund'=>$this->managerReissueEnabled?$c->recordExternalRefund($a,$e,$b):null,
    '/api/report/summary'=>$this->checked($b,['event'],fn()=>$c->eventReport($a,$e,$b['event'],$this->mediaDir)),
    '/api/hold'=>$c->holdStandard($a,$e,$b),
    '/api/guest-hold','/api/discount-hold','/api/code-hold'=>$this->hold($a,$e,$path,$b),
    '/api/confirm'=>$c->confirmManual($a,$e,$b,$this->ring->activeCrypto()),
    '/api/expire'=>$this->checked($b,['event','limit'],fn()=>['expired'=>$c->expireHolds($a,$e,$b['event'],$b['limit'])]),
    '/api/ticket/reissue'=>$this->reissueEnabled?$c->reissueTicket($a,$e,$b,$this->ring->activeCrypto()):null,
    '/api/ticket/manage'=>$this->managerReissueEnabled?$this->checked($b,['event','reservation'],fn()=>$c->ticketManagement($a,$e,$b['event'],$b['reservation'])):null,
    '/api/ticket/reissue-authorized'=>$this->managerReissueEnabled?$c->reissueAuthorized($a,$e,$b,$this->ring->activeCrypto()):null,
    '/api/ticket/reissue-prepare'=>$this->managerReissueEnabled?$c->prepareTicketReissue($a,$e,$b):null,
    '/api/ticket/reissue-review'=>$this->managerReissueEnabled?$c->reviewTicketReissue($a,$e,$b):null,
    '/api/ticket/retrieve'=>$this->checked($b,['event','reservation'],fn()=>$c->retrieveTicket($a,$e,$b['event'],$b['reservation'],$this->ring,null,$this->mediaDir)),
    '/api/ticket/link'=>$c->prepareTicketLink($a,$e,$b,$this->ring),
    '/api/ticket/template-save'=>$c->saveTicketTemplate($a,$e,$b),
    '/api/ticket/manual-record'=>$c->recordManualTicket($a,$e,$b),
    '/api/staff/admission-search'=>$this->checked($b,['event','query'],fn()=>$c->searchAdmission($a,$e,$b['event'],$b['query'])),
    '/api/staff/admission-preview'=>$this->checked($b,['event','ticket'],fn()=>$c->previewAdmissionTicket($a,$e,$b['event'],$b['ticket'])),
    '/api/staff/admission-confirm'=>$this->checked($b,['event','ticket','quantity','key','expected_admitted'],function()use($c,$a,$e,$b){if(!is_int($b['expected_admitted'])||!is_int($b['quantity']))throw new RuntimeException('invalid fields');return $c->admitAdmissionTicket($a,$e,$b['event'],$b['ticket'],$b['quantity'],$b['key'],$b['expected_admitted']);}),
    '/api/qr/preview'=>$this->checked($b,['event','token'],fn()=>$c->previewQr($a,$e,$b['event'],$b['token'])),
    '/api/qr/admit'=>$this->checked($b,array_key_exists('expected_admitted',$b)?['event','token','quantity','key','expected_admitted']:['event','token','quantity','key'],function()use($c,$a,$e,$b){if(array_key_exists('expected_admitted',$b)&&!is_int($b['expected_admitted']))throw new RuntimeException('invalid fields');return $c->admitQr($a,$e,$b['event'],$b['token'],$b['quantity'],$b['key'],$b['expected_admitted']??null);}),
    '/api/qr/outcome'=>$this->checked($b,['event','key'],fn()=>$c->admissionOutcome($a,$e,$b['event'],$b['key'])),
    '/api/adjustment/detail'=>$this->checked($b,['event','reservation'],fn()=>$c->reservationAdjustment($a,$e,$b['event'],$b['reservation'])),
    '/api/adjustment/receipt'=>$c->adjustmentReceipt($a,$e,$b),
    '/api/adjustment/change'=>$this->adjust($a,$e,$b),
    '/api/adjustment/prepare'=>$this->adjust($a,$e,$b,true),
    '/api/adjustment/review'=>$c->reviewAdjustment($a,$e,$b),
    '/api/media/layout'=>$c->layoutMedia($a,$e,$b),
    '/api/media/details'=>$c->updateMediaDetails($a,$e,$b),
    '/api/media/list'=>$this->checked($b,['event'],fn()=>$c->manageMedia($a,$e,$b['event'])),
    '/api/media/upload'=>$this->checked($b,['event','version','role','image',...(array_key_exists('receipt_key',$b)?['receipt_key']:[])],fn()=>$c->changeMedia($a,$e,$b['event'],$b['version'],$b['role'],null,$b['image'],$this->mediaDir,$b['receipt_key']??null)),
    '/api/media/remove'=>$this->checked($b,['event','version','asset',...(array_key_exists('receipt_key',$b)?['receipt_key']:[])],fn()=>$c->changeMedia($a,$e,$b['event'],$b['version'],'remove',$b['asset'],null,$this->mediaDir,$b['receipt_key']??null)),
    '/api/brand/read'=>$this->emptyCall($b,fn()=>$c->readBrand($a,$e)),
    '/api/brand/save'=>$c->saveBrand($a,$e,$b,$this->mediaDir),
    '/api/iam/lifecycle/receipt'=>$c->iamReceipt($a,$e,$b),
    '/api/iam/list','/api/iam/lifecycle/list'=>$this->emptyCall($b,fn()=>$c->staffDirectory($a,$e)),
    '/api/iam/create','/api/iam/disable','/api/iam/lifecycle/disable','/api/iam/lifecycle/password','/api/iam/lifecycle/role','/api/iam/lifecycle/reenable'=>$this->iam($a,$e,$path,$b),
    default=>null};
   if($r===null)$this->json(404,['error'=>'not_found']);$this->json(200,$r);
  }catch(PDOException $x){$this->json(503,['error'=>'unavailable']);}
  catch(\TypeError|\ValueError){$this->json(400,['error'=>'operation_rejected']);}
  catch(RuntimeException $x){$m=$x->getMessage();$code=match(true){$m==='unauthorized'=>401,in_array($m,['forbidden','self change forbidden','invalid reauthentication'],true)=>403,$m==='reauthentication rate limited'=>429,str_contains($m,'stale')||str_contains($m,'immutable')||in_array($m,['capacity insufficient','place unavailable','code unavailable','idempotency mismatch','adjustment unavailable','refund exceeds balance','reissue unavailable','pending management','pending contact','pending payment reconciliation','pending registration'],true)=>409,default=>400};$safe=$path==='/api/ticket/reissue-authorized'&&$m==='invalid reauthentication'?'manager_confirmation':(str_starts_with($path,'/api/iam/')?match($m){'username already exists'=>'username_taken','invalid staff fields'=>'staff_fields','invalid password'=>'staff_password','invalid events','duplicate event'=>'staff_events','invalid reauthentication'=>'manager_confirmation','invalid change'=>'staff_change','stale account'=>'stale_account',default=>'operation_rejected'}:(in_array($path,['/api/qr/admit','/api/staff/admission-confirm'],true)&&$m==='stale admission preview'?'stale_admission':'operation_rejected'));if($code===409&&$m==='capacity insufficient'&&in_array($path,['/api/hold','/api/guest-hold','/api/discount-hold','/api/code-hold'],true))$safe='capacity_insufficient';if(($_SERVER['HTTP_X_SOKNA_REGISTRATION_INTENT']??'')==='1'&&in_array($path,['/api/hold','/api/guest-hold','/api/discount-hold','/api/code-hold'],true))$safe=match($m){'code unavailable','invalid code amount'=>'code_unavailable','place unavailable'=>'place_unavailable','invalid discount','discount outside paid amount'=>'discount_invalid','registration closed'=>'registration_closed','invalid ticket type'=>'tariff_unavailable',default=>$safe};if($path==='/api/registration/code-quote')$safe=match($m){'code unavailable','invalid code amount'=>'code_unavailable','capacity insufficient'=>'capacity_insufficient','place unavailable'=>'place_unavailable','registration closed'=>'registration_closed','invalid ticket type'=>'tariff_unavailable',default=>$safe};$this->json($code,['error'=>$safe]);}
  catch(Throwable){$this->json(503,['error'=>'unavailable']);}
 }
 private function checked(array $b,array $keys,callable $fn):array{self::fields($b,$keys);return $fn();}
 private function emptyCall(array $b,callable $fn):array{return $this->checked($b,[],$fn);}
 private function hold(string $a,string $e,string $path,array $b):array{
  $keys=['event',array_key_exists('places',$b)?'places':'type','first','last','phone','source','quantity','key'];
  $extra=match($path){'/api/guest-hold'=>['category','inviter','reason'],'/api/discount-hold'=>['kind','value','reason'],default=>['code']};
  self::fields($b,[...$keys,...$extra]);$base=array_intersect_key($b,array_flip($keys));
  return match($path){'/api/guest-hold'=>$this->core->holdGuest($a,$e,$base,$b['category'],$b['inviter'],$b['reason']),'/api/discount-hold'=>$this->core->holdDiscount($a,$e,$base,$b['kind'],self::money($b['value']),$b['reason']),default=>$this->core->holdCode($a,$e,$base,$b['code'])};
 }
 private function manage(string $a,string $e,array $b):array{
  $op=$b['action']??null;$id=$b['id']??null;$v=$b['version']??null;if(!is_string($id)||!is_int($v)||$v<1)throw new RuntimeException('invalid fields');
  $base=['id','version','action'];$c=$this->core;$key=$b['receipt_key']??null;if(array_key_exists('receipt_key',$b)){if(!is_string($key)||!preg_match('/^[a-f0-9]{32}$/D',$key)||in_array($op,['cancel','tariff_list'],true))throw new RuntimeException('invalid fields');$base[]='receipt_key';}
  return match($op){
   'metadata'=>$this->checked($b,[...$base,'title','venue','starts_at','ends_at','capacity','slug','summary'],fn()=>$c->saveEvent($a,$e,array_diff_key($b,['action'=>1]))),
   'tariff_list'=>$this->checked($b,$base,fn()=>$c->tariffList($a,$e,$id)),
   'tariff_save'=>$this->checked($b,[...$base,'type_id','name','price_irr','enabled',...(array_key_exists('quota',$b)?['quota']:[])],fn()=>$c->saveTariff($a,$e,$id,$v,$b['type_id'],$b['name'],$b['price_irr'],$b['enabled'],$b['quota']??null,array_key_exists('quota',$b),$key)),
   'offers'=>$this->checked($b,[...$base,'group_min','group_percent','gift_paid','gift_free'],fn()=>$c->setOffers($a,$e,$id,$v,$b['group_min'],$b['group_percent'],$b['gift_paid'],$b['gift_free'],$key)),
   'code_create'=>$this->checked($b,[...$base,'code','kind','value','max_uses','expires_at'],fn()=>$c->setDiscountCode($a,$e,$id,$v,$b['code'],$b['kind'],self::money($b['value']),$b['max_uses'],$b['expires_at'],false,$key)),
   'code_disable'=>$this->checked($b,[...$base,'code'],fn()=>$c->setDiscountCode($a,$e,$id,$v,$b['code'],null,null,null,null,true,$key)),
   'cancel'=>$this->checked($b,[...$base,'reason','key'],fn()=>$c->cancelEvent($a,$e,$id,$v,$b['reason'],$b['key'])),
   default=>$this->checked($b,$base,fn()=>$c->eventAction($a,$e,$id,$v,$op,$key))};
 }
 private function adjust(string $a,string $e,array $b,bool $prepare=false):array{
  $keys=['event','reservation','version','operation','reason','key'];$extra=match($b['operation']??null){'correct'=>['first','last'],'refund'=>['amount_irr','method'],'cancel'=>[],default=>throw new RuntimeException('invalid fields')};
  self::fields($b,[...$keys,...$extra]);$full=$b+['first'=>null,'last'=>null,'amount_irr'=>null,'method'=>null];return $prepare?$this->core->prepareAdjustment($a,$e,$full):$this->core->adjustReservation($a,$e,$full);
 }
 private function iam(string $a,string $e,string $path,array $b):array{
  $op=basename($path);$keys=['manager_username','manager_password'];$c=$this->core;$key=null;if(array_key_exists('key',$b)){if(!is_string($b['key'])||!preg_match('/^[a-f0-9]{32}$/D',$b['key']))throw new RuntimeException('invalid fields');$key=$b['key'];unset($b['key']);}
  if($op==='create')return $this->checked($b,[...$keys,'username','password','role','events'],fn()=>$c->createStaff($a,$e,$b['manager_username'],$b['manager_password'],$b['username'],$b['password'],$b['role'],$b['events'],$key));
  if($path==='/api/iam/disable'){
   self::fields($b,[...$keys,'target']);$d=$c->staffDirectory($a,$e);$target=null;foreach($d['users'] as $u)if($u['id']===$b['target']&&$u['manageable'])$target=$u;
   if(!$target)throw new RuntimeException('forbidden');$b['expected']=$target['epoch'];
  }else self::fields($b,[...$keys,'target','expected',...($op==='role'?['role','events']:($op==='disable'?[]:['password']))]);
  return $c->changeStaff($a,$e,$b['manager_username'],$b['manager_password'],$b['target'],$b['expected'],$op,$b['password']??null,$b['role']??null,$b['events']??null,$key);
 }
}
