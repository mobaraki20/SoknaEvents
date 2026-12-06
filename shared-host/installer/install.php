<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
header('Cache-Control: no-store, private');header('X-Content-Type-Options: nosniff');header('Referrer-Policy: same-origin');header("Content-Security-Policy: default-src 'none'; style-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
header('Content-Type: text/html; charset=utf-8');
function esc(string $s):string{return htmlspecialchars($s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
$error='';$done=false;$req=[];
try{
 [$origin,$prefix]=sokna_route();$root=sokna_root();$i=sokna_load($root);
 if($i->installed()){http_response_code(409);$error='already_installed';}
 else{
  if($i->usesOpenSetup()||file_exists($root.'/first-use-claim.json')||is_link($root.'/first-use-claim.json')){if(($_SERVER['REQUEST_METHOD']??'')==='GET'){header('Location: setup.php',true,303);exit;}http_response_code(403);exit;}
  $req=$i::requirements();
  if(($_SERVER['REQUEST_METHOD']??'')==='POST'){
   if(($_SERVER['HTTP_ORIGIN']??'')!==$origin||!str_starts_with($_SERVER['CONTENT_TYPE']??'','application/x-www-form-urlencoded')||(int)($_SERVER['CONTENT_LENGTH']??0)>8192)throw new RuntimeException('request');
   $fields=['db_host','db_port','db_name','db_user','db_password','admin_user','admin_password','brand','token'];
   if(array_diff($fields,array_keys($_POST))||array_diff(array_keys($_POST),$fields))throw new RuntimeException('request');
   foreach($_POST as $v)if(!is_string($v))throw new RuntimeException('request');
   $b=$_POST;$token=$b['token'];unset($b['token']);
   $r=$i->run($b,$token,$origin,$prefix,file_get_contents($root.'/core/schema.sql'));$done=$r['installed'];
  }elseif(($_SERVER['REQUEST_METHOD']??'')!=='GET')throw new RuntimeException('request');
 }
}catch(Throwable $e){http_response_code(400);$safe=['private_root','document_root','https_required','host','prefix','invalid_token','already_installed','requirements','database_fields','database_not_empty','different_installation','ambiguous_install','schema_changed','admin_fields','busy','private_file','private_write','request'];$error=in_array($e->getMessage(),$safe,true)?$e->getMessage():'installation_failed';}
?>
<!doctype html><html lang="fa" dir="rtl"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>نصب آزمایشی رویدادها</title><link rel="stylesheet" href="install.css"><main>
<h1>نصب اولیهٔ سامانهٔ رویدادها</h1><p>بستهٔ آزمایشی؛ برای نصب عملیاتی تأیید نشده است.</p>
<?php if($done):?><p id="installed">نصب اولیه انجام شد.</p><a href="<?=htmlspecialchars(isset($root)?sokna_navigation_url('events.html',$root):'events.html',ENT_QUOTES,'UTF-8')?>">ورود به مدیریت</a>
<?php else:?>
<?php if($error!==''):?><p id="error" role="alert" data-code="<?=htmlspecialchars($error,ENT_QUOTES,'UTF-8')?>"><?=esc(match($error){'already_installed'=>'سامانه قبلاً نصب شده است؛ از مسیر ورود به مدیریت استفاده کنید.','invalid_token'=>'کلید نصب معتبر نیست.','database_not_empty'=>'دیتابیس مقصد خالی نیست. دیتابیس خالی و مستقل انتخاب کنید.','database_fields'=>'اطلاعات اتصال دیتابیس را بررسی کنید.','https_required'=>'نصب فقط از طریق HTTPS مجاز است.','requirements'=>'پیش‌نیازهای محیط فراهم نیست.','admin_fields'=>'نام کاربری، رمز مدیر و نام مجموعه را بررسی کنید.','busy'=>'عملیات دیگری در حال اجرا است.','ambiguous_install','schema_changed','different_installation'=>'وضعیت نصب نیاز به بررسی مستقل دارد. اطلاعات را حذف نکنید.',default=>'نصب انجام نشد. پیش‌نیازها و وضعیت مقصد را بررسی کنید.'})?></p><?php endif;?>
<?php if($error==='already_installed'):?><a href="<?=htmlspecialchars(isset($root)?sokna_navigation_url('events.html',$root):'events.html',ENT_QUOTES,'UTF-8')?>">ورود به مدیریت</a>
<?php elseif(in_array($error,['ambiguous_install','schema_changed','different_installation'],true)):?><p>نصب متوقف شد. فایل‌ها و دیتابیس را حذف نکنید؛ وضعیت نصب نیاز به بررسی دارد. برای آغاز مستقل از دیتابیس خالی و مسیر خصوصی جدا استفاده کنید.</p>
<?php elseif($req):?><section><h2>پیش‌نیازها</h2><p>PHP وب: <?=esc(PHP_VERSION)?>؛ حداقل رسمی 8.3؛ نسخه‌های جدیدترِ پشتیبانی‌شده و آزموده‌شده ترجیح دارند.</p><?php if(in_array(false,$req,true)):?><p>نسخه PHP همین مقصد را در پنل میزبان بررسی کنید. Sodium باید در PHP وب فعال باشد (CloudLinux: Select PHP Version → Extensions). اگر در دسترس نیست از پشتیبانی هاست بخواهید افزونه بومی متناسب با PHP handler را فعال کند؛ بدون آن نصب و بازیابی امن ممکن نیست.</p><?php endif;?><?php foreach($req as $k=>$ok):?><p><?=esc($k)?>: <?=$ok?'آماده':'نیازمند اصلاح'?></p><?php endforeach;?></section>
<?php if(!in_array(false,$req,true)):?><form method="post" autocomplete="off"><label>کلید یکبارمصرف نصب<input name="token" type="password" required maxlength="64"></label><label>میزبان دیتابیس<input name="db_host" value="localhost" required></label><label>درگاه دیتابیس<input name="db_port" value="3306" required></label><label>نام دیتابیس خالی<input name="db_name" required></label><label>کاربر دیتابیس<input name="db_user" required></label><label>رمز دیتابیس<input name="db_password" type="password"></label><label>نام کاربری مدیر<input name="admin_user" required></label><label>رمز مدیر (حداقل ۸ نویسه)<input name="admin_password" type="password" minlength="8" required></label><label>نام مجموعه<input name="brand" required maxlength="120"></label><button>نصب اولیه</button></form><p><a href="restore.php">بازیابی پشتیبان در نصب مستقل</a></p><?php endif;?>
<?php endif;endif;?></main></html>
