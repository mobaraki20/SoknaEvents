<?php
declare(strict_types=1);
// SOKNA EVENTS first-use transport only. Database/restore/update engines stay unchanged.
// Generated values contain an authenticated encrypted ZIP, never the owner's token/private key.
const SU_PUBLIC_KEY='@PUBLIC_KEY@';
const SU_ARCHIVE_SHA='@ARCHIVE_SHA@';
const SU_TOKEN_HASH='@TOKEN_HASH@';
const SU_NONCE='@NONCE@';
const SU_SIGNATURE='@SIGNATURE@';
const SU_CIPHERTEXT='@CIPHERTEXT@';
ini_set('display_errors','0');
header('Cache-Control: no-store, private');header('X-Content-Type-Options: nosniff');header('Referrer-Policy: same-origin');
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
header('Content-Type: text/html; charset=utf-8');
function su_fail(string $code):never{throw new RuntimeException($code);}
function su_exists(string $p):bool{return file_exists($p)||is_link($p);}
function su_under(string $p,string $base):bool{return $p===$base||str_starts_with($p,$base.'/');}
function su_escape(string $v):string{return htmlspecialchars($v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function su_requirements():array{
 $r=['PHP 8.2+ (64-bit)'=>PHP_VERSION_ID>=80200&&PHP_VERSION_ID<90000&&PHP_INT_SIZE===8,'Argon2id'=>in_array('argon2id',password_algos(),true)];
 foreach(['pdo_mysql','sodium','session','fileinfo','gd','mbstring','openssl','zip'] as $x)$r[$x]=extension_loaded($x);
 $r['sodium']=extension_loaded('sodium');
  foreach(['crypto_aead_xchacha20poly1305_ietf_encrypt','crypto_aead_xchacha20poly1305_ietf_decrypt','crypto_sign_verify_detached','crypto_secretbox_open','crypto_pwhash','crypto_secretstream_xchacha20poly1305_init_push','crypto_secretstream_xchacha20poly1305_init_pull','crypto_secretstream_xchacha20poly1305_push','crypto_secretstream_xchacha20poly1305_pull','memzero'] as $f)$r['sodium: '.$f]=extension_loaded('sodium')&&function_exists('sodium_'.$f);
 $r['Apache / LiteSpeed']=preg_match('/Apache|LiteSpeed/i',$_SERVER['SERVER_SOFTWARE']??'')===1;
 if(function_exists('apache_get_modules')){$mods=apache_get_modules();$r['Apache Rewrite / Headers']=in_array('mod_rewrite',$mods,true)&&in_array('mod_headers',$mods,true);}
 return $r;
}
function su_context():array{
 if(($_SERVER['HTTPS']??'')!=='on')su_fail('https_required');
 $host=$_SERVER['HTTP_HOST']??'';if(!is_string($host)||!preg_match('/^[a-z0-9.-]+(?::[0-9]{1,5})?$/D',$host))su_fail('invalid_destination');
 $doc=realpath($_SERVER['DOCUMENT_ROOT']??'');$web=realpath(__DIR__);$script=$_SERVER['SCRIPT_NAME']??'';
 if(!$doc||!$web||!su_under($web,$doc)||is_link(__FILE__)||realpath(__FILE__)!==__FILE__||basename($script)!==basename(__FILE__))su_fail('invalid_destination');
 $prefix=dirname($script);if($prefix==='/')$prefix='';
 if(!preg_match('~^(?:/[a-zA-Z0-9_-]+)*$~D',$prefix)||$web!==$doc.$prefix||!is_writable($web))su_fail('invalid_destination');
 return ['web'=>$web,'doc'=>$doc,'origin'=>'https://'.$host,'prefix'=>$prefix];
}
/** Use the hosting account boundary, NOT dirname(subdomain document root).
 * Host-provided SOKNA_PRIVATE_BASE is an explicit trusted configuration, not an HTTP form input.
 * Arbitrary vhost aliases cannot be enumerated from PHP; the hosting account/private base must be non-public. */
function su_private(array $c):string{
 $web=$c['web'];$doc=$c['doc'];$uid=fileowner($web);$candidates=[];if($uid===false)su_fail('private_unavailable');
 $explicit=getenv('SOKNA_PRIVATE_BASE');
 if(is_string($explicit)&&$explicit!=='')$candidates[]=$explicit;
 else{
  if(preg_match('~^(/home[0-9]*/[^/]+)(?:/|$)~D',$web,$m))$candidates[]=$m[1];
  if(preg_match('~^(/var/www/vhosts/[^/]+)(?:/|$)~D',$web,$m))$candidates[]=$m[1];
  if(function_exists('posix_getpwuid')){$u=posix_getpwuid($uid);if(is_array($u)&&is_string($u['dir']??null))$candidates[]=$u['dir'];}
  $home=getenv('HOME');if(is_string($home))$candidates[]=$home;
 }
 foreach(array_unique($candidates) as $base){
  if(!is_string($base)||$base===''||realpath($base)!==$base||is_link($base)||!is_dir($base)||!is_writable($base)||fileowner($base)!==$uid||(fileperms($base)&0022)!==0)continue;
  if(in_array($base,['/','/home','/var','/var/www','/tmp','/root'],true)||(strtolower(basename($base))==='www'||preg_match('~/(?:public_html|htdocs|httpdocs|wwwroot|public|web)(?:/|$)~i',$base)))continue;
  if(su_under($base,$doc)||su_under($base,$web)||(!$explicit&&!su_under($doc,$base)))continue;
  // Stable per canonical public directory; aliasing the same directory cannot make a second install.
  $root=$base.'/sokna-events-private-'.substr(hash('sha256',$web),0,24);
  if(su_under($root,$doc)||su_under($root,$web)||su_under($doc,$root))continue;
  if(su_exists($root)&&(is_link($root)||realpath($root)!==$root||!is_dir($root)||(fileperms($root)&0077)!==0||fileowner($root)!==$uid||!is_writable($root)))su_fail('private_conflict');
  return $root;
 }
 su_fail('private_unavailable');
}
function su_matches(string $path,string $raw,int $mode):bool{
 clearstatcache(true,$path);
 return is_file($path)&&!is_link($path)&&realpath($path)===$path&&(fileperms($path)&0777)===$mode&&filesize($path)===strlen($raw)&&hash_equals(hash('sha256',$raw),hash_file('sha256',$path));
}
function su_dir(string $path):void{
 if(!su_exists($path)&&!@mkdir($path,0700)&&!is_dir($path))su_fail('private_unavailable');
 clearstatcache(true,$path);
 if(!is_dir($path)||is_link($path)||realpath($path)!==$path||(fileperms($path)&0077)!==0||!is_writable($path))su_fail('private_conflict');
}
/** Atomic no-overwrite publication where hard links are supported. A safe exclusive-write
 * fallback never truncates an existing file; failed writes are removed only if created here. */
function su_write(string $path,string $raw,int $mode,bool $resume):void{
 if(su_exists($path)){if($resume&&su_matches($path,$raw,$mode))return;su_fail('file_conflict');}
 $old=umask(0077);$tmp=null;$created=false;$identity=null;
 try{
  if(function_exists('link')){
   $tmp=(defined('SU_STAGE_ROOT')?SU_STAGE_ROOT:dirname($path)).'/.sokna-stage-'.bin2hex(random_bytes(16)).'.php';
   $f=@fopen($tmp,'xb');if(!$f)su_fail('write_failed');
   try{if(fwrite($f,$raw)!==strlen($raw)||!fflush($f)||!fsync($f)||!@chmod($tmp,$mode))su_fail('write_failed');}finally{fclose($f);}
   if(@link($tmp,$path)){if(!su_matches($path,$raw,$mode))su_fail('write_failed');return;}
   if(su_exists($path))su_fail('file_conflict');
  }
  $f=@fopen($path,'xb');if(!$f)su_fail('write_failed');$created=true;$identity=fstat($f);
  try{if(fwrite($f,$raw)!==strlen($raw)||!fflush($f)||!fsync($f)||!@chmod($path,$mode))su_fail('write_failed');}finally{fclose($f);}
  if(!su_matches($path,$raw,$mode))su_fail('write_failed');$created=false;
 }finally{
  umask($old);if($tmp!==null&&is_file($tmp)&&!is_link($tmp))@unlink($tmp);
  if($created&&$identity!==null&&!is_link($path)){clearstatcache(true,$path);$st=@lstat($path);if($st&&$st['ino']===$identity['ino']&&$st['dev']===$identity['dev'])@unlink($path);}
 }
}
function su_state(string $root,array $c):?array{
 $path=$root.'/.universal-deploy.json';if(!su_exists($path))return null;
 if(is_link($path)||!is_file($path)||realpath($path)!==$path||(fileperms($path)&0077)!==0||filesize($path)>4096)su_fail('private_conflict');
 $s=json_decode(file_get_contents($path),true,8,JSON_THROW_ON_ERROR);
 if(!is_array($s)||($s['archive']??null)!==SU_ARCHIVE_SHA||($s['web']??null)!==$c['web']||($s['origin']??null)!==$c['origin']||($s['prefix']??null)!==$c['prefix']||!in_array($s['phase']??null,['deploying','ready'],true))su_fail('private_conflict');
 return $s;
}
function su_mark(string $root,array $s):void{
 $p=$root.'/.universal-deploy.json';$raw=json_encode($s,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
 if(!su_exists($p)){su_write($p,$raw,0600,false);return;}
 $tmp=$root.'/.universal-state-'.bin2hex(random_bytes(12));
 try{su_write($tmp,$raw,0600,false);if(!@rename($tmp,$p))su_fail('write_failed');}finally{if(is_file($tmp))@unlink($tmp);}
}
function su_empty_destination(array $c):void{
 foreach(new FilesystemIterator($c['web'],FilesystemIterator::SKIP_DOTS) as $f){
  if($f->getPathname()===__FILE__&&!$f->isLink())continue;
  if($f->getFilename()==='.well-known'&&$f->isDir()&&!$f->isLink())continue;
  if($f->getFilename()==='cgi-bin'&&$f->isDir()&&!$f->isLink()&&!(new FilesystemIterator($f->getPathname()))->valid())continue;
  su_fail('destination_not_empty');
 }
}
function su_decrypt(#[\SensitiveParameter] string $token):string{
 if(!preg_match('/^[a-f0-9]{64}$/D',$token)||!hash_equals(SU_TOKEN_HASH,hash('sha256',$token)))su_fail('invalid_token');
 $pk=base64_decode(SU_PUBLIC_KEY,true);$nonce=base64_decode(SU_NONCE,true);$cipher=base64_decode(SU_CIPHERTEXT,true);$sig=base64_decode(SU_SIGNATURE,true);
 if(!is_string($pk)||strlen($pk)!==32||!is_string($nonce)||strlen($nonce)!==24||!is_string($cipher)||strlen($cipher)>8388608||!is_string($sig)||strlen($sig)!==64||!sodium_crypto_sign_verify_detached($sig,"sokna-universal-v1\0".SU_ARCHIVE_SHA."\0".SU_TOKEN_HASH."\0".$nonce.$cipher,$pk))su_fail('invalid_package');
 $key=hash('sha256',"sokna-universal-encryption-v1\0".$token,true);
 try{$zip=sodium_crypto_secretbox_open($cipher,$nonce,$key);}finally{sodium_memzero($key);}
 if(!is_string($zip)||!hash_equals(SU_ARCHIVE_SHA,hash('sha256',$zip)))su_fail('invalid_package');return $zip;
}
/** Read only exact manifest-listed regular files, never ZipArchive::extractTo(). */
function su_entries(string $root,string $zip):array{
 $tmp=$root.'/.universal-archive-'.bin2hex(random_bytes(16));$z=new ZipArchive();$opened=false;
 try{
  su_write($tmp,$zip,0600,false);if($z->open($tmp,ZipArchive::RDONLY)!==true)su_fail('invalid_package');$opened=true;
  if($z->numFiles<1||$z->numFiles>180)su_fail('invalid_package');
  $data=[];$total=0;
  for($j=0;$j<$z->numFiles;$j++){
   $st=$z->statIndex($j);$n=$st['name']??'';$size=$st['size']??-1;
   if(!is_string($n)||isset($data[$n])||!is_int($size)||$size<0||$size>4194304||($total+=$size)>16777216||!preg_match('~^(?:MANIFEST\.json|web/(?:\.htaccess|[A-Za-z0-9_-]+\.[a-z0-9]+)|private/(?:(?:releases|control-releases)/|(?:[A-Za-z0-9_-]+/)?[A-Za-z0-9_-]+\.[a-z0-9]+))$~D',$n))su_fail('invalid_package');
   $ops=0;$attr=0;if(!$z->getExternalAttributesIndex($j,$ops,$attr))su_fail('invalid_package');
   if($ops===ZipArchive::OPSYS_UNIX){$type=($attr>>16)&0170000;if($type!==0&&$type!==(str_ends_with($n,'/')?0040000:0100000))su_fail('invalid_package');}
   $v=$z->getFromIndex($j);if(!is_string($v)||strlen($v)!==$size)su_fail('invalid_package');$data[$n]=$v;
  }
  $m=json_decode($data['MANIFEST.json']??'',true,16,JSON_THROW_ON_ERROR);
  $dirs=$m['directories']??null;$v2=($m['control_profile']??null)==='versioned-v2';$expectedDirs=$v2?['private/releases','private/control-releases']:['private/releases'];
  if(!is_array($m)||!is_array($m['files']??null)||$dirs!==$expectedDirs||count($data)!==count($m['files'])+1+count($dirs))su_fail('invalid_package');
  foreach($dirs as $d){if(($data[$d.'/']??null)!=='')su_fail('invalid_package');unset($data[$d.'/']);}unset($data['MANIFEST.json']);
  if($v2!==isset($data['private/control/ControlAnchor.php'],$data['private/control-baseline.json'],$data['private/control-state.json']))su_fail('invalid_package');
  foreach($data as $n=>$v){$e=$m['files'][$n]??null;if(!is_array($e)||($e['bytes']??null)!==strlen($v)||($e['sha256']??null)!==hash('sha256',$v))su_fail('invalid_package');}
  if(($data['private/release-trust.pub']??null)!==SU_PUBLIC_KEY||json_decode($data['private/install-token.json']??'',true)['sha256']!==SU_TOKEN_HASH||!isset($data['web/.htaccess'],$data['web/install.php'],$data['private/core/schema.sql'],$data['private/control/Slots.php']))su_fail('invalid_package');
  return $data;
 }finally{if($opened)$z->close();if(is_file($tmp)&&!is_link($tmp))@unlink($tmp);}
}
function su_deploy(array $c,string $root,#[\SensitiveParameter] string $token):void{
 $zip=su_decrypt($token); // no path or filesystem mutation before authorization
 $state=su_state($root,$c);if($state===null)su_empty_destination($c);
 su_dir($root);if(!defined('SU_STAGE_ROOT'))define('SU_STAGE_ROOT',$root);$lockpath=$root.'/.universal.lock';
 if(is_link($lockpath))su_fail('private_conflict');$old=umask(0077);try{$lock=@fopen($lockpath,'c+b');}finally{umask($old);}
 if(!$lock||!flock($lock,LOCK_EX|LOCK_NB))su_fail('busy');
 try{
  $state=su_state($root,$c);
  if(su_exists($root.'/config.json'))su_fail('already_installed');
  if($state===null){
   su_empty_destination($c);
   foreach(new FilesystemIterator($root,FilesystemIterator::SKIP_DOTS) as $f)if($f->getFilename()!=='.universal.lock')su_fail('private_conflict');
   $state=['archive'=>SU_ARCHIVE_SHA,'web'=>$c['web'],'origin'=>$c['origin'],'prefix'=>$c['prefix'],'phase'=>'deploying'];su_mark($root,$state);
  }
  // Defense in depth if an administrator later creates an alias. Nothing private enters web.
  $deny="Require all denied\n";
  if($state['phase']==='ready'){
   // A prepared installation is immutable. No recreation of a consumed token, or
   // baseline replacement while the existing DB installer may be holding its own lock.
   if(!su_matches($root.'/.htaccess',$deny,0600))su_fail('file_conflict');
   $data=su_entries($root,$zip);
   foreach($data as $n=>$v){$public=str_starts_with($n,'web/');$p=($public?$c['web']:$root).'/'.substr($n,$public?4:8);
    if(!su_matches($p,$v,$public?0644:0600)){if(su_exists($root.'/config.json'))su_fail('already_installed');su_fail('file_conflict');}}
   if(!su_matches($c['web'].'/private-location.php',"<?php\nreturn ".var_export($root,true).";\n",0644))su_fail('file_conflict');
   if(su_exists($root.'/config.json'))su_fail('already_installed');
   return;
  }
  su_write($root.'/.htaccess',$deny,0600,true);
  $data=su_entries($root,$zip);unset($zip);
  $web=$c['web'];$public=[];
  foreach($data as $n=>$v){
   if(str_starts_with($n,'web/')){$public[substr($n,4)]=$v;continue;}
   $rel=substr($n,8);$dir=dirname($root.'/'.$rel);if($dir!==$root)su_dir($dir);su_write($root.'/'.$rel,$v,0600,true);
  }
  su_dir($root.'/releases');
  if(isset($data['private/control/ControlAnchor.php'])){su_dir($root.'/control-releases');require_once $root.'/control/ControlAnchor.php';if((new \SoknaEvents\Update\ControlAnchor($root))->activeDir()!==$root.'/control')su_fail('invalid_package');}
  require_once $root.'/control/Slots.php';$slot=new \SoknaEvents\Update\Slots($root);
  if($slot->activeCore()!==$root.'/core')su_fail('invalid_package');$slot->verifyRescue();
  // No public entry point is created until all private content has been verified.
  // The protected pointer contains a path only, not a credential.
  $public['private-location.php']="<?php\nreturn ".var_export($root,true).";\n";
  foreach(['.htaccess','private-location.php','bootstrap.php'] as $name){su_write($web.'/'.$name,$public[$name],0644,true);unset($public[$name]);}
  $install=$public['install.php'];unset($public['install.php']);foreach($public as $name=>$v)su_write($web.'/'.$name,$v,0644,true);
  su_write($web.'/install.php',$install,0644,true);
  $state['phase']='ready';su_mark($root,$state);
 }finally{flock($lock,LOCK_UN);fclose($lock);}
}
$error='';$req=[];$ready=false;$origin='';$initialBufferLevel=ob_get_level();
try{
 $c=su_context();$origin=$c['origin'];$req=su_requirements();if(in_array(false,$req,true))su_fail('requirements');
 $root=su_private($c);$state=su_state($root,$c);
 if(su_exists($root.'/config.json'))su_fail('already_installed');
 if($state===null)su_empty_destination($c);
 $method=$_SERVER['REQUEST_METHOD']??'';
 if($method==='GET'){
  $ready=true;
 }elseif($method==='POST'){
  if(($_SERVER['HTTP_ORIGIN']??'')!==$origin||!str_starts_with($_SERVER['CONTENT_TYPE']??'','application/x-www-form-urlencoded')||(int)($_SERVER['CONTENT_LENGTH']??0)>8192)su_fail('invalid_request');
  $mode=$_POST['mode']??null;$token=$_POST['token']??null;if(!is_string($token)||!in_array($mode,['install','restore'],true))su_fail('invalid_request');
  $fields=['db_host','db_port','db_name','db_user','db_password','admin_user','admin_password','brand','token','mode'];
  if(array_diff(array_keys($_POST),$fields)||($mode==='install'&&array_diff($fields,array_keys($_POST))))su_fail('invalid_request');
  foreach($_POST as $v)if(!is_string($v))su_fail('invalid_request');
  su_deploy($c,$root,$token);
  if($mode==='restore'){header('Location: restore.php',true,303);exit;}
  unset($_POST['mode']);
  // The accepted installer remains the single DB engine and form validation path.
  ob_start();require __DIR__.'/install.php';$html=ob_get_clean();
  if($done??false){
   [$db,$payment]=\SoknaEvents\Install\Installer::installedConnection($i->readPrivate('config.json'),$root.'/core/schema.sql');
   if(!$payment)su_fail('verification_failed');
   @unlink(__FILE__); // if hosting policy forbids removal, the installed/config gate still refuses rerun.
  }
  // Any database validation error is retried in the original installed form, not a second extraction.
  echo str_replace('<form method="post" autocomplete="off">','<form method="post" autocomplete="off"><input type="hidden" name="mode" value="install">',$html);exit;
 }else su_fail('invalid_request');
}catch(Throwable $e){
 while(ob_get_level()>$initialBufferLevel)ob_end_clean();
 $safe=['https_required','invalid_destination','requirements','private_unavailable','private_conflict','destination_not_empty','invalid_token','invalid_package','invalid_request','busy','file_conflict','write_failed','already_installed','verification_failed'];
 $error=in_array($e->getMessage(),$safe,true)?$e->getMessage():'write_failed';http_response_code($error==='already_installed'?409:400);
 $ready=in_array($error,['invalid_token','busy','write_failed'],true)&&isset($root,$c)&&!su_exists($root.'/config.json');
}
$messages=['https_required'=>'ابتدا گواهی HTTPS را برای همین آدرس فعال کنید. اطلاعات نصب را در HTTP وارد نکنید.','invalid_destination'=>'مسیر یا آدرس نصب معتبر/قابل نوشتن نیست. فایل نصاب را در پوشه مقصد واقعی قرار دهید.','requirements'=>'پیش‌نیازهای محیط کامل نیستند. موارد زیر را در پنل هاست اصلاح کنید.','private_unavailable'=>'هاست مسیر خصوصی امن و قابل نوشتن فراهم نکرده است. از میزبان بخواهید دسترسی PHP به مسیر خصوصی خارج از همه ریشه‌های وب حساب را فراهم کند (SOKNA_PRIVATE_BASE در تنظیمات سرور در صورت نیاز).','private_conflict'=>'مسیر خصوصی موجود یا متعلق به نصب دیگری است. بدون بررسی آن را حذف نکنید.','destination_not_empty'=>'پوشه مقصد خالی نیست. فایل‌های سایت موجود را بازنویسی نمی‌کنیم؛ مقصد مستقل انتخاب کنید یا فقط فایل پیش‌فرض هاست را پس از بررسی بردارید.','invalid_token'=>'کلید نصب صحیح نیست.','invalid_package'=>'اصالت بسته احراز نشد. از نسخه اصلی تحویل‌شده استفاده کنید.','invalid_request'=>'درخواست معتبر نیست؛ دوباره از همین صفحه اقدام کنید.','busy'=>'نصب دیگری در حال اجرا است.','file_conflict'=>'فایل ناسازگار در مقصد وجود دارد. هیچ فایل موجودی بازنویسی نشد؛ وضعیت را برای بررسی حفظ کنید.','write_failed'=>'نوشتن یا آماده‌سازی کامل نشد. فضای دیسک و مجوز اجرای PHP را بررسی و با همان فایل و کلید تلاش کنید. اگر مغایرت فایل اعلام شد، وضعیت را حفظ کنید.','already_installed'=>'سامانه قبلاً نصب شده است. برای تغییر نسخه از مسیر به‌روزرسانی استفاده کنید.','verification_failed'=>'نصب ثبت شده ولی کنترل صحت نهایی تأیید نشد. فایل‌ها و دیتابیس را حذف نکنید.'];
?>
<!doctype html><html lang="fa" dir="rtl"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>نصب سامانه رویدادهای سکنا</title><style>body{font-family:Tahoma,Arial,sans-serif;background:#f5f4f0;color:#242b28;margin:0;padding:24px}main{max-width:620px;margin:auto;background:white;border:1px solid #deded7;border-radius:12px;padding:24px}h1{font-size:23px}h2{font-size:17px}p,label{line-height:1.9}label{display:block;margin:10px 0}input{display:block;box-sizing:border-box;width:100%;padding:10px;border:1px solid #b5bcb6;border-radius:6px;direction:ltr}button{background:#245d4a;color:white;border:0;padding:12px 18px;border-radius:6px;margin:6px 0;font:inherit;cursor:pointer}.secondary{background:#e8ece8;color:#244c3c}.error{color:#8e2924;background:#fff2ee;padding:10px;border-radius:6px}small{color:#56665d}</style><main><h1>نصب سامانه رویدادهای سکنا</h1><p>یک فایل، یک مقصد. نصاب فایل‌ها و دسترسی‌های خصوصی را خودکار آماده می‌کند. نسخه آزمایشی؛ خدمات واقعی پرداخت و پیامک بسته‌اند.</p>
<?php if($error!==''):?><p class="error" id="error" role="alert"><?=su_escape($messages[$error])?> <small>(<?=su_escape($error)?>)</small></p><?php endif;?>
<?php if($error==='already_installed'):?><p><a href="events.html">ورود به مدیریت</a></p><?php endif;?>
<?php if($req):?><p><small>PHP وب: <?=su_escape(PHP_VERSION)?> (<?=PHP_INT_SIZE*8?> bit). برای بهره‌برداری PHP 8.4 یا نسخه جدیدترِ تحت پشتیبانی توصیه می‌شود؛ پشتیبانی رسمی PHP 8.2 در ۳۱ دسامبر ۲۰۲۶ پایان می‌یابد.</small></p><?php if(in_array(false,$req,true)):?><p>در cPanel ابتدا نسخه PHP همین دامنه/زیرپوشه را در MultiPHP Manager بررسی کنید. اگر از CloudLinux استفاده می‌کنید، Select PHP Version → Extensions → sodium. اگر افزونه در فهرست نیست یا PHP وب آن را نمی‌بیند، میزبان باید افزونه متناظر با PHP handler را فعال کند؛ sodium جایگزین اختیاری ندارد. PDO MySQL، GD، mbstring، zip، openssl، session، fileinfo و Argon2id نیز باید آماده باشند. تغییر PHP سایت‌های دیگر لازم نیست.</p><?php endif;?><details <?=in_array(false,$req,true)?'open':''?>><summary>پیش‌نیازهای هاست</summary><?php foreach($req as $k=>$ok):?><p><?=su_escape($k)?>: <?=$ok?'آماده':'نیازمند اصلاح'?></p><?php endforeach;?></details><?php endif;?>
<?php if($ready):?><form method="post" autocomplete="off"><h2>اطلاعات نصب</h2><label>کلید نصب مالک<input name="token" type="password" required maxlength="64"></label><label>میزبان دیتابیس<input name="db_host" value="localhost" required></label><label>پورت دیتابیس<input name="db_port" value="3306" required></label><label>نام دیتابیس خالی<input name="db_name" required></label><label>کاربر دیتابیس<input name="db_user" required></label><label>رمز دیتابیس<input name="db_password" type="password"></label><label>نام کاربری مدیر<input name="admin_user" required></label><label>رمز مدیر (حداقل ۱۶ نویسه)<input name="admin_password" type="password" minlength="16" required></label><label>نام مجموعه<input name="brand" maxlength="120" required style="direction:rtl"></label><button name="mode" value="install">نصب سامانه</button><button name="mode" value="restore" class="secondary" formnovalidate>آماده‌سازی برای بازیابی پشتیبان</button></form><small>برای بازیابی، فقط کلید نصب را در این مرحله وارد کنید؛ فرم بازیابی مستقل باز خواهد شد.</small><?php endif;?></main></html>
