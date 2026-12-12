<?php
declare(strict_types=1);
namespace SoknaEvents\Payment;
use RuntimeException;
use SoknaEvents\SharedHost\TransactionCore;
use SoknaEvents\TicketKeyring;
require_once __DIR__.'/PaymentDecision.php';
require_once __DIR__.'/PaymentCoordinator.php';
/** Customer-facing bridge. Browser only supplies booking proof, never amount,
 * intent, authority, receipt or verification evidence. */
final class CustomerPayment {
 private PaymentCoordinator $coordinator;
 public function __construct(private TransactionCore $core,private TicketKeyring $ring,private string $provider,private PaymentGateway $gateway,private \Closure $redirect){
  $this->coordinator=new PaymentCoordinator($provider,$gateway,$core->preparePayment(...),$core->claimPaymentDispatch(...),$core->bindPaymentAuthority(...),$core->paymentVerificationDescriptor(...),fn($id,$proof)=>$core->reconcilePayment($id,$proof,$ring->activeCrypto()));
 }
 private function booking(string $phone,string $res,string $key):array{
  $r=$this->core->publicReservation($phone,$res,$key);
  if($r===null)throw new RuntimeException('payment unavailable');return $r;
 }
 public function start(string $phone,string $res,string $key):array{
  $r=$this->booking($phone,$res,$key);
  $s=$this->coordinator->start($phone,$res,$key);
  $url=null;
  // Only a known pending authority for the still-held booking may be offered.
  if($s['state']==='pending'&&!$s['review']&&$r['status']==='held'){
   $d=$this->core->paymentVerificationDescriptor($s['intent']);$url=($this->redirect)($d['authority']);
  }
  return $s+['redirect'=>$url];
 }
 /** Staff verifies only a scoped persisted case. No browser-supplied receipt,
  * amount, provider, authority or proof. For a credited contradiction, clearing
  * the flag requires a fresh exact proof plus the manager's reason. */
 public function staffRefresh(string $actor,string $epoch,array $b):array{
  if(count($b)!==7||array_diff(['event','intent','resolve','reason','key','username','password'],array_keys($b))||!is_bool($b['resolve'])||!is_string($b['reason'])||!is_string($b['key'])||!preg_match('/^[a-f0-9]{32}$/D',$b['key'])||!is_string($b['username'])||!is_string($b['password'])||($b['resolve']?trim($b['reason'])==='':$b['reason']!==''))throw new RuntimeException('invalid fields');
  $this->core->authorizeBackup($actor,$epoch,$b['username'],$b['password']);
  $command=array_diff_key($b,['username'=>true,'password'=>true]);
  $d=$this->core->staffPaymentDescriptor($actor,$epoch,$b['event'],$b['intent'],$this->provider,$command);
  if(isset($d['receipt']))return $d['receipt'];
  if(!$b['resolve'])return $this->coordinator->refresh($d['intent'],fn($id,$proof)=>$this->core->reconcilePayment($id,$proof,$this->ring->activeCrypto(),['actor'=>$actor,'epoch'=>$epoch,'event'=>$b['event'],'key'=>$b['key']]));
  $stamp=$d['review_stamp'];unset($d['review_stamp']);try{$p=$this->gateway->verify($d);}catch(\Throwable){$p=$d+['outcome'=>'unknown','receipt'=>null];$p['amount_irr']=null;}
  return $this->core->resolveCreditedReview($actor,$epoch,$b['event'],$d['intent'],$p,$b['reason'],$b['key'],$stamp,true);
 }
 /** Local ledger only: no dispatch, verification or delivery side effect. */
 public function state(string $phone,string $res,string $key):array{
  $r=$this->booking($phone,$res,$key);$s=$this->core->ownedPayment($phone,$res,$key,$this->provider);
  return ($s??['reservation'=>$res,'state'=>'not_started','review'=>false])+['redirect'=>null];
 }
 public function refresh(string $phone,string $res,string $key):array{
  $r=$this->booking($phone,$res,$key);
  $s=$this->core->ownedPayment($phone,$res,$key,$this->provider);
  // A verified, still-held booking with no persisted intent may enter the existing idempotent start path.
  if($s===null){if($r['status']!=='held')throw new RuntimeException('payment unavailable');return ['reservation'=>$res,'state'=>'not_started','review'=>false,'redirect'=>null];}
  if(in_array($s['state'],['pending','unknown'],true)&&!$s['review'])$s=$this->coordinator->refresh($s['intent']);
  return $s+['redirect'=>null];
 }
}
