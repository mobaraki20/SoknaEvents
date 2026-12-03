<?php
declare(strict_types=1);
require __DIR__.'/../src/SmsContract.php';
require __DIR__.'/../src/SmsHttpLab.php';
use SoknaEvents\SmsLab\{SmsHttpLab,SmsContract};
$checks=[];
function check(string $name,bool $pass):void {global $checks;$checks[]=['name'=>$name,'passed'=>$pass];echo $name.' '.($pass?'PASS':'FAIL').PHP_EOL;}
function reject(string $name,callable $fn):void{try{$fn();check($name,false);}catch(InvalidArgumentException $e){check($name,$e->getMessage()==='invalid sms request configuration'||$e->getMessage()==='invalid sms contract input'||$e->getMessage()==='report contract not verified');}}
$calls=[];$reply=['http'=>200,'body'=>'{}'];
$client=new SmsHttpLab(function(array $req)use(&$calls,&$reply):array{$calls[]=$req;return $reply;});
$phone='09120000000';$code='123456';$key='SYNTHETIC_ABC';$id='9999999999999999999';
function kva(string $id,int $status):string{return json_encode(['return'=>['status'=>200],'entries'=>[['messageid'=>$id,'status'=>$status]]],JSON_THROW_ON_ERROR);}
function meli(string $value,int $status=1):string{return json_encode(['Value'=>$value,'RetStatus'=>$status,'StrRetStatus'=>'synthetic'],JSON_THROW_ON_ERROR);}
$otp=fn($p='kavenegar',$k='SYNTHETIC_ABC',$ph='09120000000',$c='123456')=>$client->otp($p,$ph,$c,in_array($p,['melipayamak','smsir'])?'123':'QA_TEMPLATE',$k,$p==='melipayamak'?'QA_USER':null,'Code',$p==='faraz'?'90000000':null);
$reply=['http'=>200,'body'=>kva($id,1)];$r=$otp();$wire=end($calls);parse_str($wire['body'],$form);
check('kavenegar exact endpoint and method',$wire['url']==='https://api.kavenegar.com/v1/SYNTHETIC_ABC/verify/lookup.json'&&$wire['method']==='POST');
check('kavenegar form normalized fields',$form===['receptor'=>$phone,'token'=>$code,'template'=>'QA_TEMPLATE','type'=>'sms']);
check('accepted distinct from delivered',$r===SmsContract::result('kavenegar','accepted',$id,'1'));
check('receipt excludes secrets phone and code',!str_contains(json_encode($r),$key)&&!str_contains(json_encode($r),$phone)&&!str_contains(json_encode($r),$code));
$reply=['http'=>200,'body'=>kva($id,4)];$r=$client->report('kavenegar',$id,$key);$wire=end($calls);
check('report fixed GET endpoint exact id',$wire['url']==='https://api.kavenegar.com/v1/SYNTHETIC_ABC/sms/status.json?messageid='.$id&&$wire['method']==='GET'&&$wire['body']==='');
check('report sent not delivered',$r['state']==='sent');
$reply=['http'=>200,'body'=>kva($id,10)];check('confirmed delivered from matched id',$client->report('kavenegar',$id,$key)['state']==='delivered');
$reply=['http'=>200,'body'=>kva('123',10)];check('mismatched receipt unknown',$client->report('kavenegar',$id,$key)===SmsContract::result('kavenegar','unknown',$id));
$reply=['http'=>200,'body'=>kva($id,14)];check('documented definite failed state',$client->report('kavenegar',$id,$key)['state']==='failed');
$reply=['http'=>200,'body'=>kva($id,99)];check('unknown state not success',$otp()['state']==='unknown');
$reply=['http'=>200,'body'=>'{"return":{"status":200},"entries":[{"messageid":9999999999999999999,"status":1}]}'];check('large JSON integer preserved exactly',$otp()['message_id']===$id);
foreach([200=>'{',201=>kva($id,10),302=>kva($id,10),307=>kva($id,10),429=>'{}',500=>kva($id,10),503=>kva($id,10),101=>kva($id,10)] as $http=>$body){$reply=['http'=>$http,'body'=>$body];$before=count($calls);check('ambiguous HTTP '.$http.' no retry',$otp()['state']==='unknown'&&count($calls)===$before+1);}
$reply=['http'=>401,'body'=>'{"return":{"status":401}}'];check('documented explicit send rejection',$otp()['state']==='failed');check('failed report not failed delivery',$client->report('kavenegar',$id,$key)['state']==='unknown');
$reply=['http'=>200,'body'=>str_repeat('x',65537)];check('oversized response unknown',$otp()['state']==='unknown');
$reply=['http'=>200,'body'=>'null'];check('null response unknown',$otp()['state']==='unknown');
$reply=['http'=>200,'body'=>json_encode(['return'=>['status'=>200],'entries'=>[['messageid'=>$id,'status'=>10],['messageid'=>'123','status'=>10]]])];check('multiple receipts refused',$otp()['state']==='unknown');
$reply=['http'=>200,'body'=>meli($id)];$r=$otp('melipayamak','QA_KEY&=secret');$wire=end($calls);parse_str($wire['body'],$form);
check('meli endpoint exact',$wire['url']==='https://rest.payamak-panel.com/api/SendSMS/BaseServiceNumber'&&$wire['method']==='POST');
check('meli credentials form encoded without injection',$form===['username'=>'QA_USER','password'=>'QA_KEY&=secret','text'=>$code,'to'=>$phone,'bodyId'=>'123']);
check('meli accepted with exact id',$r===SmsContract::result('melipayamak','accepted',$id));
$reply=['http'=>200,'body'=>meli('1')];$r=$client->report('melipayamak',$id,$key,'QA_USER');$wire=end($calls);parse_str($wire['body'],$form);
check('meli report exact endpoint and id',$wire['url']==='https://rest.payamak-panel.com/api/SendSMS/GetDeliveries2'&&$form['recId']===$id);
check('meli delivery code 1',$r['state']==='delivered'&&$r['message_id']===$id);
foreach(['0'=>'sent','8'=>'sent','200'=>'sent','400'=>'accepted','2'=>'failed','3'=>'failed','35'=>'failed','100'=>'unknown','5'=>'unknown','999'=>'unknown','01'=>'unknown'] as $v=>$state){$reply=['http'=>200,'body'=>meli((string)$v)];check('meli documented delivery code '.$v,$client->report('melipayamak',$id,$key,'QA_USER')['state']===$state);}
foreach([meli('1',0),meli('1',-1),'{"Value":1,"RetStatus":1}','{"Value":"1","RetStatus":"1"}','{"Value":"1"}','{"value":"1","retStatus":1}','{"Value":"1","RetStatus":1.0}'] as $n=>$body){$reply=['http'=>200,'body'=>$body];check('meli unverified envelope '.$n,$client->report('melipayamak',$id,$key,'QA_USER')['state']==='unknown');}
$reply=['http'=>200,'body'=>meli('2')];check('meli explicit send error value',$otp('melipayamak')['state']==='failed');
$reply=['http'=>200,'body'=>'{"status":1,"data":{"messageId":1234,"deliveryState":1}}'];$r=$otp('smsir');$wire=end($calls);
check('smsir exact JSON endpoint and auth',$wire['url']==='https://api.sms.ir/v1/send/verify'&&$wire['method']==='POST'&&in_array('x-api-key: '.$key,$wire['headers'],true)&&json_decode($wire['body'],true)===['mobile'=>$phone,'templateId'=>123,'parameters'=>[['name'=>'Code','value'=>$code]]]);
check('smsir unconfirmed response remains unknown',$r['state']==='unknown');
$r=$client->report('smsir','1234',$key);$wire=end($calls);check('smsir report descriptor with unconfirmed status',$wire['url']==='https://api.sms.ir/v1/send/1234'&&$wire['method']==='GET'&&$r['state']==='unknown'&&$r['message_id']==='1234');
$r=$otp('faraz');$wire=end($calls);check('faraz fixed pattern endpoint and header',$wire['url']==='https://api.iranpayamak.com/ws/v1/sms/pattern'&&in_array('Api-Key: '.$key,$wire['headers'],true));
check('faraz exact JSON payload',json_decode($wire['body'],true)===['code'=>'QA_TEMPLATE','attributes'=>['Code'=>$code],'recipient'=>$phone,'line_number'=>'90000000','number_format'=>'english']);
check('faraz unconfirmed response remains unknown',$r['state']==='unknown');
$before=count($calls);reject('faraz unverified report disabled',fn()=>$client->report('faraz','123',$key));check('unverified report never dispatched',count($calls)===$before);
foreach(["x\r\nInjected: yes",'../evil','x?y','{API_KEY}','',str_repeat('a',257)] as $n=>$k){$before=count($calls);reject('bad key '.$n,fn()=>$otp('kavenegar',$k));check('bad key '.$n.' no dispatch',count($calls)===$before);}
foreach(['faraz','smsir','melipayamak'] as $p){$before=count($calls);reject('header or form injection '.$p,fn()=>$otp($p,"x\r\nFoo: bar"));check('invalid credential '.$p.' no dispatch',count($calls)===$before);}
$before=count($calls);reject('invalid phone no request',fn()=>$otp('kavenegar',$key,'bad'));reject('invalid OTP no request',fn()=>$otp('kavenegar',$key,$phone,'1'));reject('invalid report id no request',fn()=>$client->report('smsir','../x',$key));reject('unapproved provider no request',fn()=>$client->otp('other',$phone,$code,'123',$key));check('invalid descriptors never dispatched',count($calls)===$before);
$before=count($calls);reject('unexpected username rejected',fn()=>$client->otp('smsir',$phone,$code,'123',$key,'QA_USER'));reject('missing meli username rejected',fn()=>$client->otp('melipayamak',$phone,$code,'123',$key));check('invalid account config no dispatch',count($calls)===$before);
$n=0;$errorClient=new SmsHttpLab(function()use(&$n){$n++;throw new RuntimeException('SYNTHETIC_ABC 123456 private response');});$r=$errorClient->otp('kavenegar',$phone,$code,'QA_TEMPLATE',$key);
check('exception unknown no retry no leak',$n===1&&$r===SmsContract::result('kavenegar','unknown'));
foreach([[],['http'=>'200','body'=>'{}'],['http'=>200,'body'=>[]],['http'=>0,'body'=>'{}']] as $i=>$bad){$c=new SmsHttpLab(fn()=>$bad);check('invalid transport response '.$i,$c->otp('smsir',$phone,$code,'123',$key)['state']==='unknown');}
if(!extension_loaded('curl'))check('native unavailable fails closed without network',SmsHttpLab::nativeCandidate()->otp('kavenegar',$phone,$code,'QA_TEMPLATE',$key)['state']==='unknown');
$result=['scope'=>'local PHP injected synthetic HTTP responses; no external send, no real TLS/HTTP; native cURL missing gate only','checks'=>$checks,'all_pass'=>!in_array(false,array_column($checks,'passed'),true),'native_curl_available'=>extension_loaded('curl')];
file_put_contents(__DIR__.'/../results/sms-http-results.json',json_encode($result,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));
echo count($checks).' checks '.($result['all_pass']?'PASS':'FAIL').PHP_EOL;exit($result['all_pass']?0:1);
