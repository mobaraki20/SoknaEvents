<?php
declare(strict_types=1);
namespace SoknaEvents;
use PDO;use PDOException;use RuntimeException;
require_once __DIR__.'/StaffAdmin.php';
final class StaffAdminRateLimited extends RuntimeException {}
final class StaffAdminReauthDenied extends RuntimeException {}
interface StaffAdminReauthSlots {public function take(string $actor):bool;}
final class PgStaffAdminReauthSlots implements StaffAdminReauthSlots {
 public function __construct(private PDO $pdo){}
 public function take(string $actor):bool{
  // Must commit the attempt independently, before verifying any password.
  if($this->pdo->inTransaction())throw new RuntimeException('unexpected transaction');
  $s=$this->pdo->prepare('SELECT events_core.runtime_iam_reauth_slot(?)');$s->execute([$actor]);
  $v=$s->fetchColumn();if(!in_array($v,[true,false,'t','f','1','0',1,0],true))throw new RuntimeException('invalid slot response');
  return in_array($v,[true,'t','1',1],true);
 }
}
/** Only invoked after Web's authenticated enabled-actor, origin and CSRF guards. */
final class StaffAdminHttp {
 public function __construct(private StaffAdmin $service,private StaffAdminReauthSlots $slots){}
 public function available(string $actor,int $now):bool{
  try{$this->service->request($actor,'list',[],$now);return true;}catch(PDOException $e){if($e->getCode()==='42501')return false;throw $e;}
 }
 public function request(string $actor,string $op,array $body,int $now):array{
  if($op==='list')return $this->service->request($actor,$op,$body,$now);
  if(!in_array($op,['create','disable'],true))throw new RuntimeException('invalid action');
  // Directory verifies IAM permission before any password lookup or slot acquisition.
  $directory=$this->service->request($actor,'list',[],$now);$name=null;
  foreach($directory['users'] as $user)if($user['id']===$actor&&$user['enabled']===true){$name=$user['username'];break;}
  if(!is_string($name)||!is_string($body['manager_username']??null)||!hash_equals($name,$body['manager_username'])||!is_string($body['manager_password']??null)||strlen($body['manager_password'])<1||strlen($body['manager_password'])>1024)throw new StaffAdminReauthDenied('invalid reauthentication');
  if(!$this->slots->take($actor))throw new StaffAdminRateLimited('reauthentication rate limited');
  return $this->service->request($actor,$op,$body,$now);
 }
}
