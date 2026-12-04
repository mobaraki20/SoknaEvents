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
  if(!preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',$merchant)||!preg_match('~^https://[a-z0-9.-]+(?::[0-9]+)?(?:/[a-zA-Z0-9_-]+)*/events-public\.html$~D',$callback))throw new RuntimeException('gateway configuration');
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
