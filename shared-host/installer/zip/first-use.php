// An uninitialized destination is open for setup, as with ordinary web installers.
// A standard PHP session binds the two internal installation requests. No distributed installation credential.
function sz_session_name(array $c):string{return '__Secure-sokna-setup-'.substr(hash('sha256',$c['origin'].$c['prefix']."\0".SU_ARCHIVE_SHA),0,24);}
function sz_session_options(array $c):array{return ['use_strict_mode'=>1,'use_only_cookies'=>1,'use_cookies'=>1,'use_trans_sid'=>0,'cookie_secure'=>true,'cookie_httponly'=>true,'cookie_samesite'=>'Strict','cookie_path'=>$c['prefix'].'/','cookie_domain'=>'','cookie_lifetime'=>0,'cache_limiter'=>''];}
function sz_setup_session(array $c,bool $start,string $phase=''):void{
 $name=sz_session_name($c);if(!$start&&(!isset($_COOKIE[$name])||!is_string($_COOKIE[$name])))su_fail('invalid_request');
 session_name($name);if(!@session_start(sz_session_options($c)))su_fail('session_unavailable');
 try{
  if($start)$_SESSION['setup_ready']=true;
  if(($_SESSION['setup_ready']??null)!==true)su_fail('invalid_request');
  if($phase==='prepared')$_SESSION['prepared']=SU_ARCHIVE_SHA;
  if($phase==='require_prepared'&&($_SESSION['prepared']??null)!==SU_ARCHIVE_SHA)su_fail('invalid_request');
 }finally{if(!session_write_close())su_fail('session_unavailable');}
}

function sz_finish_session(array $c):void{
 if(@session_start(sz_session_options($c))){$_SESSION=[];session_destroy();}
 setcookie(sz_session_name($c),'',['expires'=>time()-3600,'path'=>$c['prefix'].'/','secure'=>true,'httponly'=>true,'samesite'=>'Strict']);
}
function sz_private_pointer(string $root):string{
 return "<?php\nif(realpath(\$_SERVER['SCRIPT_FILENAME']??'')===__FILE__){http_response_code(404);exit;}\nreturn ".var_export($root,true).";\n";
}
// Signed code is not confidential runtime data. An exact outer ZIP retained in a
// public directory is nevertheless moved out of the web namespace before DDL.
function sz_quarantine_archives(array $c,string $root):void{
 foreach(sz_archive_paths() as $p){
  if(sz_retained_archive($p)===null)su_fail('destination_not_empty');
  $dir=$root.'/setup-archives';su_dir($dir);$target=$dir.'/'.basename($p);$h=hash_file('sha256',$p);
  $bytes=file_get_contents($p);if(!is_string($h)||!is_string($bytes)||!hash_equals($h,hash('sha256',$bytes)))su_fail('file_conflict');
  su_write($target,$bytes,0600,true);
  if(!su_matches($target,$bytes,0600)||!hash_equals($h,hash_file('sha256',$p)))su_fail('file_conflict');
  if(!@unlink($p))su_fail('write_failed');
 }
}
