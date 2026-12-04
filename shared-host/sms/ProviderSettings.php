<?php
declare(strict_types=1);
namespace SoknaEvents\SmsLab;
use RuntimeException;use SoknaEvents\Recovery\Maintenance;use SoknaEvents\OtpLab\OtpSmsSender;
use SoknaEvents\Payment\{CustomerPayment,ZarinpalGateway,AlternatePaymentGateway};use SoknaEvents\SharedHost\TransactionCore;use SoknaEvents\TicketKeyring;
require_once __DIR__.'/OtpSmsSender.php';
require_once __DIR__.'/KavenegarTicketGateway.php';
require_once __DIR__.'/TicketSmsService.php';
require_once __DIR__.'/ZarinpalGateway.php';
require_once __DIR__.'/CustomerPayment.php';
/** One private operator settings file. Staging and enabling are separate.
 * Live qualification is a RELEASE decision, never supplied by an HTTP client.
 * No real transaction or message is permitted by this QA release. */
final class ProviderSettings {
 private const QUALIFIED=['sms'=>false,'payment'=>false];
 public function __construct(private string $root){
  if(realpath($root)!==$root||!is_dir($root)||is_link($root)||(fileperms($root)&0077)!==0)throw new RuntimeException('provider configuration');
 }
 public static function qualified(string $kind):bool{return self::QUALIFIED[$kind]??false;}
 private static function fields(array $b,array $names):void{if(count($b)!==count($names)||array_diff($names,array_keys($b)))throw new RuntimeException('invalid fields');}
 private function path():string{return $this->root.'/providers.json';}
 private static function credentials(string $kind,array $b):void{
  if($kind==='sms'){
   if(isset($b['provider'])&&$b['provider']!=='kavenegar'){if(!is_string($b['provider']))throw new RuntimeException('invalid provider');AlternateSmsGateway::validate($b['provider'],$b);return;}
   if(isset($b['provider']))unset($b['provider']);
   self::fields($b,['api_key','otp_template','sender']);
   foreach($b as $v)if(!is_string($v))throw new RuntimeException('invalid fields');
   OtpSmsSender::validate($b['api_key'],$b['otp_template']);
   if(!preg_match('/^[0-9]{5,20}$/D',$b['sender']))throw new RuntimeException('invalid sender');
  }elseif($kind==='payment'){
   if(isset($b['provider'])&&$b['provider']!=='zarinpal'){self::fields($b,['provider','api_key']);if(!is_string($b['provider'])||!is_string($b['api_key']))throw new RuntimeException('invalid provider');AlternatePaymentGateway::validate($b['provider'],$b['api_key']);return;}
   if(isset($b['provider']))unset($b['provider']);
   self::fields($b,['merchant_id']);if(!is_string($b['merchant_id'])||!preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',$b['merchant_id']))throw new RuntimeException('invalid merchant');
  }else throw new RuntimeException('invalid provider');
 }
 private function read():array{
  $p=$this->path();if(!file_exists($p)&&!is_link($p))return ['format'=>1,'version'=>0,'sms'=>null,'payment'=>null];
  if(!is_file($p)||is_link($p)||realpath($p)!==$p||(fileperms($p)&0077)!==0||filesize($p)>8192)throw new RuntimeException('provider configuration');
  $v=json_decode(file_get_contents($p),true,16,JSON_THROW_ON_ERROR);
  if(!is_array($v))throw new RuntimeException('provider configuration');
  self::fields($v,['format','version','sms','payment']);
  if($v['format']!==1||!is_int($v['version'])||$v['version']<1||$v['version']>=2147483647)throw new RuntimeException('provider configuration');
  foreach(['sms','payment'] as $kind)if($v[$kind]!==null){
   $x=$v[$kind];if(!is_array($x))throw new RuntimeException('provider configuration');
   self::fields($x,['credentials','enabled']);
   if(!is_array($x['credentials'])||!is_bool($x['enabled']))throw new RuntimeException('provider configuration');
   self::credentials($kind,$x['credentials']);
  }
  return $v;
 }
 private function restored():bool{
  $p=$this->root.'/install-state.json';
  if(!is_file($p)||is_link($p)||realpath($p)!==$p||(fileperms($p)&0077)!==0||filesize($p)>65536)throw new RuntimeException('provider configuration');
  $v=json_decode(file_get_contents($p),true,16,JSON_THROW_ON_ERROR);
  return ($v['phase']??null)!=='seeded';
 }
 private function active(array $v,string $kind):bool{
  if(($kind==='sms'&&($v['sms']['credentials']['provider']??'kavenegar')==='faraz')||!self::qualified($kind)||!extension_loaded('curl')||($v[$kind]['enabled']??false)!==true)return false;
  // A restored copy cannot initiate new external effects until reconciled.
  if($this->restored())return false;
  return $kind!=='payment'||$this->active($v,'sms');
 }
 public function status():array{
  $v=$this->read();return ['version'=>$v['version'],'curl'=>extension_loaded('curl'),'recovery_review_required'=>$this->restored(),
   'sms'=>['provider'=>$v['sms']['credentials']['provider']??'kavenegar','configured'=>$v['sms']!==null,'qualified'=>self::qualified('sms'),'active'=>$this->active($v,'sms')],
   'payment'=>['provider'=>$v['payment']['credentials']['provider']??'zarinpal','configured'=>$v['payment']!==null,'qualified'=>self::qualified('payment'),'active'=>$this->active($v,'payment')]];
 }
 /** Caller holds exclusive runtime lock and has reauthenticated the installation manager. */
 public function change(#[\SensitiveParameter] array $b):array{
  self::fields($b,['kind','action','version','credentials']);
  if(!in_array($b['kind'],['sms','payment'],true)||!in_array($b['action'],['configure','clear','enable','disable'],true)||!is_int($b['version'])||!is_array($b['credentials']))throw new RuntimeException('invalid fields');
  $v=$this->read();if($v['version']!==$b['version'])throw new RuntimeException('stale provider settings');
  $kind=$b['kind'];$op=$b['action'];
  if($op==='configure'){self::credentials($kind,$b['credentials']);$v[$kind]=['credentials'=>$b['credentials'],'enabled'=>false];}
  else{
   self::fields($b['credentials'],[]);
   if($op==='clear')$v[$kind]=null;
   elseif($op==='disable'){if($v[$kind]!==null)$v[$kind]['enabled']=false;}
   else{
    if($v[$kind]===null||($kind==='sms'&&($v[$kind]['credentials']['provider']??'kavenegar')==='faraz')||!self::qualified($kind)||!extension_loaded('curl')||$this->restored()||($kind==='payment'&&!$this->active($v,'sms')))throw new RuntimeException('provider activation closed');
    $v[$kind]['enabled']=true;
   }
  }
  // SMS configuration changes disable payment, since it depends on verified identity.
  if($kind==='sms'&&$op!=='enable'&&$v['payment']!==null)$v['payment']['enabled']=false;
  $v['version']++;Maintenance::writePrivate($this->path(),$v,true);return $this->status();
 }
 /** Trusted composition, also used with an injected synthetic transport in disposable CI.
  * HTTP callers cannot choose transports or qualification state. */
 public static function assemble(array $cfg,TransactionCore $core,TicketKeyring $ring,#[\SensitiveParameter] array $sms,#[\SensitiveParameter] ?array $payment=null,?\Closure $smsTransport=null,?\Closure $paymentTransport=null):array{
  self::credentials('sms',$sms);if($payment!==null)self::credentials('payment',$payment);
  $url=$cfg['origin'].$cfg['prefix'].'/events-public.html';
  $provider=$sms['provider']??'kavenegar';
  if($provider==='kavenegar'){
   $otp=new OtpSmsSender($sms['api_key'],$sms['otp_template'],$smsTransport);$sender=$otp->send(...);
   $gateway=new KavenegarTicketGateway($sms['api_key'],$sms['sender'],$smsTransport);
  }else{
   if($provider==='faraz')throw new RuntimeException('Faraz response contract not qualified');
   $gateway=new AlternateSmsGateway($provider,$sms,$smsTransport);$sender=$gateway->otp(...);
  }
  $delivery=new TicketSmsService($core,$provider,$gateway->account(),$gateway->template(),$url,$gateway->send(...),$gateway->status(...));
  $pay=null;if($payment!==null){
   $kind=$payment['provider']??'zarinpal';$g=$kind==='zarinpal'?new ZarinpalGateway($payment['merchant_id'],$url,$paymentTransport):new AlternatePaymentGateway($kind,$payment['api_key'],$url,$paymentTransport);
   $pay=new CustomerPayment($core,$ring,$g->provider(),$g,$g->redirect(...));
  }
  return ['sender'=>$sender,'sms'=>$delivery,'payment'=>$pay];
 }
 /** Separate explicit verification path for reconciliation after restore.
  * No new initiation; the caller must perform scoped manager reauthentication.
  * Still blocked unless the provider release has been qualified. */
 public function paymentForReview(array $cfg,TransactionCore $core,TicketKeyring $ring):?CustomerPayment{
  $v=$this->read();if(!self::qualified('payment')||!extension_loaded('curl')||$v['payment']===null)return null;
  $payment=$v['payment']['credentials'];$url=$cfg['origin'].$cfg['prefix'].'/events-public.html';
  $kind=$payment['provider']??'zarinpal';$g=$kind==='zarinpal'?new ZarinpalGateway($payment['merchant_id'],$url):new AlternatePaymentGateway($kind,$payment['api_key'],$url);
  return new CustomerPayment($core,$ring,$g->provider(),$g,$g->redirect(...));
 }
 public function services(array $cfg,TransactionCore $core,TicketKeyring $ring):?array{
  $v=$this->read();if(!$this->active($v,'sms'))return null;
  return self::assemble($cfg,$core,$ring,$v['sms']['credentials'],$this->active($v,'payment')?$v['payment']['credentials']:null);
 }
}
