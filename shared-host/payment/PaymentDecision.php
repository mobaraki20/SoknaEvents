<?php
declare(strict_types=1);
namespace SoknaEvents\Payment;
use RuntimeException;
/** Pure reconciliation policy. Inputs come only from locked persisted intent,
 * server-to-server provider verification and current business state.
 * A decision is not a ledger write or proof of provider verification. No HTTP route. */
final class PaymentDecision {
 private static function fields(array $a,array $keys):void{if(count($a)!==count($keys)||array_diff($keys,array_keys($a)))throw new RuntimeException('payment contract');}
 private static function id(mixed $v):bool{return is_string($v)&&preg_match('/^[a-f0-9]{32}$/D',$v)===1;}
 private static function amount(mixed $v):bool{return is_string($v)&&preg_match('/^(?:[1-9][0-9]{0,16}|100000000000000000)$/D',$v)===1;}
 private static function opaque(mixed $v):bool{return is_string($v)&&preg_match('/^[A-Za-z0-9._:-]{1,128}$/D',$v)===1;}
 public static function decide(array $intent,array $proof,array $reservation,int $now):string{
  self::fields($intent,['id','provider','amount_irr','authority','state','receipt']);
  self::fields($proof,['intent','provider','authority','outcome','amount_irr','receipt']);
  self::fields($reservation,['status','expires','amount_irr','receipt_count','ticket_count']);
  if(!self::id($intent['id'])||!self::opaque($intent['provider'])||!self::amount($intent['amount_irr'])||!self::opaque($intent['authority'])||!in_array($intent['state'],['pending','unknown','credited','review','failed'],true)||($intent['state']==='credited'?!self::opaque($intent['receipt']):$intent['receipt']!==null)||!self::id($proof['intent'])||!self::opaque($proof['provider'])||!self::opaque($proof['authority'])||!in_array($proof['outcome'],['verified','definite_failure','unknown'],true)||($proof['outcome']==='verified'?(!self::amount($proof['amount_irr'])||!self::opaque($proof['receipt'])):($proof['amount_irr']!==null||$proof['receipt']!==null))||!in_array($reservation['status'],['held','confirmed','expired','cancelled'],true)||!is_int($reservation['expires'])||!self::amount($reservation['amount_irr'])||!is_int($reservation['receipt_count'])||$reservation['receipt_count']<0||!is_int($reservation['ticket_count'])||$reservation['ticket_count']<0||$now<1)throw new RuntimeException('payment contract');
  if($intent['id']!==$proof['intent']||$intent['provider']!==$proof['provider']||$intent['authority']!==$proof['authority'])return 'review';
  if($intent['state']==='review')return 'review';
  if($intent['state']==='credited'){
   if($proof['outcome']==='unknown')return 'credited_unchanged';
   return $proof['outcome']==='verified'&&$proof['amount_irr']===$intent['amount_irr']&&$proof['receipt']===$intent['receipt']?'credited_unchanged':'review';
  }
  if($intent['state']==='failed')return $proof['outcome']==='verified'?'review':'failed_unchanged';
  if($proof['outcome']==='unknown')return 'unknown';
  if($proof['outcome']==='definite_failure')return 'failed';
  if($proof['amount_irr']!==$intent['amount_irr']||$reservation['amount_irr']!==$intent['amount_irr']||$reservation['status']!=='held'||$reservation['expires']<=$now||$reservation['receipt_count']!==0||$reservation['ticket_count']!==0)return 'review';
  // The persistence layer must independently enforce global receipt uniqueness,
  // locks, inventory, intent version, and atomic ledger+ticket+intent commit.
  return 'eligible_to_commit';
 }
}
