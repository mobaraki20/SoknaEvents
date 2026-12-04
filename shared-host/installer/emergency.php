<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
header('Cache-Control: no-store, private');header('Referrer-Policy: same-origin');header('X-Content-Type-Options: nosniff');header('X-Robots-Tag: noindex, nofollow');header('Content-Type: text/html; charset=utf-8');header("Content-Security-Policy: default-src 'none'; style-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
$error='';
try{
 [$origin,$prefix]=sokna_route();$root=sokna_root();require_once sokna_fixed($root,'FixedGate.php',true);require_once sokna_fixed($root,'EmergencyExport.php',true);
 if($_SERVER['REQUEST_METHOD']==='POST'){
  if(($_SERVER['HTTP_ORIGIN']??'')!==$origin||(int)($_SERVER['CONTENT_LENGTH']??0)>8192||!in_array(count($_POST),[2,3],true)||!is_string($_POST['recovery_key']??null)||!is_string($_POST['backup_password']??null))throw new RuntimeException('request');
  (new \SoknaEvents\Update\FixedGate($root))->authorize($_POST['recovery_key'],$origin,$prefix);
  $mode=$_POST['mode']??'pinned';if(!is_string($mode)||array_diff(array_keys($_POST),['recovery_key','backup_password','mode']))throw new RuntimeException('request');
  $r=\SoknaEvents\Update\EmergencyExport::export($root,$_POST['backup_password'],$mode);
  register_shutdown_function(fn()=>\SoknaEvents\Recovery\Maintenance::clean($r['work']));
  header('Content-Type: application/octet-stream');header('Content-Disposition: attachment; filename="'.$r['name'].'"');header('Content-Length: '.$r['bytes']);header('X-Backup-SHA256: '.$r['sha256']);header('X-Backup-Schema: '.$r['schema']);header('X-Backup-Created-At: '.$r['created_at']);header('X-Backup-Kind: '.$r['kind']);readfile($r['path']);exit;
 }elseif($_SERVER['REQUEST_METHOD']!=='GET')throw new RuntimeException('request');
}catch(Throwable $e){$m=$e->getMessage();http_response_code(match($m){'unauthorized'=>403,'rate limited'=>429,'maintenance_busy'=>503,default=>400});$error='دریافت پشتیبان ممکن نشد. کلید، رمز مستقل و نقطهٔ بازگشت را بررسی کنید.';}
?>
<!doctype html><html lang="fa" dir="rtl"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>دریافت اضطراری</title><link rel="stylesheet" href="install.css"><main><h1>دریافت اضطراری نقطهٔ بازگشت</h1><p>این مسیر مستقل از برنامه و دیتابیس است. نقطهٔ ثبت‌شدهٔ پیش از تغییر یا آخرین پشتیبان خودکار سازگار را با رمز مستقل دریافت کنید. این دو گزینه جایگزین خودکار یکدیگر نمی‌شوند. بازیابی فقط در نصب سازگار و دیتابیس خالی مجاز است؛ اطلاعات ثبت‌شده بعد از زمان پشتیبان در آن نیست.</p>
<?php if($error):?><p id="error" role="alert"><?=htmlspecialchars($error,ENT_QUOTES,'UTF-8')?></p><?php endif;?>
<form method="post" autocomplete="off"><label>کلید مستقل نگهداری<input type="password" name="recovery_key" required maxlength="64"></label><label>رمز مستقل آرشیو<input type="password" name="backup_password" required minlength="12"></label><label>نوع پشتیبان<select name="mode"><option value="pinned">نقطهٔ بازگشت پیش از تغییر</option><option value="automatic">آخرین پشتیبان خودکار سازگار</option><?php if(defined('SOKNA_CONTROL_V2')):?><option value="control">نقطه بازگشت مستقل کنترل</option><?php endif;?></select></label><button>دریافت فایل رمزنگاری‌شده</button></form><a href="update.php">بازگشت به نگهداری مستقل</a></main></html>
