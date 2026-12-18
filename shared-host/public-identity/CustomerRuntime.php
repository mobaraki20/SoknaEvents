<?php
declare(strict_types=1);
namespace SoknaEvents\OtpLab;
use RuntimeException;
use SoknaEvents\SharedHost\TransactionCore;
use SoknaEvents\TicketKeyring;
require_once __DIR__.'/FileOtpStore.php';
require_once __DIR__.'/CustomerWeb.php';
require_once __DIR__.'/CustomerIdentity.php';
require_once __DIR__.'/SmsContract.php';
require_once __DIR__.'/OtpSmsSender.php';
/** Installed application boundary. OTP challenges and sessions are ephemeral.
 * Never provision or reset missing challenge state during a public request. */
final class CustomerRuntime {
 private static function dir(string $p):void{
  if(!is_dir($p)||is_link($p)||realpath($p)!==$p||(fileperms($p)&0077)!==0||!is_writable($p))throw new RuntimeException('customer storage unavailable');
 }
 public static function provision(string $root):void{
  self::dir($root);$d=$root.'/customer';
  if(file_exists($d)||is_link($d)){self::validate($root);return;}
  $stage=$root.'/.customer-'.bin2hex(random_bytes(16));
  if(!mkdir($stage,0700))throw new RuntimeException('customer provision');
  try{
   foreach(['otp','sessions'] as $name)if(!mkdir($stage.'/'.$name,0700))throw new RuntimeException('customer provision');
   (new FileOtpStore($stage.'/otp'))->initialize();
   if(file_exists($d)||is_link($d)||!rename($stage,$d))throw new RuntimeException('customer provision');
  }finally{if(is_dir($stage)){foreach(['challenges.json','challenges.lock'] as $n)if(is_file($stage.'/otp/'.$n))unlink($stage.'/otp/'.$n);foreach(['otp','sessions'] as $n)if(is_dir($stage.'/'.$n))rmdir($stage.'/'.$n);rmdir($stage);}}
  self::validate($root);
 }
 private static function validate(string $root):void{
  foreach(['customer','customer/otp','customer/sessions'] as $n)self::dir($root.'/'.$n);
  foreach(['challenges.json','challenges.lock'] as $n){
   $p=$root.'/customer/otp/'.$n;
   if(!is_file($p)||is_link($p)||realpath($p)!==$p||(fileperms($p)&0077)!==0)throw new RuntimeException('customer storage unavailable');
  }
 }
 /** Trusted operator configuration, outside webroot. Absence means disabled.
  * Provider credentials never enter a business snapshot or browser response. */
 public static function configuration(string $root):?array{
  $p=$root.'/customer-sms.json';if(!file_exists($p)&&!is_link($p))return null;
  if(!is_file($p)||is_link($p)||realpath($p)!==$p||(fileperms($p)&0077)!==0||filesize($p)>4096)throw new RuntimeException('customer configuration');
  $v=json_decode(file_get_contents($p),true,8,JSON_THROW_ON_ERROR);
  if($v===['enabled'=>false])return null;
  if(!is_array($v)||count($v)!==4||($v['enabled']??null)!==true||($v['provider']??null)!=='kavenegar'||!is_string($v['api_key']??null)||!is_string($v['template']??null))throw new RuntimeException('customer configuration');
  OtpSmsSender::validate($v['api_key'],$v['template']);return $v;
 }
 public static function web(string $root,array $cfg,TransactionCore $core,TicketKeyring $ring,\Closure $sender,?\SoknaEvents\Payment\CustomerPayment $payment=null,?\SoknaEvents\SmsLab\TicketSmsService $sms=null,bool $ticketSendEnabled=true):CustomerWeb{
  self::validate($root);
  if(!is_string($cfg['rate']??null)||!preg_match('/^[a-f0-9]{64}$/D',$cfg['rate']))throw new RuntimeException('customer configuration');
  $key=hash_hmac('sha256','sokna-customer-otp-v1',hex2bin($cfg['rate']),true);
  $otp=new OtpLab(new FileOtpStore($root.'/customer/otp'),$key);
  return new CustomerWeb($otp,$cfg['origin'],$cfg['prefix'],$root.'/customer/sessions',$sender,
   fn($b)=>$core->quotePublic($b),fn($phone,$b)=>$core->holdPublic($phone,$b),
   fn($phone,$r,$key)=>$core->publicReservation($phone,$r,$key),
   fn($phone,$r,$key)=>$core->retrievePublicTicket($phone,$r,$key,$ring,$root.'/media'),
   fn($phone,$key)=>$core->recoverPublicReservation($phone,$key),$payment===null?null:$payment->start(...),$payment===null?null:$payment->refresh(...),($sms===null||!$ticketSendEnabled)?null:$sms->request(...),$sms===null?null:$sms->refresh(...),$payment===null?null:$payment->state(...),$sms===null?null:$sms->state(...),($sms===null||!$ticketSendEnabled)?null:$sms->retry(...));
 }
 public static function serve(string $root,array $cfg,TransactionCore $core,TicketKeyring $ring):never{
  if(is_file(__DIR__.'/ProviderSettings.php')){
   require_once __DIR__.'/ProviderSettings.php';
   $services=(new \SoknaEvents\SmsLab\ProviderSettings($root))->services($cfg,$core,$ring);
   if($services!==null)self::web($root,$cfg,$core,$ring,$services['sender'],$services['payment'],$services['sms'],$services['ticket_sms_enabled'])->serve();
   http_response_code(404);header('Cache-Control: no-store, private');header('Content-Type: application/json');echo '{"error":"not_found"}';exit;
  }
  $v=self::configuration($root);
  if($v===null){http_response_code(404);header('Cache-Control: no-store, private');header('Content-Type: application/json');echo '{"error":"not_found"}';exit;}
  $sender=new OtpSmsSender($v['api_key'],$v['template']);
  // Live gateway activation is intentionally not exposed yet. Qualification
  // must include merchant contract, recovery reconciliation and owner approval.
  self::web($root,$cfg,$core,$ring,$sender->send(...))->serve();
 }
}
