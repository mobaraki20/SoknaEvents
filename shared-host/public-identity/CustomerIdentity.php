<?php
declare(strict_types=1);
namespace SoknaEvents\OtpLab;
use RuntimeException;
require_once __DIR__.'/OtpLab.php';
/** State belongs exclusively to a dedicated server-owned customer session.
 * An HTTP adapter must supply session locking, HTTPS, Origin checks, secure cookies,
 * and actual ID rotation; no browser-supplied state is accepted. */
final class CustomerIdentity {
 public const TTL=1800;
 public const PAYMENT_RETURN_LIMIT=10;
 public function __construct(private OtpLab $otp,private \Closure $rotate,private ?\Closure $clock=null){}
 private function now():int{$n=$this->clock?($this->clock)():time();if(!is_int($n)||$n<1)throw new RuntimeException('identity clock');return $n;}
 private static function token(mixed $v):bool{return is_string($v)&&preg_match('/^[a-f0-9]{64}$/D',$v)===1;}
 public function fresh():array{return ['kind'=>'customer-v1','csrf'=>bin2hex(random_bytes(32)),'nonce'=>bin2hex(random_bytes(32)),'pending'=>null,'identity'=>null,'payment_return'=>null];}
 private function validate(array $s):void{
  if(array_diff(array_keys($s),['kind','csrf','nonce','pending','identity','payment_return','checkout_recovery'])||($s['kind']??null)!=='customer-v1'||!self::token($s['csrf']??null)||!self::token($s['nonce']??null)||!array_key_exists('pending',$s)||!array_key_exists('identity',$s)||($s['pending']!==null&&$s['identity']!==null))throw new RuntimeException('invalid customer session');
  $c=$s['checkout_recovery']??null;
  if($c!==null){if($s['identity']===null||!is_array($c)||array_keys($c)!==['hold','guards','last']||!is_array($c['guards'])||count($c['guards'])>32)throw new RuntimeException('invalid customer session');
   $h=$c['hold'];if($h!==null&&(!is_array($h)||!is_string($h['key']??null)||!preg_match('/^[a-f0-9]{32}$/D',$h['key'])||!is_string($h['event']??null)||!preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',$h['event'])||strlen(json_encode($h,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES))>8192))throw new RuntimeException('invalid customer session');
   foreach($c['guards'] as $key=>$g){if(!is_string($key)||!preg_match('/^k[a-f0-9]{32}$/D',$key)||!is_array($g)||array_keys($g)!==['reservation','payment','sms']||!is_string($g['reservation'])||!preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',$g['reservation'])||!is_bool($g['payment'])||!is_bool($g['sms']))throw new RuntimeException('invalid customer session');}
   if($c['last']!==null&&(!is_string($c['last'])||!isset($c['guards'][$c['last']])))throw new RuntimeException('invalid customer session');
  }
  $r=$s['payment_return']??null;
  if($r!==null){if($s['identity']===null||!is_array($r))throw new RuntimeException('invalid customer session');$list=array_is_list($r)?$r:[$r];if(!$list||count($list)>self::PAYMENT_RETURN_LIMIT)throw new RuntimeException('invalid customer session');$seen=[];foreach($list as $p){if(!is_array($p)||count($p)!==2||!is_string($p['reservation']??null)||!preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',$p['reservation'])||!is_string($p['key']??null)||!preg_match('/^[a-f0-9]{32}$/D',$p['key'])||isset($seen[$p['reservation']]))throw new RuntimeException('invalid customer session');$seen[$p['reservation']]=true;}}
  if($s['pending']!==null){$p=$s['pending'];if(!is_array($p)||count($p)!==3||!is_string($p['id']??null)||!preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/D',$p['id'])||!is_string($p['mobile']??null)||OtpLab::phone($p['mobile'])!==$p['mobile']||!is_int($p['until']??null))throw new RuntimeException('invalid customer session');}
  if($s['identity']!==null){$p=$s['identity'];if(!is_array($p)||count($p)!==3||!is_string($p['mobile']??null)||OtpLab::phone($p['mobile'])!==$p['mobile']||!is_int($p['issued']??null)||!is_int($p['until']??null)||$p['until']-$p['issued']!==self::TTL)throw new RuntimeException('invalid customer session');}
 }
 private function csrf(array $s,string $token):void{$this->validate($s);if(!self::token($token)||!hash_equals($s['csrf'],$token))throw new RuntimeException('csrf');}
 private function current(array $s):?string{$this->validate($s);$p=$s['identity'];$n=$this->now();return $p!==null&&$p['issued']<=$n&&$p['until']>$n?$p['mobile']:null;}
 public function status(array $s):array{
  $m=$this->current($s);$p=$s['pending'];$seconds=$p===null?0:max(0,min(180,$p['until']-$this->now()));return ['authenticated'=>$m!==null,'csrf'=>$s['csrf'],'pending'=>$seconds>0,'mobile_mask'=>$m===null?null:substr($m,0,6).'*****'.substr($m,-2),'pending_seconds'=>$seconds,'pending_mobile_mask'=>$seconds===0?null:substr($p['mobile'],0,6).'*****'.substr($p['mobile'],-2)];
 }
 public function request(array &$s,string $csrf,string $mobile,string $address,callable $sender):array{
  $this->csrf($s,$csrf);if($s['identity']!==null)throw new RuntimeException('logout required');
  $m=OtpLab::phone($mobile);$s['pending']=null;$now=$this->now();$id=$this->otp->request($m,$address,$s['nonce'],$sender);
  if($id!==null)$s['pending']=['id'=>$id,'mobile'=>$m,'until'=>$now+180];
  // No code, proof, full mobile, provider response or challenge ID is returned.
  return ['pending'=>$id!==null];
 }
 public function verify(array &$s,string $csrf,#[\SensitiveParameter] string $code):bool{
  $this->csrf($s,$csrf);if($s['identity']!==null)return false;$p=$s['pending'];if($p===null||$p['until']<=$this->now())return false;
  if(!$this->otp->verify($p['id'],$p['mobile'],$s['nonce'],$code))return false;
  $s=$this->fresh(); // consume first, then rotate; failure never authenticates the old session
  if(($this->rotate)()!==true)throw new RuntimeException('session rotation failed');
  $n=$this->now();$s['identity']=['mobile'=>$p['mobile'],'issued'=>$n,'until'=>$n+self::TTL];return true;
 }
 public function rememberPayment(array &$s,string $res,string $key):void{
  $this->purchasePhone($s);
  if(!preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',$res)||!preg_match('/^[a-f0-9]{32}$/D',$key))throw new RuntimeException('invalid fields');
  $list=array_values(array_filter($this->paymentReturns($s),fn($p)=>$p['reservation']!==$res));array_unshift($list,['reservation'=>$res,'key'=>$key]);$s['payment_return']=array_slice($list,0,self::PAYMENT_RETURN_LIMIT);
 }
 /** Only the current verified, rotated private session may recover its original checkout proof. */
 public function checkoutRecovery(array $s):array{$this->purchasePhone($s);return $s['checkout_recovery']??['hold'=>null,'guards'=>[],'last'=>null];}
 public function rememberHold(array &$s,array $body):void{$r=$this->checkoutRecovery($s);if(($r['hold']['key']??null)!==$body['key'])$r['last']=null;$r['hold']=$body;$s['checkout_recovery']=$r;}
 public function forgetHold(array &$s,string $key):void{$r=$this->checkoutRecovery($s);if(($r['hold']['key']??null)===$key){$r['hold']=null;$s['checkout_recovery']=$r;}}
 public function rememberCheckoutGuard(array &$s,string $res,string $key,string $op):void{
  $r=$this->checkoutRecovery($s);if(!preg_match('/^[a-f0-9]{32}$/D',$key)||!preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',$res)||!in_array($op,['payment','sms'],true))throw new RuntimeException('invalid fields');
  $k='k'.$key;$g=$r['guards'][$k]??['reservation'=>$res,'payment'=>false,'sms'=>false];if($g['reservation']!==$res)throw new RuntimeException('idempotency mismatch');// Guards are a bounded session recovery cache, never the authoritative provider ledger.
  // Retain the newest proof; durable payment/SMS claims survive cache eviction.
  unset($r['guards'][$k]);$g[$op]=true;$r['guards'][$k]=$g;if(count($r['guards'])>32)array_shift($r['guards']);$r['last']=$k;$s['checkout_recovery']=$r;
 }
 public function checkoutGuards(array $s,string $res,string $key):array{$r=$this->checkoutRecovery($s);$g=$r['guards']['k'.$key]??null;return $g!==null&&$g['reservation']===$res?['payment'=>$g['payment'],'sms'=>$g['sms']]:['payment'=>false,'sms'=>false];}
 /** Server-side session only; never send this array of private proofs to a browser. */
 public function paymentReturns(array $s):array{$this->purchasePhone($s);$r=$s['payment_return']??null;return $r===null?[]:(array_is_list($r)?$r:[$r]);}
 /** Legacy empty request is unambiguous only for a single pointer. */
 public function paymentReturn(array $s,?string $reservation=null):?array{$list=$this->paymentReturns($s);if($reservation===null)return count($list)===1?$list[0]:null;foreach($list as $p)if($p['reservation']===$reservation)return $p;return null;}
 public function purchasePhone(array $s):string{$m=$this->current($s);if($m===null)throw new RuntimeException('verified mobile required');return $m;}
 public function logout(array &$s,string $csrf):void{$this->csrf($s,$csrf);$s=$this->fresh();if(($this->rotate)()!==true)throw new RuntimeException('session rotation failed');}
}
