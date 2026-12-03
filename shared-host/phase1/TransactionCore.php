<?php
declare(strict_types=1);
namespace SoknaEvents\SharedHost;
use PDO; use PDOException; use RuntimeException; use Throwable; use DateTimeImmutable; use DateTimeZone;
require_once __DIR__.'/AutomaticOffers.php';

/** Phase 1 direct-SQL alternative to the standard hold primitive with automatic offers. Not wired to HTTP.
 * Codes, manual discounts, confirmation, and other writers must be ported before activation.
 * Caller is a trusted server adapter; actor and epoch MUST originate in server-side session.
 */
final class TransactionCore {
 public function __construct(private PDO $db) {
  if(PHP_INT_SIZE!==8 || $db->getAttribute(PDO::ATTR_DRIVER_NAME)!=='mysql' || $db->inTransaction())throw new RuntimeException('unsupported connection');
  $db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
  $db->setAttribute(PDO::ATTR_EMULATE_PREPARES,false);
  $v=(string)$db->query('SELECT VERSION()')->fetchColumn();
  $maria=stripos($v,'MariaDB')!==false;
  $normalized=preg_replace('/^5\.5\.5-/','',$v);
  if(!preg_match('/^\d+\.\d+\.\d+/',$normalized,$m)||version_compare($m[0],$maria?'10.6.0':'8.0.16','<'))throw new RuntimeException('unsupported database version');
  $db->exec("SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED");
  $db->exec("SET SESSION time_zone='+00:00'");
  $db->exec("SET NAMES utf8mb4 COLLATE utf8mb4_bin");
  $db->exec("SET SESSION sql_mode='STRICT_ALL_TABLES,NO_ENGINE_SUBSTITUTION,NO_ZERO_DATE,NO_ZERO_IN_DATE,ERROR_FOR_DIVISION_BY_ZERO'");
  $db->exec("SET SESSION innodb_lock_wait_timeout=5");
 }
 private function q(string $sql,array $args=[]):\PDOStatement{$s=$this->db->prepare($sql);$s->execute($args);return $s;}
 private function row(string $sql,array $args=[]):?array{return $this->q($sql,$args)->fetch(PDO::FETCH_ASSOC)?:null;}
 private static function uuid():string{$b=random_bytes(16);$b[6]=chr((ord($b[6])&15)|64);$b[8]=chr((ord($b[8])&63)|128);return vsprintf('%s%s-%s-%s-%s-%s%s%s',str_split(bin2hex($b),4));}
 private static function id(mixed $v):string{if(!is_string($v)||!preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',$v))throw new RuntimeException('invalid identifier');return $v;}
 private static function field(mixed $v,int $max):string{if(!is_string($v)||trim($v)===''||strlen($v)>$max||!preg_match('//u',$v)||str_contains($v,"\0"))throw new RuntimeException('invalid field');return $v;}
 public function lookup(string $username):?array {
  if($username===''||strlen($username)>128)return null;
  $r=$this->row('SELECT id AS actor,password_hash AS hash,auth_epoch AS epoch FROM users WHERE username=? AND enabled=1',[$username]);
  if($r!==null)$r['epoch']=(string)$r['epoch'];return $r;
 }
 public function valid(string $actor,string $epoch):bool{
  self::id($actor);
  $r=$this->row('SELECT auth_epoch FROM users WHERE id=? AND enabled=1',[$actor]);
  return $r!==null&&(string)$r['auth_epoch']===$epoch;
 }
 public function holdStandard(string $actor,string $epoch,array $b):array {
  self::id($actor);
  $fields=['event','type','first','last','phone','source','quantity','key'];
  if(array_diff($fields,array_keys($b))||array_diff(array_keys($b),$fields))throw new RuntimeException('invalid fields');
  $event=self::id($b['event']);$type=self::id($b['type']);
  $first=self::field($b['first'],256);$last=self::field($b['last'],256);
  $phone=$b['phone']===null?null:self::field($b['phone'],64);$source=$b['source'];$qty=$b['quantity'];$key=self::field($b['key'],128);
  if(!in_array($source,['whatsapp','instagram','phone','in_person','other'],true)||!is_int($qty)||$qty<1||$qty>100000)throw new RuntimeException('invalid fields');
  $fingerprint=hash('sha256',json_encode([$event,$type,$first,$last,$phone,$source,$qty],JSON_THROW_ON_ERROR));
  if($this->db->inTransaction())throw new RuntimeException('nested transaction');
  $this->db->beginTransaction();
  try{
   // New portable writers must lock the user, then event, then dependent rows.
   // IAM writers must acquire user locks before mutating role/scope/epoch.
   $user=$this->row('SELECT enabled,auth_epoch,org_id FROM users WHERE id=? FOR UPDATE',[$actor]);
   if(!$user||(int)$user['enabled']!==1||(string)$user['auth_epoch']!==$epoch)throw new RuntimeException('unauthorized');
   $ev=$this->row('SELECT * FROM events WHERE id=? FOR UPDATE',[$event]);
   if(!$ev||$ev['org_id']!==$user['org_id'])throw new RuntimeException('forbidden');
   if(!$this->row('SELECT 1 FROM event_access ea JOIN user_roles ur ON ur.user_id=ea.user_id JOIN role_permissions rp ON rp.role_id=ur.role_id WHERE ea.user_id=? AND ea.event_id=? AND rp.permission=? LIMIT 1',[$actor,$event,'reservations.write']))throw new RuntimeException('forbidden');
   $moment=(string)$this->q('SELECT UTC_TIMESTAMP(6)')->fetchColumn();
   try{$this->q("INSERT INTO idempotency_records(scope,actor_key,idem_key,request_hash,status,created_at) VALUES('hold',?,?,?,'in_progress',?)",[$actor,$key,$fingerprint,$moment]);}
   catch(PDOException $e){
    if(($e->errorInfo[1]??null)!==1062)throw $e;
    $old=$this->row("SELECT request_hash,status,response_safe_json FROM idempotency_records WHERE scope='hold' AND actor_key=? AND idem_key=? FOR UPDATE",[$actor,$key]);
    if(!$old||!hash_equals($old['request_hash'],$fingerprint))throw new RuntimeException('idempotency mismatch');
    if($old['status']!=='completed')throw new RuntimeException('idempotency review required');
    $response=json_decode($old['response_safe_json'],true,16,JSON_THROW_ON_ERROR);$this->db->commit();return $response;
   }
   $tz=new DateTimeZone('UTC');$now=new DateTimeImmutable($moment,$tz);
   if(!in_array($ev['status'],['scheduled','active'],true)||$ev['registration_status']!=='open'||($ev['registration_from']!==null&&$now<new DateTimeImmutable($ev['registration_from'],$tz))||($ev['registration_to']!==null&&$now>=new DateTimeImmutable($ev['registration_to'],$tz)))throw new RuntimeException('registration closed');
   $tt=$this->row('SELECT price_irr,quota FROM ticket_types WHERE id=? AND event_id=? AND enabled=1',[$type,$event]);
   if(!$tt)throw new RuntimeException('invalid ticket type');
   $occupied=(int)$this->q("SELECT COALESCE(SUM(quantity),0) FROM reservations WHERE event_id=? AND (status='confirmed' OR (status='held' AND expires_at>?))",[$event,$moment])->fetchColumn();
   $typeOccupied=(int)$this->q("SELECT COALESCE(SUM(i.quantity),0) FROM reservation_items i JOIN reservations r ON r.id=i.reservation_id WHERE i.ticket_type_id=? AND (r.status='confirmed' OR (r.status='held' AND r.expires_at>?))",[$type,$moment])->fetchColumn();
   if($occupied+$qty>(int)$ev['capacity']||($tt['quota']!==null&&$typeOccupied+$qty>(int)$tt['quota']))throw new RuntimeException('capacity insufficient');
   $rid=self::uuid();$price=(int)$tt['price_irr'];$gross=$price*$qty;
   $offer=AutomaticOffers::calculate($qty,$price,(int)$ev['group_min'],(int)$ev['group_percent'],(int)$ev['gift_paid'],(int)$ev['gift_free']);
   $delta=$offer===null?0:(int)$offer['discount_irr'];
   if($offer!==null){if($delta<=0||$delta>=$gross)throw new RuntimeException('invalid offer amount');$offer['event_version']=(int)$ev['version'];}
   $amount=$gross-$delta;$expires=$now->modify('+24 hours')->format('Y-m-d H:i:s.u');
   $this->q("INSERT INTO reservations(id,event_id,booking_code,first_name_snapshot,last_name_snapshot,phone_snapshot,source,category,status,quantity,expires_at,version,created_by,created_at) VALUES(?,?,?,?,?,?,?,?,'held',?,?,1,?,?)",[$rid,$event,'EV-'.str_replace('-','',$rid),$first,$last,$phone,$source,$price===0?'free':'paid',$qty,$expires,$actor,$moment]);
   $this->q('INSERT INTO reservation_items(id,reservation_id,event_id,ticket_type_id,quantity,unit_price_irr,discount_irr,line_total_irr) VALUES(?,?,?,?,?,?,?,?)',[self::uuid(),$rid,$event,$type,$qty,$price,$delta,$amount]);
   $response=['reservation_id'=>$rid,'status'=>'held','amount_irr'=>(string)$amount,'quantity'=>$qty];
   $this->q("INSERT INTO audit_events(id,org_id,actor_id,action,entity_type,entity_id,request_id,created_at) VALUES(?,?,?,'reservation.held','reservation',?,?,?)",[self::uuid(),$ev['org_id'],$actor,$rid,$key,$moment]);
   if($offer!==null){
    $json=json_encode($offer,JSON_THROW_ON_ERROR);
    $this->q('UPDATE reservations SET automatic_offer=? WHERE id=? AND event_id=?',[$json,$rid,$event]);
    $response+=['gross_irr'=>(string)$gross,'discount_irr'=>(string)$delta,'automatic_offer'=>$offer];
    $this->q("INSERT INTO audit_events(id,org_id,actor_id,action,entity_type,entity_id,request_id,created_at,safe_after_json) VALUES(?,?,?,'reservation.automatic_offer','reservation',?,?,?,?)",[self::uuid(),$ev['org_id'],$actor,$rid,$key,$moment,$json]);
   }
   $this->q("UPDATE idempotency_records SET status='completed',response_safe_json=? WHERE scope='hold' AND actor_key=? AND idem_key=?",[json_encode($response,JSON_THROW_ON_ERROR),$actor,$key]);
   $this->db->commit();return $response;
  }catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}
 }

 /** Version-checked event offer update; no edits to historical reservation prices. */
 public function setOffers(string $actor,string $epoch,string $event,int $version,int $min,int $percent,int $paid,int $free):array{
  self::id($actor);self::id($event);
  if($version<1||!AutomaticOffers::valid($min,$percent,$paid,$free))throw new RuntimeException('invalid offer');
  if($this->db->inTransaction())throw new RuntimeException('nested transaction');
  $this->db->beginTransaction();
  try{
   $u=$this->row('SELECT enabled,auth_epoch,org_id FROM users WHERE id=? FOR UPDATE',[$actor]);
   if(!$u||(int)$u['enabled']!==1||(string)$u['auth_epoch']!==$epoch)throw new RuntimeException('unauthorized');
   $ev=$this->row('SELECT * FROM events WHERE id=? FOR UPDATE',[$event]);
   if(!$ev||$ev['org_id']!==$u['org_id']||!$this->row("SELECT 1 FROM event_access ea JOIN user_roles ur ON ur.user_id=ea.user_id JOIN role_permissions rp ON rp.role_id=ur.role_id WHERE ea.user_id=? AND ea.event_id=? AND rp.permission='events.manage' LIMIT 1",[$actor,$event]))throw new RuntimeException('forbidden');
   if((int)$ev['version']!==$version||!in_array($ev['status'],['draft','scheduled'],true))throw new RuntimeException('stale or immutable event');
   $new=$version+1;$this->q('UPDATE events SET group_min=?,group_percent=?,gift_paid=?,gift_free=?,version=? WHERE id=?',[$min,$percent,$paid,$free,$new,$event]);
   $after=json_encode(['group_min'=>$min,'group_percent'=>$percent,'gift_paid'=>$paid,'gift_free'=>$free,'version'=>$new],JSON_THROW_ON_ERROR);
   $this->q("INSERT INTO audit_events(id,org_id,actor_id,action,entity_type,entity_id,request_id,created_at,safe_after_json) VALUES(?,?,?,'event.offers','event',?,?,UTC_TIMESTAMP(6),?)",[self::uuid(),$ev['org_id'],$actor,$event,self::uuid(),$after]);
   $this->db->commit();return ['id'=>$event,'version'=>$new];
  }catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}
 }
}
