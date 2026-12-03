<?php
declare(strict_types=1);
// Local loopback TLS proxy fixture only. Never copy into a release ZIP.
if(PHP_SAPI!=='cli-server'||getenv('SOKNA_LOCAL_QA')!=='YES'||($_SERVER['REMOTE_ADDR']??'')!=='127.0.0.1'){http_response_code(404);exit;}
require __DIR__.'/FileOtpStore.php';require __DIR__.'/CustomerWeb.php';
use SoknaEvents\OtpLab\{OtpLab,FileOtpStore,CustomerWeb};
$root=getenv('SOKNA_QA_ROOT');$origin=getenv('SOKNA_QA_ORIGIN');$prefix=str_starts_with($_SERVER['REQUEST_URI'],'/events-test/')?'/events-test':'';
$dir=$root.($prefix===''?'/root':'/sub');$_SERVER['HTTPS']='on'; // trusted local TLS proxy simulation, not production forwarding logic
$otp=new OtpLab(new FileOtpStore($dir.'/otp'),file_get_contents($dir.'/key'));
$sender=function($phone,$code)use($dir){$old=umask(0077);try{file_put_contents($dir.'/sink',json_encode(['phone'=>$phone,'code'=>$code]));}finally{umask($old);}};
$hold=function($phone,$body)use($dir){$old=umask(0077);try{file_put_contents($dir.'/hold',json_encode(['phone'=>$phone,'body'=>$body]));}finally{umask($old);}return ['reservation_id'=>'00000000-0000-4000-8000-000000000003','status'=>'held'];};
$status=function($phone,$reservation,$key)use($dir){$r=is_file($dir.'/hold')?json_decode(file_get_contents($dir.'/hold'),true):null;return $r&&$r['phone']===$phone&&$r['body']['key']===$key&&$reservation==='00000000-0000-4000-8000-000000000003'?['reservation_id'=>$reservation,'status'=>'held']:null;};
(new CustomerWeb($otp,$origin,$prefix,$dir.'/sessions',$sender,fn($b)=>['amount_irr'=>'250000','event_version'=>1],$hold,$status))->serve();
