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
 public static function calculate(int $qty,int $price,int $min,int $percent,int $paid,int $free):?array{
  if(PHP_INT_SIZE!==8||$qty<1||$qty>100000||$price<0||$price>1000000000000||!self::valid($min,$percent,$paid,$free))throw new RuntimeException('invalid offer');
  $gross=$qty*$price;
  // floor(gross*percent/100) without intermediate overflow (gross can be 10^17).
  $group=$min>0&&$qty>=$min?intdiv($gross,100)*$percent+intdiv(($gross%100)*$percent,100):0;
  $giftCount=$paid>0?intdiv($qty,$paid+$free)*$free:0;
  $gift=$price*$giftCount;
  if($gift>0&&$gift>=$group)return ['kind'=>'gift','discount_irr'=>(string)$gift,'gift_count'=>$giftCount,'paid'=>$paid,'free'=>$free];
  if($group>0)return ['kind'=>'group','discount_irr'=>(string)$group,'minimum'=>$min,'percent'=>$percent];
  return null;
 }
}
