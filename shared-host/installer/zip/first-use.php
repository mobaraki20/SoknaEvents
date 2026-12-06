// Standalone signed distribution. Ownership of an uninitialized public endpoint
// cannot be inferred from a browser visit, CSRF, or credentials to an arbitrary DB.
// A private first-use URL is distinct from package integrity and recovery authority.
function sz_verify_claim(string $claim):void{
 if(!preg_match('/^[a-f0-9]{64}$/D',$claim)||!hash_equals(SU_CLAIM_HASH,hash('sha256',$claim)))su_fail('first_use_required');
}
function sz_claim_name():string{return '__Secure-sokna-setup-'.substr(SU_ARCHIVE_SHA,0,20);}
function sz_claim():string{
 $claim=$_COOKIE[sz_claim_name()]??'';if(!is_string($claim))su_fail('first_use_required');sz_verify_claim($claim);return $claim;
}
function sz_claim_ready():bool{try{sz_claim();return true;}catch(RuntimeException){return false;}}
function sz_claim_request(array $c,string $root):never{
 if(defined('SZ_ROUTE_ENTRY')||($_SERVER['REQUEST_METHOD']??'')!=='POST'||($_SERVER['HTTP_ORIGIN']??'')!==$c['origin']||($_SERVER['REQUEST_URI']??'')!==$c['prefix'].'/setup.php'||!str_starts_with($_SERVER['CONTENT_TYPE']??'','application/x-www-form-urlencoded')||(int)($_SERVER['CONTENT_LENGTH']??0)>256||array_keys($_POST)!==['mode','claim']||$_POST['mode']!=='claim'||!is_string($_POST['claim'])||!sz_ajax())su_fail('invalid_request');
 if(su_exists($root.'/config.json'))su_fail('already_installed');sz_verify_claim($_POST['claim']);
 if(!setcookie(sz_claim_name(),$_POST['claim'],['expires'=>time()+7200,'path'=>$c['prefix'].'/','secure'=>true,'httponly'=>true,'samesite'=>'Strict']))su_fail('invalid_request');
 sz_json(200,['ok'=>true]);
}
function sz_local_install_token(string $root,#[\SensitiveParameter] string $claim):string{
 sz_verify_claim($claim);return hash_hmac('sha256',"sokna-local-install-v3\0".$root."\0".SU_ARCHIVE_SHA,$claim);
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
