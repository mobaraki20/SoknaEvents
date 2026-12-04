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
 public function __construct(private OtpLab $otp,private \Closure $rotate,private ?\Closure $clock=null){}
 private function now():int{$n=$this->clock?($this->clock)():time();if(!is_int($n)||$n<1)throw new RuntimeException('identity clock');return $n;}
 private static function token(mixed $v):bool{return is_string($v)&&preg_match('/^[a-f0-9]{64}$/D',$v)===1;}
 public function fresh():array{return ['kind'=>'customer-v1','csrf'=>bin2hex(random_bytes(32)),'nonce'=>bin2hex(random_bytes(32)),'pending'=>null,'identity'=>null,'payment_return'=>null];}
 private function validate(array $s):void{
  if((count($s)!==5&&(count($s)!==6||!array_key_exists('payment_return',$s)))||($s['kind']??null)!=='customer-v1'||!self::token($s['csrf']??null)||!self::token($s['nonce']??null)||!array_key_exists('pending',$s)||!array_key_exists('identity',$s)||($s['pending']!==null&&$s['identity']!==null))throw new RuntimeException('invalid customer session');
  $r=$s['payment_return']??null;
  if($r!==null&&($s['identity']===null||!is_array($r)||count($r)!==2||!is_string($r['reservation']??null)||!preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',$r['reservation'])||!is_string($r['key']??null)||!preg_match('/^[a-f0-9]{32}$/D',$r['key'])))throw new RuntimeException('invalid customer session');
  if($s['pending']!==null){$p=$s['pending'];if(!is_array($p)||count($p)!==3||!is_string($p['id']??null)||!preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/D',$p['id'])||!is_string($p['mobile']??null)||OtpLab::phone($p['mobile'])!==$p['mobile']||!is_int($p['until']??null))throw new RuntimeException('invalid customer session');}
  if($s['identity']!==null){$p=$s['identity'];if(!is_array($p)||count($p)!==3||!is_string($p['mobile']??null)||OtpLab::phone($p['mobile'])!==$p['mobile']||!is_int($p['issued']??null)||!is_int($p['until']??null)||$p['until']-$p['issued']!==self::TTL)throw new RuntimeException('invalid customer session');}
 }
 private function csrf(array $s,string $token):void{$this->validate($s);if(!self::token($token)||!hash_equals($s['csrf'],$token))throw new RuntimeException('csrf');}
 private function current(array $s):?string{$this->validate($s);$p=$s['identity'];$n=$this->now();return $p!==null&&$p['issued']<=$n&&$p['until']>$n?$p['mobile']:null;}
 public function status(array $s):array{
  $m=$this->current($s);return ['authenticated'=>$m!==null,'csrf'=>$s['csrf'],'pending'=>$s['pending']!==null&&$s['pending']['until']>$this->now(),'mobile_mask'=>$m===null?null:substr($m,0,6).'*****'.substr($m,-2)];
 }
 public function request(array &$s,string $csrf,string $mobile,string $address,callable $sender):array{
  $this->csrf($s,$csrf);if($s['identity']!==null)throw new RuntimeException('logout required');
  $s['pending']=null;$m=OtpLab::phone($mobile);$now=$this->now();$id=$this->otp->request($m,$address,$s['nonce'],$sender);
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
  $s['payment_return']=['reservation'=>$res,'key'=>$key];
 }
 public function paymentReturn(array $s):?array{$this->purchasePhone($s);return $s['payment_return']??null;}
 public function purchasePhone(array $s):string{$m=$this->current($s);if($m===null)throw new RuntimeException('verified mobile required');return $m;}
 public function logout(array &$s,string $csrf):void{$this->csrf($s,$csrf);$s=$this->fresh();if(($this->rotate)()!==true)throw new RuntimeException('session rotation failed');}
}
