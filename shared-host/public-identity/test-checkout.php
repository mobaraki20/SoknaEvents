<?php
declare(strict_types=1);
require __DIR__.'/CheckoutRequest.php';
use SoknaEvents\OtpLab\{OtpLab,OtpStore,CustomerIdentity,CheckoutRequest};
function check(string $n,bool $v):void{if(!$v)throw new RuntimeException($n);echo "PASS $n\n";}
function reject(callable $f,string $n):void{try{$f();}catch(RuntimeException){check($n,true);return;}throw new RuntimeException($n);}
$store=new class implements OtpStore{
 private ?array $row=null;
 public function issue(string $id,string $phone,string $ip,string $browser,string $verifier):bool{$this->row=[$id,$phone,$browser,$verifier];return true;}
 public function consume(string $id,string $phone,string $browser,string $verifier):bool{if($this->row!==[$id,$phone,$browser,$verifier])return false;$this->row=null;return true;}
};
$id=new CustomerIdentity(new OtpLab($store,random_bytes(32)),fn()=>true);$s=$id->fresh();$code=null;
$b=['event'=>'00000000-0000-4000-8000-000000000001','type'=>'00000000-0000-4000-8000-000000000002','first'=>' مهمان ','last'=>'آزمایشی','quantity'=>2,'key'=>bin2hex(random_bytes(16)),'event_version'=>5,'expected_amount_irr'=>'250000','code'=>null];
reject(fn()=>CheckoutRequest::hold($id,$s,$b),'anonymous checkout denied');
$id->request($s,$s['csrf'],'09120000000','192.0.2.1',function($p,$c)use(&$code){$code=$c;});
reject(fn()=>CheckoutRequest::hold($id,$s,$b),'pending OTP is not verified identity');
check('verified customer session',$id->verify($s,$s['csrf'],$code));
$r=CheckoutRequest::hold($id,$s,$b);check('canonical server phone and trimmed name',$r['phone']==='+989120000000'&&$r['body']['first']==='مهمان');
foreach(['phone'=>'09120000001','amount_irr'=>'1','source'=>'in_person','actor'=>'admin','category'=>'invited'] as $k=>$v)reject(fn()=>CheckoutRequest::hold($id,$s,$b+[$k=>$v]),'reject client field '.$k);
foreach(['quantity'=>[0,11,'2',-1],'expected_amount_irr'=>[1,'1.2','01','-1','100000000000000001'],'event_version'=>[0,'5'],'key'=>['short',str_repeat('z',32)],'event'=>['bad'],'first'=>['',"a\n",str_repeat('a',257)],'code'=>['../bad','aa']] as $k=>$values)foreach($values as $i=>$v)reject(fn()=>CheckoutRequest::hold($id,$s,array_replace($b,[$k=>$v])),'reject '.$k.' variant '.$i);
check('optional legitimate coupon accepted',CheckoutRequest::hold($id,$s,array_replace($b,['code'=>'GIFT_25']))['body']['code']==='GIFT_25');
check('free consent uses exact zero string',CheckoutRequest::hold($id,$s,array_replace($b,['expected_amount_irr'=>'0']))['body']['expected_amount_irr']==='0');
$id->logout($s,$s['csrf']);reject(fn()=>CheckoutRequest::hold($id,$s,$b),'logout removes purchase identity');
echo "LOCAL_CHECKOUT_REQUEST_QA_PASS\n";
