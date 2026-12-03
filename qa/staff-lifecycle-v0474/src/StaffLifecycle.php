<?php
declare(strict_types=1);
namespace SoknaEvents;
use PDO;use RuntimeException;
require_once __DIR__.'/StaffAdminHttp.php';
/** Candidate, no active HTTP route. Session epoch comes from the same DB snapshot as the password hash. */
interface StaffLifecycleGateway {
 public function lookup(string $username):?array;
 public function valid(string $actor,string $epoch):bool;
 public function directory(string $actor,string $epoch):array;
 public function change(string $actor,string $actorEpoch,string $target,string $expected,string $op,?string $hash,?string $role,?array $events):array;
}
final class PgStaffLifecycleGateway implements StaffLifecycleGateway {
 public function __construct(private PDO $pdo){}
 private function query(string $sql,array $args):\PDOStatement{$s=$this->pdo->prepare($sql);$s->execute($args);return $s;}
 private function data(string $sql,array $args):array{$v=json_decode((string)$this->query($sql,$args)->fetchColumn(),true,32,JSON_THROW_ON_ERROR);if(!is_array($v))throw new RuntimeException('invalid response');return $v;}
 public function lookup(string $username):?array{return $this->query('SELECT actor,hash,epoch FROM events_core.runtime_iam_login_epoch(?)',[$username])->fetch(PDO::FETCH_ASSOC)?:null;}
 public function valid(string $actor,string $epoch):bool{return in_array($this->query('SELECT events_core.runtime_iam_session_valid(?,?::bigint)',[$actor,$epoch])->fetchColumn(),[true,'t','1',1],true);}
 public function directory(string $actor,string $epoch):array{return $this->data('SELECT events_core.runtime_iam_lifecycle_directory(?,?::bigint)',[$actor,$epoch]);}
 public function change(string $actor,string $actorEpoch,string $target,string $expected,string $op,?string $hash,?string $role,?array $events):array{return $this->data('SELECT events_core.runtime_iam_lifecycle_change(?,?::bigint,?,?::bigint,?,?,?::uuid,?::uuid[])',[$actor,$actorEpoch,$target,$expected,$op,$hash,$role,$events===null?null:'{'.implode(',',$events).'}']);}
}
final class StaffLifecycle {
 public function __construct(private StaffLifecycleGateway $db,private StaffAdminReauthSlots $slots,private string $dummyHash){if(password_get_info($dummyHash)['algoName']!=='argon2id')throw new RuntimeException('invalid dummy hash');}
 private static function uuid(mixed $v):string{if(!is_string($v)||!preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',$v))throw new RuntimeException('invalid identifier');return $v;}
 private static function epoch(mixed $v):string{if(!is_string($v)||!preg_match('/^[1-9][0-9]{0,18}$/D',$v)||(strlen($v)===19&&strcmp($v,'9223372036854775807')>0))throw new RuntimeException('invalid epoch');return $v;}
 private static function fields(array $b,array $k):void{if(array_diff(array_keys($b),$k)||array_diff($k,array_keys($b)))throw new RuntimeException('invalid fields');}
 public function login(string $name,string $password,int $now):array{
  if($name===''||strlen($name)>128||$password===''||strlen($password)>1024)throw new RuntimeException('invalid credentials');
  $row=$this->db->lookup($name);$hash=$row['hash']??$this->dummyHash;
  $ok=password_verify($password,$hash);
  if(!$row||!$ok||password_get_info($hash)['algoName']!=='argon2id')throw new RuntimeException('invalid credentials');
  $actor=self::uuid($row['actor']);$epoch=self::epoch($row['epoch']);
  if(!$this->db->valid($actor,$epoch))throw new RuntimeException('invalid credentials');
  return ['actor'=>$actor,'epoch'=>$epoch,'csrf'=>bin2hex(random_bytes(32)),'expires'=>$now+3600];
 }
 public function valid(array $s,int $now):bool{
  try{$a=self::uuid($s['actor']??null);$e=self::epoch($s['epoch']??null);}catch(RuntimeException){return false;}
  return is_int($s['expires']??null)&&$s['expires']>$now&&$this->db->valid($a,$e);
 }
 /** Caller must enforce origin, CSRF, secure cookies and shared login throttle. In-flight requests already admitted are not cancelled. */
 public function request(array $s,string $op,array $b,int $now):array{
  if(!$this->valid($s,$now))throw new StaffAdminReauthDenied('invalid session');
  $actor=$s['actor'];$epoch=$s['epoch'];
  if($op==='list'){self::fields($b,[]);return $this->db->directory($actor,$epoch);}
  if(!in_array($op,['password','role','reenable'],true))throw new RuntimeException('invalid action');
  self::fields($b,array_merge(['target','expected','manager_username','manager_password'],$op==='role'?['role','events']:['password']));
  $target=self::uuid($b['target']);$expected=self::epoch($b['expected']);if($target===$actor)throw new RuntimeException('self change forbidden');
  $d=$this->db->directory($actor,$epoch);$name=null;$allowed=false;foreach($d['users'] as $u){if($u['id']===$actor&&$u['enabled']===true)$name=$u['username'];if($u['id']===$target&&($u['lifecycle_manageable']??false)===true)$allowed=true;}
  if(!$allowed||!is_string($name)||!is_string($b['manager_username'])||!hash_equals($name,$b['manager_username'])||!is_string($b['manager_password'])||strlen($b['manager_password'])<1||strlen($b['manager_password'])>1024)throw new StaffAdminReauthDenied('invalid reauthentication');
  if(!$this->slots->take($actor))throw new StaffAdminRateLimited('reauthentication rate limited');
  $reauth=$this->login($name,$b['manager_password'],$now);if($reauth['actor']!==$actor||$reauth['epoch']!==$epoch)throw new StaffAdminReauthDenied('invalid reauthentication');
  $hash=null;$role=null;$events=null;
  if($op==='role'){$role=self::uuid($b['role']);$events=$b['events'];if(!is_array($events)||!array_is_list($events)||count($events)<1||count($events)>100)throw new RuntimeException('invalid events');foreach($events as $e)self::uuid($e);if(count(array_unique($events))!==count($events))throw new RuntimeException('duplicate event');}
  else{$pw=$b['password'];if(!is_string($pw)||strlen($pw)<16||strlen($pw)>256||!preg_match('//u',$pw)||str_contains($pw,"\0"))throw new RuntimeException('invalid password');$hash=password_hash($pw,PASSWORD_ARGON2ID);}
  return $this->db->change($actor,$epoch,$target,$expected,$op,$hash,$role,$events);
 }
}
