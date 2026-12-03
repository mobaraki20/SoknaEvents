<?php
declare(strict_types=1);
// Isolated CI runner only; not a distributable front controller.
ini_set('display_errors','0');
try{
 if(!in_array($_SERVER['REMOTE_ADDR']??'',['127.0.0.1','::1'],true)||($_SERVER['HTTPS']??'')!=='on')throw new RuntimeException('QA only');
 $root='/var/lib/sokna-shared-qa';
 $prefix=str_starts_with($_SERVER['REQUEST_URI']??'','/events-test/')?'/events-test':'';
 $cfg=json_decode(file_get_contents($root.'/'.($prefix===''?'root':'sub').'.json'),true,32,JSON_THROW_ON_ERROR);
 if($cfg['qa_only']!==true||$cfg['prefix']!==$prefix)throw new RuntimeException('QA only');
 require '/var/lib/sokna-shared-qa/core/PortableWeb.php';
 $db=new PDO($cfg['dsn'],$cfg['user'],$cfg['password'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
 $core=new \SoknaEvents\SharedHost\TransactionCore($db);
 $ring=new \SoknaEvents\TicketKeyring($cfg['keys'],'qa1');
 if(str_starts_with($_SERVER['REQUEST_URI']??'',$prefix.'/api/customer/')){
  require $root.'/identity/FileOtpStore.php';require $root.'/identity/CustomerWeb.php';
  $d=$root.'/'.($prefix===''?'root':'sub').'-customer';
  $otp=new \SoknaEvents\OtpLab\OtpLab(new \SoknaEvents\OtpLab\FileOtpStore($d.'/otp'),file_get_contents($d.'/key'));
  $sink=function($phone,$code)use($d){$old=umask(0077);try{file_put_contents($d.'/sink',json_encode(['phone'=>$phone,'code'=>$code],JSON_THROW_ON_ERROR));}finally{umask($old);}};
  (new \SoknaEvents\OtpLab\CustomerWeb($otp,$cfg['origin'],$prefix,$d.'/sessions',$sink,fn($b)=>$core->quotePublic($b),fn($phone,$b)=>$core->holdPublic($phone,$b),fn($phone,$r,$key)=>$core->publicReservation($phone,$r,$key),fn($phone,$r,$key)=>$core->retrievePublicTicket($phone,$r,$key,$ring,$cfg['media']),fn($phone,$key)=>$core->recoverPublicReservation($phone,$key)))->serve();
 }
 (new \SoknaEvents\SharedHost\PortableWeb($core,$ring,$cfg['origin'],$prefix,$cfg['session'],$cfg['media'],$cfg['dummy'],$cfg['rate'],null,null,null,true))->serve();
}catch(Throwable){http_response_code(503);header('Content-Type: application/json');echo '{"error":"unavailable"}';}
