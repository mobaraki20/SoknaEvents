<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
header('Cache-Control: no-store, private');header('Referrer-Policy: same-origin');header('X-Content-Type-Options: nosniff');header('Content-Type: text/html; charset=utf-8');header("Content-Security-Policy: default-src 'none'; style-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
$error='';$done=false;$available=false;
try{
 [$origin,$prefix]=sokna_route();$root=sokna_root();$i=sokna_load($root);require_once $root.'/core/Maintenance.php';
 if($i->installed()){http_response_code(409);throw new RuntimeException('already_installed');}
 $standalone=file_exists($root.'/first-use-claim.json')||is_link($root.'/first-use-claim.json');$localToken=null;
 if($standalone){
  $path=$root.'/first-use-claim.json';$v=$i->readPrivate('first-use-claim.json');$mark=$root.'/.setup-ddl-start';
  if(($v['format']??null)!==1||!is_string($v['archive']??null)||!preg_match('/^[a-f0-9]{64}$/D',$v['archive'])||!is_string($v['sha256']??null)||!preg_match('/^[a-f0-9]{64}$/D',$v['sha256'])||!is_file($mark)||is_link($mark)||realpath($mark)!==$mark||(fileperms($mark)&0777)!==0600||file_get_contents($mark)!=="restore\n"){http_response_code(403);exit;}
  $claim=$_COOKIE['__Secure-sokna-setup-'.substr($v['archive'],0,20)]??'';
  if(!is_string($claim)||!preg_match('/^[a-f0-9]{64}$/D',$claim)||!hash_equals($v['sha256'],hash('sha256',$claim))){http_response_code(403);exit;}
  $localToken=hash_hmac('sha256',"sokna-local-install-v3\0".$root."\0".$v['archive'],$claim);
 }
 $available=true;
 if($_SERVER['REQUEST_METHOD']==='POST'){
  if(($_SERVER['HTTP_ORIGIN']??'')!==$origin||!str_starts_with($_SERVER['CONTENT_TYPE']??'','multipart/form-data;')||(int)($_SERVER['CONTENT_LENGTH']??0)>1090527232)throw new RuntimeException('request');
  $fields=['backup_password','db_host','db_port','db_name','db_user','db_password'];if(!$standalone)$fields[]='token';if(count($_POST)!==count($fields)||array_diff($fields,array_keys($_POST)))throw new RuntimeException('request');foreach($_POST as $v)if(!is_string($v))throw new RuntimeException('request');
  $f=$_FILES['archive']??null;if(count($_FILES)!==1||!is_array($f)||$f['error']!==UPLOAD_ERR_OK||$f['size']>1090519040||!is_uploaded_file($f['tmp_name']))throw new RuntimeException('backup_invalid');
  $i->restore($_POST,$standalone?$localToken:$_POST['token'],$origin,$prefix,file_get_contents($root.'/core/schema.sql'),$f['tmp_name'],$_POST['backup_password']);$done=true;
 }elseif($_SERVER['REQUEST_METHOD']!=='GET')throw new RuntimeException('request');
}catch(Throwable $e){if(http_response_code()!==409)http_response_code(400);$safe=['already_installed','invalid_token','database_not_empty','ambiguous_install','private_file','private_root','busy','request','backup_invalid','incompatible backup'];$error=in_array($e->getMessage(),$safe,true)?$e->getMessage():'restore_failed';}
?>
<!doctype html><html lang="fa" dir="rtl"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>بازیابی رویدادها</title><link rel="stylesheet" href="install.css"><main><h1>بازیابی در نصب مستقل</h1><p>فقط دیتابیس خالی و مسیر خصوصی تازه. نسخه موجود بازنویسی نمی‌شود.</p>
<?php if($done):?><p id="restored">بازیابی انجام شد.</p><a href="<?=htmlspecialchars(isset($root)?sokna_navigation_url('events.html',$root):'events.html',ENT_QUOTES,'UTF-8')?>">ورود</a>
<?php else:if($error):?><p id="error" role="alert"><?=htmlspecialchars($error,ENT_QUOTES,'UTF-8')?></p><?php endif;if($available&&$error!=='ambiguous_install'):?>
<p>حد مجاز بارگذاری این هاست: <?=htmlspecialchars((string)ini_get('upload_max_filesize'),ENT_QUOTES,'UTF-8')?>؛ حد درخواست: <?=htmlspecialchars((string)ini_get('post_max_size'),ENT_QUOTES,'UTF-8')?>.</p>
<form method="post" enctype="multipart/form-data" autocomplete="off"><label>آرشیو رمزنگاری‌شده<input type="file" name="archive" accept=".skb" required></label><label>رمز آرشیو<input type="password" name="backup_password" required></label><?php if(empty($standalone)):?><label>کلید نصب جدید<input type="password" name="token" required></label><?php endif;?><label>میزبان دیتابیس<input name="db_host" value="localhost" required></label><label>درگاه<input name="db_port" value="3306" required></label><label>دیتابیس خالی<input name="db_name" required></label><label>کاربر دیتابیس<input name="db_user" required></label><label>رمز دیتابیس<input type="password" name="db_password"></label><button>بازیابی</button></form><a href="install.php">بازگشت به نصب</a><?php endif;endif;?></main></html>
