<?php
declare(strict_types=1);
ini_set('display_errors','0');
header('Cache-Control: no-store');
$stage='bootstrap';
try{
 require __DIR__.'/bootstrap.php';
 $stage='route';sokna_route();$stage='root';$root=sokna_root();
 $stage='control';if(defined('SOKNA_CONTROL_V2'))$lock=sokna_runtime_lock($root,false);
 $stage='core';$i=sokna_load($root);$stage='navigation';
 header('Location: '.($i->installed()?sokna_ui_path('events.html',$root):'install.php'),true,303);
}catch(Throwable){
 // Only the failed stage is public. Never disclose a path, exception or key.
 http_response_code(503);header('Content-Type: text/plain; charset=utf-8');
 echo match($stage){'bootstrap'=>'راه‌اندازی PHP سامانه کامل نشد.','route'=>'پیکربندی دامنه یا HTTPS قابل تأیید نیست.','root'=>'پوشه خصوصی سامانه در محیط PHP فعلی در دسترس یا قابل تأیید نیست.','control'=>'کنترل مستقل سامانه قابل تأیید نیست یا عملیات نگهداری در جریان است.','core'=>'هسته تأییدشده سامانه در محیط فعلی بارگذاری نشد.','navigation'=>'مسیر ورود به سامانه قابل تأیید نیست.',default=>'راه‌اندازی سامانه کامل نشد.'};
 echo "\nکد مرحله: ".$stage."\nPHP: ".PHP_VERSION."\nاطلاعات محرمانه را ارسال نکنید؛ ابتدا تنظیمات همین دامنه را بررسی کنید.";
}
