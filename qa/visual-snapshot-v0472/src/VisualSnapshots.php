<?php
declare(strict_types=1);
namespace SoknaEvents;
use PDO;use RuntimeException;
require_once __DIR__.'/TicketDelivery.php';
require_once __DIR__.'/EventReport.php';
/** Candidate: only metadata from a permission-checked material/report gateway. No public historical asset URL. */
final class VisualSnapshot {
 public function __construct(private string $root){}
 private static function uuid(mixed $v):bool{return is_string($v)&&preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',$v)===1;}
 private static function fields(array $v,array $keys):bool{return count($v)===count($keys)&&!array_diff($keys,array_keys($v));}
 public function decode(mixed $v):array {
  if(!is_array($v)||!self::fields($v,['revision','display_name','product_name','palette','logo'])||!is_int($v['revision'])||$v['revision']<1||!in_array($v['palette'],['teal','navy','plum','charcoal'],true))throw new RuntimeException('invalid visual snapshot');
  foreach(['display_name','product_name'] as $k)if(!is_string($v[$k])||strlen($v[$k])>1024||trim($v[$k])===''||!preg_match('//u',$v[$k])||preg_match('/[\x00-\x1f\x7f]/',$v[$k]))throw new RuntimeException('invalid visual name');
  $logo=$v['logo'];$encoded=null;
  if($logo!==null){
   if(!is_array($logo)||!self::fields($logo,['id','key','bytes','sha256'])||!self::uuid($logo['id'])||$logo['key']!==$logo['id'].'.jpg'||!is_int($logo['bytes'])||$logo['bytes']<1||$logo['bytes']>1048576||!is_string($logo['sha256'])||!preg_match('/^[a-f0-9]{64}$/D',$logo['sha256']))throw new RuntimeException('historical logo unavailable');
   $path=$this->root.DIRECTORY_SEPARATOR.$logo['key'];if(is_link($path)||!is_file($path)||realpath($path)!==$path)throw new RuntimeException('historical logo unavailable');
   $raw=@file_get_contents($path,false,null,0,1048577);if(!is_string($raw)||strlen($raw)!==$logo['bytes']||!hash_equals($logo['sha256'],hash('sha256',$raw)))throw new RuntimeException('historical logo unavailable');
   $info=@getimagesizefromstring($raw);if($info===false||$info[2]!==IMAGETYPE_JPEG||$info[0]<1||$info[1]<1||$info[0]>1600||$info[1]>1600)throw new RuntimeException('historical logo unavailable');$encoded=base64_encode($raw);
  }
  unset($v['logo']);return $v+['logo_jpeg'=>$encoded];
 }
}
final class PgVisualTicketGateway implements TicketMaterialGateway {
 public function __construct(private PDO $pdo){}
 public function material(string $actor,string $event,string $reservation):array{$s=$this->pdo->prepare('SELECT events_core.runtime_ticket_visual_material(?,?,?)');$s->execute([$actor,$event,$reservation]);$v=json_decode((string)$s->fetchColumn(),true,32,JSON_THROW_ON_ERROR);if(!is_array($v))throw new RuntimeException('ticket unavailable');return $v;}
}
final class VisualTicketDelivery {
 public function __construct(private TicketMaterialGateway $db,private TicketKeyring $ring,private VisualSnapshot $visual){}
 private static function uuid(mixed $v):bool{return is_string($v)&&preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',$v)===1;}
 public function retrieve(string $actor,array $body):array {
  if(!self::uuid($actor)||count($body)!==2||!self::uuid($body['event']??null)||!self::uuid($body['reservation']??null))throw new RuntimeException('invalid request');
  $m=$this->db->material($actor,$body['event'],$body['reservation']);$ticket=TicketDelivery::decodeMaterial($m,$body['event'],$body['reservation'],$this->ring);
  $v=$this->visual->decode($m['visual']??null);if($v['display_name']!==$ticket['display']['brand'])throw new RuntimeException('ticket appearance mismatch');
  return $ticket+['visual'=>$v];
 }
}
final class PgVisualReportGateway implements EventReportGateway {
 public function __construct(private PDO $pdo,private VisualSnapshot $visual){}
 public function events(string $actor):array{return (new PgEventReportGateway($this->pdo))->events($actor);}
 public function summary(string $actor,string $event):array {
  $s=$this->pdo->prepare('SELECT events_core.runtime_event_report_visual(?,?)');$s->execute([$actor,$event]);$r=json_decode((string)$s->fetchColumn(),true,32,JSON_THROW_ON_ERROR);if(!is_array($r)||($r['event']??null)!==$event)throw new RuntimeException('report unavailable');$r['visual']=$this->visual->decode($r['visual']??null);return $r;
 }
}
