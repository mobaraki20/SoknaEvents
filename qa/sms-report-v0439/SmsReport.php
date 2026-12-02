<?php
declare(strict_types=1);
namespace SoknaEvents;
use PDO; use RuntimeException;
interface SmsReportGateway { public function page(string $actor,string $event,?string $reservation,?string $before,?string $beforeId,int $limit):array; }
final class PgSmsReportGateway implements SmsReportGateway {
 public function __construct(private PDO $pdo) {}
 public function page(string $actor,string $event,?string $reservation,?string $before,?string $beforeId,int $limit):array {
  $s=$this->pdo->prepare('SELECT events_core.runtime_sms_report(?,?,?,?,?,?)');$s->execute([$actor,$event,$reservation,$before,$beforeId,$limit]);$v=json_decode((string)$s->fetchColumn(),true,32,JSON_THROW_ON_ERROR);if(!is_array($v))throw new RuntimeException('sms report unavailable');return $v;
 }
}
final class SmsReport {
 public function __construct(private SmsReportGateway $db) {}
 private static function uuid(mixed $v):bool {return is_string($v)&&preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',$v)===1;}
 private static function timestamp(mixed $v):bool {return is_string($v)&&strlen($v)<=40&&preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}(?:\.[0-9]{1,6})?(?:Z|[+-][0-9]{2}:[0-9]{2})$/D',$v)===1;}
 public function request(string $actor,array $b):array {
  $keys=['event','reservation','before','before_id','limit'];
  if(!self::uuid($actor)||array_diff($keys,array_keys($b))||array_diff(array_keys($b),$keys)||!self::uuid($b['event'])||($b['reservation']!==null&&!self::uuid($b['reservation']))||($b['before']===null)!==($b['before_id']===null)||($b['before']!==null&&(!self::timestamp($b['before'])||!self::uuid($b['before_id'])))||!is_int($b['limit'])||$b['limit']<1||$b['limit']>50)throw new RuntimeException('invalid sms report request');
  return $this->db->page($actor,$b['event'],$b['reservation'],$b['before'],$b['before_id'],$b['limit']);
 }
}
