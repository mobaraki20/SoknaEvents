<?php
declare(strict_types=1);
namespace SoknaEvents;
use PDO; use RuntimeException;
require_once __DIR__.'/Runtime.php';
require_once __DIR__.'/TicketDelivery.php';
/** Read-only offline maintenance check, not an HTTP endpoint or a key manager. */
final class KeyringPreflight {
 public static function checkRows(TicketKeyring $ring, iterable $rows):int {
  $count=0;
  foreach($rows as $row){
   foreach(['key_version','token_ciphertext','token_hash','event_id','reservation_id'] as $field){
    if(!is_array($row)||!is_string($row[$field]??null))throw new RuntimeException('keyring preflight failed');
   }
   try {
    $token=$ring->forVersion($row['key_version'])->decrypt($row['token_ciphertext'],$row['event_id'],$row['reservation_id']);
    if(!hash_equals($row['token_hash'],hash('sha256',$token)))throw new RuntimeException('digest mismatch');
   }catch(\Throwable){throw new RuntimeException('keyring preflight failed');}
   ++$count;
  }
  return $count;
 }
 public static function checkDatabase(PDO $pdo,TicketKeyring $ring):int {
  if($pdo->inTransaction())throw new RuntimeException('idle maintenance connection required');
  $pdo->beginTransaction();
  try {
   $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
   $rows=$pdo->query("SELECT t.key_version,t.token_ciphertext,t.token_hash,r.event_id,t.reservation_id FROM events_core.tickets t JOIN events_core.reservations r ON r.id=t.reservation_id WHERE t.status='active'");
   $count=self::checkRows($ring,$rows);
   $pdo->commit();return $count;
  }catch(\Throwable){if($pdo->inTransaction())$pdo->rollBack();throw new RuntimeException('keyring preflight failed');}
 }
}
