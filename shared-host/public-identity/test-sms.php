<?php
declare(strict_types=1);
require __DIR__.'/SmsContract.php';
use SoknaEvents\SmsLab\SmsContract as S;
function check(string $n,bool $v):void{if(!$v)throw new RuntimeException($n);echo "PASS $n\n";}
function reject(callable $f,string $n):void{try{$f();}catch(InvalidArgumentException){check($n,true);return;}throw new RuntimeException($n);}
$m='09120000000';$code='012345';
foreach(S::PROVIDERS as $provider){$r=S::otpRequest($provider,$m,$code,'123','Code','30001234');check('descriptor '.$provider,$r['method']==='POST'&&str_starts_with($r['url'],'https://')&&str_contains(json_encode($r),$code)&&str_contains(json_encode($r),$m));}
check('Persian Arabic international phone normalization',S::mobile('۰۹۱۲-۰۰۰۰۰۰۰')===$m&&S::mobile('+989120000000')===$m&&S::mobile('٠٩١٢٠٠٠٠٠٠٠')===$m);
reject(fn()=>S::otpRequest('smsir',$m,'12345','123'),'bad OTP rejected');
reject(fn()=>S::otpRequest('smsir',$m,$code,'not-number'),'bad numeric template rejected');
reject(fn()=>S::otpRequest('faraz',$m,$code,'123'),'missing Faraz line rejected');
reject(fn()=>S::otpRequest('kavenegar',$m,$code,'../template'),'bad template token rejected');
reject(fn()=>S::reportRequest('faraz','123'),'unverified Faraz report unavailable');
reject(fn()=>S::reportRequest('smsir','../123'),'invalid report identifier rejected');
check('SMS.ir status unknown until documented mapping',S::deliveryState('smsir',1)==='unknown'&&S::deliveryState('faraz',1)==='unknown');
$wire=fn($id,$status)=>json_encode(['return'=>['status'=>200],'entries'=>[['messageid'=>$id,'status'=>$status]]]);
check('accepted is not delivered',S::kavenegarResponse(200,$wire('123',1))['state']==='accepted');
check('documented delivered state',S::kavenegarResponse(200,$wire('123',10),'123')['state']==='delivered');
check('wrong message identifier remains unknown',S::kavenegarResponse(200,$wire('123',10),'124')['state']==='unknown');
check('transport error remains unknown',S::kavenegarResponse(503,$wire('123',10))['state']==='unknown');
check('malformed response remains unknown',S::kavenegarResponse(200,'broken')['state']==='unknown');
check('known send rejection distinct from failed report request',S::kavenegarResponse(401,'{"return":{"status":401}}')['state']==='failed'&&S::kavenegarResponse(401,'{"return":{"status":401}}','123')['state']==='unknown');
check('MeliPayamak accepted large identifier preserved',S::meliSendValue('12345678901234567890')['message_id']==='12345678901234567890');
check('MeliPayamak known failure and unknown',S::meliSendValue('-110')['state']==='failed'&&S::meliSendValue('999')['state']==='unknown');
$p=S::result('kavenegar','sent','123','4');$a=S::result('kavenegar','accepted','123','1');$d=S::result('kavenegar','delivered','123','10');$f=S::result('kavenegar','failed','123','6');
check('sent not downgraded to accepted',S::reconcile($p,$a)['receipt']===$p);
check('delivery upgrades accepted or sent',S::reconcile($p,$d)['receipt']===$d);
check('terminal contradiction retained for review',S::reconcile($d,$f)===['receipt'=>$d,'review'=>true]);
reject(fn()=>S::reconcile($p,S::result('smsir','sent','123')),'cross provider reconciliation rejected');
reject(fn()=>S::reconcile($p,S::result('kavenegar','sent','999')),'cross receipt reconciliation rejected');
$report=S::safeReport($d,'ticket_link',$m);check('report excludes full phone, provider receipt and credentials',$report['recipient_mask']==='0912*****00'&&!str_contains(json_encode($report),$m)&&!isset($report['message_id'],$report['provider_code']));
check('manual resend only for definite failure and non-OTP',S::safeReport($f,'ticket_link',$m)['may_offer_manual_resend']&&!S::safeReport($f,'otp',$m)['may_offer_manual_resend']&&!S::safeReport(S::result('kavenegar','unknown'),'ticket_link',$m)['may_offer_manual_resend']);
echo "LOCAL_SMS_CONTRACT_QA_PASS\n";
