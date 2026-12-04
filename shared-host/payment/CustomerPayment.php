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
 public function __construct(private TransactionCore $core,TicketKeyring $ring,private string $provider,PaymentGateway $gateway,private \Closure $redirect){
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
 public function refresh(string $phone,string $res,string $key):array{
  $this->booking($phone,$res,$key);
  $s=$this->core->ownedPayment($phone,$res,$key,$this->provider);
  if($s===null)throw new RuntimeException('payment unavailable');
  if(in_array($s['state'],['pending','unknown'],true)&&!$s['review'])$s=$this->coordinator->refresh($s['intent']);
  return $s+['redirect'=>null];
 }
}
