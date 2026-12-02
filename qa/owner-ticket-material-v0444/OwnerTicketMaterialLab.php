<?php
declare(strict_types=1);
namespace SoknaEvents\AccountLab;
use PDO; use RuntimeException; use SoknaEvents\{TicketDelivery,TicketKeyring};
// Trusted PHP process only, synthetic lab. No HTTP, no staff actor or new QR issuance.
final class OwnerTicketMaterialLab {
 public function __construct(private PDO $pdo, #[\SensitiveParameter] private string $key,private TicketKeyring $ring){if(strlen($key)!==32)throw new RuntimeException('invalid key');}
 public function retrieve(#[\SensitiveParameter] string $token,string $nonce,string $event,string $res):?array {
  if(!OwnerTicketDetailLab::validRequest($token,$nonce,$res)||!OwnerTicketDetailLab::validRequest($token,$nonce,$event))return null;
  if($this->pdo->inTransaction())throw new RuntimeException('ticket transaction not permitted');
  $s=$this->pdo->prepare('SELECT events_core.account_lab_ticket_material(?,?,?,?)');
  $s->execute([hash('sha256',$token),hash_hmac('sha256','sokna-otp-lab-v1|browser|'.$nonce,$this->key),$event,$res]);
  $v=$s->fetchColumn();if($v===null||$v===false)return null;
  try{$m=json_decode($v,true,16,JSON_THROW_ON_ERROR);if(!is_array($m))throw new RuntimeException('ticket unavailable');return TicketDelivery::decodeMaterial($m,$event,$res,$this->ring);}catch(\Throwable){throw new RuntimeException('ticket unavailable');}
 }
}
