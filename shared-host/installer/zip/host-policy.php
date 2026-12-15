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
 // Preserve raw INI bytes; reject automatic PHP execution, including quoted values.
 foreach(preg_split('/\r\n|\n|\r/',$raw) as $i=>$line){
  if(preg_match('/^\s*(auto_prepend_file|auto_append_file)\s*=\s*(.*)$/iD',$line,$m)&&!preg_match('/^\s*(?:none|"(?:none)?"|\'(?:none)?\')?\s*(?:;.*)?$/iD',$m[2]))sz_block($file,'خط '.($i+1).' — '.$m[1].': اجرای خودکار فایل PHP با نصب مستقل سازگار نیست.');
 }
}
// Tokenize Apache configuration arguments, not regular expressions over whole lines.
// Preserve regex backslashes; quoted backslash/quote follow Apache word semantics.
function sz_apache_words(string $s):array{
 $words=[];$i=0;$n=strlen($s);
 while($i<$n){
  while($i<$n&&($s[$i]===' '||$s[$i]==="\t"))++$i;if($i===$n)break;
  $q=in_array($s[$i],['"',"'"],true)?$s[$i++]:'';$word='';$closed=$q==='';
  while($i<$n){$ch=$s[$i++];if($q!==''&&$ch===$q){$closed=true;break;}
   if($q===''&&($ch===' '||$ch==="\t"))break;
   if($q===''&&in_array($ch,['"',"'"],true))throw new InvalidArgumentException('quote');
   if($ch==='\\'&&$i<$n&&($s[$i]==='\\'||($q!==''&&$s[$i]===$q)))$ch=$s[$i++];
   $word.=$ch;
  }
  if(!$closed||($q!==''&&$i<$n&&!in_array($s[$i],[' ',"\t"],true)))throw new InvalidArgumentException('quote');
  $words[]=$word;if(count($words)>64)throw new InvalidArgumentException('arguments');
 }
 return $words;
}
function sz_challenge_pattern(string $pattern,bool $condition):bool{
 $start=$condition?'!^/':'^';
 foreach(['\\.well-known/','.well-known/'] as $dot)foreach(['acme-challenge','pki-validation','cpanel-dcv'] as $name){
  $prefix=$start.$dot.$name;if(!str_starts_with($pattern,$prefix))continue;$tail=substr($pattern,strlen($prefix));
  if($tail===''||$tail==='$')return true;
  if(!str_starts_with($tail,'/'))continue;
  if(!$condition)return in_array($tail,['/','/$','/.*','/.*$'],true);
  return strspn($tail,'/abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789_[]$+?*.^\\-')===strlen($tail)&&@preg_match('~'.substr($pattern,1).'~','')!==false;
 }
 return false;
}
function sz_module_present(string $name,array $modules):bool{
 // Only positive evidence, never infer absence from the SAPI or server banner.
 $aliases=[$name];
 $known=['rewrite_module'=>'mod_rewrite','headers_module'=>'mod_headers','mime_module'=>'mod_mime','dir_module'=>'mod_dir','ssl_module'=>'mod_ssl','proxy_fcgi_module'=>'mod_proxy_fcgi'];
 if(isset($known[$name]))$aliases[]=$known[$name];
 foreach($known as $id=>$file)if($name===$file.'.c')$aliases=array_merge($aliases,[$id,$file]);
 return (bool)array_intersect($aliases,$modules);
}
function sz_probe_catalog():array{return ['php_module','php5_module','php7_module','php8_module','mod_php.c','mod_php5.c','mod_php7.c','mod_php8.c','lsapi_module','mod_lsapi.c','suphp_module','mod_suphp.c','proxy_fcgi_module','mod_proxy_fcgi.c','fcgid_module','mod_fcgid.c','rewrite_module','mod_rewrite.c','headers_module','mod_headers.c','mime_module','mod_mime.c','dir_module','mod_dir.c','ssl_module','mod_ssl.c','expires_module','mod_expires.c','deflate_module','mod_deflate.c','filter_module','mod_filter.c','security2_module','mod_security2.c','brotli_module','mod_brotli.c','pagespeed_module','mod_pagespeed.c','LiteSpeed'];}
function sz_probe_mask():string{
 $mask='';foreach(sz_probe_catalog() as $i=>$name){
  $key='SOKNA_INSTALL_MODULE_'.str_pad((string)$i,2,'0',STR_PAD_LEFT);
  // Only server environment variables, never HTTP_* or a client-supplied header.
  $values=[];foreach([$key,'REDIRECT_'.$key] as $k)if(isset($_SERVER[$k]))$values[]=$_SERVER[$k];
  $v=count(array_unique($values,SORT_REGULAR))===1?$values[0]:null;
  $mask.=in_array($v,['1','2'],true)?$v:'0';
 }return $mask;
}
function sz_inactive_modules(string $mask):array{
 $names=sz_probe_catalog();if(strlen($mask)!==count($names)||!preg_match('/^[012]+$/D',$mask))su_fail('routing_unverified');
 $inactive=[];foreach($names as $i=>$name){if($mask[$i]==='1')$inactive[]=$name;elseif($mask[$i]==='2')$inactive[]='!'.$name;}return $inactive;
}
function sz_metadata_directive(string $name,array $a):bool{
 // Standard metadata-only directives, constrained to non-executable extensions.
 // Do not infer safety for unknown handlers, auth, proxy, filters, code loaders,
 // redirects or arbitrary Header values. Preserve original bytes in all cases.
 $extensions=['.txt','.html','.htm','.css','.js','.json','.xml','.png','.jpg','.jpeg','.gif','.webp','.avif','.ico','.svg','.woff','.woff2','.ttf','.otf','.pdf','.mp4','.webm','.mp3','.ogg','.wav','.gz','.br'];
 $exts=fn(array $v)=>$v&&!array_diff(array_map('strtolower',$v),$extensions);
 $token=fn(string $v)=>preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,39}$/D',$v)===1;
 if($name==='addlanguage'&&count($a)>=2&&$token($a[0])&&$exts(array_slice($a,1)))return true;
 if($name==='defaultlanguage'&&count($a)===1&&$token($a[0]))return true;
 if($name==='languagepriority'&&$a&&count(array_filter($a,$token))===count($a))return true;
 if($name==='fileetag'&&$a&&!array_diff(array_map(fn($v)=>strtolower(ltrim($v,'+-')),$a),['none','all','inode','mtime','size']))return true;
 if($name==='addencoding'&&count($a)>=2&&in_array(strtolower($a[0]),['gzip','x-gzip','br','compress','x-compress'],true)&&!array_diff(array_slice($a,1),['.gz','.br']))return true;
 if($name==='addtype'&&count($a)>=2){
  // Type-to-extension mapping, not a list of complete directive lines. No PHP,
  // CGI or executable handler MIME, and product extensions keep their proper type.
  $types=['text/plain'=>['.txt'],'text/html'=>['.html','.htm'],'text/css'=>['.css'],'text/javascript'=>['.js'],'application/javascript'=>['.js'],'application/json'=>['.json'],'application/xml'=>['.xml'],'text/xml'=>['.xml'],'application/pdf'=>['.pdf'],'image/png'=>['.png'],'image/jpeg'=>['.jpg','.jpeg'],'image/gif'=>['.gif'],'image/webp'=>['.webp'],'image/avif'=>['.avif'],'image/x-icon'=>['.ico'],'image/vnd.microsoft.icon'=>['.ico'],'image/svg+xml'=>['.svg'],'font/woff'=>['.woff'],'font/woff2'=>['.woff2'],'font/ttf'=>['.ttf'],'font/otf'=>['.otf'],'video/mp4'=>['.mp4'],'video/webm'=>['.webm'],'audio/mpeg'=>['.mp3'],'audio/ogg'=>['.ogg'],'audio/wav'=>['.wav'],'application/gzip'=>['.gz']];
  return isset($types[strtolower($a[0])])&&!array_diff(array_map('strtolower',array_slice($a,1)),$types[strtolower($a[0])]);
 }
 return false;
}
function sz_ht_safe(string $raw,?string $prefix=null,?array $modules=null,array $inactiveEvidence=[],bool $inspection=false):void{
 if($modules===null&&PHP_SAPI==='apache2handler'&&function_exists('apache_get_modules'))$modules=apache_get_modules();
 $modules??=[];
 if(preg_match('/^\s*#\s*(?:BEGIN|END) SOKNA EVENTS MANAGED ROUTING\s*$/mi',$raw))sz_block('.htaccess','بلوک مدیریت‌شده قبلی شناسایی شد؛ نصب تازه روی مقصد موجود مجاز نیست.');
 $stack=[];$conds=[];$lines=preg_split('/\r\n|\n|\r/',$raw);$count=count($lines);
 for($i=0;$i<$count;++$i){
  $lineNo=$i+1;$line=$lines[$i];$s=trim($line);if($s===''||str_starts_with($s,'#'))continue;
  $directive='';$bad=function(string $reason='اثر این دستور بر مسیر یا حفاظت سامانه هنوز قابل تأیید نیست.',string $code='host_settings_conflict')use($lineNo,&$directive):never{
   sz_block('.htaccess','خط '.$lineNo.($directive!==''?' — '.$directive:'').'؛ '.$reason.' فایل اصلی محفوظ است.',$code);
  };
  while(str_ends_with($line,'\\')){if(++$i>=$count)$bad('ادامه خط ناقص است.');$line=substr($line,0,-1).$lines[$i];if(strlen($line)>8192)$bad('طول دستور بیش از حد قابل بررسی است.');}
  $s=trim($line);if(strlen($s)>8192||preg_match('/[\x00-\x08\x0a-\x1f\x7f]/',$s))$bad('ساختار دستور قابل بررسی نیست.');
  $section=str_starts_with($s,'<');if($section){if(!str_ends_with($s,'>'))$bad('بخش تنظیمات ناقص است.');$s=substr($s,1,-1);}
  try{$a=sz_apache_words($s);}catch(InvalidArgumentException $e){$bad('نقل‌قول یا آرگومان قابل بررسی نیست.');}
  $name=strtolower(array_shift($a)??'');$directive=preg_match('~^/?[a-z][a-z0-9_]{0,40}$~D',$name)?$name:'';
  $scope='root';foreach($stack as $frame)if($frame['scope']!=='root')$scope=$frame['scope'];
  if($section){
   if($conds)$bad('شرط مسیریابی بدون قاعده کامل مانده است.');
   if(str_starts_with($name,'/')){if($a||!$stack||array_pop($stack)['name']!==substr($name,1))$bad('بخش تنظیمات درست بسته نشده است.');continue;}
   if(count($stack)>=8)$bad('ساختار بخش تنظیمات قابل بررسی نیست.');
   if($scope==='inactive'){
    if(!preg_match('/^[a-z][a-z0-9_]{0,40}$/D',$name))$bad('ساختار بخش غیرفعال قابل بررسی نیست.');
    $stack[]=['name'=>$name,'scope'=>'inactive'];continue;
   }
   if(count($a)!==1)$bad('ساختار بخش تنظیمات قابل بررسی نیست.');
   if($name==='ifmodule'&&preg_match('/^!?[a-z0-9_][a-z0-9_.-]*$/iD',$a[0])){
    // A negated condition whose module is positively known loaded is inactive.
    $inactive=$inspection||in_array($a[0],$inactiveEvidence,true)||(str_starts_with($a[0],'!')&&sz_module_present(substr($a[0],1),$modules));
    $stack[]=['name'=>$name,'scope'=>$inactive?'inactive':'root'];continue;
   }
   if($scope!=='root')$bad('بخش تودرتوی فایل قابل بررسی نیست.');
   // PHP handler scopes are intentionally limited to PHP extensions. Deny-only scopes
   // may protect dot files and conventional host INI files, never grant access.
   $phpPatterns=['\\.php$','\\.php[0-9]?$','\\.(php|phtml)$','\\.(?:php|phtml)$','\\.(php|php8|phtml)$','\\.(?:php|php8|phtml)$','\\.ph(p[0-9]?|tml)$'];
   $denyPatterns=['^\\.','^\\.ht','^\\.(htaccess|htpasswd)$','^\\.(?:htaccess|htpasswd)$','^(\\.user\\.ini|php\\.ini)$','^(?:\\.user\\.ini|php\\.ini)$','^\\.env$'];
   if($name==='filesmatch'&&in_array(strtolower($a[0]),$phpPatterns,true)){$stack[]=['name'=>$name,'scope'=>'php'];continue;}
   if(($name==='filesmatch'&&in_array(strtolower($a[0]),$denyPatterns,true))||($name==='files'&&in_array(strtolower($a[0]),['.htaccess','.htpasswd','.user.ini','php.ini','.env'],true))){$stack[]=['name'=>$name,'scope'=>'deny'];continue;}
   $bad('دامنه اثر این بخش بر فایل‌های محصول مشخص نیست.','host_settings_unverified');
  }
  if($scope==='inactive')continue;
  if($scope==='deny'){
   if(($name==='require'&&array_map('strtolower',$a)===['all','denied'])||($name==='order'&&count($a)===1&&strtolower($a[0])==='allow,deny')||($name==='deny'&&array_map('strtolower',$a)===['from','all']))continue;
   $bad('فقط محدودیت دسترسیِ مشخص در بخش حفاظتی قابل ادغام است.');
  }
  if($conds&&!in_array($name,['rewritecond','rewriterule'],true))$bad('شرط مسیریابی بدون قاعده کامل مانده است.');
  $handler='~^(?:application/)?x-httpd-(?:(?:ea-|alt-)?php[0-9]{0,2}|lsphp[0-9]{0,2})(?:___lsphp)?$~iD';
  if(in_array($name,['php_value','php_flag'],true)&&count($a)===2){
   $key=strtolower($a[0]);
   if(in_array($key,['auto_prepend_file','auto_append_file'],true)){if(in_array(strtolower($a[1]),['','none'],true))continue;$bad('اجرای خودکار فایل PHP با نصب مستقل سازگار نیست.');}
   // Resources, locale, upload, logging and session tuning are host-owned. Code loaders,
   // session handlers, auth/cookie overrides and unrelated settings are not inferred safe.
   if(in_array($key,['display_errors','display_startup_errors','log_errors','error_reporting','max_execution_time','max_input_time','max_input_vars','max_input_nesting_level','memory_limit','post_max_size','upload_max_filesize','max_file_uploads','file_uploads','upload_tmp_dir','session.gc_maxlifetime','session.gc_probability','session.gc_divisor','session.save_path','zlib.output_compression','zlib.output_compression_level','output_buffering','implicit_flush','date.timezone','default_charset','allow_url_fopen','short_open_tag'],true))continue;
   $bad('اثر این تنظیم PHP بر اجرای مستقل محصول نیازمند بررسی است.','host_settings_unverified');
  }
  if(in_array($name,['addhandler','addtype'],true)&&count($a)>=2&&preg_match($handler,$a[0])&&count(array_filter(array_slice($a,1),fn($v)=>preg_match('/^\.(?:php[0-9]{0,2}|phtml)$/iD',$v)))===count($a)-1)continue;
  if($name==='sethandler'&&$scope==='php'&&count($a)===1){
   if(preg_match($handler,$a[0])||(preg_match('~^proxy:unix:/[a-zA-Z0-9_./-]+\.sock\|fcgi://localhost/?$~D',$a[0])&&!preg_match('~(?:^|/)\.\.(?:/|$)~',$a[0])))continue;
   $bad('PHP handler باید محدود به PHP و پردازشگر محلی مشخص باشد.');
  }
  if($scope!=='root')$bad('دستور مسیریابی یا دسترسی در بخش PHP قابل ادغام نیست.');
  if(sz_metadata_directive($name,$a))continue;
  if($name==='rewriteengine'&&array_map('strtolower',$a)===['on'])continue;
  if($name==='rewritebase'&&count($a)===1&&preg_match('~^/(?:[a-zA-Z0-9_-]+/)*$~D',$a[0])&&($prefix===null||$a[0]===$prefix.'/'))continue;
  if($name==='rewritecond'&&count($a)>=2&&count($a)<=3&&(count($a)===2||strtoupper($a[2])==='[NC]')){
   if($a[0]==='%{HTTPS}'&&in_array(strtolower($a[1]),['off','!=on','^off$'],true)){$conds[]='ssl';continue;}
   // ACME/cPanel DCV exceptions may precede or follow the HTTPS condition. Scope is
   // confined to the known challenge prefix, without OR/skip or substitution.
   if($a[0]==='%{REQUEST_URI}'&&sz_challenge_pattern($a[1],true)){$conds[]='challenge';continue;}
   $bad('شرط مسیریابی خارج از تغییر مسیر HTTPS و استثنای تأیید دامنه است.');
  }
  if($name==='rewriterule'&&count($a)===3){
   $flags=strtoupper($a[2]);$target=$a[1];$pattern=$a[0];
   $sslFlags=preg_match('/^\[(?:R(?:=30[1278])?,L|L,R(?:=30[1278])?|R(?:=30[1278])?,END|END,R(?:=30[1278])?)\]$/D',$flags);
   if(in_array('ssl',$conds,true)&&$sslFlags&&in_array($pattern,['^','^(.*)$','^.*$','^(.*)','.*'],true)&&in_array($target,['https://%{HTTP_HOST}%{REQUEST_URI}','https://%{HTTP_HOST}/$1','https://%{SERVER_NAME}%{REQUEST_URI}','https://%{SERVER_NAME}/$1'],true)&&(!str_ends_with($target,'$1')||in_array($pattern,['^(.*)$','^(.*)'],true))){$conds=[];continue;}
   if(!$conds&&$target==='-'&&in_array($flags,['[L]','[END]'],true)&&sz_challenge_pattern($pattern,false))continue;
   $bad('این قاعده می‌تواند مسیرهای محصول را تغییر دهد؛ بازنویسی سایت یا تغییر مقصد مجاز نیست.');
  }
  if($name==='directoryindex'&&$a&&count(array_filter($a,fn($v)=>preg_match('/^(?:disabled|[a-zA-Z0-9_-]+\.(?:php|html?|php[0-9]+))$/iD',$v)))===count($a))continue;
  if($name==='options'&&$a&&count(array_diff(array_map('strtolower',$a),['-indexes','-multiviews','+followsymlinks','+symlinksifownermatch','-execcgi','-includes']))===0)continue;
  if($name==='suphp_configpath'&&count($a)===1&&preg_match('~^/[a-zA-Z0-9_/. -]+$~D',$a[0])&&!preg_match('~(?:^|/)\.\.(?:/|$)~',$a[0]))continue;
  if($name==='adddefaultcharset'&&count($a)===1&&preg_match('/^[a-zA-Z0-9_-]{1,48}$/D',$a[0]))continue;
  if($name==='addcharset'&&count($a)>=2&&preg_match('/^[a-zA-Z0-9_-]{1,48}$/D',$a[0])&&!array_diff(array_slice($a,1),['.txt','.html','.htm','.css','.js','.json','.xml']))continue;
  if($name==='addtype'&&count($a)>=2){$types=['text/plain'=>['.txt'],'text/html'=>['.html','.htm'],'text/css'=>['.css'],'text/javascript'=>['.js'],'application/javascript'=>['.js'],'image/png'=>['.png'],'application/json'=>['.json'],'font/woff2'=>['.woff2']];if(isset($types[strtolower($a[0])])&&!array_diff(array_slice($a,1),$types[strtolower($a[0])]))continue;}
  if($name==='header'){
   if(in_array(strtolower($a[0]??''),['always','onsuccess'],true))array_shift($a);
   if(count($a)===3&&strtolower($a[0])==='set'){$h=strtolower($a[1]);$v=strtolower($a[2]);if(($h==='x-content-type-options'&&$v==='nosniff')||($h==='x-frame-options'&&in_array($v,['deny','sameorigin'],true))||($h==='referrer-policy'&&in_array($v,['no-referrer','same-origin','strict-origin','strict-origin-when-cross-origin'],true))||($h==='strict-transport-security'&&preg_match('/^max-age=\d+(?:;\s*includesubdomains)?(?:;\s*preload)?$/D',$v)))continue;}
   $bad('اثر سرآیند میزبان بر پاسخ، نشست یا حفاظت سامانه نیازمند بررسی است.','host_settings_unverified');
  }
  $bad('اثر دستور شناخته‌نشده بر محصول هنوز اثبات نشده است.','host_settings_unverified');
 }
 if($stack||$conds)sz_block('.htaccess','بخش تنظیمات میزبان یا شرط مسیریابی کامل نیست؛ هیچ تغییری اعمال نشد.');
}
function sz_limits(array $c,string $root):array{
 foreach(['auto_prepend_file','auto_append_file'] as $setting)if(!in_array(strtolower(trim((string)ini_get($setting))),['','none'],true))sz_block('.user.ini / PHP',$setting.': اجرای خودکار فایل PHP در محیط مؤثر این مقصد با نصب مستقل سازگار نیست.');
 $time=(int)ini_get('max_execution_time');if($time!==0&&$time<30)sz_block('.user.ini / PHP','زمان اجرای PHP کمتر از ۳۰ ثانیه است. مقدار max_execution_time را در پنل میزبان برای این مقصد افزایش دهید.','resource_limit');
 $mem=ini_get('memory_limit');if(is_string($mem)&&$mem!=='-1'&&preg_match('/^\s*(\d+)\s*([KMG]?)\s*$/iD',$mem,$m)){ $factor=[''=>1,'K'=>1024,'M'=>1048576,'G'=>1073741824][strtoupper($m[2])];if((float)$m[1]*$factor<67108864)sz_block('.user.ini / PHP','حد حافظه PHP کمتر از ۶۴ مگابایت است. memory_limit را در پنل میزبان افزایش دهید.','resource_limit');}
 $warnings=[];foreach(array_unique([$c['web'],is_dir($root)?$root:dirname($root)]) as $p){$free=function_exists('disk_free_space')?@disk_free_space($p):false;if($free===false)$warnings[]='فضای آزاد دیسک از PHP قابل سنجش نیست؛ حداقل ۳۲ مگابایت فضای آزاد را در پنل میزبان بررسی کنید.';elseif($free<33554432)sz_block('فضای دیسک','حداقل ۳۲ مگابایت فضای آزاد برای استخراج و کنترل نصب لازم است.','resource_limit');}// The extracted installer does not need a web upload, but future ordinary maintenance does.
 // Report effective upload capability before setup; do not overwrite host-owned settings.
 $q=static function(string $v):?int{if(trim($v)==='-1')return -1;if(!preg_match('/^\s*([0-9]+)\s*([KMG]?)\s*$/iD',$v,$m))return null;$n=(int)$m[1];$f=[''=>1,'K'=>1024,'M'=>1048576,'G'=>1073741824][strtoupper($m[2])];return $n>intdiv(PHP_INT_MAX,$f)?null:$n*$f;};
 $u=$q((string)ini_get('upload_max_filesize'));$p=$q((string)ini_get('post_max_size'));$cap=34603008;
 if(!filter_var(ini_get('file_uploads'),FILTER_VALIDATE_BOOLEAN)||(int)ini_get('max_file_uploads')<1)$warnings[]='به‌روزرسانی آینده: دریافت فایل در PHP این دامنه غیرفعال است.';
 elseif($u===null||$p===null)$warnings[]='به‌روزرسانی آینده: سقف مؤثر دریافت فایل از PHP قابل تشخیص نیست.';
 else{$cap=min($cap,$u<=0?$cap:$u,$p<=0?$cap:max(0,$p-65536));if($cap<34603008)$warnings[]='به‌روزرسانی آینده: سقف مؤثر بسته در این محیط '.number_format($cap/1048576,2,'.','').' MiB است؛ بسته‌های بزرگ‌تر نیازمند بررسی ظرفیت میزبان‌اند.';}
 $configured=trim((string)ini_get('upload_tmp_dir'));$system=function_exists('sys_get_temp_dir')?sys_get_temp_dir():null;
 $writable=static function(?string $p):?bool{if($p===null||$p===''||!function_exists('is_dir')||!function_exists('is_writable'))return null;return @is_dir($p)&&@is_writable($p);};$a=$writable($configured);$b=$writable($system);
 if($a!==true&&$b!==true)$warnings[]=($configured===''||$a===false)&&$b===false?'به‌روزرسانی آینده: پوشه موقت قابل دسترس و نوشتن برای بارگذاری PHP مشاهده نشد.':'به‌روزرسانی آینده: دسترسی پوشه موقت PHP قابل تشخیص نیست.';
 return array_values(array_unique($warnings));
}
function sz_legacy(string $p):bool{
 return is_string(SZ_INNER_WRAPPER)&&is_file($p)&&!is_link($p)&&realpath($p)===$p&&filesize($p)<=12000000&&hash_equals(SZ_INNER_WRAPPER,hash_file('sha256',$p));
}
function sz_owned(string $n,string $p):bool{
 $v=SZ_ARCHIVE_FILES[$n]??null;return is_array($v)&&is_file($p)&&!is_link($p)&&realpath($p)===$p&&filesize($p)===$v['bytes']&&hash_equals($v['sha256'],hash_file('sha256',$p));
}
function sz_host_plan(string $root):?array{
 $p=$root.'/.setup-host-plan.json';if(!su_exists($p))return null;
 if(!is_file($p)||is_link($p)||realpath($p)!==$p||(fileperms($p)&0077)!==0||filesize($p)>524288)su_fail('private_conflict');
 $plan=json_decode(file_get_contents($p),true,8,JSON_THROW_ON_ERROR);
 if(!is_array($plan)||($plan['format']??null)!=='sokna-host-plan-v1'||($plan['archive']??null)!==SU_ARCHIVE_SHA||!is_int($plan['mode']??null)||$plan['mode']<0||$plan['mode']>0777)su_fail('private_conflict');
 $plan['routing']=$plan['routing']??'rewrite';if(!in_array($plan['routing'],['rewrite','direct'],true)||($plan['routing']==='direct'&&!(defined('SZ_STANDALONE')&&SZ_STANDALONE))||($plan['routing']==='rewrite'&&!in_array($plan['mode'],[0600,0640,0644],true)))su_fail('private_conflict');
 foreach(['merged','index','stub'] as $k){$plan[$k]=base64_decode($plan[$k]??'',true);if(!is_string($plan[$k])||($plan[$k]===''&&($k!=='merged'||$plan['routing']!=='direct')))su_fail('private_conflict');}
 if($plan['original']!==null){$plan['original']=base64_decode($plan['original'],true);if(!is_string($plan['original']))su_fail('private_conflict');if($plan['routing']==='rewrite')sz_ht_safe($plan['original'],null,null,sz_inactive_modules($plan['module_mask']??str_repeat('0',count(sz_probe_catalog()))));}
 if(!hash_equals(SZ_WEB_FILES['index.php']['sha256'],hash('sha256',$plan['index']))||!hash_equals(SZ_ARCHIVE_FILES['index.php']['sha256'],hash('sha256',$plan['stub'])))su_fail('private_conflict');
 return $plan;
}
function sz_plan_ht_matches(array $c,array $plan):bool{
 $p=$c['web'].'/.htaccess';
 if(($plan['routing']??'rewrite')==='direct'&&$plan['original']===null)return !su_exists($p);
 return su_matches($p,$plan['merged'],$plan['mode']);
}
function sz_pointer_bytes(string $root):string{
 return defined('SZ_STANDALONE')&&SZ_STANDALONE?sz_private_pointer($root):"<?php\nreturn ".var_export($root,true).";\n";
}
function sz_merged_ht(?string $original,string $product,string $prefix):string{
 // The product's own rules remain exact; prefix a DirectoryIndex reset to avoid additive inheritance.
 $product=str_replace("DirectoryIndex index.php\n","DirectoryIndex disabled\nDirectoryIndex index.php\n",$product,$count);if($count!==1)su_fail('invalid_package');
 // Proof route is active only while the exact installer probe file exists.
 if(!preg_match('~^(?:/[a-zA-Z0-9_-]+)*$~D',$prefix))su_fail('invalid_destination');
 $verification="RewriteCond %{DOCUMENT_ROOT}".$prefix."/setup-check/api.php -f\nRewriteRule ^api/setup-preflight$ setup-check/api.php [END]\n";
 // Keep the accepted legacy entry points, but only the wizard may authorize a
 // restore before DDL. The marker contains no credential and dotfile access is denied.
 $verification.="RewriteCond %{REQUEST_METHOD} =POST\nRewriteRule ^install\\.php(?:/|$) - [NC,F,END]\n";
 $verification.="RewriteCond %{REQUEST_METHOD} =POST\nRewriteCond %{DOCUMENT_ROOT}".$prefix."/.sokna-events-restore-ready !-f\nRewriteRule ^restore\\.php(?:/|$) - [NC,F,END]\n";
 $product=str_replace("RewriteEngine On\n","RewriteEngine On\n".$verification,$product,$count);if($count!==1)su_fail('invalid_package');
 $product.="\n<FilesMatch \"(?i:\\.zip)$\">\n Require all denied\n</FilesMatch>\n";
 $product.="\n<FilesMatch \"^(?:php\\.ini|user\\.ini|sokna-install\\.php)$\">\n Require all denied\n</FilesMatch>\n";
 return ($original===null?'':$original.(str_ends_with($original,"\n")?'':"\n"))."\n# BEGIN SOKNA EVENTS MANAGED ROUTING\n".$product."# END SOKNA EVENTS MANAGED ROUTING\n";
}
function sz_dest(array $c,string $root,?array $st,bool $inspection=false,bool $priorPreparation=false):array{
 $web=$c['web'];$plan=$priorPreparation?null:sz_host_plan($root);if($plan!==null&&$st===null)su_fail('private_conflict');$host=[];sz_archive_paths();
 foreach(new FilesystemIterator($web,FilesystemIterator::SKIP_DOTS) as $f){$n=$f->getFilename();$p=$f->getPathname();
  if($f->isLink())sz_block($n,'پیوند نمادین در مقصد نصب مجاز نیست.','destination_not_empty');
  if(in_array($n,['setup-assets','setup-package','setup-check'],true)&&$f->isDir())continue;
  if($n==='index.php'&&$plan!==null&&(su_matches($p,$plan['stub'],0644)||su_matches($p,$plan['index'],0644)))continue;
  if(isset(SZ_ARCHIVE_FILES[$n])&&sz_owned($n,$p))continue;
  if(preg_match('/\.zip$/iD',$n)){if(sz_retained_archive($p)!==null){$host[]=$n;continue;}sz_block($n,'اصالت یا ایمنی این آرشیو تأیید نشد. فایل حذف نمی‌شود؛ آن را برای نگهداری به فضای خصوصی خارج از وب منتقل کنید.','destination_not_empty');}
  if($n==='.well-known'&&$f->isDir()){$host[]=$n;continue;}
  if($n==='cgi-bin'&&$f->isDir()&&!(new FilesystemIterator($p))->valid()){$host[]=$n;continue;}
  if($n==='.sokna-events-restore-ready'&&$plan!==null&&($st['phase']??null)==='ready'&&su_matches($p,sz_restore_marker(),0644))continue;
  if($n==='sokna-install.php'){if(!sz_legacy($p))sz_block($n,'این فایل با نصاب تک‌فایلی معتبر همین محصول تطبیق ندارد؛ برای بررسی محفوظ بماند.','destination_not_empty');$host[]=$n;continue;}
  if(in_array($n,['.user.ini','php.ini'],true)){$raw=sz_read_host($p);if(!(defined('SZ_STANDALONE')&&SZ_STANDALONE))sz_ini_safe($n,$raw);$host[]=$n;continue;}
  if($n==='.htaccess'){
   $v=sz_read_host($p,131072);if($plan!==null){if(!sz_plan_ht_matches($c,$plan)&&!($st['phase']==='deploying'&&$plan['original']!==null&&su_matches($p,$plan['original'],$plan['mode'])))sz_block($n,'تنظیمات بعد از ثبت نسخه پشتیبان تغییر کرده است. ادامه نصب بدون بررسی مجاز نیست.');}
   else if(!(defined('SZ_STANDALONE')&&SZ_STANDALONE)){if(!in_array(fileperms($p)&0777,[0600,0640,0644],true))sz_block($n,'مجوز فایل مسیریابی با انتشار امن سازگار نیست.');try{sz_ht_safe($v,$c['prefix'],null,$GLOBALS['sz_inactive_evidence']??[],$inspection);}catch(RuntimeException $e){if(!$inspection||$e->getMessage()!=='host_settings_unverified')throw $e;$GLOBALS['sz_deferred_host']=true;unset($GLOBALS['sz_blocker']);}}
   $host[]=$n;continue;
  }
  if($st!==null&&isset(SZ_WEB_FILES[$n])){if(!$f->isFile()||realpath($p)!==$p||(fileperms($p)&0777)!==0644||filesize($p)!==SZ_WEB_FILES[$n]['bytes']||!hash_equals(SZ_WEB_FILES[$n]['sha256'],hash_file('sha256',$p)))sz_block($n,'فایل مرحله قبلی با بسته امضاشده تطبیق ندارد.','file_conflict');continue;}
  if($st!==null&&$n==='private-location.php'&&su_matches($p,sz_pointer_bytes($root),0644))continue;
  sz_block($n,'فایل متعلق به میزبان یا بسته معتبر شناسایی نشد؛ برای حفاظت از سایت موجود دست‌نخورده باقی می‌ماند.','destination_not_empty');
 }
 if($plan!==null&&isset($plan['host_snapshot'])&&!hash_equals($plan['host_snapshot'],sz_host_snapshot($c,$plan)))sz_block('.user.ini / PHP','تنظیم میزبان پس از تأیید تغییر کرده است.');
 if($plan!==null&&$st['phase']==='ready'&&!sz_plan_ht_matches($c,$plan))sz_block('.htaccess','فایل مسیریابی مرحله آماده‌سازی تغییر کرده است.');
 sort($host);return $host;
}
function sz_plan_data(array $c,string $root,array $data):array{
 $p=$c['web'].'/.htaccess';$plan=sz_host_plan($root);
 if($plan===null){$original=su_exists($p)?sz_read_host($p,131072):null;$direct=defined('SZ_STANDALONE')&&SZ_STANDALONE;
  if(!$direct&&$original!==null)sz_ht_safe($original,$c['prefix'],null,$GLOBALS['sz_inactive_evidence']??[]);
  if($direct){$GLOBALS['sz_host_snapshot']=sz_host_snapshot($c,null);}elseif(!isset($GLOBALS['sz_host_snapshot'],$GLOBALS['sz_module_mask'])||!hash_equals($GLOBALS['sz_host_snapshot'],sz_host_snapshot($c,null)))su_fail('routing_unverified');$mode=$original===null?0644:fileperms($p)&0777;if(!$direct&&!in_array($mode,[0600,0640,0644],true))sz_block('.htaccess','مجوز فعلی با انتشار امن سازگار نیست.');
  $stub=sz_read_host($c['web'].'/index.php');if(!hash_equals(SZ_ARCHIVE_FILES['index.php']['sha256'],hash('sha256',$stub)))sz_block('index.php','ورودی اولیه با بسته معتبر تطبیق ندارد.','file_conflict');
  $routing=$direct?'direct':'rewrite';
  $plan=['format'=>'sokna-host-plan-v1','routing'=>$routing,'archive'=>SU_ARCHIVE_SHA,'mode'=>$mode,'module_mask'=>$direct?null:$GLOBALS['sz_module_mask'],'host_snapshot'=>$GLOBALS['sz_host_snapshot'],'original'=>$original===null?null:base64_encode($original),'merged'=>base64_encode($routing==='direct'?($original??''):sz_merged_ht($original,$data['web/.htaccess'],$c['prefix'])),'index'=>base64_encode($data['web/index.php']),'stub'=>base64_encode($stub)];
  su_write($root.'/.setup-host-plan.json',json_encode($plan,JSON_THROW_ON_ERROR),0600,false);$plan=sz_host_plan($root);
 }
 if(($GLOBALS['sz_route_mode']??'rewrite')!==$plan['routing']||!hash_equals($plan['merged'],$plan['routing']==='direct'?($plan['original']??''):sz_merged_ht($plan['original'],$data['web/.htaccess'],$c['prefix']))||!hash_equals($plan['index'],$data['web/index.php']))su_fail('private_conflict');
 if($plan['routing']==='direct'){
  if(isset($data['private/routing-mode.json']))su_fail('invalid_package');
  $data['private/routing-mode.json']="{\"format\":1,\"mode\":\"direct\"}\n";unset($data['web/.htaccess']);
 }else $data['web/.htaccess']=$plan['merged'];$data['web/index.php']=$plan['stub'];return $data;
}
function sz_replace_known(string $root,string $p,string $old,string $new,int $mode):void{
 if(su_matches($p,$new,$mode))return;
 if(!su_matches($p,$old,$mode))sz_block(basename($p),'محتوای فایل پس از بررسی تغییر کرده است.','file_conflict');
 if(stat($root)['dev']!==stat(dirname($p))['dev'])sz_block(basename($p),'مسیر خصوصی و مقصد روی فایل‌سیستم یکسان نیستند؛ انتشار اتمی ممکن نیست.');
 $tmp=$root.'/.setup-publish-'.bin2hex(random_bytes(12));try{su_write($tmp,$new,0600,false);if(!@chmod($tmp,$mode)||!su_matches($p,$old,$mode)||!@rename($tmp,$p)||!su_matches($p,$new,$mode))su_fail('write_failed');}finally{if(is_file($tmp)&&!is_link($tmp))@unlink($tmp);}
}
function sz_publish_ht(array $c,string $root):void{
 $plan=sz_host_plan($root);if(!$plan)su_fail('private_conflict');if($plan['routing']==='direct'){if(!sz_plan_ht_matches($c,$plan))su_fail('host_settings_conflict');return;}$p=$c['web'].'/.htaccess';
 if($plan['original']===null)su_write($p,$plan['merged'],$plan['mode'],true);else sz_replace_known($root,$p,$plan['original'],$plan['merged'],$plan['mode']);
}
function sz_rollback_ht_if_safe(array $c,string $root):void{
 $st=su_state($root,$c);if(($st['phase']??null)!=='deploying'||su_exists($root.'/install-state.json')||su_exists($root.'/config.json')||su_exists($root.'/.setup-ddl-start'))return;
 $plan=sz_host_plan($root);if(!$plan)return;$p=$c['web'].'/.htaccess';
 if(!sz_plan_ht_matches($c,$plan))return; // Never replace external edits.
 // Remove only exact staged public product files before removing protective rules.
 // Do not remove the signed wizard, original index stub or any unrelated collision.
 foreach(SZ_WEB_FILES as $name=>$v){
  if(in_array($name,['index.php','.htaccess'],true))continue;$f=$c['web'].'/'.$name;
  if(!su_exists($f))continue;
  if(!is_file($f)||is_link($f)||realpath($f)!==$f||filesize($f)!==$v['bytes']||!hash_equals($v['sha256'],hash_file('sha256',$f)))sz_block($name,'فایل آماده‌شده پس از نصب تغییر کرده است؛ بازگشت خودکار مجاز نیست.','file_conflict');
  if(!@unlink($f))su_fail('write_failed');
 }
 $pointer=$c['web'].'/private-location.php';if(su_exists($pointer)){
  if(!su_matches($pointer,sz_pointer_bytes($root),0644))su_fail('file_conflict');
  if(!@unlink($pointer))su_fail('write_failed');
 }
 if($plan['routing']==='rewrite'){if($plan['original']===null){if(!@unlink($p))su_fail('write_failed');}
 else sz_replace_known($root,$p,$plan['merged'],$plan['original'],$plan['mode']);}
}
function sz_restore_marker():string{return "SOKNA-RESTORE-READY-V1\n".SU_ARCHIVE_SHA."\n";}
function sz_begin_db(array $c,string $root,string $mode):void{
 if(!in_array($mode,['install','restore'],true))su_fail('invalid_request');
 $p=$root.'/.universal.lock';if(!is_file($p)||is_link($p)||realpath($p)!==$p)su_fail('private_conflict');
 $lock=@fopen($p,'r+b');if(!$lock||!flock($lock,LOCK_EX|LOCK_NB))su_fail('busy');
 try{
  $st=su_state($root,$c);$plan=sz_host_plan($root);
  if(!$plan||($st['phase']??null)!=='ready'||su_exists($root.'/config.json'))su_fail('routing_unverified');
  if(!sz_plan_ht_matches($c,$plan)||!hash_equals($plan['host_snapshot'],sz_host_snapshot($c,$plan)))su_fail('host_settings_conflict');
  // Durable, mode-specific boundary under the same lock as cancel. Once the
  // database entry is authorized, rollback of host rules is no longer automatic.
  su_write($root.'/.setup-ddl-start',$mode."\n",0600,true);
  if($mode==='restore'&&$plan['routing']==='rewrite')su_write($c['web'].'/.sokna-events-restore-ready',sz_restore_marker(),0644,true);
 }finally{flock($lock,LOCK_UN);fclose($lock);}
}
function sz_cancel_prepared(array $c,string $root,string $token):void{
 sz_route_proof($c,$token);$p=$root.'/.universal.lock';
 if(!is_file($p)||is_link($p)||realpath($p)!==$p)su_fail('routing_unverified');
 $lock=@fopen($p,'r+b');if(!$lock||!flock($lock,LOCK_EX|LOCK_NB))su_fail('busy');
 try{
  $st=su_state($root,$c);$plan=sz_host_plan($root);
  if(!$plan||($st['phase']??null)!=='ready'||su_exists($root.'/install-state.json')||su_exists($root.'/config.json')||su_exists($root.'/.setup-ddl-start')||su_exists($c['web'].'/.sokna-events-restore-ready'))su_fail('routing_unverified');
  if(!sz_plan_ht_matches($c,$plan)||!hash_equals($plan['host_snapshot'],sz_host_snapshot($c,$plan)))su_fail('host_settings_conflict');
  $st['phase']='deploying';su_mark($root,$st);sz_rollback_ht_if_safe($c,$root);
 }finally{flock($lock,LOCK_UN);fclose($lock);}
}
function sz_complete(array $c,string $root):array{
 // Only the authenticated installation's own, exact public files may be removed.
 $plan=sz_host_plan($root);if(!$plan)su_fail('already_installed');$p=$root.'/.universal.lock';if(!is_file($p)||is_link($p)||realpath($p)!==$p)su_fail('private_conflict');
 $lock=@fopen($p,'r+b');if(!$lock||!flock($lock,LOCK_EX|LOCK_NB))su_fail('busy');
 try{
  $st=su_state($root,$c);if(($st['phase']??null)!=='ready'||!sz_plan_ht_matches($c,$plan))su_fail('verification_failed');
  require_once SZ_ROOT.'/bootstrap.php';$i=sokna_load($root);
  [$db,$payment,$allocated]=\SoknaEvents\Install\Installer::installedConnection($i->readPrivate('config.json'),$root.'/core/schema.sql');
  if(!$payment||!$allocated||(int)$db->query('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()')->fetchColumn()!==SZ_SCHEMA_TABLES)su_fail('verification_failed');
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
  $archivePending=[];foreach(sz_archive_paths() as $p){if(sz_retained_archive($p)==='current'){if(!@unlink($p))$archivePending[]=basename($p);}}
  if(sz_legacy(SZ_ROOT.'/sokna-install.php'))@unlink(SZ_ROOT.'/sokna-install.php');
  // Publish first. Keep a verified cleanup entry until nonessential owned files are removed.
  $essential=['setup.php','setup-engine.php',defined('SZ_META')?SZ_META:'setup-package/manifest.json',defined('SZ_SIG')?SZ_SIG:'setup-package/manifest.sig'];$pending=$archivePending;
  $marker=SZ_ROOT.'/.sokna-events-restore-ready';if(su_exists($marker)){if(su_matches($marker,sz_restore_marker(),0644))@unlink($marker);if(su_exists($marker))$pending[]=basename($marker);}
  foreach(array_keys(SZ_ARCHIVE_FILES) as $n){if($n==='guide.php'){if(!sz_owned($n,SZ_ROOT.'/'.$n))$pending[]=$n;continue;}if($n==='index.php'||in_array($n,$essential,true))continue;$p=SZ_ROOT.'/'.$n;if(sz_owned($n,$p))@unlink($p);if(su_exists($p))$pending[]=$n;}
  foreach(['setup-assets','setup-check'] as $n){$p=SZ_ROOT.'/'.$n;if(is_dir($p)&&!is_link($p))@rmdir($p);if(su_exists($p))$pending[]=$n;}
  foreach(['sokna-install.php'] as $n)if(su_exists(SZ_ROOT.'/'.$n))$pending[]=$n;
  if(!$pending){foreach($essential as $n){$p=SZ_ROOT.'/'.$n;if(sz_owned($n,$p))@unlink($p);if(su_exists($p))$pending[]=$n;}if(is_dir(SZ_ROOT.'/setup-package')&&!is_link(SZ_ROOT.'/setup-package'))@rmdir(SZ_ROOT.'/setup-package');if(su_exists(SZ_ROOT.'/setup-package'))$pending[]='setup-package';}
  return array_values(array_unique($pending));
 }finally{flock($lock,LOCK_UN);fclose($lock);}
}

function sz_route_proof(array $c,string $token):string{
 if(!preg_match('/^[a-f0-9]{64}$/D',$token)||(!(defined('SZ_STANDALONE')&&SZ_STANDALONE)&&!hash_equals(SU_TOKEN_HASH,hash('sha256',$token))))su_fail('invalid_token');
 $mode=$GLOBALS['sz_route_mode']??'rewrite';
 return hash_hmac('sha256',"sokna-routing-proof-v2\0".SU_ARCHIVE_SHA."\0".$c['origin']."\0".$c['prefix'].((defined('SZ_STANDALONE')&&SZ_STANDALONE)?"\0".$mode:''),$token);
}

function sz_host_snapshot(array $c,?array $plan):string{
 $v=[];foreach(['.htaccess','.user.ini','php.ini'] as $name){
  $path=$c['web'].'/'.$name;
  if($name==='.htaccess'&&$plan!==null){$raw=$plan['original'];$mode=$raw===null?null:$plan['mode'];}
  else{$raw=su_exists($path)?sz_read_host($path,$name==='.htaccess'?131072:65536):null;$mode=$raw===null?null:fileperms($path)&0777;}
  $v[$name]=[$raw===null?null:hash('sha256',$raw),$mode];
 }return hash('sha256',json_encode($v,JSON_THROW_ON_ERROR));
}
function sz_initial_proof(array $c,string $root,string $token):string{
 $route=sz_route_proof($c,$token);$plan=sz_host_plan($root);$mask=sz_probe_mask();
 $inactive=sz_inactive_modules($mask);
 // The route can be tested even if static inspection deferred a setting;
 // only a server-proved inactive branch or bounded active setting may proceed.
 $GLOBALS['sz_inactive_evidence']=$inactive;
 if($plan!==null&&(($GLOBALS['sz_route_mode']??'rewrite')!==$plan['routing']||(isset($plan['module_mask'])&&!hash_equals($plan['module_mask'],$mask))))su_fail('routing_unverified');
 sz_dest($c,$root,su_state($root,$c));$snapshot=sz_host_snapshot($c,$plan);
 return ((defined('SZ_STANDALONE')&&SZ_STANDALONE)?($GLOBALS['sz_route_mode']??'rewrite').'.':'').$mask.'.'.hash_hmac('sha256',"sokna-routing-evidence-v1\0".$route."\0".$snapshot."\0".$mask,$token);
}
function sz_accept_initial_proof(array $c,string $root,string $token,string $proof):void{
 $route=sz_route_proof($c,$token);$parts=explode('.',$proof);
 if(defined('SZ_STANDALONE')&&SZ_STANDALONE){if(count($parts)!==3||array_shift($parts)!==($GLOBALS['sz_route_mode']??'rewrite'))su_fail('routing_unverified');}
 if(count($parts)!==2||!preg_match('/^[a-f0-9]{64}$/D',$parts[1]))su_fail('routing_unverified');
 [$mask,$mac]=$parts;$inactive=sz_inactive_modules($mask);$plan=sz_host_plan($root);$snapshot=sz_host_snapshot($c,$plan);
 if(!hash_equals(hash_hmac('sha256',"sokna-routing-evidence-v1\0".$route."\0".$snapshot."\0".$mask,$token),$mac))su_fail('routing_unverified');
 if($plan!==null&&(($GLOBALS['sz_route_mode']??'rewrite')!==$plan['routing']||(isset($plan['module_mask'])&&!hash_equals($plan['module_mask'],$mask))))su_fail('routing_unverified');
 $GLOBALS['sz_module_mask']=$mask;$GLOBALS['sz_host_snapshot']=$snapshot;$GLOBALS['sz_inactive_evidence']=$inactive;
 sz_dest($c,$root,su_state($root,$c));
}

// Binds the prepared host-plan bytes; does not replace the browser's HTTP checks.
function sz_root_proof(array $c,string $root,string $token):string{
 $route=sz_route_proof($c,$token);$plan=sz_host_plan($root);$st=su_state($root,$c);
 if(!$plan||($st['phase']??null)!=='ready'||$plan['routing']!==($GLOBALS['sz_route_mode']??'rewrite')||!sz_plan_ht_matches($c,$plan))su_fail('routing_unverified');
 return hash_hmac('sha256',"sokna-root-proof-v1\0".$route."\0".hash('sha256',$plan['merged']),$token);
}
