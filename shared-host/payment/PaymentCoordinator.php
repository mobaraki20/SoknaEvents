<?php
declare(strict_types=1);
namespace SoknaEvents\Payment;
use RuntimeException;use Throwable;
/** Normalized, trusted server-side gateway adapter. No browser response is a proof.
 * Implementations must verify HTTPS, merchant identity and provider contract independently. */
interface PaymentGateway {
 public function initiate(array $request):array;
 public function verify(array $request):array;
}
final class PaymentCoordinator {
 public function __construct(private string $provider,private PaymentGateway $gateway,private \Closure $prepare,private \Closure $claim,private \Closure $bind,private \Closure $descriptor,private \Closure $reconcile){
  if(!self::opaque($provider))throw new RuntimeException('provider configuration');
 }
 private static function fields(array $a,array $names):void{if(count($a)!==count($names)||array_diff($names,array_keys($a)))throw new RuntimeException('payment adapter contract');}
 private static function opaque(mixed $v):bool{return is_string($v)&&preg_match('/^[A-Za-z0-9._:-]{1,128}$/D',$v)===1;}
 private static function id(mixed $v):bool{return is_string($v)&&preg_match('/^[a-f0-9]{32}$/D',$v)===1;}
 private static function amount(mixed $v):bool{return is_string($v)&&preg_match('/^(?:[1-9][0-9]{0,16}|100000000000000000)$/D',$v)===1;}
 private function safe(array $s,string $res):array{
  self::fields($s,['intent','reservation','amount_irr','state','review']);
  if(!self::id($s['intent'])||$s['reservation']!==$res||!self::amount($s['amount_irr'])||!in_array($s['state'],['prepared','dispatching','pending','unknown','credited','review','failed'],true)||!is_bool($s['review']))throw new RuntimeException('payment store contract');return $s;
 }
 /** Called with an authenticated customer phone and original booking proof.
  * Returns safe state only, no redirect or provider credential. */
 public function start(string $phone,string $res,string $key):array{
  $s=$this->safe(($this->prepare)($phone,$res,$key,$this->provider),$res);
  if($s['state']!=='prepared'||$s['review'])return $s;
  if(($this->claim)($s['intent'])!==true)return $this->safe(($this->prepare)($phone,$res,$key,$this->provider),$res);
  // Durable claim is already committed. Any failure remains ambiguous; never resend.
  try{$a=$this->gateway->initiate(['intent'=>$s['intent'],'provider'=>$this->provider,'amount_irr'=>$s['amount_irr']]);self::fields($a,['authority']);if(!self::opaque($a['authority']))throw new RuntimeException('payment adapter contract');}
  catch(Throwable){return $this->safe(($this->prepare)($phone,$res,$key,$this->provider),$res);}
  return $this->safe(($this->bind)($s['intent'],$this->provider,$a['authority']),$res);
 }
 /** Only a trusted server entrypoint may call this, after resolving intent ID.
  * All provider verification coordinates are read from persistent state. */
 public function refresh(string $id,?\Closure $receiptReconcile=null):array{
  if(!self::id($id))throw new RuntimeException('payment identifier');
  $d=($this->descriptor)($id);self::fields($d,['intent','provider','authority','amount_irr']);
  if($d['intent']!==$id||$d['provider']!==$this->provider||!self::opaque($d['authority'])||!self::amount($d['amount_irr']))throw new RuntimeException('payment descriptor contract');
  try{$p=$this->gateway->verify($d);}catch(Throwable){$p=['intent'=>$id,'provider'=>$d['provider'],'authority'=>$d['authority'],'outcome'=>'unknown','amount_irr'=>null,'receipt'=>null];}
  // Reconciliation validates every returned field and commits under DB locks.
  return ($receiptReconcile??$this->reconcile)($id,$p);
 }
}
