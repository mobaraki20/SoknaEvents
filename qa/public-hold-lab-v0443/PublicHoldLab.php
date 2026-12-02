<?php
declare(strict_types=1);
namespace SoknaEvents\AccountLab;
use PDO; use RuntimeException;
final class PublicHoldLab {
 public function __construct(private PDO $pdo,#[\SensitiveParameter] private string $key){if(strlen($key)!==32)throw new RuntimeException('invalid key');}
 public function hold(#[\SensitiveParameter] string $token,string $nonce,string $event,string $type,string $first,string $last,int $qty,string $requestKey,string $expected,?string $code=null):array {
  foreach([$token,$nonce] as $v)if(!preg_match('/^[a-f0-9]{64}$/D',$v))throw new RuntimeException('unavailable');
  foreach([$event,$type] as $v)if(!preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',$v))throw new RuntimeException('invalid');
  if(!preg_match('/^[a-f0-9]{32}$/D',$requestKey)||!preg_match('/^(0|[1-9][0-9]{0,13})$/D',$expected)||$qty<1||$qty>10||strlen($first)>320||strlen($last)>320||($code!==null&&!preg_match('/^[A-Z0-9][A-Z0-9_-]{2,31}$/D',$code)))throw new RuntimeException('invalid');
  if($this->pdo->inTransaction())throw new RuntimeException('transaction unavailable');
  $s=$this->pdo->prepare('SELECT events_core.account_lab_hold(?,?,?,?,?,?,?,?,?,?)');
  $s->execute([hash('sha256',$token),hash_hmac('sha256','sokna-otp-lab-v1|browser|'.$nonce,$this->key),$event,$type,$first,$last,$qty,$requestKey,$expected,$code]);
  return json_decode((string)$s->fetchColumn(),true,16,JSON_THROW_ON_ERROR);
 }
}
