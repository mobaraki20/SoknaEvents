<?php
declare(strict_types=1);
require __DIR__.'/FileOtpStore.php';require __DIR__.'/CustomerIdentity.php';
use SoknaEvents\OtpLab\{OtpLab,FileOtpStore,CustomerIdentity};
function check(string $n,bool $v):void{if(!$v)throw new RuntimeException($n);echo "PASS $n\n";}
function reject(callable $f,string $n):void{try{$f();}catch(RuntimeException){check($n,true);return;}throw new RuntimeException($n);}
$dir=sys_get_temp_dir().'/customer-qa-'.bin2hex(random_bytes(12));mkdir($dir,0700);$now=1800000000;$time=static function()use(&$now){return $now;};$rotations=0;$rotationOk=true;$code=null;$sink=function($m,$c)use(&$code){$code=$c;};$phone='09120000000';$ip='192.0.2.1';
try{
 $store=new FileOtpStore($dir,$time);$store->initialize();$otp=new OtpLab($store,random_bytes(32));$id=new CustomerIdentity($otp,function()use(&$rotations,&$rotationOk){$rotations++;return $rotationOk;},$time);
 $s=$id->fresh();$other=$id->fresh();check('separate browser nonce and csrf',$s['nonce']!==$other['nonce']&&$s['csrf']!==$other['csrf']);
 check('anonymous session has no phone',!$id->status($s)['authenticated']&&$id->status($s)['mobile_mask']===null);
 reject(fn()=>$id->purchasePhone($s),'anonymous purchase identity denied');
 reject(fn()=>$id->status(['actor'=>'staff','epoch'=>'1','csrf'=>$s['csrf']]),'staff session cannot be customer session');
 reject(fn()=>$id->request($s,$other['csrf'],$phone,$ip,$sink),'cross session csrf denied');
 check('request reveals pending only',$id->request($s,$s['csrf'],$phone,$ip,$sink)===['pending'=>true]);
 check('pending is not authentication',$id->status($s)['pending']&&!$id->status($s)['authenticated']);
 check('code alone cannot authenticate another browser',!$id->verify($other,$other['csrf'],$code));
 $old=$s['csrf'];$nonce=$s['nonce'];$pending=$s;$bad=$code==='000000'?'111111':'000000';check('wrong code rejected',!$id->verify($s,$old,$bad));
 check('correct proof rotates session and clears pending',$id->verify($s,$old,$code)&&$rotations===1&&$s['pending']===null&&$s['csrf']!==$old&&$s['nonce']!==$nonce);
 check('purchase phone is canonical server-verified identity',$id->purchasePhone($s)==='+989120000000');
 check('status masks phone without raw identity',!str_contains(json_encode($id->status($s)),'+989120000000'));
 reject(fn()=>$id->request($s,$s['csrf'],'09120000001',$ip,$sink),'verified identity cannot switch mobile without logout');
 check('consumed challenge cannot authenticate old copied pending state',!$id->verify($pending,$old,$code));
 $id->rememberPayment($s,'00000000-0000-4000-8000-000000000001',str_repeat('a',32));
 check('payment return pointer is server session only',$id->paymentReturn($s)===['reservation'=>'00000000-0000-4000-8000-000000000001','key'=>str_repeat('a',32)]&&!str_contains(json_encode($id->status($s)),str_repeat('a',32)));
 // Only current authenticated session can select its own remembered reservation.
 $first='00000000-0000-4000-8000-000000000001';$second='00000000-0000-4000-8000-000000000002';
 $legacy=$s;$legacy['payment_return']=['reservation'=>$first,'key'=>str_repeat('a',32)];check('historic single pointer remains usable',$id->paymentReturn($legacy)===$legacy['payment_return']);
 $id->rememberPayment($s,$second,str_repeat('b',32));check('multiple pointers cannot choose latest implicitly',$id->paymentReturn($s)===null&&count($id->paymentReturns($s))===2);
 check('older and newer pointers selected independently',$id->paymentReturn($s,$first)['key']===str_repeat('a',32)&&$id->paymentReturn($s,$second)['key']===str_repeat('b',32));
 check('foreign reservation selector cannot enumerate',$id->paymentReturn($s,'00000000-0000-4000-8000-000000000099')===null);
 $id->rememberPayment($s,$first,str_repeat('a',32));check('continuing same payment does not duplicate pointer',count($id->paymentReturns($s))===2&&$id->paymentReturns($s)[0]['reservation']===$first);
 for($n=3;$n<=12;$n++)$id->rememberPayment($s,sprintf('00000000-0000-4000-8000-%012d',$n),str_repeat('c',32));
 check('session return list bounded without changing proof ownership',count($id->paymentReturns($s))===CustomerIdentity::PAYMENT_RETURN_LIMIT&&$id->paymentReturn($s,$first)===null);
 check('public session view contains neither keys nor reservation identifiers',!str_contains(json_encode($id->status($s)),str_repeat('c',32))&&!str_contains(json_encode($id->status($s)),substr($second,0,20)));
 reject(fn()=>$id->paymentReturns($other),'different unauthenticated session denied');
 $now+=CustomerIdentity::TTL;reject(fn()=>$id->paymentReturn($s),'expired customer cannot recover payment pointer');reject(fn()=>$id->purchasePhone($s),'expired identity denied at exact boundary');
 $id->logout($s,$s['csrf']);check('logout rotates and drops identity',$rotations===2&&!$id->status($s)['authenticated']&&$s['payment_return']===null);
 $now+=901;$id->request($s,$s['csrf'],$phone,$ip,$sink);$rotationOk=false;
 reject(function()use(&$s,$id,$code){$id->verify($s,$s['csrf'],$code);},'failed session rotation fails closed');check('failed rotation leaves no verified identity',!$id->status($s)['authenticated']&&$s['pending']===null);
 // Separate synthetic phone/browser and injected time: exercise the exact expiry and replacement boundaries.
 $rotationOk=true;$now+=901;$switch=$id->fresh();$codes=[];$send=function($m,$c)use(&$codes){$codes[$m]=$c;};
 check('first pending phone has masked identity and full remaining time',$id->request($switch,$switch['csrf'],'09130000000',$ip,$send)===['pending'=>true]&&$id->status($switch)['pending_seconds']===180&&$id->status($switch)['pending_mobile_mask']==='+98913*****00');
 $copy=$switch;$before=$switch;$invalidPhone=false;try{$id->request($switch,$switch['csrf'],'invalid',$ip,$send);}catch(RuntimeException $e){$invalidPhone=$e->getMessage()==='invalid mobile';}check('invalid replacement number does not silently discard existing challenge',$invalidPhone&&$switch===$before);
 $now+=10;check('remaining pending lifetime follows server clock',$id->status($switch)['pending_seconds']===170);
 check('valid phone switch establishes new challenge',$id->request($switch,$switch['csrf'],'09140000001',$ip,$send)===['pending'=>true]&&$id->status($switch)['pending_mobile_mask']==='+98914*****01'&&$id->status($switch)['pending_seconds']===180);
 check('old phone challenge cannot authenticate even a copied old pending state',!$id->verify($copy,$copy['csrf'],$codes['+989130000000']));
 $now+=179;check('pending lifetime one second before expiry',$id->status($switch)['pending_seconds']===1&&$id->status($switch)['pending']);
 $now++;$view=$id->status($switch);check('pending expires exactly at boundary and code cannot authenticate',!$view['pending']&&$view['pending_seconds']===0&&$view['pending_mobile_mask']===null&&!$id->verify($switch,$switch['csrf'],$codes['+989140000001']));
 $now+=901;check('fresh challenge after expiry requires new explicit request',$id->request($switch,$switch['csrf'],'09140000001',$ip,$send)===['pending'=>true]&&$id->verify($switch,$switch['csrf'],$codes['+989140000001'])&&$id->purchasePhone($switch)==='+989140000001');
 echo "LOCAL_CUSTOMER_IDENTITY_QA_PASS\n";
}finally{foreach(glob($dir.'/*') as $p)unlink($p);rmdir($dir);}
