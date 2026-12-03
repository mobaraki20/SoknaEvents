<?php
declare(strict_types=1);
namespace SoknaEvents;
use PDO;use RuntimeException;
/** Candidate staff administration, not enabled by either existing entrypoint. */
interface StaffAdminGateway {
 public function directory(string $actor):array;
 public function create(string $actor,string $id,string $username,string $hash,string $role,array $events):array;
 public function disable(string $actor,string $target):array;
}
final class PgStaffAdminGateway implements StaffAdminGateway {
 public function __construct(private PDO $pdo){}
 private function call(string $sql,array $args):array{$s=$this->pdo->prepare($sql);$s->execute($args);$v=json_decode((string)$s->fetchColumn(),true,32,JSON_THROW_ON_ERROR);if(!is_array($v))throw new RuntimeException('invalid response');return $v;}
 public function directory(string $actor):array{return $this->call('SELECT events_core.runtime_iam_directory(?)',[$actor]);}
 public function create(string $actor,string $id,string $username,string $hash,string $role,array $events):array{return $this->call('SELECT events_core.runtime_iam_create(?,?,?,?,?,?::uuid[])',[$actor,$id,$username,$hash,$role,'{'.implode(',',$events).'}']);}
 public function disable(string $actor,string $target):array{return $this->call('SELECT events_core.runtime_iam_disable(?,?)',[$actor,$target]);}
}
final class StaffAdmin {
 public function __construct(private StaffAdminGateway $db,private Runtime $runtime){}
 private static function uuid(mixed $v):string{if(!is_string($v)||!preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',$v))throw new RuntimeException('invalid identifier');return $v;}
 private static function freshId():string{$b=random_bytes(16);$b[6]=chr(ord($b[6])&15|64);$b[8]=chr(ord($b[8])&63|128);return vsprintf('%s%s-%s-%s-%s-%s%s%s',str_split(bin2hex($b),4));}
 private static function fields(array $b,array $k):void{if(array_diff(array_keys($b),$k)||array_diff($k,array_keys($b)))throw new RuntimeException('invalid fields');}
 /** HTTP caller must enforce CSRF, origin, session and shared reauthentication throttling. */
 public function request(string $actor,string $op,array $body,int $now):array{
  self::uuid($actor);
  if($op==='list'){self::fields($body,[]);return $this->db->directory($actor);}
  if(!in_array($op,['create','disable'],true))throw new RuntimeException('invalid action');
  self::fields($body,$op==='create'?['manager_username','manager_password','username','password','role','events']:['manager_username','manager_password','target']);
  if(!is_string($body['manager_username'])||!is_string($body['manager_password']))throw new RuntimeException('invalid reauthentication');
  $current=$this->runtime->login($body['manager_username'],$body['manager_password'],$now);
  if(!hash_equals($actor,$current['actor']))throw new RuntimeException('invalid reauthentication');
  if($op==='disable'){if(self::uuid($body['target'])===$actor)throw new RuntimeException('self disable forbidden');return $this->db->disable($actor,$body['target']);}
  $username=$body['username'];$password=$body['password'];$events=$body['events'];$role=self::uuid($body['role']);
  if(!is_string($username)||!preg_match('/^[a-z][a-z0-9._-]{2,63}$/D',$username)||!is_string($password)||strlen($password)<16||strlen($password)>256||!preg_match('//u',$password)||str_contains($password,"\0")||!is_array($events)||!array_is_list($events)||count($events)<1||count($events)>100)throw new RuntimeException('invalid staff fields');
  foreach($events as $event)self::uuid($event);
  if(count(array_unique($events))!==count($events))throw new RuntimeException('duplicate event');
  $hash=password_hash($password,PASSWORD_ARGON2ID);
  return $this->db->create($actor,self::freshId(),$username,$hash,$role,$events);
 }
}
