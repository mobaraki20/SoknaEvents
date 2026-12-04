<?php
declare(strict_types=1);
namespace SoknaEvents\SharedHost;
use RuntimeException;
/** Exact integer-rial port of the accepted automatic_offer_amount; ties favor gifts. */
final class AutomaticOffers {
 public static function valid(int $min,int $percent,int $paid,int $free):bool{
  return (($min===0&&$percent===0)||($min>=2&&$min<=100000&&$percent>=1&&$percent<=99))
   && (($paid===0&&$free===0)||($paid>=1&&$free>=1&&$paid<=99999&&$free<=99999&&$paid+$free<=100000));
 }
 /** Calculate through one integer engine; cheapest eligible units are gifts in mixed-price orders. */
 public static function calculate(int $qty,int $price,int $min,int $percent,int $paid,int $free):?array{
  return self::calculateLines([['quantity'=>$qty,'price'=>$price]],$min,$percent,$paid,$free);
 }
 public static function calculateLines(array $lines,int $min,int $percent,int $paid,int $free):?array{
  if(PHP_INT_SIZE!==8||!self::valid($min,$percent,$paid,$free)||!$lines)throw new RuntimeException('invalid offer');
  $gross=0;$qty=0;
  foreach($lines as $l){$n=$l['quantity'];$p=$l['price'];if(!is_int($n)||!is_int($p)||$n<1||$n>100000||$p<0||$p>1000000000000||$qty+$n>100000)throw new RuntimeException('invalid offer');$qty+=$n;$gross+=$p*$n;}
  $group=$min>0&&$qty>=$min?self::percentage($gross,$percent):0;
  $giftCount=$paid>0?intdiv($qty,$paid+$free)*$free:0;$gift=0;$remaining=$giftCount;
  usort($lines,fn($a,$b)=>$a['price']<=>$b['price']);
  foreach($lines as $l){$n=min($remaining,$l['quantity']);$gift+=$n*$l['price'];$remaining-=$n;}
  if($gift>0&&$gift>=$group)return ['kind'=>'gift','discount_irr'=>(string)$gift,'gift_count'=>$giftCount,'paid'=>$paid,'free'=>$free];
  if($group>0)return ['kind'=>'group','discount_irr'=>(string)$group,'minimum'=>$min,'percent'=>$percent];
  return null;
 }
 private static function percentage(int $gross,int $percent):int{return intdiv($gross,100)*$percent+intdiv(($gross%100)*$percent,100);}
 /** Preserve the total exact automatic discount in historical per-tariff financial lines. */
 public static function lineDiscounts(array $lines,?array $offer):array{
  $out=array_fill_keys(array_keys($lines),0);if($offer===null)return $out;
  if($offer['kind']==='gift'){
   uksort($lines,fn($a,$b)=>($lines[$a]['price']<=>$lines[$b]['price'])?:strcmp($a,$b));$remaining=$offer['gift_count'];
   foreach($lines as $id=>$l){$n=min($remaining,$l['quantity']);$out[$id]=$n*$l['price'];$remaining-=$n;}
  }elseif($offer['kind']==='group'){
   ksort($lines,SORT_STRING);$gross=0;$prior=0;
   foreach($lines as $id=>$l){$gross+=$l['price']*$l['quantity'];$next=self::percentage($gross,$offer['percent']);$out[$id]=$next-$prior;$prior=$next;}
  }else throw new RuntimeException('invalid offer allocation');
  if(array_sum($out)!==(int)$offer['discount_irr'])throw new RuntimeException('offer allocation mismatch');return $out;
 }
 /** Divide a*b by d exactly without multiplying two potentially 17-digit values.
  * Bounds: 0<=a,b<=d<=10^17. Each decimal step stays below 10^18. */
 private static function proportional(int $a,int $b,int $d):int{
  if($d<1||$d>100000000000000000||$a<0||$b<0||$a>$d||$b>$d)throw new RuntimeException('invalid discount allocation');
  $q=0;$r=0;foreach(str_split((string)$b) as $digit){$r=$r*10+$a*(int)$digit;$q=$q*10+intdiv($r,$d);$r%=$d;}return $q;
 }
 public static function allocateDiscount(array $lines,?array $offer,int $delta):array{
  if($offer!==null&&in_array($offer['kind'],['gift','group'],true))return self::lineDiscounts($lines,$offer);
  $out=array_fill_keys(array_keys($lines),0);$total=0;foreach($lines as $l)$total+=$l['quantity']*$l['price'];
  if($delta<0||$delta>$total)throw new RuntimeException('invalid discount allocation');if($delta===0)return $out;
  ksort($lines,SORT_STRING);$prefix=0;$prior=0;foreach($lines as $id=>$l){$prefix+=$l['quantity']*$l['price'];$next=self::proportional($delta,$prefix,$total);$out[$id]=$next-$prior;$prior=$next;}
  if(array_sum($out)!==$delta)throw new RuntimeException('discount allocation mismatch');return $out;
 }
}
