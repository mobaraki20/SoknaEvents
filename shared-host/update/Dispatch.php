<?php
declare(strict_types=1);
namespace SoknaEvents\Update;
use RuntimeException;
require_once __DIR__.'/FixedGate.php';
/** Immutable dispatcher can inspect or roll back even when the versioned engine is broken. */
final class Dispatch {
 public static function run(string $root,string $action,?string $archive,?ControlAnchor $anchor=null):array{
  $slots=new Slots($root);$gate=new FixedGate($root);
  // Serialize selection and execution with a separate stable dispatch lock.
  $path=$root.'/control-dispatch.lock';if(is_link($path))throw new RuntimeException('maintenance_busy');
  $old=umask(0077);try{$lock=fopen($path,'c+b');}finally{umask($old);}
  if(!$lock||!flock($lock,LOCK_EX|LOCK_NB)){if($lock)fclose($lock);throw new RuntimeException('maintenance_busy');}
  try{
   if(str_starts_with($action,'routine-'))return self::routine($root,$action,$archive,$slots,$gate,$anchor);
   if($action!=='status'&&($chain=CumulativeRun::read($root))!==null&&$chain['outcome']===null)throw new RuntimeException('pending update');
   if($action==='rescue-gateway-install')return self::rescueGatewayInstall($root,$archive,$slots,$gate);
   if(in_array($action,['status','rollback'],true)){
    $runtime=Slots::runtimeLock($root,true);try{if($action==='rollback')$slots->rollback();return $gate->status();}finally{flock($runtime,LOCK_UN);fclose($runtime);}
   }
   $s=$slots->state();$j=(new MigrationJournal($root))->state();$id=$s['current'];$schema=$s['schema'];
   // Probe the new engine in a fresh request, including the candidate's actual publication code.
   if($action==='probe'&&($j!==null||$s['phase']==='probing')){
    $id=$j['context']['candidate']??$s['candidate'];$m=$slots->candidateManifest($id);$schema=$m['schema'];
   }
   $components=$slots->components($id,$schema);$engine=$components['engine']??__DIR__;
   if(!defined('SOKNA_FIXED_CONTROL'))define('SOKNA_FIXED_CONTROL',__DIR__);
   require_once $engine.'/Control.php';
   return (new Control($root))->execute($action,$archive);
  }finally{flock($lock,LOCK_UN);fclose($lock);}
 }
 /** Add-only historical rescue gateway. Its exact source is covered by the
  * signed Dispatch slot. A rollback to a slot without ABI 1 disables it. */
 public const RESCUE_GATEWAY_ABI=1;
 private static function rescuePrivateJson(string $p,int $max=65536):array{
  clearstatcache(true,$p);if(!is_file($p)||is_link($p)||realpath($p)!==$p||(fileperms($p)&0077)!==0||filesize($p)>$max)throw new RuntimeException('rescue unavailable');
  $raw=file_get_contents($p,false,null,0,$max+1);if(!is_string($raw)||strlen($raw)>$max)throw new RuntimeException('rescue unavailable');$v=json_decode($raw,true,32,JSON_THROW_ON_ERROR);if(!is_array($v))throw new RuntimeException('rescue unavailable');return $v;
 }
 private static function rescueWebroot(string $root,string $entry):string{
  if(!function_exists('sokna_root')||!function_exists('sokna_route')||\sokna_root()!==$root)throw new RuntimeException('rescue unavailable');
  [$origin,$prefix]=\sokna_route();$cfg=self::rescuePrivateJson($root.'/config.json',1048576);$script=$_SERVER['SCRIPT_FILENAME']??null;$doc=realpath($_SERVER['DOCUMENT_ROOT']??'');
  if(!is_string($script)||!$doc||realpath($script)!==$script||is_link($script)||!is_file($script)||$script!==$doc.$prefix.'/'.$entry||($_SERVER['SCRIPT_NAME']??'')!==$prefix.'/'.$entry||($cfg['origin']??null)!==$origin||($cfg['prefix']??null)!==$prefix)throw new RuntimeException('rescue unavailable');
  $web=dirname($script);if(realpath($web)!==$web||is_link($web)||!is_dir($web)||(fileperms($web)&0022)!==0||!is_file($web.'/bootstrap.php')||is_link($web.'/bootstrap.php'))throw new RuntimeException('rescue unavailable');
  return $web;
 }
 private static function rescueGatewaySource():string{
  return <<<'SOKNA_RESCUE_GATEWAY'
<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
header('Cache-Control: no-store, private');header('Referrer-Policy: same-origin');header('X-Content-Type-Options: nosniff');header('X-Robots-Tag: noindex, nofollow');header('Content-Type: text/html; charset=utf-8');header("Content-Security-Policy: default-src 'none'; style-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
$ready=false;$error='';$lock=null;
try{
 [$origin,$prefix]=sokna_route();$root=sokna_root();$anchor=sokna_anchor($root);if(!$anchor)throw new RuntimeException('rescue unavailable');
 $p=$root.'/control-anchor.lock';if(is_link($p)||!is_file($p)||realpath($p)!==$p||(fileperms($p)&0077)!==0)throw new RuntimeException('rescue unavailable');
 $lock=@fopen($p,'r+b');if(!$lock||!flock($lock,LOCK_SH|LOCK_NB))throw new RuntimeException('maintenance_busy');
 $f=fstat($lock);$s=lstat($p);if(!$f||!$s||$f['ino']!==$s['ino']||$f['dev']!==$s['dev']||($s['mode']&0170000)!==0100000||($s['mode']&0077)!==0)throw new RuntimeException('rescue unavailable');
 $dir=$anchor->activeDir();require_once $dir.'/Dispatch.php';$dispatch=\SoknaEvents\Update\Dispatch::class;
 if(!defined($dispatch.'::RESCUE_GATEWAY_ABI')||constant($dispatch.'::RESCUE_GATEWAY_ABI')!==1||!method_exists($dispatch,'rescueGatewayCheck')||!method_exists($dispatch,'rescueGatewayExport'))throw new RuntimeException('rescue unavailable');
 $dispatch::rescueGatewayCheck($root);$ready=true;
 if($_SERVER['REQUEST_METHOD']==='POST'){
  if(($_SERVER['HTTP_ORIGIN']??'')!==$origin||(int)($_SERVER['CONTENT_LENGTH']??0)>8192||count($_POST)!==2||!is_string($_POST['recovery_key']??null)||!is_string($_POST['backup_password']??null)||$_FILES)throw new RuntimeException('request');
  $anchor->authorize($_POST['recovery_key'],$origin,$prefix);$r=$dispatch::rescueGatewayExport($root,$_POST['backup_password']);
  register_shutdown_function(fn()=>\SoknaEvents\Recovery\Maintenance::clean($r['work']));
  header('Content-Type: application/octet-stream');header('Content-Disposition: attachment; filename="'.$r['name'].'"');header('Content-Length: '.$r['bytes']);header('X-Backup-SHA256: '.$r['sha256']);header('X-Backup-Source-SHA256: '.$r['source_sha256']);header('X-Backup-Schema: '.$r['schema']);header('X-Backup-Created-At: '.$r['created_at']);header('X-Backup-Kind: post-migration');readfile($r['path']);exit;
 }elseif($_SERVER['REQUEST_METHOD']!=='GET')throw new RuntimeException('request');
}catch(Throwable $e){http_response_code(match($e->getMessage()){'unauthorized'=>403,'rate limited'=>429,'maintenance_busy','rescue unavailable'=>503,default=>400});$error='دریافت پشتیبان مقصد انجام نشد. وضعیت کنترل و نقطهٔ بازگشت را بررسی کنید؛ هیچ پشتیبان دیگری جایگزین نشده است.';}
finally{if(is_resource($lock))fclose($lock);}
?>
<!doctype html><html lang="fa" dir="rtl"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>دریافت مستقل نقطه مقصد</title><link rel="stylesheet" href="install.css"><main><header class="rescue-head"><span class="eyebrow">سکنا · ابزار مستقل</span><h1>دریافت پشتیبان دقیق مقصد</h1><p>فقط نقطه تأییدشده پس از مهاجرت کامل؛ بدون اتصال به دیتابیس یا اجرای هسته اصلی.</p></header><?php if($error):?><p role="alert"><?=htmlspecialchars($error,ENT_QUOTES,'UTF-8')?></p><?php endif;if($ready):?><form method="post" autocomplete="off"><label>کلید مستقل نگهداری<input type="password" name="recovery_key" required maxlength="64" autocomplete="off" dir="ltr"></label><label>رمز جدید آرشیو (حداقل ۱۲ نویسه)<input type="password" name="backup_password" required minlength="12" autocomplete="new-password"></label><p>رمز آرشیو را جدا از فایل و خارج از هاست نگهداری کنید. بازیابی فقط در مقصد مستقل با نصاب سازگار.</p><button>دریافت فایل رمزنگاری‌شده</button></form><?php endif;?><nav class="rescue-links"><a href="emergency.php">سایر نقاط بازیابی مستقل</a><a href="update.php">نگهداری مستقل</a></nav></main></html>
SOKNA_RESCUE_GATEWAY;
 }
 private static function rescueGatewayMatches(string $dest,string $bytes):bool{
  clearstatcache(true,$dest);return is_file($dest)&&!is_link($dest)&&realpath($dest)===$dest&&(fileperms($dest)&0022)===0&&filesize($dest)===strlen($bytes)&&hash_equals(hash('sha256',$bytes),hash_file('sha256',$dest));
 }
 /** No-clobber publication: source is private, fully written and synced.
  * link() is atomic, cannot replace any existing entry, and fails across devices.
  * No rename/copy fallback is allowed. Crash leftovers contain only public code. */
 private static function rescueGatewayPublish(string $root,string $web,string $bytes):void{
  $dest=$web.'/emergency-v2.php';if(file_exists($dest)||is_link($dest)){if(self::rescueGatewayMatches($dest,$bytes))return;throw new RuntimeException('rescue collision');}
  if(!is_writable($web)||!function_exists('link')||stat($root)['dev']!==stat($web)['dev'])throw new RuntimeException('rescue publication unavailable');
  $tmp=$root.'/rescue-gateway-'.bin2hex(random_bytes(16)).'.tmp';$old=umask(0077);try{$f=@fopen($tmp,'xb');}finally{umask($old);}if(!$f)throw new RuntimeException('rescue publication unavailable');
  try{try{for($i=0,$n=strlen($bytes);$i<$n;){$w=fwrite($f,substr($bytes,$i));if(!$w)throw new RuntimeException('rescue publication unavailable');$i+=$w;}if(!fflush($f)||!fsync($f)||!chmod($tmp,0644))throw new RuntimeException('rescue publication unavailable');}finally{fclose($f);}
   if(!self::rescueGatewayMatches($tmp,$bytes)||!@link($tmp,$dest)){if(!self::rescueGatewayMatches($dest,$bytes))throw new RuntimeException('rescue publication unavailable');}
   if(!self::rescueGatewayMatches($dest,$bytes))throw new RuntimeException('rescue publication unavailable');
   $d=@fopen($web,'r');if($d){@fsync($d);fclose($d);}
  }finally{if(is_file($tmp)&&!is_link($tmp))unlink($tmp);}
 }
 private static function rescueGatewayInstall(string $root,?string $archive,Slots $slots,FixedGate $gate):array{
  if($archive!==null||($_SERVER['REQUEST_METHOD']??'')!=='POST'||count($_POST)!==2||($_POST['action']??null)!=='rescue-gateway-install'||!is_string($_POST['recovery_key']??null)||$_FILES)throw new RuntimeException('request');
  $web=self::rescueWebroot($root,'update.php');[$origin,$prefix]=\sokna_route();if(($_SERVER['HTTP_ORIGIN']??'')!==$origin)throw new RuntimeException('request');
  $anchor=\sokna_anchor($root);if(!$anchor||$anchor->activeDir()!==__DIR__)throw new RuntimeException('rescue unavailable');$anchor->authorize($_POST['recovery_key'],$origin,$prefix);
  $lock=Slots::runtimeLock($root,true);try{if((new MigrationJournal($root))->state()!==null||$slots->state()['phase']!=='ready')throw new RuntimeException('rescue unavailable');$status=$gate->status();if(!$status['current_files_verified'])throw new RuntimeException('rescue unavailable');self::rescueGatewayPublish($root,$web,self::rescueGatewaySource());return $status+['rescue_gateway_installed'=>true,'rescue_gateway_sha256'=>hash('sha256',self::rescueGatewaySource())];}finally{fclose($lock);}
 }
 public static function rescueGatewayCheck(string $root):void{
  $web=self::rescueWebroot($root,'emergency-v2.php');$anchor=\sokna_anchor($root);if(!$anchor||$anchor->activeDir()!==__DIR__||!self::rescueGatewayMatches($web.'/emergency-v2.php',self::rescueGatewaySource()))throw new RuntimeException('rescue unavailable');
 }
 /** Explicit destination only. The fixed rescue ABI verifies the envelope
  * and complete exact schema, never an active application class or DB. */
 /** Historical private 0.5.7/0.5.8 have the same immutable v5 rescue verifier.
  * Its inspectContract already verifies the full named archive contract, but its
  * catalog dispatcher predates CRM. Select only the exact accepted v7 schema
  * and byte-identical historical verifier. Never substitute a modified archive,
  * load the mutable application core, or retry after validation failure. */
 private static function inspectRescueCompatible(string $rescue,string $path,string $schema,string $release):void{
  $class=\SoknaEvents\Recovery\BusinessSnapshot::class;
  if(hash('sha256',$schema)==='51d3298691c9a52240f370dc54b8117e5ea769d82fdff54115688c40ec31d3d3'&&!defined($class.'::CRM_FORMAT')&&hash_file('sha256',$rescue.'/BusinessSnapshot.php')==='bb134195e61b0ecb01193954634b1b1fd785cc4448fa9dc64a3286e1393e6dff'){
   $catalog=[...constant($class.'::TABLES'),'payment_intents','payment_observations','ticket_sms_attempts','venue_layouts','event_seating','seat_allocations','contact_profiles','contact_reservations'];
   $method=new \ReflectionMethod($class,'inspectContract');
   if(!$method->isPrivate()||!$method->isStatic()||$method->getNumberOfParameters()!==5)throw new RuntimeException('rescue unavailable');
   $method->invoke(null,$path,$schema,$release,'sokna-events-business-crm-v7',$catalog);return;
  }
  $class::inspectRescue($path,$schema,$release);
 }
 public static function rescueGatewayExport(string $root,#[\SensitiveParameter] string $password):array{
  self::rescueGatewayCheck($root);if(($_SERVER['REQUEST_METHOD']??'')!=='POST'||!is_string($_POST['recovery_key']??null))throw new RuntimeException('request');[$origin,$prefix]=\sokna_route();if(($_SERVER['HTTP_ORIGIN']??'')!==$origin)throw new RuntimeException('request');\sokna_anchor($root)->authorize($_POST['recovery_key'],$origin,$prefix);
  $lock=Slots::runtimeLock($root,true);$work=null;
  try{
   $slots=new Slots($root);$s=$slots->state();if((new MigrationJournal($root))->state()!==null||$s['phase']!=='ready')throw new RuntimeException('rescue unavailable');
   $cfg=self::rescuePrivateJson($root.'/config.json',1048576);$v=self::rescuePrivateJson($root.'/backup-vault.json',1024);$point=self::rescuePrivateJson($root.'/post-migration-recovery.json',4096);$pin=$point['recovery']??null;
   if(($cfg['schema']??null)!==$s['schema']||count($point)!==3||($point['format']??null)!==1||($point['schema']??null)!==$s['schema']||!is_array($pin)||count($pin)!==2||!preg_match('/^sokna-recovery-[a-f0-9]{32}\.skb$/D',$pin['name']??'')||!preg_match('/^[a-f0-9]{64}$/D',$pin['sha256']??'')||($v['format']??null)!==1||!is_string($v['password']??null)||!preg_match('/^[a-f0-9]{64}$/D',$v['password'])||($v['id']??null)!==hash('sha256',$v['password']))throw new RuntimeException('rescue unavailable');
   $store=$root.'/backups';if(realpath($store)!==$store||is_link($store)||!is_dir($store)||(fileperms($store)&0077)!==0)throw new RuntimeException('rescue unavailable');$path=$store.'/'.$pin['name'];$r=self::rescuePrivateJson($path.'.json');
   if(($r['name']??null)!==$pin['name']||($r['kind']??null)!=='recovery'||($r['verified']??null)!==true||($r['sha256']??null)!==$pin['sha256']||($r['vault_id']??null)!==$v['id']||($r['schema']??null)!==$s['schema']||($r['release']??null)!==($cfg['release']??null)||!is_string($r['release']??null)||!is_int($r['created_at']??null)||$r['created_at']<1||$r['created_at']>time()||!is_file($path)||is_link($path)||realpath($path)!==$path||(fileperms($path)&0077)!==0||filesize($path)!==($r['bytes']??null)||hash_file('sha256',$path)!==$pin['sha256'])throw new RuntimeException('rescue unavailable');
   $schema=self::rescuePrivateJson($store.'/schema-'.$s['schema'].'.json',1048576)['schema']??null;if(!is_string($schema)||hash('sha256',$schema)!==$s['schema'])throw new RuntimeException('rescue unavailable');
   $slots->verifyRescue();$rescue=$root.'/rescue';require_once $rescue.'/TicketKeyring.php';require_once $rescue.'/Maintenance.php';if(!method_exists(\SoknaEvents\Recovery\BusinessSnapshot::class,'inspectRescue'))throw new RuntimeException('rescue unavailable');
   \SoknaEvents\Recovery\maintenance_secure_backup_validate_passphrase($password);$work=\SoknaEvents\Recovery\Maintenance::workspace($store);$plain=$work.'/payload.zip';$export=$work.'/recovery.skb';$verify=$work.'/verify.zip';
   \SoknaEvents\Recovery\maintenance_secure_backup_decrypt_file($path,$plain,$v['password']);self::inspectRescueCompatible($rescue,$plain,$schema,$r['release']);\SoknaEvents\Recovery\maintenance_secure_backup_encrypt_file($plain,$export,$password);\SoknaEvents\Recovery\maintenance_secure_backup_decrypt_file($export,$verify,$password);if(hash_file('sha256',$plain)!==hash_file('sha256',$verify))throw new RuntimeException('rescue unavailable');unlink($plain);unlink($verify);
   return ['path'=>$export,'work'=>$work,'name'=>'sokna-recovery-export-'.bin2hex(random_bytes(16)).'.skb','schema'=>$s['schema'],'created_at'=>$r['created_at'],'kind'=>'post-migration','source_sha256'=>$pin['sha256'],'sha256'=>hash_file('sha256',$export),'bytes'=>filesize($export)];
  }catch(\Throwable $e){if($work!==null)\SoknaEvents\Recovery\Maintenance::clean($work);throw $e;}finally{fclose($lock);}
 }
 /** Routine uses the existing dispatch and runtime locks, signature validator and engine.
  * The independent emergency credential is never read, derived or stored by this route. */
 public const ROUTINE_ABI=1;
 public const RESCUE_SESSION_ABI=1;
 private static function routineConfig(string $root,array $state,bool $mutating):array{
  $file=$root.'/config.json';if(!is_file($file)||is_link($file)||realpath($file)!==$file||(fileperms($file)&0077)!==0||filesize($file)>1048576)throw new RuntimeException('control unavailable');
  $cfg=json_decode(file_get_contents($file),true,32,JSON_THROW_ON_ERROR);
  [$origin,$prefix]=\sokna_route();$script=$_SERVER['SCRIPT_FILENAME']??'';
  $j=(new MigrationJournal($root))->state();$schemaOk=($cfg['schema']??null)===$state['schema']||($j!==null&&$j['phase']==='schema_complete'&&($cfg['schema']??null)===($j['to']??null)&&$state['schema']===($j['from']??null));
  $entry=defined('SOKNA_INDEPENDENT_ROUTINE')&&SOKNA_INDEPENDENT_ROUTINE===1?'update.php':'routine-update.php';
  if(($cfg['origin']??null)!==$origin||($cfg['prefix']??null)!==$prefix||!$schemaOk||!is_string($script)||realpath($script)!==$script||basename($script)!==$entry||($_SERVER['SCRIPT_NAME']??'')!==$prefix.'/'.$entry)throw new RuntimeException('routine unavailable');
  if($mutating&&($_SERVER['HTTP_ORIGIN']??'')!==$origin)throw new RuntimeException('origin');
  if(($_SERVER['REQUEST_METHOD']??'')!==($mutating?'POST':'GET'))throw new RuntimeException('request');
  return $cfg;
 }
 private static function routineOpenSession(string $root,array $cfg,bool $requireCookie,bool $readOnly):void{
  $dir=$root.'/sessions';if(realpath($dir)!==$dir||is_link($dir)||!is_dir($dir)||(fileperms($dir)&0077)!==0)throw new RuntimeException('session unavailable');
  $prefix=$cfg['prefix'];$origin=$cfg['origin'];$name=($prefix===''?'__Host-':'__Secure-').'sokna-'.substr(hash('sha256',$origin.$prefix),0,20);
  if(($requireCookie&&!is_string($_COOKIE[$name]??null))||session_status()!==PHP_SESSION_NONE)throw new RuntimeException('unauthorized');
  ini_set('session.use_strict_mode','1');ini_set('session.use_only_cookies','1');ini_set('session.use_trans_sid','0');
  session_save_path($dir);session_name($name);session_set_cookie_params(['lifetime'=>0,'path'=>$prefix.'/','secure'=>true,'httponly'=>true,'samesite'=>'Strict']);
  if(!session_start($readOnly?['read_and_close'=>true]:[]))throw new RuntimeException('session unavailable');
 }
 private static function routineSession(string $root,array $state,bool $mutating):string{
  $cfg=self::routineConfig($root,$state,$mutating);self::routineOpenSession($root,$cfg,true,true);
  $actor=$_SESSION['actor']??null;$epoch=$_SESSION['epoch']??null;$csrf=$_SESSION['csrf']??null;
  if(!is_string($actor)||!preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',$actor)||$actor==='00000000-0000-4000-8000-ffffffffffff'||!is_string($epoch)||!is_string($csrf)||!preg_match('/^[a-f0-9]{64}$/D',$csrf)||!is_int($_SESSION['expires']??null)||$_SESSION['expires']<=time())throw new RuntimeException('unauthorized');
  if($mutating&&(!is_string($_SERVER['HTTP_X_CSRF_TOKEN']??null)||!hash_equals($csrf,$_SERVER['HTTP_X_CSRF_TOKEN'])))throw new RuntimeException('csrf');
  // Match TransactionCore::valid/canMaintain, without loading the old application's
  // PHP classes into the separate request that must probe the candidate's real code.
  $p=self::routineDb($cfg);
  $q=$p->prepare("SELECT u.auth_epoch FROM users u WHERE u.id=? AND u.enabled=1 AND EXISTS(SELECT 1 FROM user_roles ur JOIN roles r ON r.id=ur.role_id WHERE ur.user_id=u.id AND r.name='installation-manager') AND EXISTS(SELECT 1 FROM user_roles ur JOIN role_permissions rp ON rp.role_id=ur.role_id WHERE ur.user_id=u.id AND rp.permission='iam.manage')");$q->execute([$actor]);$actual=$q->fetchColumn();
  if($actual===false||(string)$actual!==$epoch)throw new RuntimeException('forbidden');
  return $csrf;
 }
 private static function routineDb(array $cfg):\PDO{
  $b=$cfg['db']??[];foreach(['db_host'=>'/^[a-zA-Z0-9][a-zA-Z0-9.-]{0,252}$/D','db_port'=>'/^[0-9]{1,5}$/D','db_name'=>'/^[a-zA-Z0-9_-]{1,64}$/D','db_user'=>'/^[a-zA-Z0-9_.-]{1,128}$/D'] as $k=>$re)if(!is_string($b[$k]??null)||!preg_match($re,$b[$k]))throw new RuntimeException('control database');
  if((int)$b['db_port']<1||(int)$b['db_port']>65535||!is_string($b['db_password']??null)||strlen($b['db_password'])>512)throw new RuntimeException('control database');
  $p=new \PDO('mysql:host='.$b['db_host'].';port='.$b['db_port'].';dbname='.$b['db_name'].';charset=utf8mb4',$b['db_user'],$b['db_password'],[\PDO::ATTR_ERRMODE=>\PDO::ERRMODE_EXCEPTION,\PDO::ATTR_EMULATE_PREPARES=>false,\PDO::ATTR_TIMEOUT=>5]);
  $p->exec("SET NAMES utf8mb4 COLLATE utf8mb4_bin");$p->exec("SET SESSION sql_mode='STRICT_ALL_TABLES,NO_ENGINE_SUBSTITUTION,NO_ZERO_DATE,NO_ZERO_IN_DATE,ERROR_FOR_DIVISION_BY_ZERO'");
  return $p;
 }
 /** An expired or lost manager session can be re-established during a verified pause.
  * Use the verified current core and the existing password, rate and role checks.
  * This request never probes the candidate, runs a step, or bypasses migration fences. */
 private static function routineReauth(string $root,string $action,Slots $slots,FixedGate $gate,array $s):array{
  if(!in_array($s['phase'],['ready','staged','probing'],true))throw new RuntimeException('database recovery required');
  $login=$action==='routine-login';$cfg=self::routineConfig($root,$s,$login);$j=(new MigrationJournal($root))->state();
  if($j!==null&&self::routineProgress($root,$slots,$s,self::routineJob($root),$j,$cfg)===null)throw new RuntimeException('database recovery required');
  self::routineOpenSession($root,$cfg,$login,false);
  try{
   if(!$login){$_SESSION['csrf']??=bin2hex(random_bytes(32));return ['routine'=>['state'=>'login_required','csrf'=>$_SESSION['csrf'],'can_select'=>false]];}
   $csrf=$_SESSION['csrf']??null;$presented=$_SERVER['HTTP_X_CSRF_TOKEN']??null;
   if(!is_string($csrf)||!is_string($presented)||!hash_equals($csrf,$presented))throw new RuntimeException('csrf');
   $user=$_POST['username']??null;$pass=$_POST['password']??null;
   if(!is_string($user)||!is_string($pass)||$user===''||strlen($user)>128||$pass===''||strlen($pass)>1024)throw new RuntimeException('credentials');
   $v=$slots->verifySlot($s['current'],$s['schema']);if($v['sequence']!==$s['sequence'])throw new RuntimeException('routine unavailable');
   $dir=$v['path'];require_once $dir.'/TransactionCore.php';require_once $dir.'/Installer.php';
   if($j===null){[$p,$pay,$seats]=\SoknaEvents\Install\Installer::installedConnection($cfg,$dir.'/schema.sql');}
   else{
    // The verified checkpoint may have more tables than the old runtime. Use its
    // existing connection and identity methods, not a bypass of the schema fence.
    $target=$slots->verifySlot($j['context']['candidate'],$j['to'])['path'];$schema=file_get_contents($target.'/schema.sql');
    $p=\SoknaEvents\Install\Installer::connectSchema($cfg['db'],$schema,$j['to']);
    if(MigrationJournal::fingerprint($p)!==$j['fingerprint'])throw new RuntimeException('database recovery required');
    $pay=\SoknaEvents\Install\Installer::schemaHasPayment($schema);$seats=false;
   }$c=new \SoknaEvents\SharedHost\TransactionCore($p,$pay,$seats);
   if(!$c->loginSlot($user,$_SERVER['REMOTE_ADDR']??'',$cfg['rate']))throw new RuntimeException('rate limited');
   try{$fresh=$c->loginStaff($user,$pass,$cfg['dummy'],time());}catch(RuntimeException){throw new RuntimeException('credentials');}
   if(!$c->canMaintain($fresh['actor'],$fresh['epoch']))throw new RuntimeException('forbidden');
   if(!session_regenerate_id(true))throw new RuntimeException('session unavailable');$_SESSION=$fresh;
   return ['routine'=>self::routineStatus($root,$slots,$gate,$fresh['csrf'])];
  }finally{if(session_status()===PHP_SESSION_ACTIVE)session_write_close();}
 }
 /** Durable receipt of the single informed confirmation; progress always comes from
  * the existing signed release-state, not from a browser timer or a second engine. */
 private static function routineJob(string $root):?array{
  $p=$root.'/routine-confirmation.json';if(!file_exists($p)&&!is_link($p))return null;
  if(!is_file($p)||is_link($p)||realpath($p)!==$p||(fileperms($p)&0077)!==0||filesize($p)>4096)throw new RuntimeException('routine receipt');
  $r=json_decode(file_get_contents($p),true,8,JSON_THROW_ON_ERROR);$keys=is_array($r)?array_keys($r):[];sort($keys);
  if(isset($r['rollback_pending'])){if($r['rollback_pending']!==true)throw new RuntimeException('routine receipt');$keys=array_values(array_diff($keys,['rollback_pending']));}
  if($keys!==['archive_sha256','from','id','manifest_sha256','release','sequence','started_at']||!preg_match('/^[a-f0-9]{32}$/D',$r['id']??'')||!is_int($r['sequence'])||$r['sequence']<1||!is_int($r['started_at'])||$r['started_at']<1)throw new RuntimeException('routine receipt');
  foreach(['from','release'] as $k)if(!is_string($r[$k])||!preg_match('/^[a-z0-9][a-z0-9-]{0,62}$/D',$r[$k]))throw new RuntimeException('routine receipt');
  foreach(['archive_sha256','manifest_sha256'] as $k)if(!is_string($r[$k])||!preg_match('/^[a-f0-9]{64}$/D',$r[$k]))throw new RuntimeException('routine receipt');return $r;
 }
 private static function routineSave(string $root,array $r):void{
  $p=$root.'/routine-confirmation.json';$tmp=$p.'.'.bin2hex(random_bytes(12));$old=umask(0077);try{$f=fopen($tmp,'xb');}finally{umask($old);}if(!$f)throw new RuntimeException('routine receipt');
  try{try{$raw=json_encode($r,JSON_THROW_ON_ERROR);if(fwrite($f,$raw)!==strlen($raw)||!fflush($f)||!fsync($f))throw new RuntimeException('routine receipt');}finally{fclose($f);}if(is_link($p)||!rename($tmp,$p))throw new RuntimeException('routine receipt');}finally{if(is_file($tmp))unlink($tmp);}
 }
 /** Only a fully verified, explicitly confirmed state can authorize the next step.
  * Never continue a ddl_intent or a mismatched fingerprint, even after reauthentication. */
 private static function routineProgress(string $root,Slots $slots,array $s,?array $r,?array $j,array $cfg):?array{
  if($r===null)return null;
  try{
   $before=$s['current']===$r['from']&&$s['candidate']===$r['release']&&$s['high_water']===$r['sequence']&&in_array($s['phase'],['staged','probing'],true);
   $published=$j!==null&&$j['phase']==='schema_complete'&&$s['phase']==='ready'&&$s['current']===$r['release']&&$s['sequence']===$r['sequence']&&$s['high_water']===$r['sequence'];
   if(!$before&&!$published)return null;
   if(($r['rollback_pending']??false)===true)return null;
   if($before)$slots->verifySlot($s['current'],$s['schema']);
   $m=$slots->candidateManifest($r['release']);if($m['sequence']!==$r['sequence']||$m['from']!==$r['from']||hash_file('sha256',$root.'/releases/'.$r['release'].'/manifest.json')!==$r['manifest_sha256'])return null;
   $mode=$m['mode'];$plan=$mode==='migration'?json_decode($m['plan'],true,16,JSON_THROW_ON_ERROR):null;$total=$plan===null?0:count($plan['steps']);
   if($j===null){
    if(!$before||($mode==='migration'&&$s['phase']!=='staged')||$cfg['schema']!==$s['schema']||($mode==='migration'?$m['source_schema']:$m['schema'])!==$s['schema'])return null;
    return ['state'=>$s['phase'],'phase'=>$s['phase'],'mode'=>$mode,'migration_done'=>0,'migration_total'=>$total,'can_cancel'=>true];
   }
   if($mode!=='migration'||!in_array($j['phase'],['checkpoint','schema_complete'],true)||($before&&$s['phase']!=='staged')||$j['from']!==$m['source_schema']||$j['to']!==$m['schema']||$j['plan']!==hash('sha256',$m['plan']))return null;
   $stable=$cfg;unset($stable['schema']);$context=['candidate'=>$r['release'],'sequence'=>$r['sequence'],'manifest'=>hash('sha256',json_encode($m,JSON_THROW_ON_ERROR)),'installation'=>hash('sha256',json_encode($stable,JSON_THROW_ON_ERROR))];
   if($j['context']!==$context||($before&&$s['schema']!==$j['from'])||($published&&($s['schema']!==$j['to']||$s['previous']!==null||$s['recovery']!==$j['recovery']))||!in_array($cfg['schema'],$j['phase']==='schema_complete'?[$j['from'],$j['to']]:[$j['from']],true))return null;
   $n=$j['next'];if($j['phase']==='checkpoint'?($n<0||$n>=$total):$n!==$total)return null;
   $expected=$n===0?$plan['steps'][0]['before']:$plan['steps'][$n-1]['after'];
   $pin=$j['recovery'];if(!is_array($pin)||!preg_match('/^sokna-recovery-[a-f0-9]{32}\.skb$/D',$pin['name']??'')||!preg_match('/^[a-f0-9]{64}$/D',$pin['sha256']??''))return null;
   $point=$root.'/backups/'.$pin['name'];if(!is_file($point)||is_link($point)||realpath($point)!==$point||hash_file('sha256',$point)!==$pin['sha256']||$j['fingerprint']!==$expected||MigrationJournal::fingerprint(self::routineDb($cfg))!==$expected)return null;
   return ['state'=>$j['phase']==='checkpoint'?'migrating':'migration_publish','phase'=>$j['phase']==='checkpoint'?'migration-'.$n:'migration-publish','mode'=>'migration','migration_done'=>$n,'migration_total'=>$total,'can_cancel'=>false];
  }catch(\Throwable){return null;}
 }
 // Host facts only; never expose PHP paths, configuration secrets or raw warnings.
 private static function routineEnvironment():array{
  $quantity=static function(string $v):?int{if(trim($v)==='-1')return -1;if(!preg_match('/^\s*([0-9]+)\s*([KMG]?)\s*$/iD',$v,$m))return null;$n=(int)$m[1];$f=match(strtoupper($m[2])){'K'=>1024,'M'=>1048576,'G'=>1073741824,default=>1};return $n>intdiv(PHP_INT_MAX,$f)?null:$n*$f;};
  $upload=$quantity((string)ini_get('upload_max_filesize'));$post=$quantity((string)ini_get('post_max_size'));$max=34603008;
  $issues=[];if(PHP_VERSION_ID<80300||PHP_VERSION_ID>=90000||PHP_INT_SIZE!==8)$issues[]='php';
  foreach(['pdo_mysql','sodium','session','fileinfo','gd','mbstring','openssl','zip'] as $x)if(!extension_loaded($x))$issues[]=$x;
  foreach(['crypto_aead_xchacha20poly1305_ietf_encrypt','crypto_aead_xchacha20poly1305_ietf_decrypt','crypto_sign_verify_detached','crypto_secretbox_open','crypto_pwhash','crypto_secretstream_xchacha20poly1305_init_push','crypto_secretstream_xchacha20poly1305_init_pull','crypto_secretstream_xchacha20poly1305_push','crypto_secretstream_xchacha20poly1305_pull','memzero'] as $f)if(!function_exists('sodium_'.$f)){$issues[]='sodium_functions';break;}
  if(!in_array('argon2id',password_algos(),true))$issues[]='argon2id';
  if(!filter_var(ini_get('file_uploads'),FILTER_VALIDATE_BOOLEAN)||(int)ini_get('max_file_uploads')<1)$issues[]='file_uploads';
  if($upload===null||$post===null)$issues[]='upload_limits_unknown';else{$max=min($max,$upload<=0?$max:$upload,$post<=0?$max:max(0,$post-65536));if($max<1)$issues[]='upload_limits';}
  // Check both PHP's configured upload directory and its normal fallback.
  // Never publish filesystem paths or write test files. Actual UPLOAD_ERR remains authoritative.
  $configured=trim((string)ini_get('upload_tmp_dir'));$system=function_exists('sys_get_temp_dir')?sys_get_temp_dir():null;
  $writable=static function(?string $p):?bool{if($p===null||$p===''||!function_exists('is_dir')||!function_exists('is_writable'))return null;return @is_dir($p)&&@is_writable($p);};
  $primary=$writable($configured);$fallback=$writable($system);$tmp=null;
  if($primary===true){$tempStatus='configured';$tmp=$configured;}elseif($fallback===true){$tempStatus=$configured===''?'system':'fallback';$tmp=$system;}elseif(($configured===''||$primary===false)&&$fallback===false){$tempStatus='unavailable';$issues[]='upload_tmp';}else $tempStatus='unknown';
  $free=$tmp!==null&&function_exists('disk_free_space')?@disk_free_space($tmp):false;
  return ['php'=>PHP_VERSION,'max_archive_bytes'=>$max,'issues'=>$issues,'temp_status'=>$tempStatus,'temp_warning'=>in_array($tempStatus,['fallback','unknown','unavailable'],true)||($free!==false&&$free<1),'input_seconds'=>(int)ini_get('max_input_time')];
 }
 private static function routineStatus(string $root,Slots $slots,FixedGate $gate,string $csrf):array{
  $s=$slots->state();$r=self::routineJob($root);$status=$gate->status();$j=(new MigrationJournal($root))->state();$cfg=self::routineConfig($root,$s,($_SERVER['REQUEST_METHOD']??'')==='POST');$result='ready';
  $progress=self::routineProgress($root,$slots,$s,$r,$j,$cfg);
  if($j!==null)$result=$progress['state']??'recovery_required';
  elseif($s['phase']==='recovery_required'||!$status['current_files_verified'])$result='recovery_required';
  elseif($s['phase']!=='ready')$result=$progress['state']??(($r!==null&&$s['candidate']===$r['release']&&$s['high_water']===$r['sequence'])?'recovery_required':'external_pending');
  elseif($r!==null&&$s['current']===$r['release']&&$s['sequence']===$r['sequence'])$result='complete';
  elseif($r!==null&&$s['current']===$r['from'])$result='not_applied';
  // A verified directory is not an active application while the migration/probe fence is closed.
  $available=$result!=='recovery_required'&&$j===null&&in_array($s['phase'],['ready','staged'],true)&&$status['current_files_verified'];
  $target=$status['candidate_identity'];if($target===null&&$progress!==null&&$progress['state']==='migration_publish')$target=$slots->displayIdentity($r['release'],$j['to']);
  $view=['csrf'=>$csrf,'state'=>$result,'phase'=>$progress['phase']??$result,'current'=>$status['current_identity'],'current_release'=>$s['current'],'candidate'=>$target,'application_available'=>$available,'mode'=>$progress['mode']??null,'migration_done'=>$progress['migration_done']??0,'migration_total'=>$progress['migration_total']??0,'can_cancel'=>$progress['can_cancel']??false,'job'=>$r===null?null:['id'=>$r['id'],'from'=>$r['from'],'release'=>$r['release'],'started_at'=>$r['started_at']],'recovery_recorded'=>$status['recovery_recorded'],'can_select'=>in_array($result,['ready','complete','not_applied'],true),'environment'=>self::routineEnvironment()];
  return self::chainView($root,$slots,$s,$j,$cfg,$r,$progress,$view);
 }
 private static function chainPosition(array $chain,array $s,?array $j,array $cfg):array{
  $fp=$s['phase']==='ready'&&$j===null?MigrationJournal::fingerprint(self::routineDb($cfg)):null;
  return CumulativeRun::position($chain,$s,$j,$fp);
 }
 private static function chainView(string $root,Slots $slots,array $s,?array $j,array $cfg,?array $child,?array $progress,array $view):array{
  $chain=CumulativeRun::read($root);if($chain===null)return $view;
  if($chain['outcome']==='cancelled'&&$s['phase']==='ready'&&$j===null&&$s['current']===$chain['origin']['current']&&$s['schema']===$chain['origin']['schema']){$view['state']=$view['phase']='not_applied';$view['can_select']=true;$view['can_cancel']=false;return $view;}
  if($chain['outcome']!==null)return $view;
  $verifiedAvailable=$view['application_available'];$view['application_available']=false;
  $pos=self::chainPosition($chain,$s,$j,$cfg);$kind=$pos['kind'];$i=$pos['index'];$n=count($chain['route']);
  $view['job']=['id'=>$chain['id'],'from'=>$chain['origin']['current'],'release'=>$chain['target']['release'],'started_at'=>$chain['started_at']];$view['chain_total']=$n;$view['chain_done']=$i??0;$view['can_select']=false;
  if(isset($chain['control']))$view['chain_total']++;
  $first=$chain['control_first']??false;
  if($first){
   $phase=CumulativeRun::controlPhase($root,$chain);
   if($phase==='complete')$view['chain_done']++;
   elseif($kind!=='boundary'||$i!==0||!$verifiedAvailable||$phase==='blocked'){$view['state']=$view['phase']='recovery_required';$view['can_cancel']=false;return $view;}
   else{if($phase!=='control-stage'||$chain['recovery']!==null)CumulativeRun::checkPin($chain);$view['state']=$phase==='control-probe'?'probing':'staged';$view['phase']=$phase;$view['mode']='code-only';$view['can_cancel']=false;$view['migration_done']=$view['migration_total']=0;return $view;}
  }
  if(!$first&&$kind==='complete'&&$verifiedAvailable&&isset($chain['control'])){
   CumulativeRun::checkPin($chain);$phase=CumulativeRun::controlPhase($root,$chain);
   if($phase==='blocked'){$view['state']=$view['phase']='recovery_required';$view['can_cancel']=false;return $view;}
   if($phase!=='complete'){$view['state']=$phase==='control-probe'?'probing':'staged';$view['phase']=$phase;$view['mode']='code-only';$view['can_cancel']=false;$view['migration_done']=$view['migration_total']=0;return $view;}
  }
  if($kind==='complete'&&$verifiedAvailable){
   CumulativeRun::checkPin($chain);CumulativeRun::finish($root,$chain,'complete');$view['application_available']=true;$view['state']=$view['phase']='complete';$view['can_cancel']=false;$view['can_select']=true;return $view;
  }
  if($kind==='boundary'&&$verifiedAvailable){
   if($i>0)CumulativeRun::checkPin($chain);$e=$chain['route'][$i];$view['state']='staged';$view['phase']='chain-stage-'.$i;$view['mode']=$e['schema']===$e['source_schema']?'code-only':'migration';$view['can_cancel']=!$first&&$i===0;$view['migration_done']=0;$view['migration_total']=0;return $view;
  }
  if($kind==='child'&&$progress!==null&&$child===CumulativeRun::childReceipt($chain,$chain['route'][$i])){
   $view['phase']='chain-'.$i.'-'.$progress['phase'];$view['can_cancel']=!$first&&$i===0&&$progress['can_cancel'];return $view;
  }
  // A crash after a confirmed rollback can be observed without restaging a
  // consumed sequence. A later-child rollback is not full-chain success.
  if(!$first&&$kind==='blocked'&&$j===null&&$s['phase']==='ready'&&($child['rollback_pending']??false)===true&&$s['current']===$chain['origin']['current']&&$s['schema']===$chain['origin']['schema']&&$s['sequence']===$chain['origin']['sequence']&&$s['high_water']===$chain['route'][0]['sequence']&&array_diff_key($child,['rollback_pending'=>true])===CumulativeRun::childReceipt($chain,$chain['route'][0])){
   if($verifiedAvailable){CumulativeRun::finish($root,$chain,'cancelled');$view['application_available']=true;$view['state']=$view['phase']='not_applied';$view['can_cancel']=false;$view['can_select']=true;return $view;}
  }
  $view['state']=$view['phase']='recovery_required';$view['application_available']=false;$view['can_cancel']=false;return $view;
 }
 private static function validateRoute(string $root,Slots $slots,string $archive,array $s,array $cfg,array $route,bool $transportOnly=false):array{
  $p=self::routineDb($cfg);
  // First child gets the exact existing live inspection. All subsequent
  // members receive full byte/PHP/plan preflight against projected identity,
  // with additive schema contract checked against the preceding signed schema.
  $first=$transportOnly?null:CumulativeRun::withMember($archive,$route[0],fn($path)=>self::routineInspect($root,$slots,$path));
  if($transportOnly)self::routineSource($root,$slots,$s);
  $current=file_get_contents($slots->activeCore().'/schema.sql');$projected=$s;$last=null;
  foreach($route as $e){
   $v=CumulativeRun::withMember($archive,$e,fn($path)=>$slots->inspectPlanned($path,$projected,$transportOnly));$m=$v['manifest'];
   if($v['manifest_sha256']!==$e['manifest_sha256']||!is_string($m['product_version']??null)||!is_string($m['build_id']??null))throw new RuntimeException('routine incompatible');
   if($m['mode']==='migration'&&!$transportOnly){$plan=(new MigrationJournal($root))->validatePlan($m['plan'],base64_decode($m['plan_sig'],true),$m['source_schema'],$m['schema']);if(defined(MigrationJournal::class.'::EVOLUTION_FORMAT')&&$plan['format']===MigrationJournal::EVOLUTION_FORMAT)\SoknaEvents\Install\Installer::assertEvolutionMigration($current,$v['schema'],$p,$plan['steps']);else \SoknaEvents\Install\Installer::assertAdditiveMigration($current,$v['schema'],$p,$plan['steps']);}
   elseif($m['mode']==='code-only'&&$v['schema']!==$current)throw new RuntimeException('routine incompatible');
   if($first===null)$first=['from'=>$m['from'],'sequence'=>$m['sequence'],'schema'=>$m['schema'],'components'=>true,'routine_abi'=>true,'migration_abi'=>$m['mode']==='migration'];
   $current=$v['schema'];$last=$m;$projected['current']=$e['release'];$projected['schema']=$e['schema'];$projected['sequence']=$projected['high_water']=$e['sequence'];
  }
  return [$first,$last];
 }
 private static function chainPreview(string $root,Slots $slots,string $archive,array $s,array $cfg):array{
  $opened=CumulativeBundle::open($archive,CumulativeRun::publicKey($root));$p=self::routineDb($cfg);$origin=CumulativeRun::origin($s,MigrationJournal::fingerprint($p));$route=CumulativeBundle::route($opened['manifest'],$origin,$origin['fingerprint']);if(!$route)throw new RuntimeException('routine incompatible');
  $first=$opened['manifest']['format']===CumulativeBundle::PRE_CONTROL_FORMAT;
  if($first&&(!defined(ControlAnchor::class.'::COMBINED_PRE_CONTROL_ABI')||ControlAnchor::COMBINED_PRE_CONTROL_ABI!==1))throw new RuntimeException('routine incompatible');
  [$preview,$last]=self::validateRoute($root,$slots,$archive,$s,$cfg,$route,$first);
  $target=$opened['manifest']['target'];$control=$opened['manifest']['control']??null;$checkpoint=CumulativeRun::controlCheckpoint($origin,$target,$route,$first);$controlOrigin=$control===null?null:CumulativeRun::controlOrigin($root,$control,$checkpoint,$checkpoint['fingerprint']);if($first)$preview['control_first']=true;$preview['release']=CumulativeRun::confirmation($origin,$route,$target,$control,$controlOrigin);$preview['archive_sha256']=$opened['archive_sha256'];$preview['identity']=['product_version'=>$last['product_version'],'build_id'=>$last['build_id']];$preview['chain_total']=count($route)+($control!==null?1:0);$preview['control_included']=$control!==null;$preview['target_release']=$target['release'];$preview['mode']=count(array_filter($route,fn($e)=>$e['schema']!==$e['source_schema']))?'migration':'code-only';
  return [$preview,$opened,$origin,$route,$controlOrigin];
 }
 /** Called by the immutable anchor during the admitted candidate probe, before
  * publishing the control or executing any product migration. The old control
  * has verified signatures/transport; the new control now verifies full semantics. */
 public static function verifyControlFirst(string $root,array $chain):void{
  if(($chain['control_first']??false)!==true||$chain['outcome']!==null||CumulativeRun::read($root)!==$chain)throw new RuntimeException('routine changed');
  CumulativeRun::checkPin($chain);$slots=new Slots($root);$s=$slots->state();$cfg=self::routineConfig($root,$s,true);$p=self::routineDb($cfg);
  if(CumulativeRun::origin($s,MigrationJournal::fingerprint($p))!==$chain['origin'])throw new RuntimeException('routine changed');
  self::validateRoute($root,$slots,$chain['archive'],$s,$cfg,$chain['route']);
 }
 private static function routineSource(string $root,Slots $slots,array $s):array{
  $parts=$slots->components($s['current'],$s['schema']);if(!$parts||!preg_match('/^ public const ROUTINE_ABI=1;$/m',file_get_contents($parts['engine'].'/Control.php')))throw new RuntimeException('routine unavailable');
  // Preflight is read-only and runs only in the inspect/start request. Never load the
  // current runtime in a request that probes the candidate.
  $core=$slots->activeCore();require_once $core.'/TransactionCore.php';require_once $core.'/Installer.php';require_once $core.'/Maintenance.php';
  $cfg=(new \SoknaEvents\Install\Installer($root))->readPrivate('config.json');
  if(PHP_VERSION_ID<80300||in_array(false,\SoknaEvents\Install\Installer::requirements(),true))throw new RuntimeException('routine requirements');
  \SoknaEvents\Install\Installer::installedConnection($cfg,$core.'/schema.sql');
  \SoknaEvents\Recovery\Maintenance::privateDir($root.'/backups');\SoknaEvents\Recovery\Maintenance::privateDir($root.'/releases');
  return [$cfg,$parts];
 }
 private static function routineInspect(string $root,Slots $slots,string $archive,bool $resumeOrphan=false):array{
  [$cfg,$parts]=self::routineSource($root,$slots,$slots->state());
  $r=$slots->inspect($archive,static function(array $m,string $target)use($root,$cfg,$parts):array{
   if(!preg_match('/^ public const ROUTINE_MIGRATION_ABI=1;$/m',file_get_contents($parts['engine'].'/Control.php')))throw new RuntimeException('routine incompatible');
   if(!defined('SOKNA_FIXED_CONTROL'))define('SOKNA_FIXED_CONTROL',__DIR__);
   require_once $parts['engine'].'/MigrationControl.php';return (new MigrationControl($root))->inspect($cfg,$m,$target);
  },$resumeOrphan);
  if(!$r['components']||!$r['routine_abi']||!is_string($r['identity']['product_version']??null)||!is_string($r['identity']['build_id']??null)||($r['mode']==='migration'&&(!$r['migration_abi']||$r['migration']===null)))throw new RuntimeException('routine incompatible');
  return $r;
 }
 private static function pinChain(string $root,Slots $slots,array $cfg,array $chain):array{
  $core=$slots->activeCore();require_once $core.'/TransactionCore.php';require_once $core.'/Installer.php';require_once $core.'/BackupWorker.php';[$pdo]=\SoknaEvents\Install\Installer::installedConnection($cfg,$core.'/schema.sql');$point=\SoknaEvents\Recovery\BackupWorker::recoveryPoint($pdo,$root,$cfg);CumulativeRun::pin($root,$chain,$point['receipt']);return CumulativeRun::read($root);
 }
 private static function routine(string $root,string $action,?string $archive,Slots $slots,FixedGate $gate,?ControlAnchor $anchor):array{
  $lock=Slots::runtimeLock($root,true);
  try{return Slots::withMaintenanceLock($root,$lock,function()use($root,$action,$archive,$slots,$gate,$lock,$anchor){
   $s=$slots->state();$independent=defined('SOKNA_INDEPENDENT_ROUTINE')&&SOKNA_INDEPENDENT_ROUTINE===1;
   if($independent){if($anchor===null||!method_exists($anchor,'rescueCsrf')||!is_string($csrf=$anchor->rescueCsrf())||in_array($action,['routine-login-challenge','routine-login'],true))throw new RuntimeException('unauthorized');self::routineConfig($root,$s,$action!=='routine-status');}
   else{if(in_array($action,['routine-login-challenge','routine-login'],true))return self::routineReauth($root,$action,$slots,$gate,$s);$csrf=self::routineSession($root,$s,$action!=='routine-status');}
   $j=(new MigrationJournal($root))->state();
   if($action==='routine-status')return ['routine'=>self::routineStatus($root,$slots,$gate,$csrf)];
   $chain=CumulativeRun::read($root);
   if($action==='routine-inspect'||$action==='routine-start'){
    if($j!==null)throw new RuntimeException('database recovery required');
    $single=defined('SOKNA_ROUTINE_SINGLE_UPLOAD')&&SOKNA_ROUTINE_SINGLE_UPLOAD===1;
    if($archive===null){if(!$single||$action!=='routine-start'||!is_string($_POST['archive_sha256']??null))throw new RuntimeException('archive required');$archive=CumulativeRun::previewPath($root,$_POST['archive_sha256'],$csrf);}
    if($chain!==null&&$chain['outcome']===null){$oldView=self::routineStatus($root,$slots,$gate,$csrf);if(!in_array($oldView['state'],['complete','not_applied'],true))throw new RuntimeException('pending update');if($action==='routine-start')CumulativeRun::finish($root,$chain,$oldView['state']==='complete'?'complete':'cancelled');}
    $bundle=CumulativeRun::isBundle($archive);$cfg=self::routineConfig($root,$s,true);
    if($bundle){[$preview,$opened,$origin,$route,$controlOrigin]=self::chainPreview($root,$slots,$archive,$s,$cfg);}else{$preview=self::routineInspect($root,$slots,$archive);}
    if($action==='routine-inspect'){if($single){CumulativeRun::rememberPreview($root,$archive,$preview['archive_sha256'],$csrf);$preview['upload_stored']=true;}return ['routine'=>self::routineStatus($root,$slots,$gate,$csrf)+['preview'=>$preview]];}
    if(($_POST['confirmed']??null)!=='yes'||($_POST['archive_sha256']??null)!==$preview['archive_sha256']||($_POST['release']??null)!==$preview['release'])throw new RuntimeException('routine confirmation');
    if($bundle){CumulativeRun::create($root,$archive,$opened,$origin,$route,$controlOrigin);if($single)CumulativeRun::forgetPreview($root);return ['routine'=>self::routineStatus($root,$slots,$gate,$csrf)];}
    CumulativeRun::retire($root);$r=['id'=>bin2hex(random_bytes(16)),'from'=>$preview['from'],'release'=>$preview['release'],'sequence'=>$preview['sequence'],'manifest_sha256'=>$preview['manifest_sha256'],'archive_sha256'=>$preview['archive_sha256'],'started_at'=>time()];self::routineSave($root,$r);
    $slots->stage($archive);if($single)CumulativeRun::forgetPreview($root);return ['routine'=>self::routineStatus($root,$slots,$gate,$csrf)];
   }
   if(!in_array($action,['routine-next','routine-cancel'],true))throw new RuntimeException('invalid action');
   $r=self::routineJob($root);$cfg=self::routineConfig($root,$s,true);$progress=self::routineProgress($root,$slots,$s,$r,$j,$cfg);$activeChain=$chain!==null&&$chain['outcome']===null;$chainIndex=null;
   if($activeChain){
    $pos=self::chainPosition($chain,$s,$j,$cfg);$chainIndex=$pos['index'];$view=self::routineStatus($root,$slots,$gate,$csrf);
    if($view['state']==='recovery_required'||in_array($view['state'],['complete','not_applied'],true)||($_POST['job']??null)!==$chain['id']||($_POST['phase']??null)!==$view['phase'])throw new RuntimeException('routine changed');
    $first=$chain['control_first']??false;
    if(isset($chain['control'])&&((!$first&&$pos['kind']==='complete')||($first&&$pos['kind']==='boundary'&&$chainIndex===0&&str_starts_with($view['phase'],'control-')))){
     if($action!=='routine-next'||$anchor===null)throw new RuntimeException('database recovery required');
     if($first&&$chain['recovery']===null){if($view['phase']!=='control-stage')throw new RuntimeException('cumulative receipt');$chain=self::pinChain($root,$slots,$cfg,$chain);}
     CumulativeRun::checkPin($chain);$phase=CumulativeRun::controlPhase($root,$chain);if($phase!==$view['phase'])throw new RuntimeException('routine changed');
     $anchor->advanceCombined($chain,$phase,$lock);return ['routine'=>self::routineStatus($root,$slots,$gate,$csrf)];
    }
    if($pos['kind']==='boundary'){
     if($action==='routine-cancel'){if($first||$chainIndex!==0)throw new RuntimeException('database recovery required');CumulativeRun::finish($root,$chain,'cancelled');return ['routine'=>self::routineStatus($root,$slots,$gate,$csrf)];}
     if($chain['recovery']===null){
      if($chainIndex!==0)throw new RuntimeException('cumulative receipt');$chain=self::pinChain($root,$slots,$cfg,$chain);
     }
     CumulativeRun::checkPin($chain);$e=$chain['route'][$chainIndex];
     CumulativeRun::withMember($chain['archive'],$e,function($path)use($root,$slots,$chain,$e){
      $preview=self::routineInspect($root,$slots,$path,true);if($preview['archive_sha256']!==$e['sha256']||$preview['manifest_sha256']!==$e['manifest_sha256'])throw new RuntimeException('routine changed');
      self::routineSave($root,CumulativeRun::childReceipt($chain,$e));$slots->stage($path,true);
     });return ['routine'=>self::routineStatus($root,$slots,$gate,$csrf)];
    }
    if($pos['kind']!=='child'||$progress===null||$r!==CumulativeRun::childReceipt($chain,$chain['route'][$chainIndex]))throw new RuntimeException('routine changed');
    if($action==='routine-cancel'&&($first||$chainIndex!==0||!$view['can_cancel']))throw new RuntimeException('database recovery required');
    if($action==='routine-next'){
     CumulativeRun::checkPin($chain);
    }
   }elseif($progress===null||($_POST['job']??null)!==$r['id']||($_POST['phase']??null)!==$progress['phase'])throw new RuntimeException('routine changed');
   if($action==='routine-cancel'){if(!$progress['can_cancel'])throw new RuntimeException('database recovery required');$r['rollback_pending']=true;self::routineSave($root,$r);try{$slots->rollback();if($activeChain)CumulativeRun::finish($root,$chain,'cancelled');}catch(\Throwable){return ['routine'=>self::routineStatus($root,$slots,$gate,$csrf)+['operation_error'=>'rollback_failed']];}return ['routine'=>self::routineStatus($root,$slots,$gate,$csrf)];}
   try{
    $step=match($progress['state']){'staged'=>'prepare','probing','migration_publish'=>'probe','migrating'=>'migrate',default=>throw new RuntimeException('routine changed')};
    $id=$step==='prepare'?$s['current']:$r['release'];$schema=$step==='prepare'?$s['schema']:$slots->candidateManifest($id)['schema'];
    $parts=$slots->components($id,$schema);if(!$parts)throw new RuntimeException('routine incompatible');$engine=$parts['engine'];
    if(!defined('SOKNA_FIXED_CONTROL'))define('SOKNA_FIXED_CONTROL',__DIR__);
    require_once $engine.'/Control.php';if(!defined(Control::class.'::ROUTINE_ABI')||Control::ROUTINE_ABI!==1||!method_exists(Control::class,'executeLocked')||(new \ReflectionClass(Control::class))->getFileName()!==$engine.'/Control.php'||($progress['mode']==='migration'&&(!defined(Control::class.'::ROUTINE_MIGRATION_ABI')||Control::ROUTINE_MIGRATION_ABI!==1)))throw new RuntimeException('routine incompatible');
    (new Control($root))->executeLocked($step,null,$lock);
   }catch(\Throwable $e){
    // After any DDL intent the existing migration journal is the forward fence.
    // Never call code rollback or silently retry an ambiguous DDL/publication.
    $now=$slots->state();$after=(new MigrationJournal($root))->state();
    if($after!==null)return ['routine'=>self::routineStatus($root,$slots,$gate,$csrf)+['operation_error'=>'step_failed']];
    $next=self::routineProgress($root,$slots,$now,$r,null,$cfg);
    if($next!==null){$r['rollback_pending']=true;self::routineSave($root,$r);try{$slots->rollback();}catch(\Throwable){return ['routine'=>self::routineStatus($root,$slots,$gate,$csrf)+['operation_error'=>'rollback_failed']];}}
    elseif($now['phase']!=='ready'||$now['current']!==$r['release'])throw new RuntimeException('database recovery required');
    return ['routine'=>self::routineStatus($root,$slots,$gate,$csrf)+['operation_error'=>'step_failed']];
   }
   if($activeChain){$now=$slots->state();$after=(new MigrationJournal($root))->state();$chain=CumulativeRun::read($root);if(!isset($chain['control'])&&self::chainPosition($chain,$now,$after,$cfg)['kind']==='complete'){CumulativeRun::checkPin($chain);CumulativeRun::finish($root,$chain,'complete');}}
   return ['routine'=>self::routineStatus($root,$slots,$gate,$csrf)];
  });}finally{flock($lock,LOCK_UN);fclose($lock);}
 }
 /** Stable gateway renders this page from the currently verified control slot. */
 public static function routinePage(string $nonce,string $back,bool $independent=false):string{
  return str_replace(['__NONCE__','__BACK__','__BRIDGE_SHA__','__LEGACY_BRIDGE__','__INDEPENDENT__','__ENDPOINT__','__PAGE_TITLE__','__SELECT_HINT__','__INDEPENDENT_LINKS__'],[htmlspecialchars($nonce,ENT_QUOTES,'UTF-8'),htmlspecialchars($back,ENT_QUOTES,'UTF-8'),hash('sha256',self::rescueGatewaySource()),defined(ControlAnchor::class.'::FORMAT')&&ControlAnchor::FORMAT==='sokna-events-control-release-v3'?' hidden':'',$independent?'true':'false',$independent?'update.php':'routine-update.php',$independent?'نگهداری مستقل':'به‌روزرسانی سامانه',$independent?'فایل ZIP معتبر را انتخاب و نصب را تأیید کنید. احراز هویت مستقل فقط برای همین نشست است.':'فایل ZIP به‌روزرسانی را انتخاب و نصب را تأیید کنید. بررسی امضا، سازگاری و مراحل فنی خودکار است؛ کلید نگهداری برای به‌روزرسانی عادی لازم نیست.',$independent?'<section class="card" aria-label="کارهای مستقل"><div class="actions"><a href="emergency.php">دریافت پشتیبان</a><a href="update.php?rescue=1">تعمیر و بازیابی تخصصی</a></div><div class="actions" id="independent-actions" hidden><form id="independent-report" method="post" action="update.php"><input type="hidden" name="action" value="report"><input type="hidden" name="csrf"><button type="submit" class="secondary" disabled>دریافت گزارش پشتیبانی</button></form><form id="independent-exit" method="post" action="update.php"><input type="hidden" name="action" value="logout"><input type="hidden" name="csrf"><button type="submit" class="secondary" disabled>خروج از نشست مستقل</button></form></div><p id="independent-actions-note" class="muted" role="status" hidden></p></section>':''],<<<'HTML'
<!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>به‌روزرسانی سامانه | سکنا</title><style nonce="__NONCE__">
/* Same neutral/teal palette as the product. No dependency on an application asset while paused. */
:root{color-scheme:light;--bg:#f5f7f6;--surface:#fff;--text:#17312e;--muted:#4e625e;--line:#dfe6e3;--brand:#0f6b66;--brand-soft:#eaf6f4;--success:#2f715b;--success-soft:#e4f1eb;--danger:#a63f36;--danger-soft:#fae9e7;--warn:#955f16;--warn-soft:#fbf0dc;--focus:#0f6b66}*{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--text);font:15px/1.75 Vazirmatn,"Noto Sans Arabic",Tahoma,"Segoe UI",system-ui,Arial,sans-serif}main{max-width:680px;margin:auto;padding:20px 16px 32px}header{display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;margin-bottom:16px}.wordmark{font-weight:bold;color:#063f3c;letter-spacing:-.3px}a{color:var(--brand);text-underline-offset:4px}h1{font-size:clamp(22px,5vw,28px);margin:0 0 10px;line-height:1.55}h2{font-size:17px;margin:0 0 8px}p{margin:0 0 10px}.muted{color:var(--muted);font-size:14px}.card{background:var(--surface);border:1px solid var(--line);border-radius:14px;padding:18px;margin:12px 0}.card>p:last-child{margin-bottom:0}.versions{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:16px;margin:0 0 14px;padding-bottom:14px;border-bottom:1px solid var(--line)}.versions.single{grid-template-columns:minmax(0,1fr)}.versions div{min-width:0}.version{font-size:23px;font-weight:bold;overflow-wrap:anywhere;display:block;text-align:right;line-height:1.5;font-variant-numeric:tabular-nums}.target{border-inline-start:1px solid var(--line);padding-inline-start:16px;color:#063f3c}.state-tag{display:inline-flex;font-size:13px;font-weight:bold;padding:2px 9px;border-radius:20px;background:var(--brand-soft);color:#063f3c;margin-bottom:8px}.state-tag[data-tone=good]{color:var(--success);background:var(--success-soft)}.state-tag[data-tone=warn]{color:var(--warn);background:var(--warn-soft)}.state-tag[data-tone=bad]{color:var(--danger);background:var(--danger-soft)}#status{margin:0}button,input{font:inherit}#login-form label{display:block;margin:8px 0 4px}#login-form input{display:block;width:100%;border:1px solid #cbd7d3;border-radius:8px;padding:8px 10px;min-height:44px;background:white;color:var(--text)}#login-form button{margin-top:12px}#bridge-form{margin:8px 0 12px}#bridge-form label{display:block;margin:8px 0 4px}#bridge-key{display:block;width:100%;border:1px solid #cbd7d3;border-radius:8px;padding:8px 10px;min-height:44px;background:white;color:var(--text);margin-bottom:8px}#bridge-message{overflow-wrap:anywhere;margin-top:8px}button,.primary-link{display:inline-flex;align-items:center;justify-content:center;border:1px solid var(--brand);border-radius:8px;padding:9px 16px;min-height:44px;background:var(--brand);color:white;font-weight:bold;cursor:pointer;text-decoration:none}button.secondary{color:var(--brand);background:#fff;border-color:#cbd7d3}button:disabled,input:disabled{opacity:.55;cursor:not-allowed}button:focus-visible,input:focus-visible,a:focus-visible,summary:focus-visible,#status-title:focus-visible{outline:2px solid var(--focus);outline-offset:3px}.file-picker{position:relative;display:flex;align-items:center;gap:10px;flex-wrap:wrap;margin:10px 0}.file-picker input{position:absolute;inline-size:1px;block-size:1px;opacity:0;inset-inline-start:0}.file-picker label{display:inline-flex;align-items:center;min-height:44px;padding:8px 14px;border:1px solid #cbd7d3;border-radius:8px;color:#063f3c;background:var(--brand-soft);cursor:pointer;font-weight:bold}.file-picker input:focus-visible+label{outline:2px solid var(--focus);outline-offset:3px}.file-picker input:disabled+label{opacity:.55;cursor:not-allowed}#archive-name{overflow-wrap:anywhere;min-width:0;max-width:100%}#refresh,#another{border-color:transparent;padding-inline:0;text-decoration:underline;text-underline-offset:4px;background:transparent;color:var(--brand)}#refresh{margin-top:4px}.steps{list-style:none;padding:0;margin:6px 0 12px}.steps li{display:grid;grid-template-columns:28px 1fr;align-items:start;gap:9px;min-height:38px;padding:5px 0;color:var(--muted)}.steps li::before{content:attr(data-number);font-weight:bold;text-align:center;line-height:26px;width:26px;height:26px;border-radius:50%;border:1px solid #cbd7d3;background:#fff}.steps li[data-step=done]{color:var(--success)}.steps li[data-step=done]::before{content:'✓';background:var(--success-soft);border-color:var(--success-soft)}.steps li[data-step=active]{color:#063f3c;font-weight:bold}.steps li[data-step=active]::before{color:#fff;background:var(--brand);border-color:var(--brand)}.step-state{display:block;font-size:12px;font-weight:normal}.error{color:var(--danger);background:var(--danger-soft);padding:9px 11px;border-radius:8px;margin:10px 0 0}.actions{display:flex;gap:10px;flex-wrap:wrap;margin-top:12px;align-items:center}.actions:empty{display:none}summary{cursor:pointer;color:var(--muted);min-height:44px;display:list-item;padding:8px 0}[hidden]{display:none!important}.note{border-inline-start:3px solid #e7b95f;padding:6px 10px;background:var(--warn-soft);color:#63420f;border-radius:4px;font-size:14px}small{font-size:13px}.emergency{margin-top:10px;padding-inline:3px}.emergency[open]{border-top:1px solid var(--line)}.emergency p{margin-bottom:7px}.emergency a{display:inline-block;min-height:44px;padding:9px 0}.result-detail{margin-top:10px;color:var(--muted);font-size:14px}@media(max-width:400px){main{padding:16px 12px 24px}.card{padding:14px;margin:10px 0}.versions{gap:10px}.target{padding-inline-start:10px}.version{font-size:21px}.actions .primary-link,.actions #start{flex:1 1 100%}header{margin-bottom:12px}} </style></head>
<body><main><header><span class="wordmark">سکنا · رویدادها</span><a id="top-back" href="__BACK__" hidden>نگهداری سامانه</a></header><h1>__PAGE_TITLE__</h1>__INDEPENDENT_LINKS__
<section class="card" aria-labelledby="status-title"><div class="versions single" id="versions" aria-label="نسخه‌ها" hidden><div><small id="current-label">نسخه فعال</small><b class="version" id="current" dir="ltr">—</b></div><div class="target" id="target-wrap" hidden><small>نسخه مقصد</small><b class="version" id="target" dir="ltr">—</b></div></div><details id="routine-technical" hidden><summary>جزئیات فنی نسخه و کنترل</summary><p class="muted" id="current-release" dir="ltr" hidden></p><p class="muted" id="control-version" hidden></p></details><span class="state-tag" id="state-tag" data-tone="neutral" aria-hidden="true">در حال بررسی</span><h2 id="status-title" tabindex="-1" hidden>نتیجه به‌روزرسانی</h2><p id="status" role="status" aria-live="polite">در حال دریافت وضعیت…</p><p id="error" role="alert" class="error" hidden></p><div id="result-actions" class="actions" hidden><a class="primary-link" id="return-app" href="__BACK__">بازگشت به برنامه</a><button class="secondary" id="another" type="button">انتخاب بسته دیگر</button></div><button class="secondary" id="refresh" type="button" disabled hidden>بررسی دوباره وضعیت</button></section>
<section class="card" id="reauth" hidden aria-labelledby="reauth-title"><h2 id="reauth-title">ورود دوباره مدیر</h2><p class="muted">با حساب مدیر وارد شوید تا همان عملیات ادامه یابد. بسته را دوباره بارگذاری نکنید.</p><form id="login-form"><label for="login-user">نام کاربری</label><input id="login-user" autocomplete="username" required maxlength="128"><label for="login-password">رمز عبور</label><input id="login-password" type="password" autocomplete="current-password" required maxlength="1024"><button id="login-button" type="submit" disabled>ورود و بررسی وضعیت</button></form></section>
<section class="card" id="selection" hidden aria-labelledby="selection-title"><h2 id="selection-title">انتخاب بسته به‌روزرسانی</h2><p class="muted" id="selection-hint">__SELECT_HINT__</p><p id="environment" class="note" role="status" hidden></p><div class="file-picker"><input id="archive" type="file" accept=".zip,application/zip" aria-describedby="archive-name environment" disabled><label for="archive">انتخاب فایل ZIP</label><span id="archive-name" class="muted" aria-live="polite">فایلی انتخاب نشده است.</span></div><div id="confirmation" hidden><p id="verified"></p><p id="migration-note" class="note" hidden>این بسته ساختار دیتابیس را تغییر می‌دهد. پس از شروع مهاجرت، بازگشت خودکار به کد قبلی ممکن نیست. پشتیبان مستقل و رمز آن را خارج از هاست نگهداری کنید.</p><p id="code-note" class="note">پیش از فعال‌سازی نقطه بازگشت ساخته می‌شود. در زمان نصب ممکن است برنامه موقتاً در دسترس نباشد. پشتیبان مستقل را خارج از هاست نگهداری کنید.</p><div class="actions"><button id="start" disabled type="button">تأیید و نصب نسخه جدید</button></div></div></section>
<section class="card" id="progress" hidden aria-labelledby="progress-title"><h2 id="progress-title">مراحل نصب</h2><ol class="steps"><li id="step-package" data-number="۱"><div>بررسی بسته و آماده‌سازی <small class="step-state"></small></div></li><li id="step-backup" data-number="۲"><div>ساخت نقطه بازگشت <small class="step-state"></small></div></li><li id="step-migration" data-number="۳" hidden><div>ارتقای ساختار دیتابیس <small class="step-state" id="migration-count"></small></div></li><li id="step-health" data-number="۳"><div>آزمون سلامت و فعال‌سازی <small class="step-state"></small></div></li></ol><p class="muted">در صورت قطع ارتباط، فقط وضعیت ثبت‌شده را دوباره بررسی کنید.</p><div class="actions" id="cancel-actions" hidden><button class="secondary" id="cancel" type="button" hidden>انصراف و بازگشت امن</button></div></section>
<details class="emergency" id="emergency"><summary>بازیابی و نگهداری اضطراری</summary><p class="muted">اگر مسیر عادی در دسترس نیست یا بازگشت تأیید نشده، از ابزار مستقل و کلید نگهداری استفاده کنید. فایل‌ها یا دیتابیس را دستی حذف یا جایگزین نکنید.</p><p><a href="update.php">نگهداری مستقل</a> · <a href="emergency.php">دریافت پشتیبان اضطراری</a></p><details id="historical-bridge"__LEGACY_BRIDGE__><summary>فقط نصب‌های قدیمی: افزودن یک‌باره مسیر دریافت نقطه مقصد</summary><p class="muted">اگر در ابزار اضطراری فعلی گزینه نقطه دقیق پس از مهاجرت وجود دارد، این اقدام لازم نیست. در نصب قدیمی، پس از ارتقای امضاشده کنترل، می‌توانید مسیر مستقل مقصد را اضافه کنید. هیچ فایل موجودی جایگزین نمی‌شود. این اقدام بسته یا دیتابیس را ارتقا نمی‌دهد.</p><form id="bridge-form" autocomplete="off"><label for="bridge-key">کلید مستقل نگهداری همین نصب</label><input id="bridge-key" type="password" dir="ltr" autocomplete="off" required maxlength="64" pattern="[0-9a-f]{64}"><button id="bridge-install" type="submit" class="secondary">افزودن یا تأیید مسیر مستقل مقصد</button></form><p id="bridge-message" role="status" aria-live="polite" hidden></p><p><a id="bridge-open" href="emergency-v2.php">بررسی مسیر مستقل مقصد (در صورت نصب)</a></p></details></details><noscript><p class="error">برای مسیر عادی، JavaScript لازم است. ابزار مستقل نگهداری در دسترس است.</p></noscript></main>
<script nonce="__NONCE__">
'use strict';const $=id=>document.getElementById(id),input=$('archive'),start=$('start'),refresh=$('refresh'),cancel=$('cancel');let state=null,preview=null,file=null,busy=false,timer=null,failures=0,ambiguous=0,paused=false,loginCsrf=null,selectAnother=false,lastTerminal=null;
const text=(id,v)=>$(id).textContent=v,show=(id,v)=>$(id).hidden=!v,err=v=>{text('error',v||'');show('error',!!v)};function clearFile(){file=null;input.value='';text('archive-name','فایلی انتخاب نشده است.');}
const pending=s=>!!s&&['staged','probing','migrating','migration_publish'].includes(s.state),terminal=s=>!!s&&['complete','not_applied'].includes(s.state);
function environmentBlocked(s){return !!s?.environment?.issues?.length;}
function environmentView(s){const e=s?.environment;if(!e){show('environment',false);return;}const messages={php:'نسخه PHP باید ۸٫۳ یا جدیدترِ پشتیبانی‌شده باشد.',file_uploads:'دریافت فایل در PHP غیرفعال است.',upload_limits:'سقف مؤثر دریافت فایل کافی نیست.',upload_limits_unknown:'سقف مؤثر دریافت فایل قابل تشخیص نیست.',upload_tmp:'هیچ‌یک از پوشه‌های موقت PHP برای بارگذاری قابل دسترس و نوشتن نیستند. تنظیمات مسیر موقت همین دامنه باید بررسی شود.',sodium_functions:'توابع ضروری امضای دیجیتال یا رمزنگاری در دسترس نیستند.',argon2id:'Argon2id در دسترس نیست.'};const size=(e.max_archive_bytes/1048576).toLocaleString('fa-IR',{maximumFractionDigits:2});const issues=e.issues.map(x=>messages[x]||'افزونه ضروری '+x+' فعال نیست.');text('environment','PHP '+e.php+' · سقف محافظه‌کارانه بسته: '+size+' مگابایت. '+issues.join(' ')+(e.temp_status==='fallback'?' PHP می‌تواند از پوشه موقت جایگزین استفاده کند.':e.temp_warning&&e.temp_status!=='unavailable'?' مسیر موقت یا فضای آزاد دریافت فایل نیاز به بررسی دارد.':''));show('environment',true);}
function independentActions(){
 if(!__INDEPENDENT__)return;const region=$('independent-actions'),note=$('independent-actions-note'),valid=typeof state?.csrf==='string'&&/^[a-f0-9]{64}$/.test(state.csrf);
 region.hidden=!valid;note.hidden=!valid||!busy&&!pending(state);note.textContent=note.hidden?'':'تا پایان مرحله جاری صبر کنید؛ برای تعمیر تخصصی مسیر مستقل در دسترس است.';
 for(const id of ['independent-report','independent-exit']){const f=$(id);f.elements.csrf.value=valid?state.csrf:'';f.querySelector('button').disabled=!valid||busy||pending(state);}
}
function buttons(){show('routine-technical',!!state&&(!$('current-release').hidden||!$('control-version').hidden));independentActions();refresh.disabled=busy||!!preview;input.disabled=busy||!state?.can_select||environmentBlocked(state)||$('selection').hidden;start.disabled=busy||!preview||!state?.can_select||environmentBlocked(state);cancel.disabled=busy;$('login-button').disabled=busy||!loginCsrf;$('another').disabled=busy;$('bridge-install').disabled=busy||pending(state);$('bridge-key').disabled=busy||pending(state);}
function identity(v){return v?.product_version||'—'}
function tag(label,tone='neutral'){text('state-tag',label);$('state-tag').dataset.tone=tone;}
function step(id,kind,detail){const e=$(id);e.dataset.step=kind;if(kind==='active')e.setAttribute('aria-current','step');else e.removeAttribute('aria-current');e.querySelector('.step-state').textContent=detail||({done:'انجام شد',active:'در انتظار تکمیل',waiting:'در انتظار'}[kind]);}
function versions(s,target){show('versions',!!s&&(!!s.current||!!target));text('current-label',s?.application_available?'نسخه فعال':'آخرین نسخه فایل‌های تأییدشده');text('current',identity(s?.current));text('current-release',s?.current&&typeof s.current_release==='string'?s.current_release:'');show('current-release',!!s?.current&&typeof s.current_release==='string');text('target',identity(target));show('target-wrap',!!target);$('versions').classList.toggle('single',!target);}
function render(s){state=s;show('reauth',false);loginCsrf=null;const p=pending(s),done=terminal(s),recovery=s.state==='recovery_required',select=s.can_select&&(!done||selectAnother),migration=s.mode==='migration'||preview?.mode==='migration';
 if(s.operation_error&&p)paused=true;environmentView(s);const cv=s.control;if(cv){text('control-version','نسل کنترل '+cv.protocol+'، توالی '+cv.sequence+' · '+(cv.verified?'فایل‌های کنترل تأیید شده':'کنترل تأیید نشده'));show('control-version',true);}else show('control-version',false);
 versions(s,s.candidate||preview?.identity||null);show('selection',select&&!p);show('confirmation',!!preview&&select);show('migration-note',preview?.mode==='migration');show('code-note',preview?.mode!=='migration');show('progress',p);show('cancel',p&&s.can_cancel);show('cancel-actions',p&&s.can_cancel);show('result-actions',done&&!selectAnother&&s.application_available);show('top-back',s.application_available&&!done);show('refresh',recovery||s.state==='external_pending'||p&&paused);show('status-title',false);
 show('step-migration',migration);$('step-health').dataset.number=migration?'۴':'۳';step('step-package','done');step('step-backup',s.state==='staged'?'active':'done');step('step-migration',s.state==='migrating'?'active':s.state==='migration_publish'?'done':'waiting',s.state==='migrating'?Number(s.migration_done).toLocaleString('fa-IR')+' از '+Number(s.migration_total).toLocaleString('fa-IR')+' مرحله ثبت شده':null);step('step-health',['probing','migration_publish'].includes(s.state)?'active':'waiting');
 const messages={ready:['آماده','سامانه آماده بررسی بسته است.'],staged:['آماده‌سازی','بسته معتبر آماده شده است؛ نقطه بازگشت ساخته می‌شود.'],probing:['آزمون سلامت','نقطه بازگشت ثبت شده است؛ نسخه جدید در انتظار آزمون سلامت است.'],migrating:['ارتقای دیتابیس','نقطه بازگشت ثبت شده است؛ تغییرات دیتابیس در حال پیشرفت است.'],migration_publish:['آزمون نهایی','تغییر ساختار ثبت شده است؛ سلامت نسخه مقصد و فعال‌سازی بررسی می‌شود.'],complete:['نصب موفق','نسخه جدید فعال شد و بررسی سلامت موفق بود.','good'],not_applied:['نسخه قبلی فعال است','نسخه قبلی فعال است؛ به‌روزرسانی جدید فعال نشده است.','warn'],external_pending:['در انتظار بررسی','عملیات مستقلی در جریان است. از ابزار نگهداری مستقل وضعیت را بررسی کنید.','warn'],recovery_required:['نیاز به بازیابی','وضعیت نسخه فعال یا بازگشت تأیید نشده است. عملیات جدید آغاز نکنید.','bad']};const msg=messages[s.state]||['نامطمئن','وضعیت قابل تشخیص نیست.','warn'];tag(msg[0],msg[2]);text('status',done&&selectAnother?'سامانه آماده بررسی بسته است.':msg[1]+(p&&s.chain_total?' (بخش '+Number((s.chain_done||0)+1).toLocaleString('fa-IR')+' از '+Number(s.chain_total).toLocaleString('fa-IR')+')':''));
 if(recovery){$('emergency').open=true;err('ادامه خودکار و بازگشت کد متوقف است. وضعیت را با ابزار مستقل بررسی کنید.');}else if(p&&paused){err('ادامه خودکار متوقف شده است. وضعیت را بررسی کنید؛ برای ادامه امن دکمه بررسی دوباره را بزنید.');}else if(s.operation_error&&s.state==='not_applied'){err('آزمون نسخه جدید ناموفق بود. بازگشت به نسخه فعال قبلی تأیید شد.');}else if(s.operation_error){err('نتیجه درخواست نیاز به بررسی دوباره دارد.');}else{err('');}
 if((done&&!selectAnother||recovery)&&lastTerminal!==s.state){lastTerminal=s.state;$('status').setAttribute('tabindex','-1');$('status').focus({preventScroll:true});}else if(!done&&!recovery)lastTerminal=null;buttons();}
async function call(action,fields={},archive=null){const opts={cache:'no-store',credentials:'same-origin'};let url=action==='login-challenge'?'__ENDPOINT__?login=1':'__ENDPOINT__?status=1';if(action&&action!=='login-challenge'){url='__ENDPOINT__';const body=new FormData();body.set('action',action);Object.entries(fields).forEach(([k,v])=>body.set(k,v));if(archive)body.set('archive',archive);Object.assign(opts,{method:'POST',headers:{'X-CSRF-Token':action==='login'?loginCsrf:state.csrf},body});}const r=await fetch(url,opts);let data;try{data=await r.json()}catch{const e=Error(r.status===413?'درخواست بارگذاری توسط وب‌سرور به دلیل حجم رد شد.':r.status===408||r.status===504?'مهلت دریافت یا پاسخ پایان یافت؛ وضعیت ارتباط و هاست را بررسی کنید.':r.status===403?'وب‌سرور درخواست را رد کرد؛ تنظیمات امنیتی یا نشست را بررسی کنید.':'پاسخ معتبر از سامانه دریافت نشد (HTTP '+r.status+').');e.code=r.status;throw e;}if(!r.ok||!data.routine){const e=Error(data.message||'وضعیت قابل دریافت نیست.');e.code=r.status;throw e;}return data.routine;}
function schedule(){clearTimeout(timer);if(!paused&&pending(state))timer=setTimeout(advance,900);}
function uncertain(message){state=null;preview=null;clearFile();versions(null,null);show('control-version',false);$('routine-technical').open=false;show('selection',false);show('progress',false);show('result-actions',false);show('top-back',false);show('reauth',false);loginCsrf=null;show('refresh',true);tag('نامطمئن','warn');text('status','وضعیت فعلی هنوز تأیید نشده است.');err(message);}
async function loginRequired(){clearTimeout(timer);if(__INDEPENDENT__){location.replace('update.php');return;}uncertain('');show('reauth',true);tag('ورود مدیر');text('status','برای ادامه، ورود مدیر لازم است.');loginCsrf=null;try{const challenge=await call('login-challenge');loginCsrf=challenge.csrf;err('');$('login-user').focus();}catch(e){err(e.message);$('emergency').open=true;}buttons();}
async function read(){if(busy)return;clearTimeout(timer);busy=true;buttons();try{const s=await call(null);failures=0;preview=null;clearFile();render(s);}catch(e){if(e.code===401||e.code===403){await loginRequired();}else{uncertain(e.message);if(++failures<=8)timer=setTimeout(read,2500);}}finally{busy=false;buttons();if(state)schedule();}}
async function advance(){if(busy||!pending(state))return;const job=state.job?.id,phase=state.phase;if(!job||!phase)return;busy=true;buttons();try{render(await call('next',{job,phase}));failures=0;ambiguous=0;}catch(e){ambiguous++;if(ambiguous>=3||[400,401,403].includes(e.code))paused=true;uncertain('نتیجه آخرین درخواست مشخص نیست؛ ابتدا وضعیت ثبت‌شده بررسی می‌شود.');timer=setTimeout(read,1800);}finally{busy=false;buttons();if(state)schedule();}}
input.addEventListener('change',async()=>{if(busy||!state?.can_select)return;preview=null;file=input.files[0]||null;text('archive-name',file?.name||'فایلی انتخاب نشده است.');show('confirmation',false);err('');versions(state,null);if(!file)return;if(environmentBlocked(state)){err('ابتدا پیش‌نیازهای محیط را برطرف کنید.');clearFile();return;}if(state?.environment&&file.size>state.environment.max_archive_bytes){err('حجم این بسته بیشتر از سقف مؤثر دریافت فایل در هاست است.');clearFile();return;}busy=true;buttons();tag('در حال بررسی');text('status','در حال بررسی امضا، نسخه و فایل‌های بسته…');try{const s=await call('inspect',{},file);preview=s.preview;render(s);tag('بسته تأیید شد','good');text('status','بسته برای نصب آماده است.');text('verified',preview.control_first?'امضا، فایل‌ها و مسیر ارتقا تأیید شد. پیش از فعال‌سازی کنترل و تغییر دیتابیس، پشتیبان مستقل ثبت و قرارداد کامل مهاجرت با کنترل جدید آزموده می‌شود.':preview.mode==='migration'?'امضا، نسخه مبدأ و طرح تغییر ساختار تأیید شد. تعداد مراحل دیتابیس: '+Number(preview.migration.steps).toLocaleString('fa-IR'):'امضا، نسخه مبدأ و بررسی اولیه محیط تأیید شد.');}catch(e){err(e.message);tag('بسته تأیید نشد','bad');text('status','بسته تأیید نشد.');clearFile();}finally{busy=false;buttons();}});
start.addEventListener('click',async()=>{if(busy||!preview||!file)return;paused=false;ambiguous=0;failures=0;busy=true;buttons();tag('در حال آماده‌سازی');text('status','در حال ثبت و آماده‌سازی بسته…');try{const s=await call('start',{confirmed:'yes',archive_sha256:preview.archive_sha256,release:preview.release},preview.upload_stored?null:file);preview=null;clearFile();selectAnother=false;render(s);}catch(e){uncertain('نتیجه آغاز عملیات هنوز تأیید نشده است. وضعیت واقعی دوباره بررسی می‌شود.');timer=setTimeout(read,1800);}finally{busy=false;buttons();if(state)schedule();}});
cancel.addEventListener('click',async()=>{if(busy||!state?.job||!state.can_cancel)return;clearTimeout(timer);busy=true;buttons();try{render(await call('cancel',{job:state.job.id,phase:state.phase}));}catch(e){uncertain('نتیجه انصراف هنوز مشخص نیست. وضعیت دوباره بررسی می‌شود.');timer=setTimeout(read,1800);}finally{busy=false;buttons();}});
$('login-form').addEventListener('submit',async e=>{e.preventDefault();if(busy||!loginCsrf)return;busy=true;buttons();err('');const password=$('login-password');try{const s=await call('login',{username:$('login-user').value,password:password.value});paused=false;ambiguous=0;failures=0;render(s);}catch(e){err(e.message);password.focus();}finally{password.value='';busy=false;buttons();if(state)schedule();}});
// The historical fixed update.php already authenticates this exact explicit
// command. Never retain the key or retry a mutation automatically. An exact
// receipt confirms publication, not that any particular recovery point exists.
$('bridge-form').addEventListener('submit',async e=>{e.preventDefault();if(busy||pending(state))return;const field=$('bridge-key'),key=field.value;field.value='';if(!/^[a-f0-9]{64}$/.test(key)){text('bridge-message','کلید مستقل نگهداری را بررسی کنید.');show('bridge-message',true);field.focus();return;}clearTimeout(timer);busy=true;buttons();text('bridge-message','در حال بررسی کنترل امضاشده و مسیر نصب…');show('bridge-message',true);const body=new FormData();body.set('action','rescue-gateway-install');body.set('recovery_key',key);try{const r=await fetch('update.php',{method:'POST',credentials:'same-origin',cache:'no-store',redirect:'error',body});const page=new DOMParser().parseFromString(await r.text(),'text/html');const raw=page.querySelector('#result[data-state]')?.getAttribute('data-state');const d=raw?JSON.parse(raw):null;if(!r.ok||d?.rescue_gateway_installed!==true||d.rescue_gateway_sha256!=='__BRIDGE_SHA__')throw Error('bridge receipt');text('bridge-message','مسیر مستقل مقصد تأیید شد. این رسید فقط نصب مسیر را تأیید می‌کند؛ اعتبار نقطه پشتیبان هنگام دریافت بررسی می‌شود.');$('bridge-open').focus();}catch{ text('bridge-message','نتیجه افزودن مسیر تأیید نشد. ابتدا مسیر موجود و وضعیت کنترل مستقل را بررسی کنید؛ ارسال خودکار دوباره انجام نمی‌شود.');}finally{body.delete('recovery_key');field.value='';busy=false;buttons();}});
if(__INDEPENDENT__)for(const id of ['independent-report','independent-exit'])$(id).addEventListener('submit',e=>{if(!state||busy||pending(state)||!(/^[a-f0-9]{64}$/).test(state.csrf||'')||e.currentTarget.elements.csrf.value!==state.csrf)e.preventDefault();});
$('another').addEventListener('click',()=>{if(busy||!state?.can_select)return;selectAnother=true;render(state);input.focus();});refresh.addEventListener('click',()=>{paused=false;ambiguous=0;failures=0;read();});read();
</script></body></html>
HTML);
 }
}
