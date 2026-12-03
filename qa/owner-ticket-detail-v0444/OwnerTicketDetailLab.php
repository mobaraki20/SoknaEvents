<?php
declare(strict_types=1);
namespace SoknaEvents\AccountLab;
use PDO; use RuntimeException;
// Advisory read only. No raw ticket material or mutation.
final class OwnerTicketDetailLab {
 public function __construct(private PDO $pdo, #[\SensitiveParameter] private string $key) {
  if(strlen($key)!==32)throw new RuntimeException('invalid key');
 }
 public static function validRequest(string $token,string $nonce,string $reservation):bool {
  return preg_match('/^[a-f0-9]{64}$/D',$token)===1 && preg_match('/^[a-f0-9]{64}$/D',$nonce)===1 && preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',$reservation)===1;
 }
 public function detail(#[\SensitiveParameter] string $token,string $nonce,string $reservation):?array {
  if(!self::validRequest($token,$nonce,$reservation))return null;
  $s=$this->pdo->prepare('SELECT events_core.account_lab_ticket_detail(?,?,?)');
  $s->execute([hash('sha256',$token),hash_hmac('sha256','sokna-otp-lab-v1|browser|'.$nonce,$this->key),$reservation]);
  $v=$s->fetchColumn();
  if($v===null||$v===false)return null;
  $out=json_decode($v,true,16,JSON_THROW_ON_ERROR);
  if(!is_array($out)||($out['reservation']??null)!==$reservation||!is_bool($out['image_available']??null))throw new RuntimeException('ticket unavailable');
  return $out;
 }
}
