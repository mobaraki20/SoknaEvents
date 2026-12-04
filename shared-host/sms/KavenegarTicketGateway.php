<?php
declare(strict_types=1);
namespace SoknaEvents\SmsLab;
use RuntimeException;use SoknaEvents\OtpLab\OtpSmsSender;
require_once __DIR__.'/OtpSmsSender.php';
/** Bounded fixed-origin provider adapter. No live call is made by qualification tests. */
final class KavenegarTicketGateway {
 public function __construct(#[\SensitiveParameter] private string $key,private string $line,private ?\Closure $transport=null){
  OtpSmsSender::validate($key,'ticket');if(!preg_match('/^[0-9]{5,20}$/D',$line))throw new RuntimeException('sms configuration');
  if($transport===null&&!extension_loaded('curl'))throw new RuntimeException('SMS transport unavailable');
 }
 public function account():string{return hash('sha256','kavenegar:account:v1:'.$this->key);}
 public function template():string{return hash('sha256','kavenegar:ticket-link:v1:'.$this->line);}
 private function sendRequest(string $op,array $body,?string $id=null):array{
  $url='https://api.kavenegar.com/v1/'.rawurlencode($this->key).'/sms/'.$op.'.json';$form=http_build_query($body,'','&',PHP_QUERY_RFC3986);
  $method=$op==='status'?'GET':'POST';
  [$status,$raw]=$this->transport?($this->transport)($url,$form,$method):OtpSmsSender::post($url,$form,$method);
  return SmsContract::kavenegarResponse($status,$raw,$id);
 }
 public function send(string $phone,#[\SensitiveParameter] string $link):array{
  if(!preg_match('~^https://[a-z0-9.-]+(?::[0-9]+)?(?:/[a-zA-Z0-9_-]+)*/events-public\.html#ticket=[a-f0-9]{32}$~D',$link))throw new RuntimeException('sms link');
  return $this->sendRequest('send',['receptor'=>SmsContract::mobile($phone),'sender'=>$this->line,'message'=>"بلیت رویداد شما آماده است. برای دریافت بلیت با شماره همراه خود وارد شوید:\n".$link]);
 }
 public function status(string $id):array{
  SmsContract::reportRequest('kavenegar',$id);
  return $this->sendRequest('status',['messageid'=>$id],$id);
 }
}
