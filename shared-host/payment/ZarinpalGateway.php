<?php
declare(strict_types=1);
namespace SoknaEvents\Payment;
use RuntimeException;
require_once __DIR__.'/PaymentCoordinator.php';
/** Candidate bank adapter. Based on provider REST v4 examples, not live qualified.
 * Never interprets a browser callback as proof. Ambiguous results remain unknown. */
final class ZarinpalGateway implements PaymentGateway {
 private const BASE='https://api.zarinpal.com/pg/v4/payment/';
 public function __construct(#[\SensitiveParameter] private string $merchant,private string $callback,private ?\Closure $transport=null){
  if(!preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',$merchant)||!preg_match('~^https://[a-z0-9.-]+(?::[0-9]+)?(?:/[a-zA-Z0-9_-]+)*/(?:events-public\.html|asset\.php\?name=events-public\.html)$~D',$callback))throw new RuntimeException('gateway configuration');
  if($transport===null&&!extension_loaded('curl'))throw new RuntimeException('gateway transport unavailable');
 }
 public function provider():string{return 'zarinpal:'.hash('sha256','live-v4|'.$this->merchant);}
 private static function authority(mixed $v):bool{return is_string($v)&&preg_match('/^[A-Za-z0-9]{36}$/D',$v)===1;}
 public function redirect(string $authority):string{if(!self::authority($authority))throw new RuntimeException('gateway authority');return 'https://www.zarinpal.com/pg/StartPay/'.$authority;}
 private function request(string $op,array $body):array{
  $body=['merchant_id'=>$this->merchant]+$body;
  $raw=json_encode($body,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
  [$status,$response]=$this->transport?($this->transport)(self::BASE.$op.'.json',$raw):self::post(self::BASE.$op.'.json',$raw);
  if($status!==200||!is_string($response)||strlen($response)>65536)throw new RuntimeException('gateway response');
  $v=json_decode($response,true,16,JSON_THROW_ON_ERROR|JSON_BIGINT_AS_STRING);
  if(!is_array($v)||!is_array($v['data']??null)||($v['errors']??null)!==[]||!is_int($v['data']['code']??null))throw new RuntimeException('gateway response');
  return $v['data'];
 }
 private function amount(array $r):int{
  if(($r['provider']??null)!==$this->provider()||!is_string($r['amount_irr']??null)||!preg_match('/^(?:[1-9][0-9]{0,16}|100000000000000000)$/D',$r['amount_irr']))throw new RuntimeException('gateway amount');
  return (int)$r['amount_irr'];
 }
 public function initiate(array $r):array{
  $v=$this->request('request',['amount'=>$this->amount($r),'currency'=>'IRR','callback_url'=>$this->callback,'description'=>'SOKNA EVENTS']);
  if($v['code']!==100||!self::authority($v['authority']??null))throw new RuntimeException('gateway response');return ['authority'=>$v['authority']];
 }
 public function verify(array $r):array{
  if(!self::authority($r['authority']??null))throw new RuntimeException('gateway authority');
  $v=$this->request('verify',['amount'=>$this->amount($r),'authority'=>$r['authority']]);
  $receipt=$v['ref_id']??null;if(is_int($receipt))$receipt=(string)$receipt;
  if(!in_array($v['code'],[100,101],true)||!is_string($receipt)||!preg_match('/^[1-9][0-9]{0,19}$/D',$receipt))throw new RuntimeException('gateway verification unknown');
  return ['intent'=>$r['intent'],'provider'=>$r['provider'],'authority'=>$r['authority'],'outcome'=>'verified','amount_irr'=>$r['amount_irr'],'receipt'=>$receipt];
 }
 private static function post(#[\SensitiveParameter] string $url,#[\SensitiveParameter] string $body):array{
  $h=curl_init($url);$raw='';if(!$h)throw new RuntimeException('gateway transport unavailable');
  try{
   curl_setopt_array($h,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$body,CURLOPT_HTTPHEADER=>['Content-Type: application/json','Accept: application/json'],CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_CONNECTTIMEOUT=>3,CURLOPT_TIMEOUT=>8,CURLOPT_WRITEFUNCTION=>function($h,$s)use(&$raw){if(strlen($raw)+strlen($s)>65536)return 0;$raw.=$s;return strlen($s);}]);
   if(curl_exec($h)!==true)throw new RuntimeException('gateway transport unavailable');
   return [(int)curl_getinfo($h,CURLINFO_RESPONSE_CODE),$raw];
  }finally{curl_close($h);}
 }
}

/** Zibal and Vandar direct IPG adapters. Verified using provider-owned contracts.
 * Not enabled by the release qualification gate. No fallback or automatic initiation retry. */
final class AlternatePaymentGateway implements PaymentGateway {
 public function __construct(private string $kind,#[\SensitiveParameter] private string $key,private string $callback,private ?\Closure $transport=null){
  self::validate($kind,$key);
  if(!preg_match('~^https://[a-z0-9.-]+(?::[0-9]+)?(?:/[a-zA-Z0-9_-]+)*/(?:events-public\.html|asset\.php\?name=events-public\.html)$~D',$callback)||strlen($callback)>255)throw new RuntimeException('gateway configuration');
  if($transport===null&&!extension_loaded('curl'))throw new RuntimeException('gateway transport unavailable');
 }
 public static function validate(string $kind,#[\SensitiveParameter] string $key):void{
  if(!in_array($kind,['zibal','vandar'],true)||!preg_match('/^[A-Za-z0-9._~+=\/-]{16,128}$/D',$key))throw new RuntimeException('gateway configuration');
 }
 public function provider():string{return $this->kind.':'.hash('sha256',$this->kind.':direct-ipg:v1:'.$this->key);}
 private function authority(mixed $v):string{
  if(is_int($v))$v=(string)$v;
  if(!is_string($v)||!preg_match($this->kind==='zibal'?'/^[1-9][0-9]{0,18}$/D':'/^[A-Za-z0-9]{1,128}$/D',$v))throw new RuntimeException('gateway authority');return $v;
 }
 public function redirect(string $authority):string{
  return ($this->kind==='zibal'?'https://gateway.zibal.ir/start/':'https://ipg.vandar.io/v3/').$this->authority($authority);
 }
 private static function rial(mixed $v):string{
  if(is_int($v))$v=(string)$v;
  if(!is_string($v)||!preg_match('/^(?:[1-9][0-9]{0,16}|100000000000000000)(?:\.0{1,2})?$/D',$v))throw new RuntimeException('gateway amount');
  return explode('.',$v,2)[0];
 }
 private function input(array $r):int{
  if(($r['provider']??null)!==$this->provider()||!is_string($r['intent']??null)||!preg_match('/^[a-f0-9]{32}$/D',$r['intent'])||!is_string($r['amount_irr']??null)||self::rial($r['amount_irr'])!==$r['amount_irr'])throw new RuntimeException('gateway amount');
  return (int)$r['amount_irr'];
 }
 private function wire(string $op,array $b):array{
  $url=$this->kind==='zibal'?'https://gateway.zibal.ir/v1/'.$op:'https://ipg.vandar.io/api/v3/'.$op;
  $body=[$this->kind==='zibal'?'merchant':'api_key'=>$this->key]+$b;
  $raw=json_encode($body,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
  [$code,$response]=$this->transport?($this->transport)($url,$raw):self::post($url,$raw);
  if($code!==200||!is_string($response)||strlen($response)>65536)throw new RuntimeException('gateway response');
  $v=json_decode($response,true,16,JSON_THROW_ON_ERROR|JSON_BIGINT_AS_STRING);if(!is_array($v))throw new RuntimeException('gateway response');return $v;
 }
 public function initiate(array $r):array{
  $amount=$this->input($r);if($amount<1000)throw new RuntimeException('gateway minimum');
  if($this->kind==='zibal'){
   $v=$this->wire('request',['amount'=>$amount,'callbackUrl'=>$this->callback,'orderId'=>$r['intent'],'description'=>'SOKNA EVENTS']);
   if(($v['result']??null)!==100)throw new RuntimeException('gateway response');
   return ['authority'=>$this->authority($v['trackId']??null)];
  }
  $v=$this->wire('send',['amount'=>$amount,'callback_url'=>$this->callback,'factorNumber'=>$r['intent'],'description'=>'SOKNA EVENTS']);
  if(($v['status']??null)!==1)throw new RuntimeException('gateway response');return ['authority'=>$this->authority($v['token']??null)];
 }
 private static function receipt(mixed $v):string{
  if(is_int($v))$v=(string)$v;
  if(!is_string($v)||!preg_match('/^[1-9][0-9]{0,19}$/D',$v))throw new RuntimeException('gateway receipt');return $v;
 }
 private function proof(array $r,string $amount,string $receipt):array{
  return ['intent'=>$r['intent'],'provider'=>$r['provider'],'authority'=>$r['authority'],'outcome'=>'verified','amount_irr'=>$amount,'receipt'=>$receipt];
 }
 public function verify(array $r):array{
  $this->input($r);$id=$this->authority($r['authority']??null);
  if($this->kind==='zibal'){
   // An exact persisted trackId is the only verification coordinate.
   $v=$this->wire('verify',['trackId'=>(int)$id]);
   if(!in_array($v['result']??null,[100,201],true)||($v['status']??null)!==1)throw new RuntimeException('gateway verification unknown');
   if(isset($v['orderId'])&&$v['orderId']!==$r['intent'])throw new RuntimeException('gateway order mismatch');
   return $this->proof($r,self::rial($v['amount']??null),self::receipt($v['refNumber']??null));
  }
  // Vandar verify responds once. A subsequent transaction query with code 2
  // is the documented already-verified state; do not call verify again.
  $v=$this->wire('transaction',['token'=>$id]);
  if(($v['status']??null)!==1||($v['factorNumber']??null)!==$r['intent'])throw new RuntimeException('gateway order mismatch');
  $amount=self::rial($v['amount']??null);$receipt=self::receipt($v['transId']??null);
  if(($v['code']??null)===2)return $this->proof($r,$amount,$receipt);
  if(($v['code']??null)!==1||$amount!==$r['amount_irr'])throw new RuntimeException('gateway verification unknown');
  $verified=$this->wire('verify',['token'=>$id]);
  if(($verified['status']??null)!==1||($verified['factorNumber']??null)!==$r['intent']||self::receipt($verified['transId']??null)!==$receipt)throw new RuntimeException('gateway verification unknown');
  return $this->proof($r,self::rial($verified['amount']??null),$receipt);
 }
 private static function post(#[\SensitiveParameter] string $url,#[\SensitiveParameter] string $body):array{
  if(!preg_match('~^https://(?:gateway\.zibal\.ir/v1/(?:request|verify)|ipg\.vandar\.io/api/v3/(?:send|transaction|verify))$~D',$url))throw new RuntimeException('gateway transport unavailable');
  $h=curl_init($url);$raw='';if(!$h)throw new RuntimeException('gateway transport unavailable');
  try{
   curl_setopt_array($h,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$body,CURLOPT_HTTPHEADER=>['Content-Type: application/json','Accept: application/json'],CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_CONNECTTIMEOUT=>3,CURLOPT_TIMEOUT=>8,CURLOPT_WRITEFUNCTION=>function($h,$s)use(&$raw){if(strlen($raw)+strlen($s)>65536)return 0;$raw.=$s;return strlen($s);}]);
   if(curl_exec($h)!==true)throw new RuntimeException('gateway transport unavailable');
   return [(int)curl_getinfo($h,CURLINFO_RESPONSE_CODE),$raw];
  }finally{curl_close($h);}
 }
}
