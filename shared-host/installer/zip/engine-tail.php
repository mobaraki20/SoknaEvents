const SZ_ENGINE_REVISION='@SETUP_REVISION@';
if(defined('SZ_STANDALONE')&&SZ_STANDALONE&&(!defined('SZ_ENTRY_REVISION')||!hash_equals(SZ_ENGINE_REVISION,SZ_ENTRY_REVISION)))su_fail('setup_mismatch');
// Wizard adapter: all writes remain in su_deploy and the accepted Installer::run.
// The accepted OTP store needs a private file created with umask 0077 and flock.
// Detect an incompatible filesystem/default ACL before staging product or changing DB.
function sz_private_probe(string $root):void{
 $dir=$root.'/.setup-check-'.bin2hex(random_bytes(12));$path=$dir.'/lock';$h=null;$made=false;
 try{
  if(!@mkdir($dir,0700))su_fail('private_permissions');$made=true;
  if(is_link($dir)||realpath($dir)!==$dir||(fileperms($dir)&0077)!==0)su_fail('private_permissions');
  $old=umask(0077);try{$h=@fopen($path,'x+b');}finally{umask($old);}
  if(!$h||!flock($h,LOCK_EX|LOCK_NB)||(fileperms($path)&0077)!==0||realpath($path)!==$path||!fflush($h)||!fsync($h))su_fail('private_permissions');
 }finally{if(is_resource($h)){flock($h,LOCK_UN);fclose($h);}if($made){if(is_file($path)&&!is_link($path))@unlink($path);@rmdir($dir);}}
}
// A retained archive is identified by its signed inventory, not its download name.
// Bound archive count and bytes; never extract entries or accept executable suffixes.
function sz_archive_name(string $n):bool{
 return preg_match('/^[A-Za-z0-9][A-Za-z0-9 _()\-]*(?:\.[0-9]+[A-Za-z0-9 _()\-]*)*\.zip$/iD',$n)===1&&strlen($n)<=180;
}
function sz_retained_archive(string $p):?string{
 clearstatcache(true,$p);
 if(dirname($p)!==SZ_ROOT||!sz_archive_name(basename($p))||!is_file($p)||is_link($p)||realpath($p)!==$p||filesize($p)>8388608)return null;
 $z=new ZipArchive();if($z->open($p,ZipArchive::RDONLY)!==true)return null;
 try{
  if($z->numFiles>24||$z->numFiles<18)return null;
  $meta=defined('SZ_META')?SZ_META:'setup-package/manifest.json';$sigName=defined('SZ_SIG')?SZ_SIG:'setup-package/manifest.sig';
  foreach([$meta,$sigName] as $n){$v=$z->statName($n);if(!$v||$v['size']<1||$v['size']>65536)return null;}
  $raw=$z->getFromName($meta);$sigRaw=$z->getFromName($sigName);if(!is_string($raw)||!is_string($sigRaw))return null;
  $rawFile=$raw;$sigFile=$sigRaw;
  if(defined('SZ_STANDALONE')&&SZ_STANDALONE){$guard="<?php http_response_code(404); exit; __halt_compiler();\n";if(!str_starts_with($raw,$guard)||!str_starts_with($sigRaw,$guard))return null;$raw=substr($raw,strlen($guard));$sigRaw=substr($sigRaw,strlen($guard));}
  $sig=base64_decode($sigRaw,true);$pk=base64_decode(SZ_TRUST,true);
  if(!is_string($sig)||strlen($sig)!==64||!is_string($pk)||strlen($pk)!==32||!sodium_crypto_sign_verify_detached($sig,(defined('SZ_FORMAT')?SZ_FORMAT:'sokna-setup-zip-v2')."\0".$raw,$pk))return null;
  $m=json_decode($raw,true,12);if(!is_array($m)||($m['format']??null)!==(defined('SZ_FORMAT')?SZ_FORMAT:'sokna-setup-zip-v2')||($m['product']??null)!=='sokna-events'||!is_array($m['files']??null))return null;
  $expected=$m['files']+[$meta=>['bytes'=>strlen($rawFile),'sha256'=>hash('sha256',$rawFile)],$sigName=>['bytes'=>strlen($sigFile),'sha256'=>hash('sha256',$sigFile)]];
  // Historical v2 before guide.php is also recognized; other layouts remain untouched.
  $catalog=array_keys(SZ_ARCHIVE_FILES);$names=array_keys($expected);sort($catalog);sort($names);
  if($names!==$catalog&&$names!==array_values(array_diff($catalog,['guide.php'])))return null;
  $seen=[];$dirs=[];$total=0;
  for($j=0;$j<$z->numFiles;$j++){
   $v=$z->statIndex($j);$n=$v['name']??'';if(isset($seen[$n])||isset($dirs[$n]))return null;
   $ops=0;$attr=0;if(!$z->getExternalAttributesIndex($j,$ops,$attr))return null;
   $type=$ops===ZipArchive::OPSYS_UNIX?(($attr>>16)&0170000):0;
   if(in_array($n,['setup-assets/','setup-package/','setup-check/'],true)){
    if($v['size']!==0||!in_array($type,[0,0040000],true))return null;$dirs[$n]=true;continue;
   }
   if(!isset($expected[$n])||!is_array($expected[$n])||!is_int($expected[$n]['bytes']??null)||$expected[$n]['bytes']<1||$expected[$n]['bytes']>8388608||$v['size']!==$expected[$n]['bytes']||!in_array($type,[0,0100000],true))return null;
   $total+=$v['size'];if($total>12000000)return null;
   $b=$z->getFromIndex($j);if(!is_string($b)||strlen($b)!==$expected[$n]['bytes']||!is_string($expected[$n]['sha256']??null)||!hash_equals($expected[$n]['sha256'],hash('sha256',$b)))return null;$seen[$n]=true;
  }
  if(count($seen)!==count($expected))return null;
  foreach(SZ_ARCHIVE_FILES as $n=>$v)if(!isset($expected[$n])||$v['bytes']!==$expected[$n]['bytes']||!hash_equals($v['sha256'],$expected[$n]['sha256']))return 'historical';
  return 'current';
 }finally{$z->close();}
}
function sz_archive_paths():array{
 $paths=[];foreach(new FilesystemIterator(SZ_ROOT,FilesystemIterator::SKIP_DOTS) as $f)if(preg_match('/\.zip$/iD',$f->getFilename())){
  if(count($paths)>=12)sz_block('ZIP','تعداد آرشیوها بیش از ظرفیت بررسی امن نصاب است. آرشیوهای اضافی را خارج از ریشه وب نگه دارید.','destination_not_empty');
  $paths[]=$f->getPathname();
 }return $paths;
}
function sz_db_test(array $b,string $root):array{
 $host=$b['db_host'];$port=$b['db_port'];$name=$b['db_name'];$user=$b['db_user'];$pass=$b['db_password'];
 if(!preg_match('/^[a-zA-Z0-9][a-zA-Z0-9.-]{0,252}$/D',$host)||!preg_match('/^[0-9]{1,5}$/D',$port)||(int)$port<1||(int)$port>65535||!preg_match('/^[a-zA-Z0-9_-]{1,64}$/D',$name)||!preg_match('/^[a-zA-Z0-9_.-]{1,128}$/D',$user)||strlen($pass)>512)su_fail('database_fields');
 try{
  $p=new PDO('mysql:host='.$host.';port='.$port.';dbname='.$name.';charset=utf8mb4',$user,$pass,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_TIMEOUT=>5]);
  $v=(string)$p->query('SELECT VERSION()')->fetchColumn();$maria=stripos($v,'MariaDB')!==false;$normalized=preg_replace('/^5\.5\.5-/','',$v);
  if(!preg_match('/^\d+\.\d+\.\d+/',$normalized,$m)||version_compare($m[0],$maria?'10.6.0':'8.0.16','<'))su_fail('unsupported_database');
  $count=0;foreach(['TABLES'=>'TABLE_SCHEMA','ROUTINES'=>'ROUTINE_SCHEMA','TRIGGERS'=>'TRIGGER_SCHEMA','EVENTS'=>'EVENT_SCHEMA'] as $t=>$col)$count+=(int)$p->query("SELECT COUNT(*) FROM information_schema.$t WHERE $col=DATABASE()")->fetchColumn();
  $resume=is_file($root.'/install-state.json');if($count!==0&&!$resume)su_fail('database_not_empty');
  return ['engine'=>$maria?'MariaDB':'MySQL','resume'=>$resume];
 }catch(PDOException $e){su_fail('database_connection');}
}
function sz_fields(string $mode):array{
 if(defined('SZ_STANDALONE')&&SZ_STANDALONE){
  $fields=['mode'];if(in_array($mode,['test','install','restart_preparation'],true))$fields=array_merge($fields,['db_host','db_port','db_name','db_user','db_password']);
  if($mode==='install')$fields=array_merge($fields,['admin_user','admin_password','brand']);
  if(count($_POST)!==count($fields)||array_diff($fields,array_keys($_POST)))su_fail('invalid_request');
  foreach($_POST as $v)if(!is_string($v))su_fail('invalid_request');return $_POST;
 }
 $fields=['db_host','db_port','db_name','db_user','db_password','admin_user','admin_password','brand','token','mode','routing_proof','root_proof'];$required=$mode==='restore'?['token','mode','routing_proof','root_proof']:($mode==='test'?array_values(array_diff($fields,['admin_user','admin_password','brand','root_proof'])):($mode==='prepare'?array_values(array_diff($fields,['root_proof'])):$fields));
 if(array_diff(array_keys($_POST),$fields)||array_diff($required,array_keys($_POST)))su_fail('invalid_request');
 foreach($_POST as $v)if(!is_string($v))su_fail('invalid_request');return $_POST;
}
// Only an identifiable old staging journal, before any database boundary, may
// be preserved and replaced. A configured installation or unknown files are never moved.
function sz_previous_preparation(array $c,string $root):bool{
 $p=$root.'/.universal-deploy.json';
 if(!is_file($p)||is_link($p)||realpath($p)!==$p||(fileperms($p)&0077)!==0||filesize($p)>4096)return false;
 try{$j=json_decode(file_get_contents($p),true,8,JSON_THROW_ON_ERROR);}catch(Throwable){return false;}
 if(!is_array($j)||!is_string($j['archive']??null)||!preg_match('/^[a-f0-9]{64}$/D',$j['archive'])||hash_equals(SU_ARCHIVE_SHA,$j['archive'])||($j['web']??null)!==$c['web']||($j['origin']??null)!==$c['origin']||($j['prefix']??null)!==$c['prefix']||!in_array($j['phase']??null,['deploying','ready'],true))return false;
 foreach(['config.json','install-state.json','.setup-ddl-start','restore-state.json'] as $name)if(su_exists($root.'/'.$name))return false;
 foreach(['private-location.php','bootstrap.php','api.php','asset.php','install.php','restore.php','update.php','emergency.php','.sokna-events-restore-ready'] as $name)if(su_exists($c['web'].'/'.$name))return false;
 $lock=$root.'/.universal.lock';return is_file($lock)&&!is_link($lock)&&realpath($lock)===$lock&&(fileperms($lock)&0077)===0;
}
function sz_preserve_preparation(array $c,string $root):void{
 $lockpath=$root.'/.universal.lock';if(!sz_previous_preparation($c,$root))su_fail('private_conflict');
 $h=@fopen($lockpath,'r+b');if(!$h||!flock($h,LOCK_EX|LOCK_NB))su_fail('busy');
 try{
  clearstatcache();if(!sz_previous_preparation($c,$root))su_fail('private_conflict');
  $hold=$root.'-preserved-'.bin2hex(random_bytes(12));if(su_exists($hold))su_fail('file_conflict');
  // Recheck the public namespace against only the new signed package, not the old journal.
  sz_dest($c,$hold,null);if(!@rename($root,$hold))su_fail('private_write');
 }finally{flock($h,LOCK_UN);fclose($h);}
}
function sz_handle(array $s):array{
 try{
  $s['requirements']=su_requirements();if(!(defined('SZ_STANDALONE')&&SZ_STANDALONE)&&in_array(false,$s['requirements'],true))su_fail('requirements');
  $c=su_context();$s['origin']=$c['origin'];$s['prefix']=$c['prefix'];$standalone=defined('SZ_STANDALONE')&&SZ_STANDALONE;
  if($standalone){$s['routing']='direct';$s['entry_url']='asset.php?name=events.html';}
  try{$root=su_private($c);}catch(RuntimeException $e){if($standalone&&$e->getMessage()==='private_conflict')sz_block('مسیر خصوصی','نوع، مالکیت، مجوز یا پیوند مسیر قبلی با حفاظت لازم سازگار نیست.','private_conflict');throw $e;}$s['private_ready']=true;
  $previous=$standalone&&sz_previous_preparation($c,$root);$s['previous_preparation']=$previous;
  try{$st=$previous?null:su_state($root,$c);}catch(RuntimeException $e){
   if($standalone&&$e->getMessage()==='private_conflict'){if(su_exists($root.'/config.json')&&su_matches($c['web'].'/private-location.php',sz_private_pointer($root),0644))su_fail('existing_installation');sz_block('دفتر نصب قبلی','نسخه یا مقصد دفتر نصب قبلی با بسته حاضر مطابقت ندارد یا نشانه آغاز دیتابیس وجود دارد.','private_conflict');}throw $e;
  }
  if($standalone&&$st===null&&!$previous&&is_dir($root))foreach(new FilesystemIterator($root,FilesystemIterator::SKIP_DOTS) as $f)if($f->getFilename()!=='.universal.lock')sz_block('فضای خصوصی','محتوای قبلی بدون دفتر نصب قابل تشخیص است؛ هیچ فایلی جابه‌جا نشد.','private_conflict');
  $plan=$previous?null:sz_host_plan($root);
  $s['routing']=$standalone?'direct':($plan['routing']??'');$s['entry_url']=$s['routing']==='direct'?'asset.php?name=events.html':'events.html';
  if(in_array(false,$s['requirements'],true))su_fail('requirements');

  if(su_exists($root.'/config.json')){if(!sz_host_plan($root))su_fail('already_installed');if(($_SERVER['REQUEST_METHOD']??'')!=='GET')su_fail('already_installed');$s['cleanup_pending']=sz_complete($c,$root);if(!$s['cleanup_pending']){header('Location: '.$s['entry_url'],true,303);exit;}$s['done']=true;return $s;}if(SZ_MISSING_PAYLOAD)su_fail('invalid_package');
  $s['resource_warnings']=sz_limits($c,$root);$s['host_files']=sz_dest($c,$root,$st,true,$previous);$s['retained_archives']=array_map('basename',sz_archive_paths());if(!empty($GLOBALS['sz_deferred_host']))$s['resource_warnings'][]='اثر بعضی تنظیمات میزبان در آزمون واقعی بررسی می‌شود؛ پیش از تأیید، فایل و دیتابیس تغییر نمی‌کنند.';$s['resume']=$st!==null;
  $s['ready']=true;
  $method=$_SERVER['REQUEST_METHOD']??'';if($method==='GET'){if($standalone)sz_setup_session($c,true);return $s;}
  if($method!=='POST'||($_SERVER['HTTP_ORIGIN']??'')!==$c['origin']||!str_starts_with($_SERVER['CONTENT_TYPE']??'','application/x-www-form-urlencoded')||(int)($_SERVER['CONTENT_LENGTH']??0)>8192)su_fail('invalid_request');
  $mode=$_POST['mode']??null;
  if($standalone){
   // One standard PHP endpoint; no synthetic URL, Apache module mask or client route selector.
   if(defined('SZ_ROUTE_ENTRY')||parse_url($_SERVER['REQUEST_URI']??'',PHP_URL_PATH)!==$c['prefix'].'/setup.php'||($_SERVER['SCRIPT_NAME']??'')!==$c['prefix'].'/setup.php'||!sz_ajax()||!is_string($mode)||!in_array($mode,['test','prepare','install','restore','restart_preparation'],true))su_fail('invalid_request');
   $GLOBALS['sz_route_mode']='direct';sz_setup_session($c,false);$token='';$b=sz_fields($mode);unset($b['mode']);
   if($mode==='test'){
    $db=sz_db_test($b,$root);sz_json(200,['ok'=>true,'message'=>'اتصال '.$db['engine'].' موفق بود. '.($db['resume']?'نصب نیمه‌تمام از نقطه امن بررسی می‌شود.':'دیتابیس خالی است.')]);
   }
   if($previous&&!in_array($mode,['test','restart_preparation'],true))su_fail('previous_preparation');
   if($mode==='restart_preparation'){
    // Explicit choice plus valid credentials to an empty independent DB. No DDL here.
    $db=sz_db_test($b,$root);if($db['resume'])su_fail('private_conflict');
    if($previous)sz_preserve_preparation($c,$root);elseif($st!==null)su_fail('private_conflict');
   }
   if(in_array($mode,['prepare','restart_preparation'],true)){
    su_deploy($c,$root,$token);sz_setup_session($c,false,'prepared');
    // Only actual existing host configuration files require a protection check.
    $protected=array_values(array_intersect(['.htaccess','.user.ini','php.ini'], $s['host_files']));
    sz_json(200,['ok'=>true,'routing'=>'direct','protected'=>$protected,'message'=>'فایل‌های امضاشده در مسیر امن آماده شدند.']);
   }
   sz_setup_session($c,false,'require_prepared');
  }else{
  // Legacy encrypted transport, retained for its historical acceptance contract.
  if($mode==='cancel'&&!defined('SZ_ROUTE_ENTRY')){
   if(array_keys($_POST)!==['token','mode']||!is_string($_POST['token'])||!sz_ajax())su_fail('invalid_request');
   $GLOBALS['sz_route_mode']='rewrite';sz_cancel_prepared($c,$root,$_POST['token']);sz_json(200,['ok'=>true]);
  }
  $uri=$_SERVER['REQUEST_URI']??'';$initial=$c['prefix'].'/setup-check/api/preflight';$prepared=$c['prefix'].'/api/setup-preflight';
  $GLOBALS['sz_route_mode']='rewrite';
  if(!defined('SZ_ROUTE_ENTRY')||SZ_ROUTE_ENTRY!==SZ_ROOT.'/setup-check/api.php'||!in_array($uri,[$initial,$prepared],true))su_fail('routing_unverified');
  if(array_keys($_POST)===['token']){
   if(!is_string($_POST['token'])||!sz_ajax())su_fail('invalid_request');
   $proofKey=$_POST['token'];sz_json(200,['ok'=>true,'proof'=>$uri===$prepared?sz_root_proof($c,$root,$proofKey):sz_initial_proof($c,$root,$proofKey)]);
  }
  if(($uri===$initial&&!in_array($mode,['test','prepare'],true))||($uri===$prepared&&!in_array($mode,['install','restore'],true)))su_fail('routing_unverified');
  if(!is_string($mode)||!in_array($mode,['test','prepare','install','restore'],true))su_fail('invalid_request');$b=sz_fields($mode);$token=$b['token'];$proof=$b['routing_proof'];$rootProof=$b['root_proof']??'';unset($b['token'],$b['mode'],$b['routing_proof'],$b['root_proof']);
  sz_accept_initial_proof($c,$root,$token,$proof);
  if($uri===$initial&&!hash_equals($GLOBALS['sz_module_mask'],sz_probe_mask()))su_fail('routing_unverified');
  if($mode==='test'){
   if(!sz_ajax())su_fail('invalid_request');$zip=su_decrypt($token);sodium_memzero($zip);$db=sz_db_test($b,$root);
   sz_json(200,['ok'=>true,'message'=>'اتصال '.$db['engine'].' موفق بود. '.($db['resume']?'نصب نیمه‌تمام باید از نقطه امن بررسی شود.':'دیتابیس خالی است؛ مجوز نوشتن هنگام نصب بررسی می‌شود.')]);
  }
  if($mode==='prepare'){
   if(!sz_ajax())su_fail('invalid_request');su_deploy($c,$root,$token);sz_json(200,['ok'=>true,'routing'=>$GLOBALS['sz_route_mode'],'message'=>'بسته و مسیر خصوصی بررسی و آماده شدند.']);
  }
  if(!hash_equals(sz_root_proof($c,$root,$token),$rootProof))su_fail('routing_unverified');
  }
  // Recheck the exact staged files, private boundary and unmodified host settings before any DDL.
  su_deploy($c,$root,$token);
  sz_dest($c,$root,su_state($root,$c));sz_limits($c,$root);
  if(SZ_SCHEMA_SHA256!==null&&!hash_equals(SZ_SCHEMA_SHA256,hash_file('sha256',$root.'/core/schema.sql')))su_fail('invalid_package');
  sz_begin_db($c,$root,$mode);
  if($mode==='restore'){header('Location: '.$c['prefix'].'/restore.php',true,303);exit;}
  require_once SZ_ROOT.'/bootstrap.php';$i=sokna_load($root);$r=$i->run($b,$standalone?null:$token,$c['origin'],$c['prefix'],file_get_contents($root.'/core/schema.sql'));
  if(($r['installed']??false)!==true||($r['tables']??0)!==SZ_SCHEMA_TABLES)su_fail('verification_failed');
  [$db,$payment,$allocated]=\SoknaEvents\Install\Installer::installedConnection($i->readPrivate('config.json'),$root.'/core/schema.sql');
  if(!$payment||!$allocated||(int)$db->query('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()')->fetchColumn()!==SZ_SCHEMA_TABLES)su_fail('verification_failed');
  $s['routing']=$GLOBALS['sz_route_mode'];$s['entry_url']=$s['routing']==='direct'?'asset.php?name=events.html':'events.html';
  $s['cleanup_pending']=sz_complete($c,$root);$s['done']=true;$s['ready']=false;
  if($standalone)sz_finish_session($c);
  if(!sz_ajax()){header('Location: '.$c['prefix'].'/'.$s['entry_url'],true,303);exit;}
 }catch(Throwable $e){
  $safe=['previous_preparation','existing_installation','setup_mismatch','https_required','invalid_destination','requirements','private_unavailable','private_permissions','private_conflict','destination_not_empty','host_settings_conflict','host_settings_unverified','resource_limit','routing_unverified','session_unavailable','invalid_token','invalid_package','invalid_request','busy','file_conflict','write_failed','already_installed','verification_failed','database_fields','database_connection','database_permission','database_not_empty','unsupported_database','admin_fields','ambiguous_install','schema_changed','different_installation','private_file','private_write','installation_failed'];
  $s['error']=in_array($e->getMessage(),$safe,true)?$e->getMessage():($e instanceof PDOException?(in_array((int)($e->errorInfo[1]??0),[1044,1142,1143,1227],true)?'database_permission':'database_connection'):'installation_failed');
  $s['blocker']=$GLOBALS['sz_blocker']??null;
  if($s['error']==='installation_failed')error_log('SOKNA_SETUP_FAILURE '.get_class($e).' '.basename($e->getFile()).':'.$e->getLine());
  if(in_array($s['error'],['session_unavailable','already_installed','existing_installation','setup_mismatch','verification_failed','invalid_package','destination_not_empty','host_settings_conflict','host_settings_unverified','resource_limit','private_permissions','private_conflict','ambiguous_install','schema_changed','different_installation'],true))$s['ready']=false;
 }
 return $s;
}
