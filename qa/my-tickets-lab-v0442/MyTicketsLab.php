<?php
declare(strict_types=1);
namespace SoknaEvents\AccountLab;
use PDO; use RuntimeException;
final class MyTicketsLab {
 public function __construct(private PDO $pdo,#[\SensitiveParameter] private string $key){if(strlen($key)!==32)throw new RuntimeException('invalid key');}
 public function page(#[\SensitiveParameter] string $token,string $nonce,?string $after,int $limit=20):array {
  if(!preg_match('/^[a-f0-9]{64}$/D',$token)||!preg_match('/^[a-f0-9]{64}$/D',$nonce))throw new RuntimeException('unavailable');
  if($after!==null&&!preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',$after))throw new RuntimeException('invalid cursor');
  if($limit<1||$limit>20)throw new RuntimeException('invalid page');
  $s=$this->pdo->prepare('SELECT events_core.account_lab_tickets(?,?,?,?)');
  $s->execute([hash('sha256',$token),hash_hmac('sha256','sokna-otp-lab-v1|browser|'.$nonce,$this->key),$after,$limit]);
  return json_decode((string)$s->fetchColumn(),true,16,JSON_THROW_ON_ERROR);
 }
}
