<?php
declare(strict_types=1);
namespace SoknaEvents;
use PDO; use RuntimeException;
interface EventReportGateway { public function events(string $actor):array; public function summary(string $actor,string $event):array; }
final class PgEventReportGateway implements EventReportGateway {
 public function __construct(private PDO $pdo) {}
 private function call(string $sql,array $args):array {$s=$this->pdo->prepare($sql);$s->execute($args);$v=json_decode((string)$s->fetchColumn(),true,32,JSON_THROW_ON_ERROR);if(!is_array($v))throw new RuntimeException('report unavailable');return $v;}
 public function events(string $actor):array {return $this->call('SELECT events_core.runtime_report_events(?)',[$actor]);}
 public function summary(string $actor,string $event):array {return $this->call('SELECT events_core.runtime_event_report(?,?)',[$actor,$event]);}
}
final class EventReport {
 public function __construct(private EventReportGateway $db) {}
 private static function uuid(mixed $v):bool {return is_string($v)&&preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',$v)===1;}
 public function request(string $actor,string $op,array $body):array {
  if(!self::uuid($actor))throw new RuntimeException('invalid report request');
  if($op==='events'&&$body===[]){$rows=$this->db->events($actor);if(count($rows)>200)throw new RuntimeException('report event list limit');return ['events'=>$rows];}
  if($op==='summary'&&count($body)===1&&self::uuid($body['event']??null))return $this->db->summary($actor,$body['event']);
  throw new RuntimeException('invalid report request');
 }
}
