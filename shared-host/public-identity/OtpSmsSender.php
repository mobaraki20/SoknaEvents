<?php
declare(strict_types=1);
namespace SoknaEvents\OtpLab;
use RuntimeException;
use SoknaEvents\SmsLab\SmsContract;
require_once __DIR__.'/SmsContract.php';
/** Kavenegar OTP adapter. One bounded HTTPS request, no retry, redirect,
 * raw provider response, credential or OTP persistence. */
final class OtpSmsSender {
 public static function validate(string $key,string $template):void{
  if(!preg_match('/^[A-Za-z0-9_-]{16,128}$/D',$key)||!preg_match('/^[A-Za-z0-9_-]{1,64}$/D',$template))throw new RuntimeException('SMS configuration');
 }
 public function __construct(#[\SensitiveParameter] private string $key,private string $template,private ?\Closure $transport=null){self::validate($key,$template);if($transport===null&&!extension_loaded('curl'))throw new RuntimeException('SMS transport unavailable');}
 public function send(string $phone,#[\SensitiveParameter] string $code):void{
  $d=SmsContract::otpRequest('kavenegar',$phone,$code,$this->template);
  $url=str_replace('{API_KEY}',rawurlencode($this->key),$d['url']);
  $body=http_build_query($d['body'],'','&',PHP_QUERY_RFC3986);
  [$status,$raw]=$this->transport?($this->transport)($url,$body):self::post($url,$body);
  $r=SmsContract::kavenegarResponse($status,$raw);
  if(!in_array($r['state'],['accepted','sent','delivered'],true))throw new RuntimeException('SMS submission not confirmed');
 }
 public static function post(#[\SensitiveParameter] string $url,#[\SensitiveParameter] string $body,string $method='POST'):array{
  if(!in_array($method,['POST','GET'],true)||!preg_match('~^https://api\.kavenegar\.com/v1/[A-Za-z0-9_-]{16,128}/(?:verify/lookup|sms/send|sms/status)\.json$~D',$url))throw new RuntimeException('SMS transport unavailable');
  $h=curl_init($method==='GET'?$url.'?'.$body:$url);$raw='';
  if(!$h)throw new RuntimeException('SMS transport unavailable');
  try{
   curl_setopt_array($h,[CURLOPT_HTTPHEADER=>['Content-Type: application/x-www-form-urlencoded','Accept: application/json'],CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_CONNECTTIMEOUT=>3,CURLOPT_TIMEOUT=>8,CURLOPT_WRITEFUNCTION=>function($h,$s)use(&$raw){if(strlen($raw)+strlen($s)>65536)return 0;$raw.=$s;return strlen($s);}]);
   if($method==='POST')curl_setopt_array($h,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$body]);
   if(curl_exec($h)!==true)throw new RuntimeException('SMS transport unavailable');
   return [(int)curl_getinfo($h,CURLINFO_RESPONSE_CODE),$raw];
  }finally{curl_close($h);}
 }
}
