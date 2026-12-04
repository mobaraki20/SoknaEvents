<?php
declare(strict_types=1);
namespace SoknaEvents\OtpLab;
use RuntimeException;
require_once __DIR__.'/CustomerIdentity.php';
/** The verified server session supplies the phone; the browser supplies only consent to a quote. */
final class CheckoutRequest {
 public static function hold(CustomerIdentity $identity,array $session,array $body):array{
  $assigned=array_key_exists('places',$body);$fields=['event',$assigned?'places':'type','first','last','quantity','key','event_version','expected_amount_irr','code'];
  if(count($body)!==count($fields)||array_diff($fields,array_keys($body)))throw new RuntimeException('invalid fields');
  $phone=$identity->purchasePhone($session);
  if($assigned&&!is_array($body['places']))throw new RuntimeException('invalid fields');
  foreach($assigned?['event']:['event','type'] as $k)if(!is_string($body[$k])||!preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',$body[$k]))throw new RuntimeException('invalid identifier');
  foreach(['first','last'] as $k){$v=$body[$k];if(!is_string($v)||trim($v)===''||strlen($v)>256||!preg_match('//u',$v)||preg_match('/\p{Cc}/u',$v))throw new RuntimeException('invalid name');$body[$k]=trim($v);}
  if(!is_int($body['quantity'])||$body['quantity']<1||$body['quantity']>10||!is_int($body['event_version'])||$body['event_version']<1||!is_string($body['key'])||!preg_match('/^[a-f0-9]{32}$/D',$body['key']))throw new RuntimeException('invalid fields');
  $amount=$body['expected_amount_irr'];if(!is_string($amount)||!preg_match('/^(0|[1-9][0-9]{0,16}|100000000000000000)$/D',$amount))throw new RuntimeException('invalid amount');
  if($body['code']!==null&&(!is_string($body['code'])||!preg_match('/^[A-Z0-9][A-Z0-9_-]{2,31}$/D',$body['code'])))throw new RuntimeException('invalid code');
  return ['phone'=>$phone,'body'=>$body];
 }
}
