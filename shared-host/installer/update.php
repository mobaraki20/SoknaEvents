<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
header('Cache-Control: no-store, private');header('Referrer-Policy: same-origin');header('X-Content-Type-Options: nosniff');header('X-Robots-Tag: noindex, nofollow');header('Content-Type: text/html; charset=utf-8');header("Content-Security-Policy: default-src 'none'; style-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
$error='';$result=null;$available=false;
try{
 [$origin,$prefix]=sokna_route();$root=sokna_root();
 if(!is_file($root.'/control/FixedGate.php')||!is_file($root.'/config.json'))throw new RuntimeException('control unavailable');
 require_once sokna_fixed($root,'Dispatch.php');$c=new \SoknaEvents\Update\FixedGate($root);$available=true;
 if($_SERVER['REQUEST_METHOD']==='POST'){
  if(($_SERVER['HTTP_ORIGIN']??'')!==$origin||(int)($_SERVER['CONTENT_LENGTH']??0)>34603008+65536)throw new RuntimeException('request');
  if(count($_POST)!==2||!is_string($_POST['action']??null)||!is_string($_POST['recovery_key']??null))throw new RuntimeException('request');
  $c->authorize($_POST['recovery_key'],$origin,$prefix);$file=null;
  if($_POST['action']==='stage'){
   $f=$_FILES['archive']??null;if(!is_array($f)||$f['error']!==UPLOAD_ERR_OK||$f['size']>34603008||!is_uploaded_file($f['tmp_name']))throw new RuntimeException('archive required');$file=$f['tmp_name'];
  }
  $result=\SoknaEvents\Update\Dispatch::run($root,$_POST['action'],$file);
 }elseif($_SERVER['REQUEST_METHOD']!=='GET')throw new RuntimeException('request');
}catch(Throwable $e){$m=$e->getMessage();http_response_code(match($m){'unauthorized'=>403,'rate limited'=>429,'maintenance_busy'=>503,default=>400});$error=in_array($m,['unauthorized','rate limited','maintenance_busy','control unavailable','request','archive required','not staged','pending update','database recovery required','health failed','no previous release'],true)?$m:'operation_rejected';}
function ue(string $s):string{return htmlspecialchars($s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
?>
<!doctype html><html lang="fa" dir="rtl"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>نگهداری مستقل رویدادها</title><link rel="stylesheet" href="install.css"><main>
<h1>به‌روزرسانی و بازیابی مستقل</h1><p>نسخهٔ آزمایشی؛ بستهٔ امضاشده و Migration افزایشی تأییدشده پذیرفته می‌شود. کلید اضطراری مستقل از ورود مدیر است.</p>
<?php if($error):?><p id="error" role="alert"><?=ue($error)?></p><?php endif;if($result!==null):?><pre id="result"><?=ue(json_encode($result,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE))?></pre><?php endif;?>
<?php if($available):?><form method="post" enctype="multipart/form-data" autocomplete="off"><label>کلید مستقل نگهداری<input type="password" name="recovery_key" required maxlength="64"></label><label>عملیات<select name="action"><option value="status">بررسی وضعیت</option><option value="stage">آماده‌سازی بستهٔ امضاشده</option><option value="prepare">ساخت نقطهٔ بازگشت و توقف برنامه</option><option value="migrate">اجرای قدم بعدی تغییر دیتابیس</option><option value="probe">آزمون و فعال‌سازی</option><option value="rollback">بازگشت کنترل‌شده به نسخهٔ قبلی</option></select></label><label>بستهٔ ZIP (فقط آماده‌سازی)<input type="file" name="archive" accept=".zip"></label><button>انجام عملیات</button></form><?php endif;?><a href="emergency.php">دریافت اضطراری نقطهٔ بازگشت</a> · <a href="events.html">بازگشت به برنامه</a></main></html>
