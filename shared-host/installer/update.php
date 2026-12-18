<?php
declare(strict_types=1);
require __DIR__.'/bootstrap.php';
header('Cache-Control: no-store, private');header('Referrer-Policy: same-origin');header('X-Content-Type-Options: nosniff');header('X-Robots-Tag: noindex, nofollow');header('Content-Type: text/html; charset=utf-8');header("Content-Security-Policy: default-src 'none'; style-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
$error='';$result=null;$available=false;$anchor=null;
try{
 [$origin,$prefix]=sokna_route();$root=sokna_root();
 if(!is_file($root.'/control/FixedGate.php')||!is_file($root.'/config.json'))throw new RuntimeException('control unavailable');
 $anchor=sokna_anchor($root);if($anchor===null){require_once sokna_fixed($root,'Dispatch.php');$c=new \SoknaEvents\Update\FixedGate($root);}else{$c=$anchor;}$available=true;
 if($_SERVER['REQUEST_METHOD']==='POST'){
  if(($_SERVER['HTTP_ORIGIN']??'')!==$origin||(int)($_SERVER['CONTENT_LENGTH']??0)>34603008+65536)throw new RuntimeException('request');
  if(count($_POST)!==2||!is_string($_POST['action']??null)||!is_string($_POST['recovery_key']??null))throw new RuntimeException('request');
  $c->authorize($_POST['recovery_key'],$origin,$prefix);$file=null;
  if(in_array($_POST['action'],['stage','control-stage'],true)){
   $f=$_FILES['archive']??null;if(!is_array($f)||$f['error']!==UPLOAD_ERR_OK||$f['size']>34603008||!is_uploaded_file($f['tmp_name']))throw new RuntimeException('archive required');$file=$f['tmp_name'];
  }
  $result=$anchor===null?\SoknaEvents\Update\Dispatch::run($root,$_POST['action'],$file):$anchor->run($_POST['action'],$file);
 }elseif($_SERVER['REQUEST_METHOD']!=='GET')throw new RuntimeException('request');
}catch(Throwable $e){$m=$e->getMessage();http_response_code(match($m){'unauthorized'=>403,'rate limited'=>429,'maintenance_busy'=>503,default=>400});$error=in_array($m,['unauthorized','rate limited','maintenance_busy','control unavailable','request','archive required','not staged','pending update','database recovery required','health failed','no previous release'],true)?$m:'operation_rejected';}
function ue(string $s):string{return htmlspecialchars($s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function versionLabel(?array $identity,?string $slot):string{
 if($slot===null)return '—';
 return $identity['product_version']??'بدون شماره تأییدشده';
}
function updatePhase(array $r):array{
 if(($r['control_phase']??null)==='staged')return ['کنترل جدید آماده شده','برنامه متوقف است؛ نقطه بازگشت کنترل را بسازید یا آماده‌سازی را لغو کنید.'];
 if(($r['control_phase']??null)==='prepared')return ['کنترل جدید در انتظار آزمون','نقطه بازگشت ثبت شده؛ آزمون و فعال‌سازی کنترل را اجرا کنید.'];
 if(isset($r['control_files_verified'])&&!$r['control_files_verified'])return ['کنترل جاری نامعتبر است','از بازگشت کنترل سازگار یا نجات مستقل استفاده کنید.'];
 if(($r['control_operation']??false)&&($r['control_phase']??null)==='ready')return ['کنترل آماده است','کنترل منتخب معتبر است. وضعیت برنامه را جداگانه بررسی کنید.'];
 $j=$r['migration_phase']??null;
 if($j==='ddl_intent')return ['نیازمند بازیابی','تغییر دیتابیس در وضعیت نامشخص است. عملیات را تکرار نکنید؛ ابتدا نقطهٔ بازگشت را دریافت کنید.'];
 if($j==='checkpoint')return ['تغییر ساختار دیتابیس','مرحلهٔ ثبت‌شده: '.(int)$r['migration_next'].'؛ قدم بعدی تغییر دیتابیس را اجرا کنید. برنامه تا پایان بسته می‌ماند.'];
 if($j==='schema_complete')return ['آمادهٔ فعال‌سازی','تغییر دیتابیس کامل شده؛ اکنون آزمون و فعال‌سازی را انجام دهید. بازگشت به کد قدیمی مجاز نیست.'];
 if(($r['phase']??null)==='staged')return ['بسته آماده است','برنامه هنوز فعال است. پس از ساخت نقطهٔ بازگشت، ورود و عملیات موقتاً متوقف می‌شوند.'];
 if(($r['phase']??null)==='probing')return ['در انتظار آزمون','نقطهٔ بازگشت ثبت شده؛ آزمون و فعال‌سازی را اجرا کنید یا به نسخهٔ معتبر قبلی برگردید.'];
 if(!($r['current_files_verified']??false))return ['نیازمند بررسی','فایل‌های جاری معتبر نیستند. مسیر اضطراری در دسترس است؛ تنها بازگشت سازگار مجاز است.'];
 if(($r['phase']??null)==='ready')return ['آماده','فایل‌های نسخهٔ جاری تأیید شده‌اند. این بررسی به معنی سلامت کامل دیتابیس نیست.'];
 return ['نیازمند بررسی','وضعیت را بررسی کنید و از اجرای تکراری عملیات نامشخص خودداری کنید.'];
}
function nextAction(?array $r):string{
 if($r===null)return 'ابتدا وضعیت را بخوانید؛ برای این مرحله فایل لازم نیست.';
 if(($r['migration_phase']??null)==='ddl_intent')return 'عملیات را تکرار نکنید. ابتدا پشتیبان پیش از تغییر را دریافت کنید.';
 if(($r['control_phase']??null)==='staged')return 'قدم بعدی: ساخت نقطه بازگشت کنترل.';
 if(($r['control_phase']??null)==='prepared')return 'قدم بعدی: آزمون و فعال‌سازی کنترل.';
 if(($r['migration_phase']??null)==='checkpoint')return 'قدم بعدی: اجرای مرحله ثبت‌شده بعدی دیتابیس.';
 if(($r['migration_phase']??null)==='schema_complete')return 'قدم بعدی: آزمون و فعال‌سازی نسخه مقصد.';
 if(($r['phase']??null)==='staged')return 'قدم بعدی: ساخت نقطه بازگشت برنامه.';
 if(($r['phase']??null)==='probing')return 'قدم بعدی: آزمون و فعال‌سازی نسخه آماده‌شده.';
 return 'اگر عملیات دیگری لازم نیست، وضعیت را دوباره بررسی کنید یا از برنامه استفاده کنید.';
}
function updateError(string $code):string{return match($code){
 'unauthorized'=>'کلید نگهداری معتبر نیست.',
 'rate limited'=>'تعداد تلاش‌های ناموفق زیاد است. بعداً دوباره بررسی کنید.',
 'maintenance_busy'=>'عملیات دیگری در حال اجرا است. پس از پایان آن وضعیت را بررسی کنید.',
 'archive required'=>'فایل ZIP امضاشده را انتخاب کنید.',
 'pending update'=>'بسته‌ای در حال آماده‌سازی یا آزمون است؛ ابتدا وضعیت آن را بررسی کنید.',
 'database recovery required'=>'بازگشت خودکار مجاز نیست. از مسیر بازیابی مستقل استفاده کنید.',
 'ticket sms policy rollback incompatible'=>'نسخه قبلی سیاست ارسال پیامک بلیت را نمی‌شناسد. تنظیمات حفظ شده‌اند؛ به‌روزرسانی سازگار یا بازیابی مستقل را انتخاب کنید.',
 'health failed'=>'آزمون سلامت موفق نبود. نسخهٔ جدید فعال نشده است.',
 'no previous release'=>'نسخهٔ قبلی سازگار برای بازگشت وجود ندارد.',
 default=>'عملیات پذیرفته نشد. وضعیت و سازگاری بسته را بررسی کنید.'
 };}
?>
<!doctype html><html lang="fa" dir="rtl"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>نگهداری مستقل رویدادها</title><link rel="stylesheet" href="install.css"><main>
<header class="rescue-head"><span class="eyebrow">سکنا · ابزار مستقل</span><h1>نگهداری اضطراری</h1><p>برای بررسی یا بازیابی هنگامی که برنامه اصلی در دسترس نیست. به‌روزرسانی معمول از پنل مدیریت انجام می‌شود.</p></header>
<?php if($error):?><p id="error" role="alert"><?=ue(updateError($error))?></p><?php endif;if($result!==null):[$phaseTitle,$phaseHelp]=updatePhase($result);?>
<section id="result" aria-live="polite" data-state="<?=ue(json_encode($result,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE))?>">
<h2 id="phase-title"><?=ue($phaseTitle)?></h2><p><?=ue($phaseHelp)?></p>
<dl><dt><?=($result['current_files_verified']??false)?'نسخه فایل‌های تأییدشده':'آخرین شناسه ثبت‌شده (تأیید نشده)'?></dt><dd dir="ltr"><?=ue(versionLabel($result['current_identity']??null,$result['current']??null))?></dd>
<dt>نسخهٔ آماده‌شده</dt><dd dir="ltr"><?=ue(versionLabel($result['candidate_identity']??null,$result['candidate']??null))?></dd>
<dt>نسخهٔ قبلی سازگار</dt><dd dir="ltr"><?=ue(versionLabel($result['previous_identity']??null,$result['previous']??null))?></dd>
<dt>نقطهٔ بازگشت</dt><dd><?=$result['recovery_recorded']?'ثبت شده؛ برای بازیابی قابل بررسی است':'هنوز ثبت نشده'?></dd></dl><details><summary>جزئیات فنی نسخه و کنترل</summary><dl><dt>شناسه نسخه جاری</dt><dd dir="ltr"><?=ue((string)($result['current']??'—'))?></dd><dt>شناسه ساخت</dt><dd dir="ltr"><?=ue((string)($result['current_identity']['build_id']??'—'))?></dd><?php if(isset($result['control_phase'])):?><dt>نسل کنترل / شماره انتشار</dt><dd dir="ltr">2 / <?=ue((string)$result['control_sequence'])?></dd><dt>وضعیت کنترل</dt><dd><?=ue($result['control_phase'])?></dd><dt>شناسه کنترل جاری</dt><dd dir="ltr"><?=ue($result['control_active'])?></dd><dt>شناسه نصب برای بسته کنترل</dt><dd dir="ltr"><?=ue($result['control_installation'])?></dd><dt>آخرین شماره پذیرفته‌شده</dt><dd><?=ue((string)$result['control_high_water'])?></dd><dt>هش ساختار دیتابیس مبدأ</dt><dd dir="ltr"><?=ue((string)$result['control_source_schema'])?></dd><?php endif;?>
</dl></details>
</section><?php endif;?>
<?php if($available):?><form method="post" enctype="multipart/form-data" autocomplete="off"><p class="next-action" role="note"><?=ue(nextAction($result))?></p><label>کلید مستقل نگهداری<input type="password" name="recovery_key" required maxlength="64" autocomplete="off" dir="ltr"></label><details id="advanced-actions" <?=($result!==null&&(($result['phase']??'ready')!=='ready'||($result['control_phase']??'ready')!=='ready'))?'open':''?>> <summary>عملیات تخصصی و انتخاب بسته</summary><label>عملیات موردنیاز<select name="action"><option value="status">بررسی وضعیت</option><option value="stage">آماده‌سازی بستهٔ امضاشده</option><option value="prepare">ساخت نقطهٔ بازگشت و توقف برنامه</option><option value="migrate">اجرای قدم بعدی تغییر دیتابیس</option><option value="probe">آزمون و فعال‌سازی</option><option value="rollback">بازگشت کنترل‌شده به نسخهٔ قبلی</option><?php if($anchor!==null):?><optgroup label="ارتقای کنترل مستقل"><option value="control-status">وضعیت کنترل مستقل</option><option value="control-stage">آماده‌سازی بستهٔ کنترل امضاشده</option><option value="control-prepare">نقطهٔ بازگشت کنترل</option><option value="control-probe">آزمون و فعال‌سازی کنترل</option><option value="control-abort">لغو کنترل آماده‌شده</option><option value="control-rollback">بازگشت کنترل سازگار</option></optgroup><?php endif;?></select></label><p class="muted">فایل ZIP فقط هنگام انتخاب آماده‌سازی بسته لازم است. برای عملیات دیگر فایل انتخاب نکنید.</p><label>بستهٔ ZIP (فقط آماده‌سازی)<input type="file" name="archive" accept=".zip"></label></details><button>اجرای عملیات انتخاب‌شده</button></form><?php endif;?><nav class="rescue-links" aria-label="مسیرهای مستقل"><a href="emergency.php">دریافت پشتیبان برای بازیابی</a><a href="<?=htmlspecialchars(isset($root)?sokna_navigation_url('events.html',$root):'events.html',ENT_QUOTES,'UTF-8')?>">بازکردن برنامه (در صورت دسترسی)</a></nav></main></html>
