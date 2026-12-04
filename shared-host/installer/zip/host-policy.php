// Shared-host compatibility adapter. No change to signed product code, trust or schema.
function sz_block(string $file,string $reason,string $code='host_settings_conflict'):never{
 $GLOBALS['sz_blocker']=['file'=>substr($file,0,180),'reason'=>$reason];su_fail($code);
}
function sz_read_host(string $p,int $max=65536):string{
 clearstatcache(true,$p);
 if(!is_file($p)||is_link($p)||realpath($p)!==$p||filesize($p)>$max||!is_readable($p))sz_block(basename($p),'فایل باید عادی، قابل خواندن و بدون پیوند نمادین باشد.');
 $s=file_get_contents($p);if(!is_string($s)||str_contains($s,"\0"))sz_block(basename($p),'ساختار فایل قابل بررسی نیست.');return $s;
}
function sz_ini_safe(string $file,string $raw):void{
 // Never rewrite INI settings. Reject directives capable of injecting code into the application.
 foreach(preg_split('/\r?\n/',$raw) as $line)if(preg_match('/^\s*(?:auto_prepend_file|auto_append_file)\s*=\s*(.*?)\s*(?:;.*)?$/i',$line,$m)&&!in_array(strtolower(trim($m[1]," \t\"'")),['','none'],true))sz_block($file,'تنظیم اجرای خودکار فایل PHP با نصب مستقل سازگار نیست؛ تنظیم را با میزبان بررسی کنید.');
}
function sz_ht_safe(string $raw):void{
 $stack=[];$ssl=false;$lineNo=0;
 foreach(preg_split('/\r\n|\n|\r/',$raw) as $line){++$lineNo;$s=trim($line);if($s===''||str_starts_with($s,'#'))continue;
  $bad=fn()=>sz_block('.htaccess','قاعده ناشناخته یا متعارض در خط '.$lineNo.'؛ تنظیم موجود محفوظ است. از میزبان بخواهید فقط همین قاعده را بررسی کند.');
  if(strlen($s)>2048||preg_match('/[\x00-\x1f]/',$s)&&str_contains($s,"\0")||str_ends_with($s,'\\'))$bad();
  if(preg_match('/^<IfModule\s+(!?(?:mime_module|mod_mime\.c|php[0-9_]*_module|mod_php[0-9]*\.c|lsapi_module|mod_lsapi\.c|mod_suphp\.c|suphp_module|mod_rewrite\.c|rewrite_module|mod_fcgid\.c|fcgid_module))>$/iD',$s,$m)){if(count($stack)>3||$ssl)$bad();$stack[]='ifmodule';continue;}
  if(preg_match('~^<FilesMatch\s+"?\\\\\.php\$"?>$~iD',$s)){if(count($stack)>3||$ssl)$bad();$stack[]='filesmatch';continue;}
  if(strcasecmp($s,'</FilesMatch>')===0){if(array_pop($stack)!=='filesmatch'||$ssl)$bad();continue;}
  if(strcasecmp($s,'</IfModule>')===0){if(array_pop($stack)!=='ifmodule'||$ssl)$bad();continue;}
  if($ssl){
   if(preg_match('~^RewriteCond\s+%\{REQUEST_URI\}\s+!\^/\\?\.well-known/(?:acme-challenge|pki-validation)/?\$?(?:\s+\[NC\])?$~iD',$s))continue;
   if(preg_match('~^RewriteRule\s+(?:\^|\^\(\.\*\)\$|\^\.\*\$)\s+https://%\{HTTP_HOST\}(?:%\{REQUEST_URI\}|/\$1)\s+\[(?:R(?:=30[1278])?,L|L,R(?:=30[1278])?)\]$~iD',$s)){$ssl=false;continue;}
   $bad();
  }
  if(preg_match('/^RewriteEngine\s+On$/iD',$s))continue;
  if(preg_match('/^RewriteCond\s+%\{HTTPS\}\s+(?:off|!=on|\^off\$)(?:\s+\[NC\])?$/iD',$s)){$ssl=true;continue;}
  if(preg_match('/^DirectoryIndex\s+(?:index\.php|index\.html|index\.htm)(?:\s+(?:index\.php|index\.html|index\.htm))*$/iD',$s))continue;
  if(preg_match('/^Options\s+(?:-Indexes|-MultiViews|\+FollowSymLinks|\+SymLinksIfOwnerMatch)(?:\s+(?:-Indexes|-MultiViews|\+FollowSymLinks|\+SymLinksIfOwnerMatch))*$/iD',$s))continue;
  if(preg_match('/^(?:AddHandler|AddType)\s+(?:application\/)?x-httpd-(?:(?:ea-|alt-)?php[0-9]{0,2}|lsphp[0-9]{0,2})(?:___lsphp)?(?:\s+\.(?:php[0-9]{0,2}|phtml))+$/iD',$s))continue;
  if(preg_match('/^suPHP_ConfigPath\s+(?:"\/[a-zA-Z0-9_\/. -]+"|\/[a-zA-Z0-9_\/.-]+)$/iD',$s))continue;
  if(preg_match('/^php_(?:value|flag)\s+([a-zA-Z0-9_.]+)\s+(.+)$/iD',$s,$m)&&in_array(strtolower($m[1]),['display_errors','log_errors','error_reporting','max_execution_time','max_input_time','max_input_vars','memory_limit','post_max_size','upload_max_filesize','session.gc_maxlifetime','session.save_path','zlib.output_compression','output_buffering','date.timezone'],true))continue;
  $bad();
 }
 if($stack||$ssl)sz_block('.htaccess','بخش تنظیمات میزبان کامل نیست؛ هیچ تغییری اعمال نشد.');
}
function sz_limits(array $c,string $root):array{
 $time=(int)ini_get('max_execution_time');if($time!==0&&$time<30)sz_block('.user.ini / PHP','زمان اجرای PHP کمتر از ۳۰ ثانیه است. مقدار max_execution_time را در پنل میزبان برای این مقصد افزایش دهید.','resource_limit');
 $mem=ini_get('memory_limit');if(is_string($mem)&&$mem!=='-1'&&preg_match('/^\s*(\d+)\s*([KMG]?)\s*$/iD',$mem,$m)){ $factor=[''=>1,'K'=>1024,'M'=>1048576,'G'=>1073741824][strtoupper($m[2])];if((float)$m[1]*$factor<67108864)sz_block('.user.ini / PHP','حد حافظه PHP کمتر از ۶۴ مگابایت است. memory_limit را در پنل میزبان افزایش دهید.','resource_limit');}
 $warnings=[];foreach(array_unique([$c['web'],is_dir($root)?$root:dirname($root)]) as $p){$free=function_exists('disk_free_space')?@disk_free_space($p):false;if($free===false)$warnings[]='فضای آزاد دیسک از PHP قابل سنجش نیست؛ حداقل ۳۲ مگابایت فضای آزاد را در پنل میزبان بررسی کنید.';elseif($free<33554432)sz_block('فضای دیسک','حداقل ۳۲ مگابایت فضای آزاد برای استخراج و کنترل نصب لازم است.','resource_limit');}return array_values(array_unique($warnings));
}
function sz_legacy(string $p):bool{
 return is_file($p)&&!is_link($p)&&realpath($p)===$p&&filesize($p)<=12000000&&hash_equals(SZ_INNER_WRAPPER,hash_file('sha256',$p));
}
function sz_owned(string $n,string $p):bool{
 $v=SZ_ARCHIVE_FILES[$n]??null;return is_array($v)&&is_file($p)&&!is_link($p)&&realpath($p)===$p&&filesize($p)===$v['bytes']&&hash_equals($v['sha256'],hash_file('sha256',$p));
}
function sz_host_plan(string $root):?array{
 $p=$root.'/.setup-host-plan.json';if(!su_exists($p))return null;
 if(!is_file($p)||is_link($p)||realpath($p)!==$p||(fileperms($p)&0077)!==0||filesize($p)>262144)su_fail('private_conflict');
 $plan=json_decode(file_get_contents($p),true,8,JSON_THROW_ON_ERROR);
 if(!is_array($plan)||($plan['format']??null)!=='sokna-host-plan-v1'||($plan['archive']??null)!==SU_ARCHIVE_SHA||!in_array($plan['mode']??null,[0600,0640,0644],true))su_fail('private_conflict');
 foreach(['merged','index','stub'] as $k){$plan[$k]=base64_decode($plan[$k]??'',true);if(!is_string($plan[$k])||$plan[$k]==='')su_fail('private_conflict');}
 if($plan['original']!==null){$plan['original']=base64_decode($plan['original'],true);if(!is_string($plan['original']))su_fail('private_conflict');sz_ht_safe($plan['original']);}
 if(!hash_equals(SZ_WEB_FILES['index.php']['sha256'],hash('sha256',$plan['index']))||!hash_equals(SZ_ARCHIVE_FILES['index.php']['sha256'],hash('sha256',$plan['stub'])))su_fail('private_conflict');
 return $plan;
}
function sz_merged_ht(?string $original,string $product):string{
 // The product's own rules remain exact; prefix a DirectoryIndex reset to avoid additive inheritance.
 $product=str_replace("DirectoryIndex index.php\n","DirectoryIndex disabled\nDirectoryIndex index.php\n",$product,$count);if($count!==1)su_fail('invalid_package');
 $product.="\n<FilesMatch \"^(?:php\\.ini|user\\.ini|sokna-install\\.php)$\">\n Require all denied\n</FilesMatch>\n";
 return ($original===null?'':$original.(str_ends_with($original,"\n")?'':"\n"))."\n# BEGIN SOKNA EVENTS MANAGED ROUTING\n".$product."# END SOKNA EVENTS MANAGED ROUTING\n";
}
function sz_dest(array $c,string $root,?array $st):array{
 $web=$c['web'];$plan=sz_host_plan($root);if($plan!==null&&$st===null)su_fail('private_conflict');$host=[];
 foreach(new FilesystemIterator($web,FilesystemIterator::SKIP_DOTS) as $f){$n=$f->getFilename();$p=$f->getPathname();
  if($f->isLink())sz_block($n,'پیوند نمادین در مقصد نصب مجاز نیست.','destination_not_empty');
  if(in_array($n,['setup-assets','setup-package','setup-check'],true)&&$f->isDir())continue;
  if($n==='index.php'&&$plan!==null&&(su_matches($p,$plan['stub'],0644)||su_matches($p,$plan['index'],0644)))continue;
  if(isset(SZ_ARCHIVE_FILES[$n])&&sz_owned($n,$p))continue;
  if($n==='SOKNA-EVENTS-CLEAN-INSTALL.zip'&&sz_retained_archive())continue;
  if($n==='.well-known'&&$f->isDir()){$host[]=$n;continue;}
  if($n==='cgi-bin'&&$f->isDir()&&!(new FilesystemIterator($p))->valid()){$host[]=$n;continue;}
  if($n==='sokna-install.php'){if(!sz_legacy($p))sz_block($n,'این فایل با نصاب تک‌فایلی معتبر همین محصول تطبیق ندارد؛ برای بررسی محفوظ بماند.','destination_not_empty');$host[]=$n;continue;}
  if(in_array($n,['.user.ini','php.ini'],true)){sz_ini_safe($n,sz_read_host($p));$host[]=$n;continue;}
  if($n==='.htaccess'){
   $v=sz_read_host($p,131072);if($plan!==null){if(!su_matches($p,$plan['merged'],$plan['mode'])&&!($st['phase']==='deploying'&&$plan['original']!==null&&su_matches($p,$plan['original'],$plan['mode'])))sz_block($n,'تنظیمات بعد از ثبت نسخه پشتیبان تغییر کرده است. ادامه نصب بدون بررسی مجاز نیست.');}
   else{if(!in_array(fileperms($p)&0777,[0600,0640,0644],true))sz_block($n,'مجوز فایل مسیریابی با انتشار امن سازگار نیست.');sz_ht_safe($v);}
   $host[]=$n;continue;
  }
  if($st!==null&&isset(SZ_WEB_FILES[$n])){if(!$f->isFile()||realpath($p)!==$p||(fileperms($p)&0777)!==0644||filesize($p)!==SZ_WEB_FILES[$n]['bytes']||!hash_equals(SZ_WEB_FILES[$n]['sha256'],hash_file('sha256',$p)))sz_block($n,'فایل مرحله قبلی با بسته امضاشده تطبیق ندارد.','file_conflict');continue;}
  if($st!==null&&$n==='private-location.php'&&su_matches($p,"<?php\nreturn ".var_export($root,true).";\n",0644))continue;
  sz_block($n,'فایل متعلق به میزبان یا بسته معتبر شناسایی نشد؛ برای حفاظت از سایت موجود دست‌نخورده باقی می‌ماند.','destination_not_empty');
 }
 if($plan!==null&&$st['phase']==='ready'&&!su_matches($web.'/.htaccess',$plan['merged'],$plan['mode']))sz_block('.htaccess','فایل مسیریابی مرحله آماده‌سازی تغییر کرده است.');
 sort($host);return $host;
}
function sz_plan_data(array $c,string $root,array $data):array{
 $p=$c['web'].'/.htaccess';$plan=sz_host_plan($root);
 if($plan===null){$original=su_exists($p)?sz_read_host($p):null;if($original!==null)sz_ht_safe($original);$mode=$original===null?0644:fileperms($p)&0777;if(!in_array($mode,[0600,0640,0644],true))sz_block('.htaccess','مجوز فعلی با انتشار امن سازگار نیست.');
  $stub=sz_read_host($c['web'].'/index.php');if(!hash_equals(SZ_ARCHIVE_FILES['index.php']['sha256'],hash('sha256',$stub)))sz_block('index.php','ورودی اولیه با بسته معتبر تطبیق ندارد.','file_conflict');
  $plan=['format'=>'sokna-host-plan-v1','archive'=>SU_ARCHIVE_SHA,'mode'=>$mode,'original'=>$original===null?null:base64_encode($original),'merged'=>base64_encode(sz_merged_ht($original,$data['web/.htaccess'])),'index'=>base64_encode($data['web/index.php']),'stub'=>base64_encode($stub)];
  su_write($root.'/.setup-host-plan.json',json_encode($plan,JSON_THROW_ON_ERROR),0600,false);$plan=sz_host_plan($root);
 }
 if(!hash_equals($plan['merged'],sz_merged_ht($plan['original'],$data['web/.htaccess']))||!hash_equals($plan['index'],$data['web/index.php']))su_fail('private_conflict');
 $data['web/.htaccess']=$plan['merged'];$data['web/index.php']=$plan['stub'];return $data;
}
function sz_replace_known(string $root,string $p,string $old,string $new,int $mode):void{
 if(su_matches($p,$new,$mode))return;
 if(!su_matches($p,$old,$mode))sz_block(basename($p),'محتوای فایل پس از بررسی تغییر کرده است.','file_conflict');
 if(stat($root)['dev']!==stat(dirname($p))['dev'])sz_block(basename($p),'مسیر خصوصی و مقصد روی فایل‌سیستم یکسان نیستند؛ انتشار اتمی ممکن نیست.');
 $tmp=$root.'/.setup-publish-'.bin2hex(random_bytes(12));try{su_write($tmp,$new,0600,false);if(!@chmod($tmp,$mode)||!su_matches($p,$old,$mode)||!@rename($tmp,$p)||!su_matches($p,$new,$mode))su_fail('write_failed');}finally{if(is_file($tmp)&&!is_link($tmp))@unlink($tmp);}
}
function sz_publish_ht(array $c,string $root):void{
 $plan=sz_host_plan($root);if(!$plan)su_fail('private_conflict');$p=$c['web'].'/.htaccess';
 if($plan['original']===null)su_write($p,$plan['merged'],$plan['mode'],true);else sz_replace_known($root,$p,$plan['original'],$plan['merged'],$plan['mode']);
}
function sz_rollback_ht_if_safe(array $c,string $root):void{
 $st=su_state($root,$c);if(($st['phase']??null)!=='deploying'||su_exists($root.'/install-state.json')||su_exists($root.'/config.json'))return;
 $plan=sz_host_plan($root);if(!$plan)return;$p=$c['web'].'/.htaccess';
 if(!su_matches($p,$plan['merged'],$plan['mode']))return; // Never replace external edits.
 if($plan['original']===null){if(!@unlink($p))su_fail('write_failed');}
 else sz_replace_known($root,$p,$plan['merged'],$plan['original'],$plan['mode']);
}
function sz_complete(array $c,string $root):array{
 // Only the authenticated installation's own, exact public files may be removed.
 $plan=sz_host_plan($root);if(!$plan)su_fail('already_installed');$p=$root.'/.universal.lock';if(!is_file($p)||is_link($p)||realpath($p)!==$p)su_fail('private_conflict');
 $lock=@fopen($p,'r+b');if(!$lock||!flock($lock,LOCK_EX|LOCK_NB))su_fail('busy');
 try{
  $st=su_state($root,$c);if(($st['phase']??null)!=='ready'||!su_matches($c['web'].'/.htaccess',$plan['merged'],$plan['mode']))su_fail('verification_failed');
  require_once SZ_ROOT.'/bootstrap.php';$i=sokna_load($root);
  [$db,$payment,$allocated]=\SoknaEvents\Install\Installer::installedConnection($i->readPrivate('config.json'),$root.'/core/schema.sql');
  if(!$payment||!$allocated||(int)$db->query('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()')->fetchColumn()!==31)su_fail('verification_failed');
  // Publish original product entry before cleaning the old wizard, so interruption cannot remove the only entry.
  sz_replace_known($root,SZ_ROOT.'/index.php',$plan['stub'],$plan['index'],0644);
  // Atomic replacement does not invalidate cached PHP bytecode. Invalidate this entry
  // before reporting success or removing the wizard; never reset unrelated sites' cache.
  if(function_exists('opcache_invalidate')){
   $active=function_exists('opcache_is_script_cached')&&@opcache_is_script_cached(SZ_ROOT.'/index.php');
   $invalidated=@opcache_invalidate(SZ_ROOT.'/index.php',true);
   if($active&&!$invalidated)sz_block('index.php','حافظه OPcache ورودی قبلی را نگه داشته است؛ میزبان باید امکان پاک‌سازی cache همین فایل را فراهم کند.','verification_failed');
  }
  clearstatcache(true,SZ_ROOT.'/index.php');
  if(sz_retained_archive())@unlink(SZ_ROOT.'/SOKNA-EVENTS-CLEAN-INSTALL.zip');
  if(sz_legacy(SZ_ROOT.'/sokna-install.php'))@unlink(SZ_ROOT.'/sokna-install.php');
  // Publish first. Keep a verified cleanup entry until nonessential owned files are removed.
  $essential=['setup.php','setup-engine.php','setup-package/manifest.json','setup-package/manifest.sig'];$pending=[];
  foreach(array_keys(SZ_ARCHIVE_FILES) as $n){if($n==='index.php'||in_array($n,$essential,true))continue;$p=SZ_ROOT.'/'.$n;if(sz_owned($n,$p))@unlink($p);if(su_exists($p))$pending[]=$n;}
  foreach(['setup-assets','setup-check'] as $n){$p=SZ_ROOT.'/'.$n;if(is_dir($p)&&!is_link($p))@rmdir($p);if(su_exists($p))$pending[]=$n;}
  foreach(['SOKNA-EVENTS-CLEAN-INSTALL.zip','sokna-install.php'] as $n)if(su_exists(SZ_ROOT.'/'.$n))$pending[]=$n;
  if(!$pending){foreach($essential as $n){$p=SZ_ROOT.'/'.$n;if(sz_owned($n,$p))@unlink($p);if(su_exists($p))$pending[]=$n;}if(is_dir(SZ_ROOT.'/setup-package')&&!is_link(SZ_ROOT.'/setup-package'))@rmdir(SZ_ROOT.'/setup-package');if(su_exists(SZ_ROOT.'/setup-package'))$pending[]='setup-package';}
  return array_values(array_unique($pending));
 }finally{flock($lock,LOCK_UN);fclose($lock);}
}

function sz_route_proof(array $c,string $token):string{
 if(!preg_match('/^[a-f0-9]{64}$/D',$token)||!hash_equals(SU_TOKEN_HASH,hash('sha256',$token)))su_fail('invalid_token');
 return hash_hmac('sha256',"sokna-routing-proof-v2\0".SU_ARCHIVE_SHA."\0".$c['origin']."\0".$c['prefix'],$token);
}
