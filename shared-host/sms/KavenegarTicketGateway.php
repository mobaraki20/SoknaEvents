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
 public function send(string $phone,#[\SensitiveParameter] string $link,array $seats=[]):array{
  if(!preg_match('~^https://[a-z0-9.-]+(?::[0-9]+)?(?:/[a-zA-Z0-9_-]+)*/(?:events-public\.html|asset\.php\?name=events-public\.html)#ticket=[a-f0-9]{32}$~D',$link))throw new RuntimeException('sms link');
  return $this->sendRequest('send',['receptor'=>SmsContract::mobile($phone),'sender'=>$this->line,'message'=>SmsContract::ticketMessage($link,$seats)]);
 }
 public function status(string $id):array{
  SmsContract::reportRequest('kavenegar',$id);
  return $this->sendRequest('status',['messageid'=>$id],$id);
 }
}

/** Additional documented REST adapters sharing the existing durable SMS service.
 * Same bounded transport, no SDK dependency. No automatic retries or provider fallback.
 * The release qualification gate remains in ProviderSettings. */
final class AlternateSmsGateway {
 public function __construct(private string $provider,#[\SensitiveParameter] private array $credentials,private ?\Closure $transport=null){
  self::validate($provider,$credentials);if($transport===null&&!extension_loaded('curl'))throw new RuntimeException('SMS transport unavailable');
 }
 public static function validate(string $provider,#[\SensitiveParameter] array $c):void{
  $keys=match($provider){'smsir'=>['provider','api_key','otp_template','sender','parameter'],'melipayamak'=>['provider','api_key','otp_template','sender','username'],'faraz'=>['provider','api_key','otp_template','sender','parameter'],default=>throw new RuntimeException('SMS configuration')};
  if(count($c)!==count($keys)||array_diff($keys,array_keys($c))||($c['provider']??null)!==$provider)throw new RuntimeException('SMS configuration');
  foreach($c as $v)if(!is_string($v))throw new RuntimeException('SMS configuration');
  if(!preg_match('/^[A-Za-z0-9_.~+=\/-]{16,128}$/D',$c['api_key'])||!preg_match('/^[0-9]{5,20}$/D',$c['sender']))throw new RuntimeException('SMS configuration');
  if($provider==='melipayamak'){
   if(!preg_match('/^[A-Za-z0-9_.@-]{1,128}$/D',$c['username'])||!preg_match('/^[1-9][0-9]{0,8}$/D',$c['otp_template']))throw new RuntimeException('SMS configuration');
  }elseif(!preg_match('/^[A-Za-z0-9_-]{1,32}$/D',$c['parameter'])||($provider==='smsir'?!preg_match('/^[1-9][0-9]{0,8}$/D',$c['otp_template']):!preg_match('/^[A-Za-z0-9_-]{1,64}$/D',$c['otp_template'])))throw new RuntimeException('SMS configuration');
  if($provider==='smsir'&&(strlen($c['sender'])>18||(int)$c['sender']<1))throw new RuntimeException('SMS configuration');
 }
 public function account():string{return hash('sha256',$this->provider.':account:v1:'.($this->credentials['username']??'').'|'.$this->credentials['api_key']);}
 public function template():string{return hash('sha256',$this->provider.':ticket-link:v1:'.$this->credentials['sender']);}
 private function wire(string $operation,array $body):array{
  $c=$this->credentials;$method='POST';$headers=['Accept: application/json'];$json=false;$expected=null;
  if($this->provider==='smsir'){
   $json=true;$headers[]='x-api-key: '.$c['api_key'];
   $suffix=match($operation){'otp'=>'verify','send'=>'bulk','report'=>$body['id'],default=>throw new RuntimeException('SMS operation')};
   $url='https://api.sms.ir/v1/send/'.$suffix;
   if($operation==='report'){$method='GET';$expected=$body['id'];$body=[];}
  }elseif($this->provider==='melipayamak'){
   $op=match($operation){'otp'=>'BaseServiceNumber','send'=>'SendSMS','report'=>'GetDeliveries2',default=>throw new RuntimeException('SMS operation')};
   $url='https://rest.payamak-panel.com/api/SendSMS/'.$op;
   if($operation==='report'){$expected=$body['id'];$body=['UserName'=>$c['username'],'PassWord'=>$c['api_key'],'recID'=>$expected];}
   else $body=['username'=>$c['username'],'password'=>$c['api_key']]+$body;
  }else{
   if($operation==='report')return SmsContract::result('faraz','unknown',$body['id']);
   $json=true;$headers[]='Api-Key: '.$c['api_key'];
   $url='https://api.iranpayamak.com/ws/v1/sms/'.match($operation){'otp'=>'pattern','send'=>'simple',default=>throw new RuntimeException('SMS operation')};
  }
  $headers[]='Content-Type: '.($json?'application/json':'application/x-www-form-urlencoded');
  $raw=$method==='GET'?'':($json?json_encode($body,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE):http_build_query($body,'','&',PHP_QUERY_RFC3986));
  [$status,$response]=$this->transport?($this->transport)($url,$raw,$method,$headers):self::request($url,$raw,$method,$headers);
  if($this->provider==='faraz')return SmsContract::farazSubmission($status,$response);
  return $this->provider==='smsir'?SmsContract::smsirResponse($status,$response,match($operation){'otp'=>'verify','send'=>'bulk','report'=>'report'},$expected):SmsContract::meliResponse($status,$response,$expected);
 }
 public function otp(string $phone,#[\SensitiveParameter] string $code):void{
  $c=$this->credentials;$d=SmsContract::otpRequest($this->provider,$phone,$code,$c['otp_template'],$c['parameter']??'Code',$c['sender']);$b=$d['body'];
  if($this->provider==='melipayamak'){unset($b['username'],$b['password']);}
  $r=$this->wire('otp',$b);if($r['state']!=='accepted')throw new RuntimeException('SMS submission not confirmed');
 }
 public function send(string $phone,#[\SensitiveParameter] string $link,array $seats=[]):array{
  if(!preg_match('~^https://[a-z0-9.-]+(?::[0-9]+)?(?:/[a-zA-Z0-9_-]+)*/(?:events-public\.html|asset\.php\?name=events-public\.html)#ticket=[a-f0-9]{32}$~D',$link))throw new RuntimeException('sms link');
  $m=SmsContract::mobile($phone);$message=SmsContract::ticketMessage($link,$seats);
  $b=match($this->provider){'smsir'=>['lineNumber'=>(int)$this->credentials['sender'],'messageText'=>$message,'mobiles'=>[$m],'sendDateTime'=>null],
   'melipayamak'=>['to'=>$m,'from'=>$this->credentials['sender'],'text'=>$message,'isFlash'=>'false'],'faraz'=>['text'=>$message,'recipients'=>[$m],'line_number'=>$this->credentials['sender'],'number_format'=>'english'],default=>throw new RuntimeException('SMS operation')};
  return $this->wire('send',$b);
 }
 public function status(string $id):array{
  if(!preg_match('/^[1-9][0-9]{0,19}$/D',$id))throw new RuntimeException('SMS identifier');
  return $this->wire('report',['id'=>$id]);
 }
 private static function request(#[\SensitiveParameter] string $url,#[\SensitiveParameter] string $raw,string $method,#[\SensitiveParameter] array $headers):array{
  if(!preg_match('~^https://(?:api\.sms\.ir/v1/send/(?:verify|bulk|[1-9][0-9]{0,19})|rest\.payamak-panel\.com/api/SendSMS/(?:BaseServiceNumber|SendSMS|GetDeliveries2)|api\.iranpayamak\.com/ws/v1/sms/(?:pattern|simple))$~D',$url)||!in_array($method,['GET','POST'],true))throw new RuntimeException('SMS transport unavailable');
  $h=curl_init($url);$response='';if(!$h)throw new RuntimeException('SMS transport unavailable');
  try{
   curl_setopt_array($h,[CURLOPT_HTTPHEADER=>$headers,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_CONNECTTIMEOUT=>3,CURLOPT_TIMEOUT=>8,CURLOPT_WRITEFUNCTION=>function($h,$s)use(&$response){if(strlen($response)+strlen($s)>65536)return 0;$response.=$s;return strlen($s);}]);
   if($method==='POST')curl_setopt_array($h,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$raw]);
   if(curl_exec($h)!==true)throw new RuntimeException('SMS transport unavailable');
   return [(int)curl_getinfo($h,CURLINFO_RESPONSE_CODE),$response];
  }finally{curl_close($h);}
 }
}
