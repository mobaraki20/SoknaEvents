<?php
declare(strict_types=1);
namespace SoknaEvents;
use PDO; use RuntimeException;
interface ReservationAdjustmentGateway { public function detail(string $actor,string $event,string $res):array; public function change(string $actor,array $body):array; }
final class PgReservationAdjustmentGateway implements ReservationAdjustmentGateway {
 public function __construct(private PDO $pdo) {}
 private function call(string $sql,array $args):array {$s=$this->pdo->prepare($sql);$s->execute($args);$v=json_decode((string)$s->fetchColumn(),true,32,JSON_THROW_ON_ERROR);if(!is_array($v))throw new RuntimeException('adjustment unavailable');return $v;}
 public function detail(string $actor,string $event,string $res):array {return $this->call('SELECT events_core.runtime_reservation_adjustment(?,?,?)',[$actor,$event,$res]);}
 public function change(string $actor,array $b):array {return $this->call('SELECT events_core.runtime_adjust_reservation(?,?,?,?,?,?,?,?::bigint,?,?,?)',[$actor,$b['event'],$b['reservation'],$b['version'],$b['operation'],$b['first']??null,$b['last']??null,$b['amount_irr']??null,$b['method']??null,$b['reason'],$b['key']]);}
}
final class ReservationAdjustment {
 public function __construct(private ReservationAdjustmentGateway $db) {}
 private static function uuid(mixed $v):bool {return is_string($v)&&preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',$v)===1;}
 private static function fields(array $b,array $k):bool {return count($b)===count($k)&&!array_diff($k,array_keys($b));}
 private static function text(mixed $v,int $max):bool {return is_string($v)&&trim($v)!==''&&strlen($v)<=$max*4&&preg_match('//u',$v)===1&&preg_match_all('/./us',$v)<=$max&&!preg_match('/[\x00-\x1f\x7f]/',$v);}
 public function request(string $actor,string $op,array $b):array {
  if(!self::uuid($actor)||!self::uuid($b['event']??null)||!self::uuid($b['reservation']??null))throw new RuntimeException('invalid adjustment');
  if($op==='detail'&&self::fields($b,['event','reservation']))return $this->db->detail($actor,$b['event'],$b['reservation']);
  if($op!=='change'||!is_int($b['version']??null)||$b['version']<1||$b['version']>=2147483647||!self::text($b['reason']??null,250)||!is_string($b['key']??null)||!preg_match('/^[a-f0-9]{32}$/D',$b['key']))throw new RuntimeException('invalid adjustment');
  $base=['event','reservation','version','operation','reason','key'];
  $valid=match($b['operation']??null){
   'correct'=>self::fields($b,[...$base,'first','last'])&&self::text($b['first'],80)&&self::text($b['last'],80),
   'cancel'=>self::fields($b,$base),
   'refund'=>self::fields($b,[...$base,'amount_irr','method'])&&is_string($b['amount_irr'])&&preg_match('/^([1-9][0-9]{0,16}|100000000000000000)$/D',$b['amount_irr'])&&in_array($b['method'],['cash','card_to_card','pos'],true),
   default=>false};
  if(!$valid)throw new RuntimeException('invalid adjustment fields');return $this->db->change($actor,$b);
 }
}
