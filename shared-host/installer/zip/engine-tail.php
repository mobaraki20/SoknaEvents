// Wizard adapter: all writes remain in su_deploy and the accepted Installer::run.
// File Manager may retain the uploaded archive. Only the exact named, manifest-matching
// regular archive is permitted. No deletion of arbitrary ZIP files or extra entries.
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
function sz_retained_archive():bool{
 $p=SZ_ROOT.'/SOKNA-EVENTS-CLEAN-INSTALL.zip';if(!is_file($p)||is_link($p)||realpath($p)!==$p||filesize($p)>8388608)return false;
 $z=new ZipArchive();if($z->open($p,ZipArchive::RDONLY)!==true)return false;
 try{$expected=SZ_ARCHIVE_FILES;$seen=[];if($z->numFiles!==count($expected))return false;
  for($j=0;$j<$z->numFiles;$j++){$v=$z->statIndex($j);$n=$v['name']??'';if(isset($seen[$n])||!isset($expected[$n])||$v['size']!==$expected[$n]['bytes'])return false;$seen[$n]=true;
   $ops=0;$attr=0;if(!$z->getExternalAttributesIndex($j,$ops,$attr)||($ops===ZipArchive::OPSYS_UNIX&&(($attr>>16)&0170000)!==0100000))return false;
   $b=$z->getFromIndex($j);if(!is_string($b)||strlen($b)!==$expected[$n]['bytes']||!hash_equals($expected[$n]['sha256'],hash('sha256',$b)))return false;
  }return count($seen)===count($expected);
 }finally{$z->close();}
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
 $fields=['db_host','db_port','db_name','db_user','db_password','admin_user','admin_password','brand','token','mode'];$required=$mode==='restore'?['token','mode']:($mode==='test'?array_values(array_diff($fields,['admin_user','admin_password','brand'])):$fields);
 if(array_diff(array_keys($_POST),$fields)||array_diff($required,array_keys($_POST)))su_fail('invalid_request');
 foreach($_POST as $v)if(!is_string($v))su_fail('invalid_request');return $_POST;
}
function sz_handle(array $s):array{
 try{
  $s['requirements']=su_requirements();if(in_array(false,$s['requirements'],true))su_fail('requirements');
  $c=su_context();$s['origin']=$c['origin'];$s['prefix']=$c['prefix'];$root=su_private($c);$s['private_ready']=true;$st=su_state($root,$c);
  if(su_exists($root.'/config.json'))su_fail('already_installed');if(SZ_MISSING_PAYLOAD)su_fail('invalid_package');
  if($st===null)su_empty_destination($c);$s['resume']=$st!==null;$s['ready']=true;
  $method=$_SERVER['REQUEST_METHOD']??'';if($method==='GET')return $s;
  if($method!=='POST'||($_SERVER['HTTP_ORIGIN']??'')!==$c['origin']||!str_starts_with($_SERVER['CONTENT_TYPE']??'','application/x-www-form-urlencoded')||(int)($_SERVER['CONTENT_LENGTH']??0)>8192)su_fail('invalid_request');
  $mode=$_POST['mode']??null;if(!is_string($mode)||!in_array($mode,['test','prepare','install','restore'],true))su_fail('invalid_request');$b=sz_fields($mode);$token=$b['token'];unset($b['token'],$b['mode']);
  if($mode==='test'){
   if(!sz_ajax())su_fail('invalid_request');$zip=su_decrypt($token);sodium_memzero($zip);$db=sz_db_test($b,$root);
   sz_json(200,['ok'=>true,'message'=>'اتصال '.$db['engine'].' موفق بود. '.($db['resume']?'نصب نیمه‌تمام باید از نقطه امن بررسی شود.':'دیتابیس خالی است؛ مجوز نوشتن هنگام نصب بررسی می‌شود.')]);
  }
  if($mode==='prepare'){
   if(!sz_ajax())su_fail('invalid_request');su_deploy($c,$root,$token);sz_json(200,['ok'=>true,'message'=>'بسته و مسیر خصوصی بررسی و آماده شدند.']);
  }
  su_deploy($c,$root,$token);
  if($mode==='restore'){header('Location: restore.php',true,303);exit;}
  require_once SZ_ROOT.'/bootstrap.php';$i=sokna_load($root);$r=$i->run($b,$token,$c['origin'],$c['prefix'],file_get_contents($root.'/core/schema.sql'));
  if(($r['installed']??false)!==true||($r['tables']??0)!==31)su_fail('verification_failed');
  [$db,$payment,$allocated]=\SoknaEvents\Install\Installer::installedConnection($i->readPrivate('config.json'),$root.'/core/schema.sql');
  if(!$payment||!$allocated||(int)$db->query('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()')->fetchColumn()!==31)su_fail('verification_failed');
  // Removing the sealed payload is safe after the accepted engine has consumed the token and published config.
  // All remaining setup assets are public, and the same config gate blocks subsequent deployment.
  if(sz_retained_archive())@unlink(SZ_ROOT.'/SOKNA-EVENTS-CLEAN-INSTALL.zip');@unlink(SZ_ROOT.'/setup-package/payload.bin');$s['done']=true;$s['ready']=false;
 }catch(Throwable $e){
  $safe=['https_required','invalid_destination','requirements','private_unavailable','private_permissions','private_conflict','destination_not_empty','invalid_token','invalid_package','invalid_request','busy','file_conflict','write_failed','already_installed','verification_failed','database_fields','database_connection','database_permission','database_not_empty','unsupported_database','admin_fields','ambiguous_install','schema_changed','different_installation','private_file','private_write','installation_failed'];
  $s['error']=in_array($e->getMessage(),$safe,true)?$e->getMessage():($e instanceof PDOException?(in_array((int)($e->errorInfo[1]??0),[1044,1142,1143,1227],true)?'database_permission':'database_connection'):'installation_failed');
  if($s['error']==='installation_failed')error_log('SOKNA_SETUP_FAILURE '.get_class($e).' '.basename($e->getFile()).':'.$e->getLine());
  if(in_array($s['error'],['already_installed','verification_failed','invalid_package','destination_not_empty','private_permissions','private_conflict','ambiguous_install','schema_changed','different_installation'],true))$s['ready']=false;
 }
 return $s;
}
