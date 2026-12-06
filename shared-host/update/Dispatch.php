<?php
declare(strict_types=1);
namespace SoknaEvents\Update;
use RuntimeException;
require_once __DIR__.'/FixedGate.php';
/** Immutable dispatcher can inspect or roll back even when the versioned engine is broken. */
final class Dispatch {
 public static function run(string $root,string $action,?string $archive):array{
  $slots=new Slots($root);$gate=new FixedGate($root);
  // Serialize selection and execution with a separate stable dispatch lock.
  $path=$root.'/control-dispatch.lock';if(is_link($path))throw new RuntimeException('maintenance_busy');
  $old=umask(0077);try{$lock=fopen($path,'c+b');}finally{umask($old);}
  if(!$lock||!flock($lock,LOCK_EX|LOCK_NB)){if($lock)fclose($lock);throw new RuntimeException('maintenance_busy');}
  try{
   if(str_starts_with($action,'routine-'))return self::routine($root,$action,$archive,$slots,$gate);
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
 /** Routine uses the existing dispatch and runtime locks, signature validator and engine.
  * The independent emergency credential is never read, derived or stored by this route. */
 public const ROUTINE_ABI=1;
 private static function routineSession(string $root,array $state,bool $mutating):string{
  $file=$root.'/config.json';if(!is_file($file)||is_link($file)||realpath($file)!==$file||(fileperms($file)&0077)!==0||filesize($file)>1048576)throw new RuntimeException('control unavailable');
  $cfg=json_decode(file_get_contents($file),true,32,JSON_THROW_ON_ERROR);
  [$origin,$prefix]=\sokna_route();$script=$_SERVER['SCRIPT_FILENAME']??'';
  if(($cfg['origin']??null)!==$origin||($cfg['prefix']??null)!==$prefix||($cfg['schema']??null)!==$state['schema']||!is_string($script)||realpath($script)!==$script||basename($script)!=='routine-update.php'||($_SERVER['SCRIPT_NAME']??'')!==$prefix.'/routine-update.php')throw new RuntimeException('routine unavailable');
  if($mutating&&($_SERVER['HTTP_ORIGIN']??'')!==$origin)throw new RuntimeException('origin');
  if(($_SERVER['REQUEST_METHOD']??'')!==($mutating?'POST':'GET'))throw new RuntimeException('request');
  $dir=$root.'/sessions';if(realpath($dir)!==$dir||is_link($dir)||!is_dir($dir)||(fileperms($dir)&0077)!==0)throw new RuntimeException('session unavailable');
  $name=($prefix===''?'__Host-':'__Secure-').'sokna-'.substr(hash('sha256',$origin.$prefix),0,20);
  if(!is_string($_COOKIE[$name]??null)||session_status()!==PHP_SESSION_NONE)throw new RuntimeException('unauthorized');
  ini_set('session.use_strict_mode','1');ini_set('session.use_only_cookies','1');ini_set('session.use_trans_sid','0');
  session_save_path($dir);session_name($name);session_set_cookie_params(['lifetime'=>0,'path'=>$prefix.'/','secure'=>true,'httponly'=>true,'samesite'=>'Strict']);
  if(!session_start(['read_and_close'=>true]))throw new RuntimeException('session unavailable');
  $actor=$_SESSION['actor']??null;$epoch=$_SESSION['epoch']??null;$csrf=$_SESSION['csrf']??null;
  if(!is_string($actor)||!preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',$actor)||$actor==='00000000-0000-4000-8000-ffffffffffff'||!is_string($epoch)||!is_string($csrf)||!preg_match('/^[a-f0-9]{64}$/D',$csrf)||!is_int($_SESSION['expires']??null)||$_SESSION['expires']<=time())throw new RuntimeException('unauthorized');
  if($mutating&&(!is_string($_SERVER['HTTP_X_CSRF_TOKEN']??null)||!hash_equals($csrf,$_SERVER['HTTP_X_CSRF_TOKEN'])))throw new RuntimeException('csrf');
  // Match TransactionCore::valid/canMaintain, without loading the old application's
  // PHP classes into the separate request that must probe the candidate's real code.
  $b=$cfg['db']??[];foreach(['db_host'=>'/^[a-zA-Z0-9][a-zA-Z0-9.-]{0,252}$/D','db_port'=>'/^[0-9]{1,5}$/D','db_name'=>'/^[a-zA-Z0-9_-]{1,64}$/D','db_user'=>'/^[a-zA-Z0-9_.-]{1,128}$/D'] as $k=>$re)if(!is_string($b[$k]??null)||!preg_match($re,$b[$k]))throw new RuntimeException('control database');
  if((int)$b['db_port']<1||(int)$b['db_port']>65535||!is_string($b['db_password']??null)||strlen($b['db_password'])>512)throw new RuntimeException('control database');
  $p=new \PDO('mysql:host='.$b['db_host'].';port='.$b['db_port'].';dbname='.$b['db_name'].';charset=utf8mb4',$b['db_user'],$b['db_password'],[\PDO::ATTR_ERRMODE=>\PDO::ERRMODE_EXCEPTION,\PDO::ATTR_EMULATE_PREPARES=>false,\PDO::ATTR_TIMEOUT=>5]);
  $q=$p->prepare("SELECT u.auth_epoch FROM users u WHERE u.id=? AND u.enabled=1 AND EXISTS(SELECT 1 FROM user_roles ur JOIN roles r ON r.id=ur.role_id WHERE ur.user_id=u.id AND r.name='installation-manager') AND EXISTS(SELECT 1 FROM user_roles ur JOIN role_permissions rp ON rp.role_id=ur.role_id WHERE ur.user_id=u.id AND rp.permission='iam.manage')");$q->execute([$actor]);$actual=$q->fetchColumn();
  if($actual===false||(string)$actual!==$epoch)throw new RuntimeException('forbidden');
  return $csrf;
 }
 /** Durable receipt of the single informed confirmation; progress always comes from
  * the existing signed release-state, not from a browser timer or a second engine. */
 private static function routineJob(string $root):?array{
  $p=$root.'/routine-confirmation.json';if(!file_exists($p)&&!is_link($p))return null;
  if(!is_file($p)||is_link($p)||realpath($p)!==$p||(fileperms($p)&0077)!==0||filesize($p)>4096)throw new RuntimeException('routine receipt');
  $r=json_decode(file_get_contents($p),true,8,JSON_THROW_ON_ERROR);$keys=is_array($r)?array_keys($r):[];sort($keys);
  if($keys!==['archive_sha256','from','id','manifest_sha256','release','sequence','started_at']||!preg_match('/^[a-f0-9]{32}$/D',$r['id']??'')||!is_int($r['sequence'])||$r['sequence']<1||!is_int($r['started_at'])||$r['started_at']<1)throw new RuntimeException('routine receipt');
  foreach(['from','release'] as $k)if(!is_string($r[$k])||!preg_match('/^[a-z0-9][a-z0-9-]{0,62}$/D',$r[$k]))throw new RuntimeException('routine receipt');
  foreach(['archive_sha256','manifest_sha256'] as $k)if(!is_string($r[$k])||!preg_match('/^[a-f0-9]{64}$/D',$r[$k]))throw new RuntimeException('routine receipt');return $r;
 }
 private static function routineSave(string $root,array $r):void{
  $p=$root.'/routine-confirmation.json';$tmp=$p.'.'.bin2hex(random_bytes(12));$old=umask(0077);try{$f=fopen($tmp,'xb');}finally{umask($old);}if(!$f)throw new RuntimeException('routine receipt');
  try{try{$raw=json_encode($r,JSON_THROW_ON_ERROR);if(fwrite($f,$raw)!==strlen($raw)||!fflush($f)||!fsync($f))throw new RuntimeException('routine receipt');}finally{fclose($f);}if(is_link($p)||!rename($tmp,$p))throw new RuntimeException('routine receipt');}finally{if(is_file($tmp))unlink($tmp);}
 }
 private static function routinePending(string $root,Slots $slots,array $s,?array $r):bool{
  if($r===null||$s['current']!==$r['from']||$s['candidate']!==$r['release']||!in_array($s['phase'],['staged','probing'],true))return false;
  try{$m=$slots->candidateManifest($s['candidate']);return $m['mode']==='code-only'&&$m['sequence']===$r['sequence']&&$m['from']===$r['from']&&hash_file('sha256',$root.'/releases/'.$r['release'].'/manifest.json')===$r['manifest_sha256'];}catch(\Throwable){return false;}
 }
 private static function routineStatus(string $root,Slots $slots,FixedGate $gate,string $csrf):array{
  $s=$slots->state();$r=self::routineJob($root);$status=$gate->status();$result='ready';
  if($status['migration_phase']!==null||$s['phase']==='recovery_required')$result='recovery_required';
  elseif($s['phase']!=='ready')$result=self::routinePending($root,$slots,$s,$r)?$s['phase']:'external_pending';
  elseif(!$status['current_files_verified'])$result='recovery_required';
  elseif($r!==null&&$s['current']===$r['release']&&$s['sequence']===$r['sequence'])$result='complete';
  elseif($r!==null&&$s['current']===$r['from'])$result='not_applied';
  return ['csrf'=>$csrf,'state'=>$result,'current'=>$status['current_identity'],'current_release'=>$s['current'],'candidate'=>$status['candidate_identity'],'job'=>$r===null?null:['id'=>$r['id'],'from'=>$r['from'],'release'=>$r['release'],'started_at'=>$r['started_at']],'recovery_recorded'=>$status['recovery_recorded'],'can_select'=>in_array($result,['ready','complete','not_applied'],true)];
 }
 private static function routineInspect(string $root,Slots $slots,string $archive):array{
  $r=$slots->inspect($archive);
  if($r['mode']!=='code-only'||!$r['components']||!$r['routine_abi']||!is_string($r['identity']['product_version']??null)||!is_string($r['identity']['build_id']??null))throw new RuntimeException('routine incompatible');
  $s=$slots->state();$parts=$slots->components($s['current'],$s['schema']);if(!$parts||!preg_match('/^ public const ROUTINE_ABI=1;$/m',file_get_contents($parts['engine'].'/Control.php')))throw new RuntimeException('routine unavailable');
  // Preflight is read-only and runs only in the inspect/start request. Never load the
  // current runtime in a request that probes the candidate.
  $core=$slots->activeCore();require_once $core.'/TransactionCore.php';require_once $core.'/Installer.php';require_once $core.'/Maintenance.php';
  $cfg=(new \SoknaEvents\Install\Installer($root))->readPrivate('config.json');
  if(in_array(false,\SoknaEvents\Install\Installer::requirements(),true))throw new RuntimeException('routine requirements');
  \SoknaEvents\Install\Installer::installedConnection($cfg,$core.'/schema.sql');
  \SoknaEvents\Recovery\Maintenance::privateDir($root.'/backups');\SoknaEvents\Recovery\Maintenance::privateDir($root.'/releases');
  return $r;
 }
 private static function routine(string $root,string $action,?string $archive,Slots $slots,FixedGate $gate):array{
  $lock=Slots::runtimeLock($root,true);
  try{
   $s=$slots->state();$csrf=self::routineSession($root,$s,$action!=='routine-status');$j=(new MigrationJournal($root))->state();
   if($action==='routine-status')return ['routine'=>self::routineStatus($root,$slots,$gate,$csrf)];
   if($j!==null)throw new RuntimeException('database recovery required');
   if($action==='routine-inspect'||$action==='routine-start'){
    if($archive===null)throw new RuntimeException('archive required');$preview=self::routineInspect($root,$slots,$archive);
    if($action==='routine-inspect')return ['routine'=>self::routineStatus($root,$slots,$gate,$csrf)+['preview'=>$preview]];
    if(($_POST['confirmed']??null)!=='yes'||($_POST['archive_sha256']??null)!==$preview['archive_sha256']||($_POST['release']??null)!==$preview['release'])throw new RuntimeException('routine confirmation');
    $r=['id'=>bin2hex(random_bytes(16)),'from'=>$preview['from'],'release'=>$preview['release'],'sequence'=>$preview['sequence'],'manifest_sha256'=>$preview['manifest_sha256'],'archive_sha256'=>$preview['archive_sha256'],'started_at'=>time()];self::routineSave($root,$r);
    // Same exact Slots stage, still under the runtime lock. No backup/stop on inspect.
    $slots->stage($archive);return ['routine'=>self::routineStatus($root,$slots,$gate,$csrf)];
   }
   if(!in_array($action,['routine-next','routine-cancel'],true))throw new RuntimeException('invalid action');
   $r=self::routineJob($root);if(!self::routinePending($root,$slots,$s,$r)||($_POST['job']??null)!==$r['id']||($_POST['phase']??null)!==$s['phase'])throw new RuntimeException('routine changed');
   if($action==='routine-cancel'){$slots->rollback();return ['routine'=>self::routineStatus($root,$slots,$gate,$csrf)];}
   try{
    $step=$s['phase']==='staged'?'prepare':'probe';$id=$step==='prepare'?$s['current']:$s['candidate'];
    $parts=$slots->components($id,$s['schema']);if(!$parts)throw new RuntimeException('routine incompatible');$engine=$parts['engine'];
    if(!defined('SOKNA_FIXED_CONTROL'))define('SOKNA_FIXED_CONTROL',__DIR__);
    require_once $engine.'/Control.php';if(!defined(Control::class.'::ROUTINE_ABI')||Control::ROUTINE_ABI!==1||!method_exists(Control::class,'executeLocked')||(new \ReflectionClass(Control::class))->getFileName()!==$engine.'/Control.php')throw new RuntimeException('routine incompatible');
    (new Control($root))->executeLocked($step,null,$lock);
   }catch(\Throwable $e){
    // Only the confirmed, schema-preserving pending candidate can be abandoned.
    // A completed publication is not rolled back because its response failed.
    $now=$slots->state();if(self::routinePending($root,$slots,$now,$r)&&(new MigrationJournal($root))->state()===null){
     try{$slots->rollback();}catch(\Throwable){throw new RuntimeException('database recovery required');}
    }elseif($now['phase']!=='ready'||$now['current']!==$r['release'])throw new RuntimeException('database recovery required');
    return ['routine'=>self::routineStatus($root,$slots,$gate,$csrf)+['operation_error'=>'step_failed']];
   }
   return ['routine'=>self::routineStatus($root,$slots,$gate,$csrf)];
  }finally{flock($lock,LOCK_UN);fclose($lock);}
 }
 /** Stable gateway renders this page from the currently verified control slot. */
 public static function routinePage(string $nonce,string $back):string{
  return str_replace(['__NONCE__','__BACK__'],[htmlspecialchars($nonce,ENT_QUOTES,'UTF-8'),htmlspecialchars($back,ENT_QUOTES,'UTF-8')],<<<'HTML'
<!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>به‌روزرسانی سامانه | سکنا</title><style nonce="__NONCE__">
*{box-sizing:border-box}body{margin:0;background:#f5f4f0;color:#242c29;font:16px/1.85 Tahoma,Arial,sans-serif}main{max-width:740px;margin:auto;padding:28px 16px 48px}header{display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;margin-bottom:22px}a{color:#305c4b;text-decoration:underline;text-underline-offset:4px}h1{font-size:clamp(23px,5vw,30px);margin:0;line-height:1.55}h2{font-size:18px;margin:0 0 8px}p{margin:0 0 12px}.muted{color:#57635b;font-size:14px}.card{background:#fff;border:1px solid #dcded6;border-radius:16px;padding:22px;margin:16px 0}.versions{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:18px}.versions div{min-width:0}.version{font-size:25px;font-weight:bold;overflow-wrap:anywhere;display:block;text-align:right}.target{border-inline-start:1px solid #dcded6;padding-inline-start:18px}button,input{font:inherit}button{border:1px solid #315e49;border-radius:9px;padding:10px 18px;min-height:44px;background:#315e49;color:white;font-weight:bold;cursor:pointer}button.secondary{color:#315e49;background:#fff}button:disabled,input:disabled{opacity:.55;cursor:not-allowed}button:focus-visible,input:focus-visible,a:focus-visible{outline:3px solid #b68b49;outline-offset:3px}input[type=file]{max-width:100%;margin:12px 0;color:#242c29}input[type=file]::file-selector-button{font:inherit;border:1px solid #aeb8af;background:#f4f6f1;border-radius:8px;padding:8px;margin-inline-end:10px;color:#234635}ol{padding-inline-start:25px;margin:12px 0}.steps li{padding:4px 0}.steps li[data-done="true"]{font-weight:bold;color:#315e49}.error{color:#9e342b}.actions{display:flex;gap:12px;flex-wrap:wrap;margin-top:12px}summary{cursor:pointer;color:#526058}[hidden]{display:none!important}.note{border-inline-start:3px solid #b68b49;padding-inline-start:12px}small{font-size:13px}@media(max-width:400px){.card{padding:16px}.versions{gap:10px}.target{padding-inline-start:10px}.version{font-size:21px}} </style></head>
<body><main><header><span>سکنا · رویدادها</span><a href="__BACK__">نگهداری سامانه</a></header><h1>به‌روزرسانی سامانه</h1><p class="muted">نسخه جدید را با حفظ اطلاعات و امکان بازگشت نصب کنید.</p>
<section class="card versions" aria-label="نسخه‌ها"><div><small>نسخه فعلی</small><b class="version" id="current" dir="ltr">—</b></div><div class="target"><small>نسخه مقصد</small><b class="version" id="target" dir="ltr">—</b></div></section>
<section class="card" aria-labelledby="status-title"><h2 id="status-title">وضعیت به‌روزرسانی</h2><p id="status" role="status" aria-live="polite">در حال دریافت وضعیت…</p><p id="error" role="alert" class="error" hidden></p><button class="secondary" id="refresh" type="button" disabled>بررسی دوباره وضعیت</button></section>
<section class="card" id="selection" hidden><h2>انتخاب بسته به‌روزرسانی</h2><p class="muted">فایل ZIP امضاشده مخصوص نسخه فعلی را انتخاب کنید. پیش از نصب، اعتبار بسته و سازگاری آن بررسی می‌شود.</p><label for="archive">فایل به‌روزرسانی</label><br><input id="archive" type="file" accept=".zip,application/zip" disabled><div id="confirmation" hidden><p id="verified"></p><p class="note">در زمان نصب ممکن است سامانه برای مدت کوتاهی در دسترس نباشد. نقطه بازگشت پیش از فعال‌سازی ساخته می‌شود. از قبل یک پشتیبان مستقل خارج از هاست نگهداری کنید.</p><button id="start" disabled type="button">تأیید و نصب نسخه جدید</button></div></section>
<section class="card" id="progress" hidden><h2>مراحل نصب</h2><ol class="steps"><li id="step-package">بررسی بسته و آماده‌سازی</li><li id="step-backup">ساخت نقطه بازگشت و توقف موقت</li><li id="step-health">آزمون سلامت و فعال‌سازی</li></ol><p class="muted">اگر ارتباط قطع شد، پس از بارگذاری مجدد وضعیت ثبت‌شده بررسی می‌شود. بسته را دوباره ارسال نکنید.</p><div class="actions"><button class="secondary" id="cancel" type="button" hidden>انصراف و بازگشت امن</button></div></section>
<details><summary>بازیابی و نگهداری اضطراری</summary><p class="muted">اگر نسخه جاری یا مسیر عادی در دسترس نیست، ابزار مستقل با کلید نگهداری همچنان قابل استفاده است.</p><p><a href="update.php">نگهداری مستقل</a> · <a href="emergency.php">دریافت پشتیبان اضطراری</a></p></details><noscript><p class="error">برای مسیر عادی، JavaScript لازم است. ابزار مستقل نگهداری در دسترس است.</p></noscript></main>
<script nonce="__NONCE__">
'use strict';const $=id=>document.getElementById(id),input=$('archive'),start=$('start'),refresh=$('refresh'),cancel=$('cancel');let state=null,preview=null,file=null,busy=false,timer=null,failures=0,ambiguous=0,paused=false;
const text=(id,v)=>$(id).textContent=v,show=(id,v)=>$(id).hidden=!v,err=v=>{text('error',v||'');show('error',!!v)};
function buttons(){refresh.disabled=busy;input.disabled=busy||!state?.can_select;start.disabled=busy||!preview||!state?.can_select;cancel.disabled=busy;}
function identity(v){return v?.product_version||'—'}
function render(s){state=s;const p=['staged','probing'].includes(s.state);text('current',identity(s.current));text('target',identity(s.candidate||preview?.identity||(s.state==='complete'?s.current:null)));show('selection',s.can_select&&!p);show('confirmation',!!preview&&s.can_select);show('progress',p||s.state==='complete');show('cancel',p);$('step-package').dataset.done=String(p||s.state==='complete');$('step-backup').dataset.done=String(s.state==='probing'||s.state==='complete');$('step-health').dataset.done=String(s.state==='complete');
 const messages={ready:'سامانه آماده بررسی بسته است.',staged:'بسته معتبر آماده شده است؛ نقطه بازگشت ساخته می‌شود.',probing:'نقطه بازگشت ثبت شده است؛ نسخه جدید در انتظار آزمون سلامت است.',complete:'نسخه جدید فعال شد و بررسی سلامت موفق بود.',not_applied:'نسخه قبلی فعال است؛ به‌روزرسانی جدید فعال نشده است.',external_pending:'عملیات مستقلی در جریان است. از ابزار نگهداری مستقل وضعیت را بررسی کنید.',recovery_required:'وضعیت نیاز به بررسی مستقل دارد. عملیات جدید آغاز نکنید.'};text('status',messages[s.state]||'وضعیت قابل تشخیص نیست.');if(p&&paused)err('ادامه خودکار متوقف شده است. وضعیت را بررسی کنید؛ برای ادامه امن دکمه بررسی دوباره را بزنید.');if(s.operation_error)err('فعال‌سازی موفق نبود. وضعیت نسخه فعلی را بررسی کنید.');buttons();}
async function call(action,fields={},archive=null){const opts={cache:'no-store',credentials:'same-origin'};let url='routine-update.php?status=1';if(action){url='routine-update.php';const body=new FormData();body.set('action',action);Object.entries(fields).forEach(([k,v])=>body.set(k,v));if(archive)body.set('archive',archive);Object.assign(opts,{method:'POST',headers:{'X-CSRF-Token':state.csrf},body});}const r=await fetch(url,opts);let data;try{data=await r.json()}catch{throw Error('ارتباط با سامانه برقرار نشد.')}if(!r.ok||!data.routine){const e=Error(data.message||'وضعیت قابل دریافت نیست.');e.code=r.status;throw e;}return data.routine;}
function schedule(){clearTimeout(timer);if(!paused&&state&&['staged','probing'].includes(state.state))timer=setTimeout(advance,900);}
async function read(){if(busy)return;clearTimeout(timer);busy=true;buttons();try{const s=await call(null);failures=0;err('');preview=null;file=null;input.value='';render(s);}catch(e){state=null;show('selection',false);show('progress',false);text('status','وضعیت فعلی هنوز تأیید نشده است.');err(e.message);if(e.code!==401&&e.code!==403&&++failures<=8)timer=setTimeout(read,2500);}finally{busy=false;buttons();if(state)schedule();}}
async function advance(){if(busy||!state||!['staged','probing'].includes(state.state))return;const job=state.job?.id,phase=state.state;if(!job)return;busy=true;buttons();try{render(await call('next',{job,phase}));failures=0;ambiguous=0;}catch(e){state=null;ambiguous++;if(ambiguous>=3||[400,401,403].includes(e.code))paused=true;err('نتیجه آخرین درخواست مشخص نیست؛ ابتدا وضعیت ثبت‌شده بررسی می‌شود.');text('status','در حال بررسی مجدد…');timer=setTimeout(read,1800);}finally{busy=false;buttons();if(state)schedule();}}
input.addEventListener('change',async()=>{if(busy||!state?.can_select)return;preview=null;file=input.files[0]||null;show('confirmation',false);err('');text('target','—');if(!file)return;busy=true;buttons();text('status','در حال بررسی امضا، نسخه و فایل‌های بسته…');try{const s=await call('inspect',{},file);preview=s.preview;render(s);text('verified','امضا، نسخه مبدأ و بررسی اولیه محیط تأیید شد. نسخه مقصد: '+identity(preview.identity));}catch(e){err(e.message);text('status','بسته تأیید نشد.');file=null;input.value='';}finally{busy=false;buttons();}});
start.addEventListener('click',async()=>{if(busy||!preview||!file)return;busy=true;buttons();text('status','در حال ثبت و آماده‌سازی بسته…');try{const s=await call('start',{confirmed:'yes',archive_sha256:preview.archive_sha256,release:preview.release},file);preview=null;file=null;input.value='';render(s);}catch(e){state=null;preview=null;file=null;input.value='';show('selection',false);err('نتیجه آغاز عملیات هنوز تأیید نشده است. وضعیت واقعی دوباره بررسی می‌شود.');timer=setTimeout(read,1800);}finally{busy=false;buttons();if(state)schedule();}});
cancel.addEventListener('click',async()=>{if(busy||!state?.job)return;clearTimeout(timer);busy=true;buttons();try{render(await call('cancel',{job:state.job.id,phase:state.state}));}catch(e){state=null;err('نتیجه انصراف هنوز مشخص نیست. وضعیت دوباره بررسی می‌شود.');timer=setTimeout(read,1800);}finally{busy=false;buttons();}});
refresh.addEventListener('click',()=>{paused=false;ambiguous=0;failures=0;read();});read();
</script></body></html>
HTML);
 }
}
